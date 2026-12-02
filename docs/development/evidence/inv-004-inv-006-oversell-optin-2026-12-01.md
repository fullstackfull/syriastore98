# `INV-006` / `GAP-182` — can a merchant opt in to overselling at all? Measured on both surfaces

**Date:** 2026-12-01 · **Branch:** `wk/store` · **Assignment:** assess the existing pre-order status
against `INV-006`'s "optional and explicit" wording before anything is built; answer whether the
opt-in exists on merchant web and in Flutter, because flipping the default without one would be a
capability removal rather than the fix the plan asked for.

**Nothing in `ProductStockService` or any stock writer was changed.** This is measurement only.

---

## 0. The headline answers, in the order they decide things

| question | measured answer |
|---|---|
| Can a merchant set `stock_order_status` on **merchant web**? | **YES**, in four views, every one shipping `not_allow` **checked** |
| Can a merchant set it from the **Flutter admin app**? | **NO.** The app's product form sends **17** field keys and this is not one of them; the only Dart occurrence is the response model |
| Does the **admin API** accept it? | **YES** — `BackorderPolicy::forCreate($request->stock_order_status)`, and an explicit `allow` round-trips (driven) |
| So would flipping the reader's default remove the opt-in? | **No for merchant web and no for the API.** For Flutter it would make a column the app cannot set decide stock behaviour — but the app's creates **already** land `not_allow` today, so nothing changes for them |
| Is `ORDER_STATUS_PRE_ORDER` the explicit opt-in? | **NO.** It is `orders.delivered_status = 8`, set from **caller-supplied** `order_type`, and **no stock code reads `order_type` at all** |
| Is the assessment the register asks for still outstanding? | **No — it was done 2026-11-26** in the traceability row. `GAP-182`'s register row is the stale half |

---

## 1. The assignment's requirement text is `INV-004`, not `INV-006`, and the distinction is the task

The brief quoted **«منع البيع فوق المتاح افتراضياً»** — *prevent selling above available by
default*. Read from the plan rather than from the brief, that is the 04-B bullet the register pairs
with **`INV-004`**:

| | plan bullet | register id |
|---|---|---|
| `MASTER-PRODUCT-PLAN-v1.0-WITH-AMENDMENTS.md:268` | منع البيع فوق المتاح افتراضياً | **`INV-004`** |
| `:270` | الطلب المسبق الاختياري والصريح | **`INV-006`** |

(`BASE.md:254` / `:256` carry the same two bullets, so the amendments did not move them. The register
states its own caveat: the per-id pairing inside `INV-001…010` is **its ordered reading**, not a
stated mapping — 10 ids, 10 texts, count-matched.)

**They are two clauses and they pull in opposite directions**, which is exactly why "optional and
explicit" cannot be treated as a nicety:

- **`INV-004`** sets the DEFAULT: refuse.
- **`INV-006`** requires the EXCEPTION to exist, be optional, and be explicit.

So the brief's worry — *flipping the default would take away overselling with no way to opt back in*
— is `INV-006` protecting `INV-004` from itself. The right question is therefore not "may we flip
it" but **"is the opt-in reachable on every surface a merchant has"**, which is what was measured.

---

## 2. Merchant web: the opt-in exists in four views and already defaults to strict

| view | control | default |
|---|---|---|
| `resources/views/product/create.blade.php` | `x-ss.choice-group name="stock_order_status"`, three radios | `not_allow` `checked="checked"` |
| `resources/views/product/edit.blade.php` | same three radios | the **stored** value is `checked` (all three arms) |
| `resources/views/product/attribute_combinations.blade.php` | per-variant `stock_order_status_{{ $str }}` | `not_allow` `checked="checked"` |
| `attribute_combinations_edit.blade.php` / `_data.blade.php` | per-variant | stored value |

`tests/Feature/Commerce/BackorderChoiceIsExplicitTest` → **13 passed, 59 assertions**, and one of its
cases (`test_the_web_create_form_default_is_still_what_lands`) exists precisely so the create-form
default cannot move silently. **A merchant clicking through the shipped web form already produces a
non-oversellable product**, and can choose `notify_customer` or `allow` deliberately.

**A vendored module renders the same group with the same strict default:**
`packages/workdo/AuctionProduct/src/resources/views/pages/{create,edit}.blade.php`.

---

## 3. Flutter: no control, no key — measured in the app repository

`/home/user/StoreSyria_app98`, measured over `lib/`:

- `stock_order_status` appears **twice in the whole app**, both in
  `lib/core/model/product_model.dart` — once parsed from JSON (`json['stock_order_status']`), once
  written back into a map in `toJson()`. `stockOrderStatus` appears **four** times: declaration,
  constructor parameter, those two. **No screen, controller or binding reads or sets it.**
- The product create/update request is **not** the model's `toJson()`. It is a hand-built
  `Map<String, String> fields` in `AddProductController`, passed to
  `ProductRepository.addProduct()` → `NetworkHttps.multipartRequest`. Its keys, measured:
  `store_id`, `name`, `category_id`, `description`, `price`, `sale_price`, `product_stock`,
  `trending`, `cost_price`, `status`, `tax_id`, `tax_status`, `shipping_id`, `product_weight`,
  `track_stock`, `stock_status`, `variant_product` — plus `product_id` on update. **`stock_order_status`
  is not among them.**
- Endpoints: `API.addProductUrl = '/addproduct'`, `API.updateProductUrl = '/updateproduct'`, which
  `routes/api.php` routes to `DashboardController::AddProduct` / `UpdateProduct`.
- Pre-order in the app is **display only** — `pre_order` and `order_desc_pre_order` in both
  `translations/en.dart` and `ar.dart`, used by `order_status_badge.dart` and a `filter_tabs.dart`
  tab. There is no pre-order or backorder **management** anywhere in the app.

**So: a merchant cannot opt in from Flutter.** What they get instead is the API's own default, and
that default is already the strict one.

---

## 4. `GAP-182`'s Flutter lead is now stale, and so is the premise of the test that blocks `P04-P1-05`

The brief flagged *"Flutter's `AddProduct()`/`UpdateProduct()` write the column nowhere"* as a lead.
**It was true and it no longer is.** `App\Support\Commerce\BackorderPolicy` is applied at **six**
host writer sites, two of them in the admin API:

```
Api\DashboardController::AddProduct()     forCreate($request->stock_order_status)   | untracked()
Api\DashboardController::UpdateProduct()  forUpdate($request->…, getOriginal(…))    | untracked()
ProductController::store()                parent limb, variant limb
ProductController::update()               parent limb, variant limb (ssVariantValue, NOT_ALLOW)
```

`forCreate()` maps an absent key, `null`, `''`, `0`, an array and a typo to `not_allow`;
`forUpdate()` keeps a stored explicit choice when the key is absent, which is the separate defect of
a PUT demoting a merchant's `not_allow` to oversellable.

**Consequence worth stating plainly: two green tests in this suite now assert opposite things about
the same endpoint.**

| test | what it drives | what it asserts |
|---|---|---|
| `BackorderChoiceIsExplicitTest::test_the_admin_api_create_stores_an_explicit_backorder_choice` | a real `POST /api/admin/addproduct` with **no** `stock_order_status` | the stored value is `not_allow` |
| `CommerceJourneyTest`'s case `test_a_product_with_no_oversell_choice_sells_its_last_unit_twice` — **renamed on 2026-12-02 when the owner's `J74` inverted it; it is now `CommerceJourneyTest::test_a_product_with_no_oversell_choice_is_refused_beyond_its_stock`, and the citation is written out of the `Class::method` shape here because this file is a dated record of a measurement taken before that** | a product row fabricated with `stock_order_status = NULL` | *"premise: the column must be NULL, **which is the state the shipped Flutter admin app leaves every product it creates in**"* |

Both pass, because the pin never goes through the endpoint. **The pin still measures something
real** — the READER permits a stored NULL, and two orders for one unit land with `product_stock` at
`-1` — **but its stated premise names a cause that no longer exists.** The NULL population is now
*legacy rows*, not new Flutter creates, and that changes what the remaining work is: not a default,
a **backfill decision on live data**.

`BackorderPolicy`'s own docblock reserves exactly that to the owner (point 1: *"Reading a stored NULL
as 'refuse' would change the behaviour of every product the Flutter admin app has ever created, on
live data"*). **No row count is offered here**: this container has no production access, and a count
taken off a dev fixture would be a number about the fixture.

*Minor, same family:* that file's docblock bullet still reads *"`AddProduct()` … **never writes the
column at all**. Grep the method"* in the present tense. Its heading scopes it (*"WHAT WAS MEASURED
BEFORE THIS FILE EXISTED"*), so it is not wrong — but it is one heading away from the
`CommerceJourneyTest` docblock that `CLAUDE.md` records as having described a fixed defect in the
present tense for days.

---

## 5. THE FINDING: a seventh and eighth writer family, in a vendored module, still writes NULL and `0`

`BackorderPolicy`'s docblock says *"The column is written from **six** sites across two
controllers."* That census was over `app/`. Over `packages/` as well:

`packages/workdo/AuctionProduct/src/app/Http/Controllers/AuctionProductController.php` writes the
host models — its import is a grouped `use App\Models\{Store, Product, …, ProductVariant, …}`, so
`App\Models\Product` and `App\Models\ProductVariant`, the very rows `ProductStockService`
decrements:

| line | what it writes when the key is absent |
|---|---|
| 296, 574, 1002 | `$request->stock_order_status` → **NULL** |
| 747, 1432 | `!empty($request['stock_order_status_<combination>']) ? … : 0` → the integer **`0`** |

NULL and `0` are both unrecognised, so both read as "allow" at `mustNotOversell()`. Its own form
ships `not_allow` checked, so clicking through is safe; the exposure is a request that omits the
radio and every variant whose combination key is absent — which is the `0` default the host writers
were changed *away* from.

**This is the strongest argument for the reader-side change, and it is a structural one:**
`AuctionProduct` is vendored, and `CLAUDE.md` forbids editing `packages/workdo/` as a shortcut. **So
no write-side policy can ever cover it.** A default that lives in `mustNotOversell()` covers every
writer, vendored ones included; a default that lives in `BackorderPolicy` covers the six it is
called from. That is a reason to put the default at the reader that does not depend on the legacy
backfill question at all.

*Method note:* the grouped `use App\Models\{…}` import is also why a census grepping
`use App\Models\Product;` would have reported this module as not touching products — the same
enumerate-the-safe-set lesson, in an import syntax.

---

## 6. The brief's last question, answered: `ORDER_STATUS_PRE_ORDER` is a LABEL, not the opt-in

Measured end to end:

- **`orders.delivered_status = 8`** → `pre_order` in `App\Support\Api\OrderStatusContract`, rendered
  as `__('Pre Order')` by `OrderDataTable`. `OrderStateDimensions` already records it as *"an order
  TYPE, which is not a state in any of the four dimensions"*.
- **Where the 8 comes from** (`PaymentService`, and the same shape in `PaymentController`,
  `PayUPaymentController`, `AuthorizeNetPaymnetController`):
  ```php
  if (module_is_active('PreOrder') && \Auth::guard('customers')->user()
      && isset($requests_data['order_type']) && $requests_data['order_type'] == 'pre_order') {
      $order->delivered_status = 8;
  } else { $order->delivered_status = 0; }
  ```
  **The flag is caller-supplied.** It is not read from `pre_orders.enable_pre_order`, and not from
  the product's own `pre_order_settings` row. The module's storefront template is literally
  `<input type="hidden" class="order_type" name="order_type" value="pre_order">`.
- **It governs no stock.** `order_type` appears **zero** times in `app/Models/Cart.php` and **zero**
  times in `app/Services/ProductStockService.php`. A pre-order and an ordinary order are identical to
  every stock decision.

**So the pre-order status cannot be the explicit opt-in**, and treating it as one would make a
shopper-supplied field the merchant's permission to oversell.

**But the module's own two tables ARE shaped like `INV-006`**, which is the part worth keeping:

| table | grain | default |
|---|---|---|
| `pre_orders.enable_pre_order` | per **store** | `'off'` |
| `pre_order_settings` (`product_id`, `variant_id`, `available_date`, `qty`, `status`) | per **product/variant** | `status` **0** |

Optional at both levels, explicit at the product level, with an availability date — i.e. *optional
and explicit*, off by default, by construction. And `pre_order_settings` with `status = 1` **is**
read — seven sites in `Api\ApiController` (`PreOrderSetting::where('product_id', …)->where('status', 1)`, matched by seven `enable_pre_order` reads in the same file), all storefront **display**, deciding whether to show the
pre-order affordance.

**What does not exist is the enforcement link.** Nothing checks, when an order arrives tagged
`pre_order`, that the store enabled pre-orders and that the product has a `status = 1` row with
available `qty`. The traceability row already states the converse half: a product with
`pre_order_settings.status = 1` but `stock_order_status = 'not_allow'` is **refused** at checkout, so
a merchant can enable a pre-order the checkout will not take.

*Incidental, vendored, not fixed:* `2024_10_24_094830_add_order_type_to_carts_table.php` adds the
column to `carts` and its `down()` tests `Schema::hasColumn('orders', 'order_type')` — the wrong
table, so the rollback is a no-op. Harmless in production (rollbacks are not run) and in a vendored
file.

---

## 7. The assessment `GAP-182` asks for has already been done — the register row is the stale half

`GAP-182`'s `Next action` reads: *"Assess the existing pre-order status against INV-006's 'optional
and explicit' wording before building anything new."*

`MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s **`INV-006`** row, *first assessed 2026-11-26*, already
carries that assessment and goes further than the brief assumed: it names **both** mechanisms, cites
both plan bullets with `INV-004`'s, reserves the reader and the existing rows to the owner, records
that the two mechanisms are **not wired together**, and its `Next action` is *"put the wiring
question to the owner. Do not close this row on the write side alone."*

**So this is the third instance of the `GAP-305` habit-1 shape in two assignments** (after
`P04-P1-05`, where the artefact existed under a sibling's id): a dated assessment landed in one
document and the bullet that dispatches work, in the other document, was never revised. Here the
two are in **different files**, which is worse than a row contradicting itself, because a reader
checking the row never sees the register and a coordinator reading the register never sees the row.

---

## 8. What the build would be, in the order the dependencies actually run

Stated as options with their costs; **none of it was built, and the sequencing is the coordinator's.**

1. **Reader-side default — `mustNotOversell()` returns true unless the value is a recognised
   permissive word.** This is the only change that covers the vendored `AuctionProduct` writers (§5)
   and any future one. It is also the change that reprices every legacy NULL row, so it carries the
   live-data question below. A stock-path change; independent review either way.
2. **The legacy-row question, which is the owner's and not a default at all.** Either (a) the reader
   treats a stored NULL as refuse — behaviour changes for existing products with no migration, or
   (b) a one-off backfill writes `not_allow` into unrecognised rows — a persistent migration on live
   data. Both are reserved to the owner by `CLAUDE.md` §2; **(b) additionally needs a row count that
   only production can give.**
3. **A Flutter control**, if the opt-in is to be reachable from the app rather than merely defaulted:
   one radio group in `add_new_product_screen.dart` and one key in `AddProductController`'s `fields`
   map. The model already parses `stock_order_status`, so an edit screen would have a value to show.
   Note the shape: the app sends `Map<String, String>`, so the three words go over as-is, and
   `forUpdate()` already preserves a stored choice when the key is absent — so a **partial** rollout
   (create only) is safe.
4. **The pre-order wiring question** — whether enabling a pre-order should imply permitting a
   backorder for that product. The traceability row already has this as the owner's and it is a
   business rule, not an engineering choice. Until it is answered, `pre_order_settings.status = 1`
   plus `stock_order_status = 'not_allow'` stays a merchant-visible contradiction.
5. **Not worth building: a validator.** Three of the writer keys come from the unbounded
   `stock_order_status_<combination>` family (arbitrary merchant text, e.g. `stock_order_status_S-Red`),
   which a validator cannot enumerate. That is why `BackorderPolicy` is read-site rather than a rule,
   and the same reasoning applies to anything proposed for the vendored writers.

---

## 9. What was run

```
php artisan test tests/Feature/Commerce/BackorderChoiceIsExplicitTest.php  -> 13 passed (59 assertions)
php artisan test tests/Unit/Ui/ChoiceGuidanceCoverageTest.php              -> 12 passed (287 assertions)
grep/census over app/, packages/, database/, resources/views/
grep/census over /home/user/StoreSyria_app98/lib (Dart)
blade compileString on resources/views/product/edit.blade.php + php -l     -> no syntax errors
render of components.ss.choice-group with hint=true                        -> see the appendix
```

---

## Appendix — an unrelated live defect found while measuring the opt-in surfaces

**The merchant product EDIT screen renders the literal `1` where two help texts belong, and points
`aria-describedby` at it.** Found by reading the control the brief asked about; reported rather than
fixed, because `product/edit.blade.php` was last touched by a **paused** Phase 2.5 checkpoint
(`598cccdd6`, *"P2.5 safe pause: resumable checkpoint at 119/295 verified"*) and this is an
unfinished edit of theirs. It is on the dev branch as well as here.

```
resources/views/product/edit.blade.php:264     :hint= + HINT1 +      (the Stock Status group)
resources/views/product/edit.blade.php:305     :hint= + HINT2 +      (the Allow BackOrders group)
```

A census over every `.blade.php` for a bound attribute whose value is unquoted finds **exactly these
two sites**, so the shape is contained.

**It is not a 500** — Blade compiles the attribute to `'hint' => true, 'HINT2' => true` and
`php -l` on the compiled output is clean. **It renders, which is worse than failing:**

```html
<fieldset class="ss-choicegroup" data-ss-choicegroup="stock_order_status"
          aria-describedby="stock_order_status-group-help">
    <legend class="ss-choicegroup__legend">Allow BackOrders:</legend>
    <p class="ss-field__hint" id="stock_order_status-group-help">1</p>
```

So a sighted merchant sees a stray `1` twice, in both languages, and a screen reader announces each
group as *described by* "1" — the exact failure `components/ss/choice-group.blade.php`'s own docblock
says it exists to remove: *"a dangling reference is worse than silence, because a reader announces
neither."*

**Why nothing caught it.** `ChoiceGuidanceCoverageTest` is green (12 passed, 287 assertions) and
correct: its `DESCRIBED`, `GROUPED` and `INSTRUCTIONS` tables enumerate the order, shipping, coupon
and roles screens, and **neither product view is in any of them**. An enumerated census is right
about what it lists and silent about everything else — and the component's guard fires on *a hint
nothing references* and on *a reference pointing at nothing*, neither of which is true here, because
both exist and the hint is just meaningless.

**The fix is two lines and the intended text is already in the repository**, as the create form's own
hints:

```
stock_status        "This is what customers see on the product page. It does not change the quantity you hold."
stock_order_status  "Decide what happens when this product runs out of stock." . " " . "Allowing backorders means customers can still order and pay for it."
```

Both strings are already in `create.blade.php` and already have Arabic translations (the coverage
test's "every instruction has a real arabic translation" case passes for the create-form set), so
the fix is a copy, and the product screens should join the census's tables in the same change so the
next unfinished edit is not invisible.
