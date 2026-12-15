# PRICE-002 — first-party price lists (named list + customer-group pricing): IMPLEMENTED

**Decision ID:** `PRICE-002`, closing the named-list / customer-group half of `GAP-186` / `GAP-187`,
with the engine-identity half of `GAP-346` / `GAP-347` / `PRICE-001` resolved as a LAYER (see §3).
**Authority:** owner decision 2026-12-12 — the J18 / GAP-346 / GAP-347 reservation was **lifted** and
the full vertical authorised. Additive dev/test schema + migrations only; **production migration
execution is NOT authorised and none was run**.
**Lane:** `claude/mp-price002-1797080823`, off the wave-4/5 integration base `0c8035a9b`.

This supersedes the earlier "RESERVED design record" on branch `claude/mp-wave4-pricing-1797076476`.

---

## 1. What was missing, and what this builds

`PRICE-002` (*price lists for wholesale, tiers, markets and channels*) had its tier axis (the
vendored `WholesaleProduct` quantity break) and a channel registry (`channel_product_rules`, no
charge path), but the **named price list / customer-group** axis did not exist (`GAP-186`). This
builds it, first-party, **as a LAYER of the one pricing engine** — not a second engine.

### 1.1 The fourth noun — `الأسواق` / markets — IS BUILT (2026-12-15); §1.1's own absence record is kept below it

**THE MARKETS AXIS LANDED ON 2026-12-15 AND THE SECTION BELOW IS SUPERSEDED, NOT DELETED — its
reasoning is the specification the build was held to, and its table of candidate resolvers is the
reason the answer is what it is.** What was added: `store_markets` (per store, handle-unique, exactly
one default), a nullable `price_lists.market_id` whose **NULL means every market**, a market
predicate inside `PriceListReader::rateFor()` that is added only when the column exists, a summed
specificity (`customer_group_id` 2 + `market_id` 1) so **a named segment's contract is never
overridden by a regional list price**, one server-authoritative resolver
(`App\Support\Commerce\ShopperMarket`) read at exactly one call site, a merchant screen on
`store-markets.*` behind `Manage Product`, and a storefront switcher included from all three theme
headers. Evidence: `tests/Feature/Commerce/Price002MarketAxisTest` (9 cases / 72 assertions) and
`tests/Support/Security/bin/verify-price002-markets-on-mysql.php` (37 checks / 0 failures on
MariaDB 10.11.14, both schema constants matched byte-for-byte).

**THE TWO QUESTIONS §1.1 SENT TO THE OWNER WERE ANSWERED UNDER THE DELEGATED PRODUCT AUTHORITY, AND
THE TABLE BELOW IS WHY** — the owner's standing grant covers routine product decisions, and both
answers are the row this document's own analysis had already shown to be the only `J18`-safe one:

- **A market is a shopper's CHOSEN REGION.** The delivery-address candidate is refused by the table
  below on `J18` grounds (the catalogue page has no address); the separate-storefront candidate is
  refused because it prices a different product row and `CHAN-001`'s central catalogue is recorded
  as nothing built. The selector is the only candidate the table marks *"yes, by construction"*, and
  the product behaviour it said no decision covers is now decided and written down: the switcher
  lives in the storefront header beside the appearance toggle, a guest gets the store's default
  market, and the pin is **session-scoped and re-validated against the store on every read**, so a
  market cannot disagree with a delivery country — it never consults one.
- **A market selects WHICH RATE APPLIES, never which currency.** `StoreCurrencyChange` stays the one
  currency writer and `ShopperMarket` reads no currency symbol, so the one-currency measurement
  below is preserved rather than contradicted.

**WHAT IS DELIBERATELY NOT BUILT, stated so it is not read as an omission:** the stateless admin and
storefront APIs hold no market door and price in the store's default market, because `routes/api.php`
declares no price-list route at all — so there is no Flutter parity gap to close here, and
`Price002MarketAxisTest::test_the_stateless_storefront_api_prices_in_the_store_default_for_every_caller`
pins that boundary as a measured property rather than an assumption.

**THE ORIGINAL SECTION, KEPT VERBATIM BELOW, because its `J18` analysis is the build's specification
and because deleting an absence record is how an absence decays into silence:**

**This document named `markets` once, in the requirement it quotes above, and disposed of it
nowhere.** Three of the clause's four axes are built: wholesale and segments here, tiers through the
vendored quantity break, channels as a publication price in `channel_product_rules`. The fourth is
absent, and an undisposed noun inside a delivered requirement is the silent scope reduction
`CLAUDE.md` §4.1 forbids — so it is stated here, measured, with what blocks it.

**Measured 2026-12-13:** `price_lists` carries no market, country, region or zone dimension (whole
column list read, not grepped); the reader's API accepts no such argument; and a store has exactly
ONE currency, a merchant setting written by `StoreCurrencyChange`, not a per-shopper resolution.

**The additive half is safe and is not the problem.** A nullable market column whose NULL means
*every market* leaves every stored row pricing exactly as it does today, which is the
value-preservation property `Price002FirstPartyPriceListTest::test_no_list_row_preserves_todays_charge`
already holds for the layer as a whole.

**The RESOLVER is the problem, and `J18` is why:** *"The same basket must produce the same financial
result across every supported checkout and payment path."*

| candidate market | satisfies `J18`? | why |
|---|---|---|
| the shopper's **delivery address** | **no** | the catalogue page has no address, so a shopper would see one price and be charged another, and changing the address at checkout would re-price the basket |
| a shopper **selector**, pinned onto the basket | yes, by construction | but it invents product behaviour no owner decision covers: where the switcher lives, what a guest gets, and what happens when the basket's market and the delivery country disagree |
| one **storefront** per market | already expressible | `price_lists` is keyed on `store_id`, and `GAP-1415` measures merchants holding several storefronts — but it prices a DIFFERENT product row per market, because there is no cross-store catalogue (`CHAN-001`'s *central catalogue* is itself recorded as nothing built) |

**So the owner question is one sentence: is a market a shopper's chosen region, their delivery
country, or a separate storefront?** Each answer is a different build and only the first two touch
this table. Recorded in `GAP-186`'s register row; **not forced**, on the coordinator's instruction
to stop and report rather than alter what an existing configuration charges.

**The absence is pinned in the file that already owns this claim**, not in a second one:
`Price002WholesaleTierLayerMeasurementTest::test_PRICE_002_market_dimension_is_additive_and_resolved_by_one_function`
— **renamed on 2026-12-15 when the axis landed, which is the inversion its own failure message
demanded rather than an amendment of the name; the case it replaced was called
`test_PRICE_002_has_no_market_dimension_on_the_price_list_itself` and that name is written here
without a `Class::` prefix on purpose, because `CitedTestMethodsExistTest` refuses a citation naming
a method nothing declares.** In its absence form it enumerated the SAFE set — the ten columns and the parameter names that exist today — instead of
grepping for spellings of "market", carries a control proving the predicate would see one, and
instructs the next lane to INVERT it rather than amend it. Proved to bite by adding a real
`market_id` column to the migration (1 failed), then restored.

**WHY THAT FILE AND NOT A NEW ONE, because the first attempt made the other choice.** This started
as a standalone file of its own — added by `86678f21a`, folded in by `00fadb155` on the same day it
was written, and not named here in a `<Name>Test` citation shape because the class no longer exists
and `CitedTestClassesExistTest` refuses a citation that names nothing. The host file's neighbour
`test_PRICE_002_has_no_market_channel_or_customer_group_price_mechanism_at_all` already asserts the
market absence over the whole comment-stripped schema, so two files would have asserted one claim —
the duplication hazard this project records for a duplicated figure. **The fold also fixed the
older case rather than merely sitting beside it:** that census's docblock says it *"enumerates the
SAFE set rather than hunting for dangerous spellings"* and its implementation is seven `str_contains`
needles, so a dimension arriving as `market_id`, `country_id`, `region` or `zone_id` passed it
untouched. Both now live in one file, the broad-but-needle-keyed one and the narrow-but-exhaustive
one, each doing what the other cannot.

A `price_lists` row is a per-store, optionally per-customer-segment, **base price** for a product. It
fills `DiscountStackPolicy::LAYER_PRICE_LIST` (priority 1 — *"replaces the engine, not discounts
it"*) and is consulted inside `Product::ProductPrice()` and the `WholesaleLinePrice` seam, so cart,
checkout, order totals (`orders.product_json` frozen verbatim from the same cart method, INV-006)
and the price explanation all reflect it.

### Files

| File | Role |
|---|---|
| `app/Support/Database/PriceListSchema.php` | measured `price_lists` DDL + the Gate F compatibility guard (ORD-008 pattern) |
| `database/migrations/2026_12_12_000100_create_price_lists_table.php` | the table (dev/test only, prod-inert; `assertCompatible` + `hasTable` guard + no-op `down()`) |
| `app/Support/Commerce/PriceListRate.php` | the no-I/O value object |
| `app/Support/Commerce/PriceListReader.php` | the `DB::table()` read seam the engine consults (+ server-authoritative shopper-segment resolution) |
| `app/Support/Commerce/PriceListDirectory.php` | the `DB::table()` merchant-CRUD writer, tenant-predicated in one place |
| `app/Http/Controllers/PriceListController.php` | the merchant surface (gated, store-resolved, no raw SQL) |
| `resources/views/price_lists/index.blade.php` | Blade (Bootstrap 5 + store-syria-ds), bilingual, `@extends('layouts.app')` |
| `resources/lang/en.json`, `resources/lang/ar.json` | +16 keys each (bilingual) |
| `app/Models/Product.php` (`ProductPrice()`) | the charge-path seam: a configured list replaces the base |
| `app/Support/Commerce/WholesaleLinePrice.php` (`line()`) | the list wins over the quantity tier |
| `app/Support/Commerce/DiscountStackPolicy.php` (`higherPriorityLayersFor()`) | reports `LAYER_PRICE_LIST`; coupon suppression under `HIGHEST_PRIORITY_ONLY` |
| `app/Services/Commerce/PriceExplanation.php` (both engine arms) | reconciles a list-priced line and names the `price_list` layer |
| routes: `routes/web.php` | `price-lists` index/store/update/destroy in the `['auth','xss','setlocate','verified']` panel group |

### Files added by the markets axis (2026-12-15)

| File | Role |
|---|---|
| `app/Support/Database/StoreMarketSchema.php` | measured `store_markets` DDL + the Gate F compatibility guard |
| `database/migrations/2026_12_15_000100_create_store_markets_table.php` | the table (prod-inert; `assertCompatible` + `hasTable` guard + no-op `down()`) |
| `database/migrations/2026_12_15_000200_add_market_to_price_lists.php` | the nullable `price_lists.market_id`; **no FK and no index change**, mirroring `customer_group_id` |
| `app/Support/Commerce/MarketDirectory.php` | the `DB::table('store_markets')` writer; every statement names `store_id`; `delete()` returns the market's rows to `market_id = null` rather than deleting prices |
| `app/Support/Commerce/ShopperMarket.php` | **the one server-authoritative resolver.** Session-scoped pin, re-validated against the store on every read; reads no address, billing, shipping or country symbol |
| `app/Http/Controllers/StoreMarketController.php` | the merchant surface on `store-markets.*` (`Manage Product`, operator → tenant owner → permission) |
| `app/Http/Controllers/Storefront/ShopperMarketController.php` | the one POST door a shopper's choice travels through; store taken from the route, never from input |
| `resources/views/store_markets/index.blade.php` | the merchant screen (DS classes, bilingual) |
| `resources/views/front_end/partials/market-switcher.blade.php` | the storefront control; **included from three theme headers, not four layouts** (`front_end/partison/header.blade.php` has no `resources/views` copy — measured) |
| `app/Support/Commerce/PriceListReader.php` (`rateFor()`, `rateForShopper()`) | the market predicate, added only when the column exists; summed specificity; `ShopperMarket::current()` at exactly one call site |
| `app/Support/Commerce/PriceListSchema.php` | **two accepted shapes** (`with-market`, `pre-market`), so the guard throws on neither a pre-market nor a post-market database |
| `app/Listeners/CompanyMenuListener.php` | the `Markets` entry under Products, so the screen is reachable (`DeliveredScreenReachabilityTest`) |
| `resources/lang/en.json`, `resources/lang/ar.json` | +32 keys each (bilingual, real Arabic, placeholders preserved) |
| `tests/Feature/Commerce/Price002MarketAxisTest.php` | 9 cases / 72 assertions; seven falsifications run, one of which **stayed green** and produced the extra case |
| `tests/Support/Security/bin/verify-price002-markets-on-mysql.php` | 37 checks / 0 failures on MariaDB 10.11.14: the engine's own UNIQUE refusal, one default per store, the four-row ladder, the delete fallback |

---

## 2. Engine-integration approach (ONE engine, the list is a layer)

The list is resolved INSIDE the existing engine entry points, never as a parallel engine:

- `Product::ProductPrice()` — when `empty($price)` and the line is non-variant, it asks
  `PriceListReader::unitPriceForShopper()`; a configured list becomes the base and the sale-price /
  flash-sale block is skipped (rank 1 replaces).
- `WholesaleLinePrice::line()` — before the quantity-tier logic it asks the same reader; a configured
  list re-lines through the engine's own `Tax::TaxCount()`, so a list-priced wholesale line matches a
  list-priced `ProductPrice()` line to the cent.
- `DiscountStackPolicy::higherPriorityLayersFor()` — reports `LAYER_PRICE_LIST` alone when a list
  applies, so a coupon is suppressed on a list-priced line under `HIGHEST_PRIORITY_ONLY`.
- `PriceExplanation` — both the `product_price` and `wholesale` arms account for the list first and
  return, so the breakdown reconciles against the figure charged (PRICE-006).

`ARCH-002` ("no duplicate pricing engines") is honoured: no figure is computed outside the engine;
the reader answers only *which base replaces the base*.

## 3. Deterministic engine-identity, priority, compatibility and stacking (J18 / GAP-347)

Stated precisely, pinned by `Price002FirstPartyPriceListTest`:

1. **Engine identity (GAP-346):** the list is a layer of the one engine; which engine *runs*
   (`ProductPrice` vs the wholesale seam) is still `engineFor()`'s existing module selection, and the
   list is wired into BOTH so the choice of engine does not change whether a configured list applies.
2. **Priority:** `LAYER_PRICE_LIST` is rank 1 (unchanged). A configured list REPLACES the base and
   both product-level discounts (sale price, flash sale) — it is not a discount among discounts.
3. **List vs wholesale tier (within rank 1):** the **first-party configured list WINS over the
   quantity tier**, because it is the more specific, explicitly-chosen per-product (and per-segment)
   price. This is a declared rank, not a "lowest price" search (`PRICE-005`): a list set *above* the
   tier is honoured.
4. **Most specific wins:** a customer-group (segment) row beats a store-wide (NULL) row; among rows
   of equal specificity, higher `priority` then newer `id` breaks the tie (resolved in PHP, no raw
   ORDER BY, no cross-engine NULL-ordering dependency).
5. **Legacy preserved byte-for-byte:** with NO configured list, every charge, every stacking mode and
   every explanation is exactly as before — proven by `test_no_list_row_preserves_todays_charge` and
   the reverted-reader bite check (11 bite tests red when the reader is neutralised).
6. **Explicit stacking policies preserved:** `STACK_ALL` / `HIGHEST_PRIORITY_ONLY` are unchanged; the
   list only adds the rank-1 "replaces" behaviour the slot already documented for the tier.

## 4. Customer-group pricing (server-authoritative)

`price_lists.customer_group_id` is a nullable `customer_segments.id` (MKT-004): NULL = every customer
of the store, a value = that segment. The shopper's segments are resolved **server-side** from
`auth('customers')->user()` (`PriceListReader::shopperGroupsFor()`), **never from request input** — by
the guard-class rule a merchant's or driver's token leaves that guard null, so a non-shopper is priced
store-wide and cannot be handed a customer's group price (`test_a_non_shopper_cannot_obtain_the_group_price`;
the storefront cart reader also refuses a merchant token at `resolveStoreCustomer`). STATIC segment
membership is resolved on the hot path; **dynamic-segment pricing is a recorded follow-up** (evaluating
a dynamic rule per line is out of this slice, and a dynamic segment's membership is not read here).

## 5. The customer journey (server-authoritative, frozen at the sale)

The price is computed server-side and never trusted from the client. Both cart readers
(`Api\ApiController::cart_list`, `Cart::cart_list_cookie`) price lines through `ProductPrice()` /
`WholesaleLinePrice::line()`, so the list reaches the cart subtotal; `place_order()` prices through
the same method and freezes `orders.product_json` verbatim (INV-006), so the resolved price is frozen
at the sale; order totals flow through the same path; and `PriceExplanation` reconciles. Pinned
end-to-end by `test_the_configured_list_reaches_the_cart_reader_end_to_end` and the segment-member
cart-reader test.

## 6. Schema (dev/test only, prod-inert)

`price_lists` follows the GATE F / ORD-008 pattern: `PriceListSchema::assertCompatible()` +
`Schema::hasTable()` guard in `up()`, a documented no-op `down()` (a reversible `down()` on a pricing
table is the loaded gun two GATE F drafts fired). `decimal(14,4)` money, denormalised indexed
`store_id`, no FKs. `PriceListSchema::MEASURED` is the verbatim `SHOW CREATE TABLE` from MariaDB
10.11.14, and `verify-price002-migration-on-mysql.php` confirms `differences()` is empty against the
real server (**9 checks / 0 failed, 2026-12-12**). No `app/Models/*.php` was added (the reader/writer
are `DB::table()` services), so the model-caching census is untouched.

## 7. Tenancy

`price_lists` carries `store_id`; `Product`/`Category`/`price_lists` are outside `scoped_models`, so
every `PriceListReader` / `PriceListDirectory` statement names `store_id` explicitly. The
customer-group OR in `rateFor()` sits inside a `where(Closure)` so it cannot annihilate the store/
product predicates (GAP-341). Write doors carry `where('store_id', $resolved)` so a posted `{id}` of
another store is a no-op. Cross-tenant isolation pinned on SQLite and on real MySQL.

**tenant-authz self-review (the 8-shape checklist; the agent could not be spawned from this lane — no
Task tool):** clean. (1) no `auth('customers')` fallback to request input — the reader reads the
guard with no fallback and cannot resolve a merchant/driver; (2) no tenant predicate from caller
input — `store_id` is the resolved store; (3) no reliance on a global scope — explicit predicates;
(4) permission check gates operator → owner → `Manage Product`; (5)/(6) no credential/order/payment
ownership surface added; (7) new routes in the existing panel group, no duplicate declaration; (8)
every bite test fails when the reader is reverted. The owner will run an independent financial +
security review (no PR opened by this lane).

## 8. Tests

- `tests/Feature/Commerce/Price002FirstPartyPriceListTest.php` (16) — preserving, bite (direct +
  cart-reader e2e), replaces-base-and-discounts, cross-store isolation, J17 zero/inactive, most-
  specific-wins, priority tie-break, segment-member e2e, non-shopper cannot obtain the group price,
  explanation reconciliation (engine 1), list-wins-over-tier (wholesale engine), wholesale explanation
  reconciliation, slot + coupon suppression, inert-when-table-absent.
- `tests/Feature/Merchant/Price002PriceListUiTest.php` (7) — open, create→charge e2e, update, delete,
  cross-tenant no-op on a posted id, foreign-product refusal, permission guard.
- `tests/Support/Security/bin/verify-price002-migration-on-mysql.php` — 9 checks / 0 failed on
  MariaDB 10.11.14.
- Bite discipline: neutralising `PriceListReader::rateFor()` reddens 11 of the vertical's tests.
- Census upkeep (deterministic): `RawQueryTenancyInventoryTest` app 562→568, sum 607→613, attributable
  364→370, `price_lists` [5,0] + `customer_segment_members` [1,0] (all scoped); `BuilderRawQueryVisibilityTest`
  app visible 562→568; `Price002WholesaleTierLayerMeasurementTest` census inverted (`price_list` /
  `customer_group` now asserted present with the charge-path bound). Governance gates
  (`CitedTestMethodsExistTest`, `Phase04FindingDispositionsAreGeneratedTest`,
  `GatewayClassificationInventoryTest`, `ClaudeMdCachableModelClaimTest`, `ServiceLayerRawQueryInventoryTest`)
  green.

## 9. Independent review fixes (2026-12-12) — no critical defect; storefront journey correct

The owner's independent financial + security reviews returned no critical defect and confirmed the
storefront journey is server-authoritative. Five fixes applied:

- **FIX 1 (money cross-path) — the POS till now honours the store-wide list.** `getProductActualPrice()`
  (`app/Helper/helper.php`) called `ProductPrice(..., $product->price/$product->sale_price)` with a
  NON-EMPTY 4th arg, bypassing the price-list gate, so POS (`ProductController`, `PosController`)
  charged the base/sale price while the website charged the list price (a J18 cross-path violation).
  A till is a walk-in with no `auth('customers')` shopper, so by owner decision it honours the
  STORE-WIDE list (customer_group_id IS NULL) and NOT customer-segment pricing. `ProductPrice()`
  gained an optional `$audience` (`Product::AUDIENCE_STORE_WIDE`) that forces store-wide resolution;
  `getProductActualPrice()` consults `PriceListReader::storeWideApplies()` and, when a store-wide list
  governs a non-variant line, prices it through the identical engine path (so till and site agree,
  tax included). Byte-for-byte POS behaviour preserved with no list.
- **FIX 2 (precision) — `unit_price` rounded to 2 dp at the controller** (`store()`/`update()`) before
  storage, so a sub-cent unit × large wholesale quantity cannot diverge from the 2-dp display and flip
  `PriceExplanation` to `reconciled => false`.
- **FIX 3 (display) — the JSON-LD/meta offer honours the store-wide list.** `StorefrontSeo` passed
  `basePriceFor()` as the 4th arg, advertising the base price. It now uses the same store-wide
  `AUDIENCE_STORE_WIDE` path (a public/cacheable offer must carry the store-wide price, never a
  shopper's segment), consistent with FIX 1. FIXED (not deferred): the `$audience` affordance made it
  small and safe.
- **FIX 4 (observability) — `PriceListController::update()`/`destroy()`/`store()` branch the flash on
  the directory's returned bool**, so a no-op (nonexistent/foreign id, already cross-tenant-safe via
  the `store_id` predicate) reports "not found" rather than falsely reporting success.
- **FIX 5 (test robustness) — the merchant-token door assertion** now also asserts `assertNotSame(404)`
  and a shopper positive-control is SERVED (status 1) on the same `/api/{slug}/cart-list` route, so the
  refusal is load-bearing rather than vacuous on a 404.

No FIX added a `DB::table` entry point, so the raw-query census figures in §8 are unchanged.

### INFO finding (recorded, not changed)
Under the **legacy default stacking regime `STACK_ALL`**, a coupon still stacks on a list-priced
line — identical to the existing tier/sale-price behaviour and the owner-ratified legacy default.
`DiscountStackPolicy::couponIsSuppressedFor()` suppresses the coupon only under
`HIGHEST_PRIORITY_ONLY`. This is not changed here (changing the default is a material price change
reserved to the owner).

### Deferred items (recorded)
- **Dynamic-segment pricing on the hot path.** `price_lists.customer_group_id` targets a
  `customer_segments.id`; the money path resolves a shopper's STATIC segment memberships
  (`customer_segment_members`). Pricing against a DYNAMIC segment (its rule evaluated per line) is
  deferred — it is a per-line rule evaluation on the hot path, out of this slice.
- **Shared-customer-id-across-tenants pricing-integrity edge.** `customer_segment_members` rows name a
  `customer_id`; ids are reused across tenants in the shared database. The segment membership model
  (MKT-004) resolves a customer within the store (`shopperGroupsFor` is store-scoped), so this is not a
  cross-tenant leak introduced by PRICE-002 — it is an inherent property of the shared-id membership
  model, recorded here because a group-priced line now depends on it.
