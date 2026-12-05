# `J58` / `INV-006` — pre-order and ordinary backorder are independent explicit permissions

**Owner ruling, 2026-12-02, verbatim:**

> *"Pre-order and ordinary backorder are independent explicit permissions. Enabling one must not
> enable the other."*

This document records what was measured, what was built, and the **Flutter-side note the ruling
owes** — the admin app lives in a second repository (`StoreSyria_app98`), which a separate lane
owns, so nothing here changes Dart.

---

## 1. The two permissions, as the code really holds them

Measured on 2026-12-02 against this tree, not inferred from naming.

| | ordinary backorder | pre-order |
|---|---|---|
| where it lives | `products.stock_order_status`, `product_variants.stock_order_status` — a **host** column | `pre_orders.enable_pre_order` plus per-product `pre_order_settings.status` — **module** tables, `packages/workdo/PreOrder` |
| granularity | per product (and per variant) | per **store**, and the module must be active at all |
| vocabulary | `not_allow` / `notify_customer` / `allow`; see `App\Support\Commerce\BackorderPolicy` | `'on'` / `'off'`, default `'off'` |
| who refuses an oversell | `App\Services\ProductStockService::mustNotOversell()`, plus 27 further `== 'not_allow'` comparisons in `App\Models\Cart` and `Api\ApiController` | nothing — the module **adds** a Pre Order button and an `order_type` on the cart row; it removes no refusal |

So "enabling pre-orders" is a store-level act on module tables, and "allowing backorders" is a
per-product act on a host column. **Neither writer can reach the other's table**, and the oversell
decider reads neither pre-order signal.

---

## 2. What was already true, and what was not

**Already true:** the independence. `mustNotOversell()` names only `stock_order_status`, and the
PreOrder module's own gate (`ViewComposer::boot()`, `PreOrderSettingController::getOutOfStockProductIds()`)
reads `enable_pre_order` and the product's stock and **never** `stock_order_status`. Nothing had to
be changed in either direction.

**Not true, and this is the deliverable:** that a merchant could *find out*.

1. **Nothing on either product form said so.** A merchant who switches the module's store-level
   setting on had no way to learn from `product/create` or `product/edit` that the per-product
   "Allow BackOrders" choice still governs an ordinary sale.

2. **The Arabic form actively denied it — a measured defect, now fixed.** `resources/lang/ar.json`
   translated the existing backorder hint *"Allowing backorders means customers can still order and
   pay for it."* as **«السماح بالطلب المسبق يعني …»** — *allowing **pre-order** means …* — while the
   group's own legend translates "BackOrders" as «الطلبات الخلفية». So the two permissions were one
   word on the Arabic screen, which is the opposite of what `INV-006` asks for. The value now reads
   «السماح بالطلبات الخلفية يعني …», consistent with its own legend.

3. **Nothing asserted the independence**, so a future change could have coupled them silently.

---

## 3. What was built

* **One sentence on both product forms**, as a third clause of the existing "Allow BackOrders:"
  instruction, so it is announced with the group rather than hung off one radio:

  * EN — *"Pre-orders are a separate setting. Turning them on does not allow backorders here."*
  * AR — «الطلب المسبق إعداد منفصل. تشغيله لا يسمح بالطلبات الخلفية هنا.»

  Added to `ChoiceGuidanceCoverageTest::INSTRUCTIONS`, so the length bound (40–160 characters) and
  the real-Arabic-translation rule that govern every other merchant instruction govern this one too.
  `PreOrderAndBackorderStayIndependentTest` asserts in the other direction that the literal is
  declared there, so the notice cannot escape those rules.

* **`tests/Feature/Commerce/PreOrderAndBackorderStayIndependentTest`** — 7 cases. The module is
  absent in a PHPUnit run, and that is asserted as a premise rather than assumed, so three claims
  are testable here: the oversell decision cannot see pre-order state (both answers taken on one
  store); no host decider *names* a pre-order signal (comment-stripped, keyed on the method, with
  the detector proved on a planted copy of the decider's own text); and allowing backorders grants
  no pre-order capability, driven through the real `CartController::product_cartlist()` writer.

* **`tests/Support/Security/bin/verify-preorder-backorder-independence.php`** — the half that cannot
  live in the suite, because the module loads only when an `add_on_managers` row exists *before* the
  application boots and in-process module loading pollutes the process-global Composer `ClassLoader`
  for every later test. A subprocess against a throwaway SQLite file, with the module's own
  migrations run, `pre_orders.enable_pre_order = 'on'`, 21 registered `preorder` routes as the
  load premise, and **both** legs taken on the same store:

  ```
  11 checks, 0 failed
    not_allow  →  insufficient_stock,  product_stock 1 (unmoved)
    allow      →  applied,             product_stock -4
  ```

  No MySQL is needed: nothing in the claim is engine-sensitive — it is about which column a PHP
  decider reads. (Re-measured 2026-12-02 in this container: no `mysqld`/`mariadbd` on `PATH` and no
  `/var/lib/mysql`, so a real-engine run was not available here in any case.)

---

## 4. THE FLUTTER NOTE — what the admin-app lane owes

`StoreSyria_app98` is the shipped **merchant admin** app. It is not in this repository and no Dart
was written for this ruling. Three things, in order of how user-visible they are.

### 4.1 The product form's backorder control, and the same sentence

`Api\DashboardController::AddProduct()` and `::UpdateProduct()` now write the column explicitly
through `BackorderPolicy::forCreate()` / `::forUpdate()`, so the server side is already correct for
every client:

* **a request that omits `stock_order_status` lands `not_allow`** on create (the strict choice, and
  the web create form's own default); and
* **an update that omits it keeps the merchant's stored choice** rather than replacing it with a
  default.

What the app owes is the *merchant-facing* half:

1. Offer the three-way control (`not_allow` / `notify_customer` / `allow`) on its product create and
   edit forms, if it does not already, and **send the field on update** — an app that omits it now
   preserves the stored value, so a merchant who changes the choice on the web will not see the app
   silently revert it, but equally the app cannot change it.
2. Carry the same third sentence beneath that control, in both languages, using the same two
   strings so one wording serves both surfaces:
   * `Pre-orders are a separate setting. Turning them on does not allow backorders here.`
   * «الطلب المسبق إعداد منفصل. تشغيله لا يسمح بالطلبات الخلفية هنا.»

### 4.2 Do not derive one switch from the other in the client

The ruling is a client-side rule as much as a server-side one. The app must not, for example, hide
the backorder control when pre-orders are on, pre-select `allow` because pre-orders are on, or show
one label for both. If the app ever surfaces the store's pre-order setting, it is a **separate**
control with a separate label.

### 4.3 No API change is required, and that is the point

Nothing was added to or removed from any endpoint for this ruling, so there is no contract change
and no compatibility risk for the shipped build. The app's current behaviour is **safe but silent**:
a merchant using only the app gets the strict default and no explanation.

---

## 5. Disposition

| | |
|---|---|
| server-side mechanism | **complete** — unchanged, because it was already independent; now asserted in both directions |
| merchant web interface | **complete** — bilingual notice on both forms, contrast and locale rules carried by the existing instruction ratchet |
| Arabic wording defect | **fixed** — the backorder hint no longer uses the pre-order term |
| Flutter interface | **not done**, specified in §4; owned by the admin-app lane |
| human acceptance | **absent** |

No global counter, per-phase figure or traceability total is moved by this change.
