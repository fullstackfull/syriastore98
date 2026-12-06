# `J62` / `PRD-005` — fixed and flexible product bundles, priced through the engine that already exists

**Owner ruling, 2026-12-02, verbatim:**

> *"Complete fixed and flexible product bundles. A flexible bundle allows selection from
> merchant-defined eligible products with explicit quantity limits and transparent pricing. Support
> merchant-configured pricing rules consistent with the existing pricing engine. **Do not create a
> second pricing engine.**"*

---

## 1. What was actually there — two measurements that change the scope

### 1.1 `bundle_products` holds neither a quantity nor a price

`packages/workdo/BundleProduct`'s table is `product_id`, a JSON list of member ids, `created_by`
and `store_id`. So "two of this and one of that" was not expressible, and neither was "choose three
of these eight". That matches `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `PRD-005` row.

### 1.2 **The vendored "bundle" is a recommendation strip, not a sellable bundle** — finding B

This was not in the register and it changes what "complete" can mean. The module's only storefront
surface is `ViewComposer::boot()`, which pushes `bundle_product_slider.blade.php` — a **swiper of
`<x-product-card>` elements** onto the product-detail page, behind the store's
`enable_bundle_product` setting. There is:

* no bundle line item,
* no bundle price,
* no quantity anywhere,
* nothing at checkout.

The traceability row's *"the fixed half exists"* is a true claim **about the definition table and
its ownership guards** (`BundleProductMemberOwnershipGuard`, `ModuleResourceOwnershipGuard`), and a
reader can easily take it for a working bundle. It is recorded here and in
`App\Support\Commerce\ProductBundle`'s own docblock so the next reader does not.

---

## 2. What was built

Two first-party classes, no migration, no new model, no new raw query.

| | |
|---|---|
| `App\Support\Commerce\ProductBundle` | the definition, the selection limits, and the condition SHAPE the existing engine reads. Pure: no I/O, no money. |
| `App\Services\Commerce\ProductBundleDefinitions` | per-store storage, product and pricing-rule ownership, and the only place the engine's rule row is resolved. |

### 2.1 The line the ruling draws in bold

* **SELECTION is this layer's job.** Which products are eligible, how many of each, how many in
  all. Merchant limits; not money; nothing else in the platform enforces them.
* **MONEY is the engine's job.** `ProductPricingRule::productPricingApply()`, keyed on the store's
  `all_rules_condition` setting and each rule's own `rule_status`. This layer performs **no
  arithmetic on a price** — asserted over its own source with comments stripped
  (`test_nothing_in_this_layer_does_arithmetic_on_money`), so *"no second pricing engine"* is a
  ratchet and not a promise. It also never calls the engine
  (`test_this_layer_does_not_invoke_the_engine`) and never writes the engine's table
  (`test_the_pricing_rule_reader_is_read_only`).

### 2.2 How a bundle's price reaches the engine

A definition names a `product_pricing_rules` row (`pricing_rule_id`) and nothing else about money.
`ProductBundle::engineConditions()` emits that rule's `conditions` in the engine's own vocabulary:

| bundle fact | engine condition |
|---|---|
| a fixed bundle's members must all be present | `cart_items_products` · `all` · the member ids |
| a flexible bundle's eligible set | `cart_items_products` · `at_least_one` · the eligible ids |
| the minimum units the limits imply | `cart_item_quantity_products` · `at_least` |
| the maximum units the limits imply | `cart_item_quantity_products` · `not_more_than` |
| each member's own cap | `cart_item_quantity_products` · `not_more_than` · **that one id** |

Every emitted key is checked against the engine's own evaluator **arm for that condition type**, so
a key of our own invention cannot pass — a key the engine ignores turns a conditional discount into
an unconditional one.

`fixed_price`, `percentage_discount` and `fixed_discount` stay entirely the merchant's choice on the
rule itself. This layer never reads them.

---

## 3. What could NOT be expressed through the existing engine — five findings

Each is stated rather than worked around, because working around one would be building the second
engine the ruling forbids.

**3.1 "How many of the eligible products were chosen" is not an engine condition.**
`cart_item_quantity_products` sums *quantities*; `cart_item_count` counts the *whole cart's* lines.
Neither counts distinct products within a set. So `select_min` / `select_max` are enforced by
`ProductBundle::refusalForSelection()` and are stated to the engine only as the quantity bounds they
imply. Two units of ONE eligible product satisfy the engine's "at least 2" condition and are refused
here. **This is validation, not pricing**, which is why it does not cross the ruling's line.

**3.2 A single total for a flexible bundle is not expressible.** `discount_type => 'fixed_price'` is
applied PER UNIT — the engine's own arm computes `final_price = discount_value * qty`. So *"any
three for 99"* cannot be stated. *"33 each once you take at least three of these"* can, and is a
different offer. A FIXED bundle has no such limit: the bundle is itself a product and its own
`products.price` is the total.

**3.3 A bundle cannot be one cart line.** `carts` has no bundle grouping column and the engine prices
lines. A bundle is therefore a set of separately-discounted lines. Nothing here writes a cart row.

**3.4 `only` is unusable for a bundle.** It requires the cart to be EXACTLY the selected set, so it
would refuse a shopper who put anything else in their basket — a shop-wide exclusivity rule, not a
bundle. `all` and `at_least_one` are used instead.

**3.5 A per-member cap costs one condition per member.** `cart_item_quantity_products` sums its set,
so a cap stated over the whole eligible set bounds the total and not the member. The `conditions`
document therefore grows with the member count.

---

## 4. A defect in the engine, contained rather than fixed — finding A

**Measured in `ProductPricingRule`:** every condition arm can only falsify the running flag —
`$condition_json_check = false`, **728** occurrences — except `cart_items_products`, which
**assigns** it:

```php
$condition_json_check = !empty(array_intersect($cartProductIds, $selectedProductIds));   // 41
$condition_json_check = empty(array_diff($selectedProductIds, $cartProductIds));         // 82
```

The arms run in a single `foreach` over the stored JSON, so **a `cart_items_products` condition
placed AFTER a quantity condition overwrites that condition's refusal** and the discount applies to
a basket that does not qualify. `date_and_time` has the same shape.

That file must not be edited (`CLAUDE.md` §2; enforced by `guard-no-workdo-changes.sh`), so the
defect is **contained**: `engineConditions()` always emits the set-membership condition **first**
and never emits a second one. The three counts above are pinned by
`test_the_vendored_condition_hazard_is_still_there`, so an upstream correction reddens it and the
ordering rule can be re-read rather than carried forever — and a new assigning arm reddens it too,
because the containment might then be insufficient.

**This is a lead about the engine's other callers, not a finding against them.** Any
merchant-configured rule whose conditions happen to be stored in that order is affected, and the
module's own repeater UI decides the order. Reaching it needs a rule with both kinds of condition.

---

## 5. Tenancy

Three predicates, none of them from a request.

1. **The `settings` read and write name `store_id`.** `Setting` carries no global scope at all.
2. **Every product a definition names must belong to the store.** `Product` carries `StoreScope` but
   is **not** in `config/tenancy.php`'s `scoped_models`, so the scope adds no predicate for any
   principal — that was the S19 stock drain. The check **asks about the rows, not the values**: the
   lookup runs WITHOUT a store filter and refuses if any matched row is foreign, so *"missing"* and
   *"someone else's"* stay different answers (`UNKNOWN_PRODUCT` vs `FOREIGN_PRODUCT`).
3. **The pricing rule must belong to the store.** Otherwise store A borrows store B's discount,
   which is a money defect and not a confidentiality one.

A store-less product (`products.store_id IS NULL`) is **refused** here, which is stricter than the
storefront cart writer's provable-mismatch rule. That asymmetry is deliberate: the cart writer's
tolerance is load-bearing for a working storefront, and a new definition inherits nothing.

---

## 6. Why a `settings` row and not a new table

Three reasons, all load-bearing, and the cost is stated.

1. **No migration.** `CLAUDE.md` §2 reserves persistent migrations to the owner and this branch is
   authorised for development and test only. A definition layer needing a table would be a layer
   that does not work where it ships.
2. **No new model.** A file in `app/Models/` cannot be added without an edit to CLAUDE.md's
   model-caching paragraph, whose totals are asserted against `glob('app/Models/*.php')`.
3. **No new raw query.** Three censuses count `DB::` entry points in `app/` by directory, and
   `BuilderRawQueryVisibilityTest` is **already red on this branch** (it declares 287 against a real
   288; measured identical at the branch tip `2c9cf7423`), so an addition would be indistinguishable
   from the cause.

**The cost:** one JSON document per store rather than one row per bundle, so there is no index on a
bundle and no `ORDER BY`. Acceptable for a record read once per product page and written from a
form; the thing to revisit if bundles ever need listing at scale.

The engine's own rule row is read through an anonymous **read-only, non-`Cachable`** Eloquent model
rather than the vendored class, for three measured reasons recorded on the method — the chief one
being that the vendored class is not autoloadable when the module is not registered, even where the
table exists, so requiring it made a bundle's price unresolvable for a reason unrelated to the data.

---

## 7. Evidence

| | |
|---|---|
| `tests/Unit/Commerce/FlexibleBundleThroughTheExistingEngineTest` | 16 cases — the definition, the selection reasons, the engine's vocabulary, the ordering containment, the vendored-hazard pin, and the two "no second engine" censuses |
| `tests/Feature/Commerce/ProductBundleDefinitionTenancyTest` | 14 cases — storage, both ownership questions, the module-absent path, and a round trip through **the engine's own `json_decode`** (no associative flag, which is what the engine does) |
| `tests/Support/bin/mutate-j62-product-bundles.py` | **30 mutations, all caught** |
| `tests/Unit/Commerce/ShopperBundleSelectionContractTest` | 18 cases — the stored document, the reason set measured against the constants the two producing classes DECLARE (so a new reason with no sentence fails), one distinct sentence per reason, the member locator agreeing with the engine, and four source ratchets: no money arithmetic beyond the one allowed statement, no stock vocabulary at all, no database read from the order-line reader, and exactly two `refusalForSelection(` sites |
| `tests/Feature/Storefront/ShopperBundleSelectorTest` | 25 cases — both kinds rendered, the six refusal constants each as its own flash sentence WITH a positive control, Arabic/RTL, the dark-mode utility set read out of `storefront-appearance.css` rather than hard-coded, accessible names, two cross-store refusals, basket persistence and grouped removal with a loose-line control, re-validation after the merchant tightens or withdraws the definition, the order slice, and the column-absent arm driven by DROPPING the column |

The shopper slice's own three defects were all found by those cases and none of them was visible to
a status code — two instances of the Blade compiler trap inside the comments explaining the code
(a raw-PHP directive named in a comment, then a comment delimiter quoted in a comment), and a
directive named in a JavaScript comment, which Blade compiled into a push nothing closed and
PHPUnit reported as nine RISKY tests with no failure and no error. The tenancy case was separately
mutation-proved: `BundleSelectionController::basketOwner()`'s `P4-F003` comparison was replaced by
`if (false)`, which reddened it, and the mutation reverted.

Three of those mutations found real defects in this work, which is why they exist:

* a **present-but-unparseable `pricing_rule_id` degraded to "no rule"** — a merchant who chose a
  discount would have been shown a bundle without one, no refusal and no explanation. Absent and
  unusable are now different facts;
* the engine-vocabulary census asked whether a key occurred **anywhere** in the 8,600-line engine,
  and a mutation renaming `cart_items_products_selected` to `selected_products` survived it —
  because `->selected_products` is a **real** engine key, read 82 times, for `buy_x_get_y`. The
  census is now scoped to the condition's own arm;
* the identifier parser's `filter_var` was asserted only against `'x'`, which `is_numeric` refuses
  too. `'5.9'`, `5.9` and `'1e2'` are the inputs that separate them — they cast to the real row ids
  5, 5 and 100.

---

## 8. Disposition — what is NOT done

| | |
|---|---|
| fixed and flexible definitions, with per-member quantities | **built** |
| explicit selection limits, with a distinct reason for every refusal | **built** |
| pricing through the existing engine, with no second engine | **built**, and ratcheted |
| tenant isolation on products and on the pricing rule | **built**, mutation-proved |
| **a merchant UI for composing a bundle** | **BUILT, 2026-12-05 (LATE NIGHT)** — `App\Http\Controllers\ProductBundleDefinitionController` on `product-bundle.{index,store,destroy}`, `resources/views/product_bundle/`, an entry point from the product row, 52 keys in both language files. The row's own prediction held: it was its own slice, it needed no vendored edit and no migration, and `ProductBundle`'s refusal vocabulary was already the validation contract. `ProductBundleComposerScreenTest` **20 cases** and `ProductBundleDefinitionTenancyTest` **15** (35 passed / 123 assertions); `mutate-j62-bundle-composer.py` **14 mutations, 13 caught + 1 declared survivor**, two of them on the Arabic half. **The independent authorization review of the slice found no cross-tenant access and one LIVE defect in THIS layer, confirmed by execution:** `ProductBundleDefinitions::forget()` wrote the document unconditionally with a `null` owner, so the first DELETE for a store with no `settings` row violated `settings.created_by`'s NOT NULL — invisible to every case in both suites, because each one calls `remember()` first. Fixed by an early return plus an `auth()->id()` fallback in `writeDocument()`, and both halves are now mutation-driven. It also found that `rulesFor()`'s store predicate and `destroy()`'s permission had no instrument at all, which is the point worth carrying: a mutation roster measures the TESTS, so a door with no test has no mutation either. Two read methods were added below it — `ProductBundleDefinitions::rulesFor()` and `ProductBundle::allowedRangeOf()` — and §6's three source censuses still pass (16 cases / 136 assertions). |
| **a shopper-facing flexible selector** | **BUILT, 2026-12-06** — `resources/views/front_end/pages/bundle-selector.blade.php`, included by the product page, posting to `App\Http\Controllers\BundleSelectionController::add()`. Every submission goes through `ProductBundle::refusalForSelection()`, exactly as this cell predicted, and each of the six reasons reaches the shopper as its own sentence in both languages (`App\Support\Commerce\BundleRefusalMessages`). `ShopperBundleSelectorTest` **25 cases** with `ShopperBundleSelectionContractTest`'s **18** (43 passed / 459 assertions). |
| **a bundle as one purchasable cart line** | **SUPERSEDED, 2026-12-06 — and the row's own second clause was the thing to drop, not its first.** It is still true that `carts` has no grouping column and that one line cannot carry a bundle. What was wrong was treating ONE LINE as the requirement: §2's finding 3 already says the engine prices LINES, so a bundle is **bought as its member lines** — each an ordinary `carts` row — and the grouping is one nullable TEXT column (`App\Support\Commerce\CartBundleSelection`, development and test only, `down()` a documented no-op). That shape needs **no change to pricing, to `ProductStockService`, or to any of the nine near-copies of the checkout block**: the merchant's named rule prices the lines through the existing engine, member stock is consumed by the unchanged checkout path, and the order records the selection because the two cart readers write one additive `bundle` key that `orders.product_json` already copies verbatim. |
| **complementary products** (`PRD-005`'s third noun) | ~~still not located~~ **— STALE WHEN WRITTEN, corrected 2026-12-05.** They are built and reachable: `App\Http\Controllers\ProductComplementController` on four named routes with an entry point from the product row. This cell said otherwise for three days because it was copied from the gap register rather than measured, which is the duplicated-figure hazard arriving in a disposition table. |
| human acceptance | absent |

`PRD-005` therefore stays **partially implemented** — human acceptance is absent and no per-phase
verified figure moves — but the shopper journey is no longer the gap: clause (ii) is engineered end
to end, from the product page to the order-detail screens.

### 8.2 THE ORDER-DETAIL HALF OF THAT SENTENCE WAS FALSE UNTIL IT WAS DRIVEN (2026-12-06)

The paragraph above says "from the product page to the order-detail screens", and every step of it
was true except the last. Both screens render `BundleOrderLine::sentence($item, $order['product'])`
— and `Order::order_detail()` **rebuilds every `product_json` line into a fixed list of keys**
(`product_id`, `image`, `name`, `orignal_price`, `total_orignal_price`, `final_price`, `qty`,
`variant_id`, `variant_name`, `return`), so the bundle key was discarded on the way to both of them.
**Every bundle bought printed nothing on either screen**, and the failure was silent in both
directions, because a line with no bundle is unmarked as well.

Nothing in this document's §7 evidence could see it. Every case there renders the basket, or reads
the SLICE a checkout copies; the two order views had never been rendered from an array that had been
through `order_detail()`. What found it was a journey — `tests/Feature/Journeys/`
`BundleAndComplementPurchaseJourneyTest` (4 cases / 125 assertions, five mutants killed), written
for `P04-P9-01` and recorded in that row and in
`docs/development/phase-4/P04-P9-01-REACHABILITY-AND-JOURNEYS.md` §4.6 — which drives a real
purchase to a real `orders` row and then opens both screens. **The lesson is the one this project
keeps paying for: a slice that ends at a surface it never rendered has not been measured at its
end.**

Fixed by preserving the key **only when the line carries one**, so an order written before this
feature leaves `order_detail()` byte-identical, the Flutter admin app's `order-detail` payload
included. The merchant screen's `data-ss-line-bundle` marker also now wraps the badge **and** the
sentence, as the shopper's always did — one reader serves both screens, where before a harness that
found the marker on the merchant screen read the label and not the members.

**And one product rule was measured rather than changed:** a GUEST cannot open their own order
screen at all. `OrderDocumentAccessGuard` refuses a guest order to an anonymous caller on
`orders.is_guest` (P1-ORD-09), so for a guest purchase the merchant's screen is the only one that
shows what was bought as a bundle. That is pre-existing, deliberate and outside this lane's remit;
it is stated here because "the shopper sees the members on their order" is only true of a shopper
who was signed in when they bought.

### 8.1 Decisions taken under lane authority, 2026-12-06

Recorded here because the lane was instructed to decide rather than stop, and each one is a product
rule a later reader would otherwise have to re-derive.

1. **A bundle is bought as its member lines.** See the superseded row above. The alternative — one
   synthetic cart line for the parent — would have needed a price of its own, which is the second
   pricing engine the ruling forbids in bold, and a stock decrement the existing service does not
   know how to make.
2. **Re-validation on the way to checkout INFORMS; it does not block.** A definition can change
   after a line was added, so `cart-bundle-notice` re-asks the engine on every basket render and
   prints the refusal's own sentence with a one-click remove. It does not refuse the order: such a
   basket is still priced CORRECTLY — it simply stops qualifying for the bundle rule and each line
   is charged its ordinary price — and blocking would mean editing nine near-copies of the checkout
   block to refuse a basket the money path already handles. The residual is therefore: a shopper
   can check out a bundle that no longer matches its definition, undiscounted, having been told so.
3. **A bundle member must be a non-variant product.** The composer collects a `product_id` and a
   quantity and cannot name a variant, and `CartController::product_cartlist()` refuses a variant
   product with no variant chosen — so such a member is un-addable by construction. The selector
   says so on the member rather than reporting it as a stock problem.
4. **An unsellable member makes the bundle unavailable, not the selection invalid.** The member is
   listed with its reason (never hidden: a shopper shown four of five members reads the fifth as
   never having existed) and has no control; when what remains cannot satisfy the definition the
   whole chooser is replaced by one sentence.
5. **The bundle block is on the cart page and the checkout summary; the narrow sidebar carries only
   the per-line badge.** Three surfaces render the basket and the same shopper reaches all three,
   so the badge is on every one — `GAP-241`'s own first fix was a key added on one arm only.

---

## 9. Two findings for the gap register — this lane's reserved block is `GAP-900`-`GAP-919`

**NEITHER ID IS WRITTEN HERE, AND A CENSUS IS WHY — it was right and this section was wrong.**

The first version of this section assigned two ids out of that block and cited them bare.
`CitedGapIdsAreRegisteredTest` turned red and said what it is for:

> *"An id is a promise that a row somewhere says what it means… three pieces of finished work, one
> of them a money-formatter defect, that a reader meeting the id in a comment could not resolve."*

There are no rows, so the promise was empty. Creating them needs the register's own header figures
moved, which this lane is instructed not to do — so the findings are named rather than numbered, and
the integrator assigns the two ids out of the block above when the rows go in. The block is written
as a RANGE, which is the exclusion that test documents for exactly this state.

### Finding A — the pricing engine's `cart_items_products` arm overwrites a preceding refusal

§4 has the measurement: 41 + 82 assignments against 728 falsifications, in four evaluator copies.

**Scope.** Any merchant-configured rule whose stored `conditions` happen to put a set-membership
condition after a quantity, customer, guest, login or date condition — and the module's own repeater
UI decides the order, so a merchant can produce it by dragging a row. **Consequence:** the rule
applies to a basket that does not qualify, which is a money defect.

**A LEAD, NOT A FINDING AGAINST A LIVE STORE.** Reaching it needs a rule carrying both kinds of
condition, and nothing here measured how many such rules exist. Contained for bundles only, by
condition order.

**Remediation is in `packages/workdo/`**, so it needs one of the host-side routes the skill records —
a view or DataTable override, a container binding, or a listener — none of which can reach a method
body. The honest options are a first-party re-shaping of a rule's stored `conditions` on write, or
an upstream report.

### Finding B — `BundleProduct` is a product-detail carousel and the register reads otherwise

§1.2 has the measurement. Not a security or money defect: a **scope-reporting** one. The `PRD-005`
row's *"the fixed half exists"* is true about `bundle_products` and its ownership guards, and false
about anything a shopper can buy — and two lanes could read it opposite ways.
