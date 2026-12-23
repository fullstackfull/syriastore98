# Store Syria — Commerce domain (cart, coupons, shipping, tax, payments, orders, returns, delivery)

Repo B: `/home/user/syriastore98` read at commit `1eebc721463c85aaf527ff7f669371e9fa1d050f` (read-only; nothing executed).
Every `path:line` below is relative to that repo unless prefixed `repo-A`. No `.env` was opened; no secret value is quoted.

Legend
- **CONFIRMED** = read in code at this commit (path:line given).
- **INFERRED** = a consequence deduced from confirmed code, not executed/measured here.
- **UNKNOWN** = could not be settled from the repository.
- Register IDs (`NEW-…`, `R4-…`, `SEC-…`) refer to `docs/STABILIZATION-REGISTER.md`; those rows are cited, not re-audited.

Withheld material (D-023): this repository is public. Security-relevant observations on the customer API (areas: authentication, authorization, input validation, payment verification, secrets handling, logging/privacy, availability, configuration) were handed to the owner out of band and are deliberately not described in this file. Silence on transactions, stock, totals, ownership, identity or payment handling in a section below means "withheld", never "verified safe". Where a marker says "details withheld", the full text is in the owner's private archive.

---

## 0. Headline findings (one screen)

1. **Carts are server rows, keyed by `customer_id` + `store_id`, not sessions.** `carts` table (`database/migrations/2024_01_18_103138_create_carts_table.php`), `App\Models\Cart::$fillable = ['customer_id','product_id','variant_id','qty','price','cookie_session_id','store_id']` (`app/Models/Cart.php:19-21`). The web storefront's guest cart uses `cookie_session_id` + `Cart::cart_list_cookie()`; the mobile API never writes a cookie cart. CONFIRMED.
2. **Every commerce API route, including every `-guest` route, now requires a valid Sanctum bearer token.** `custom.auth` returns 401 with no bearer (`app/Http/Middleware/CustomAuth.php:56-58`), and `place-order-guest`, `cart-check-guest`, `search-guest` all carry `custom.auth` (`routes/api.php:73,105`). INFERRED consequence: anonymous guest checkout over the API is not possible at this commit.
3. **There is no customer login route in `routes/api.php`.** `AuthController::login()` exists (`app/Http/Controllers/Api/AuthController.php:137-211`) but the only routes bound are `register`, `forgot-password-*`, `logout` (`routes/api.php:46-54`). The only API login routes are `adminlogin` (:47, :134) and `delivery-login` (:333). CONFIRMED. Customer token issuance (authentication): details withheld from the public repository (D-023). Cross-domain: see the auth reader; recorded here because every commerce call depends on it.
4. **Authorization** of customer-scoped calls: details withheld from the public repository (D-023).
5. **Three API order writers exist and they disagree.** `place-order`/`place-order-guest` → `place_order()` (`ApiController.php:2944-3457`, writes `payment_status = 'Unpaid'` at :3243); `order-save` → `ordersave()` (:6734-7291, derives `payment_status` through `PaymentVerificationService::resolveOrderPaymentStatus()` at :7166-7171); `confirm-order` → `confirm_order()` (:5929-6182) is a **preview only** — it writes nothing.
6. **`payment-list`** returns the payment methods enabled for the store (§6.1). A Store Syria adapter consumes only the client-facing fields (`status`, `name`, `name_string`, `image`, `detail` and, for Stripe, the publishable key).
7. **Paymera is not offered by `payment-list`** (no `paymera` entry among indices 0-51, `ApiController.php:1911-2925`). Paymera's real flow is web-only: `PaymentService::processPaymera()` posts to the gateway's create-payment endpoint with callback/trigger URLs (`app/Services/PaymentService.php:392-401`; hosts withheld from the public repository (D-023)).
8. **COD is `Paid` at order time by default** (`config/services.php:156-158` → `COD_SETTLEMENT=order`; `PaymentVerificationService.php:171-193`), opt-in `delivery` policy settles in `OrderController::order_status_change()` (`app/Http/Controllers/OrderController.php:907-920`). Register `NEW-COD-OFF`. CONFIRMED.
9. **Customer cancel and return paths.** `order-cancel` resolves through `resolveChangeableOrder()` (`Api/DashboardController.php:3917-3947`), which serves merchant-side and delivery-boy callers only — a **customer** token falls through to `'Order not found.'` (INFERRED). The customer-facing transitions are `order-status-change` (`cancel`, `return`) and `product-return` (§7.8).
10. **Order lifecycle vocabulary** (CONFIRMED, `app/Models/Order.php:131-150`, `database/migrations/2024_01_23_061635_create_orders_table.php`): `delivered_status` 0 Pending, 1 Delivered, 2 Cancel, 3 Return (with `return_status` 1 request / 2 approved / 3 cancelled), 4 Confirmed, 5 Picked Up, 6 Shipped, 8 Pre-order (module); `payment_status` `Paid` | `Unpaid` | `Pending` (the last from `PaymentVerificationService::STATUS_PENDING`, :43); `payment_type` string key (`cod`, `bank_transfer`, `stripe`, `paymera`, … 52 values in `PaymentController::getValidPaymentTypes()` :1374-1385).
11. **Invoices, tracking and refunds are web-only.** Receipt `GET order-receipt/{encrypted id}` (`routes/web.php:1265`), shipping label PDF (:1178), tracking `POST {slug}/order-track` (`routes/customer.php:85`), refund request `POST {slug}/order-refund-request/{id}` (`routes/customer.php:332`, `AccountProfileController.php:923-983`). No `/api` route exists for any of them. CONFIRMED by reading all 407 lines of `routes/api.php`.
12. **Delivery Syria integration is three pieces**: (a) a shipping method literally named `'Delivery Syria'` whose cost is `total weight × cost` (`app/Http/Controllers/CartController.php:423-442`, zone method list `app/Models/ShippingZone.php:19-24`); (b) an inbound status webhook `POST /api/delivery-syria/orders/update-status` (authenticated per store; mechanics withheld from the public repository (D-023)), statuses 0-6 (`Api/DeliverySyriaOrderController.php:85-101`); (c) a merchant parcels page that calls a Delivery Syria parcel-list endpoint (`app/Http/Controllers/DeliverySyriaController.php`; URL withheld from the public repository (D-023)). A second webhook `POST /api/delivery-syria/status` syncs Zid orders (`DeliverySyriaStatusController.php:59-291`). CONFIRMED.
13. **Logging/privacy**: details withheld from the public repository (D-023).

---

## 1. Transport and envelope (applies to everything below)

| Item | Status | Evidence |
|---|---|---|
| Base path | CONFIRMED | API routes file is `routes/api.php` (`bootstrap/app.php:10`), so every path is `/api/...`. Customer routes are `POST /api/{slug}/<action>`; admin routes `/api/admin/<action>` (`routes/api.php:133`). |
| Store resolution | CONFIRMED | `getStore($slug)` = `Store::where('slug', $slug)->first()` (`app/Helper/helper.php:2406-2409`). Most handlers return `{"status":0,"message":"Store not found.","data":{"message":"Store not found."}}` on miss. |
| Success envelope | CONFIRMED | `{"status":1,"message":"...","data":<payload>}` (`app/Traits/ApiResponser.php:26-44`). When `$count_data` is passed (cart_qty), a top-level `"count"` is merged in (:34-37); `max_price` is **always** merged because `isset($max_price)` is always true for the default `0` (:39-42) — so every success body carries `"max_price":0` unless overridden. |
| Error envelope | CONFIRMED | `{"status":0,"message":"...","data":{"message":"..."}}`, HTTP 200 by default (`ApiResponser.php:54-67`). Validation failures are HTTP 200 with `status:0`. 401 is used only for the `Unauthenticated.` cases. |
| Auth | CONFIRMED | `custom.auth` (`bootstrap/app.php:23` → `CustomAuth`). Requires `Authorization: Bearer {id}|{secret}` (Sanctum `findToken`, `CustomAuth.php:51-66`); touches `last_used_at` (:88). No bearer / bad bearer / expired → `401 {"status":0,"message":"Unauthenticated.","data":{"message":"Unauthenticated."}}` (:98-105). Customer-scoped calls also carry `customer_id` in the request body (adapter requirement: send the signed-in customer's id). |
| Rate limit | CONFIRMED | `throttleApi('120,1')` on the api group (`bootstrap/app.php:54`); `throttle:auth` on login/OTP routes (`routes/api.php:47-52,333`). Register `SEC-R1-02 / R2-07`. |
| Logging | CONFIRMED | withheld (D-023) |
| Money formatting | CONFIRMED | `SetNumber()` returns a **string** `"1250.00"` (`helper.php:129-137`: `number_format` then strip commas). Most price fields in cart/coupon/order payloads are therefore JSON strings, while `Order::$casts` makes the raw order columns floats (`Order.php:76-84`). Clients must parse both. |

---

## 2. Cart

### 2.1 Storage
- Table `carts`: `customer_id` (int, default 0, nullable), `product_id`, `variant_id`, `qty`, `price` (**integer** column), `store_id`, timestamps (`2024_01_18_103138_create_carts_table.php`); later `size_data` (`2024_06_19_083502`), `cookie_session_id` (`2024_11_22_052453`). CONFIRMED.
- One row per (`customer_id`, `product_id`, `variant_id`, `store_id`) is the lookup key used by `cart_qty` (`ApiController.php:1587-1592`) and the per-line delete on order placement. CONFIRMED.
- The stored `price` is written on add but **never read back**: `cart_list()` recomputes from `Product::ProductPrice()` / `ProductVariant` (:621-653) — already recorded at `docs/discovery/03-FEATURE-MATRIX.md:265`.
- Web guest carts use `cookie_session_id` (`Cart::cart_list_cookie`, `Cart.php:193`; `Cart::cookie_to_cart()` merges cookie rows to a customer at :822). The API has no cookie path and no "merge guest cart" endpoint. CONFIRMED.

### 2.2 `POST /api/{slug}/add-cart` → `addtocart()` (`routes/api.php:69`; `ApiController.php:887-1543`)
Request (CONFIRMED :896-911): `product_id` (required), `qty` (required), `variant_id` (nullable; required in practice when `product.variant_product == 1` and module `SizeGuideline` is off → error `Please Select a variant in a product.` :927-935), `attribute_id` (optional alternate variant id, :955), `customer_id`. Customer must exist → else `401 Unauthenticated.` (:912-915).
Behaviour: computes `$final_price` with WholesaleProduct / PreOrder / stock checks (`Product has out of stock.` when `product_stock <= out_of_stock_threshold && stock_order_status == 'not_allow'`, or `track_stock == 0 && stock_status == 'out_of_stock'`, :1013-1017). The remaining ~400 lines (:1130-1543) are the same branches repeated for module combinations and the upsert of the `Cart` row (not re-quoted; INFERRED from the pattern at `cart_qty`/web `CartController` that an existing row's `qty` is incremented and `price` accumulated).
Response: `success([...])` with a cart count in the envelope's `count` key (same pattern as `cart_qty`, :1690-1702). Exact body not re-quoted — UNKNOWN beyond the envelope.

### 2.3 `POST /api/{slug}/cart-qty` → `cart_qty()` (`routes/api.php:70`; `ApiController.php:1545-1704`)
Request (CONFIRMED :1552-1557): `customer_id` (required), `product_id`, `variant_id` (required; send `0` for simple products), `quantity_type` in `increase|decrease|remove`.
Rules: `increase` is refused with `can not increase product quantity.` when `cart.qty >= variant.stock` under `stock_management == 'on'` and `manage_stock` (:1611-1617); `CartQuantityControl` module hook (:1606-1614); `decrease` refused at qty 1 (`Can not decrease product quantity.` :1683); `remove` deletes the row (:1693-1700).
Response: `{"count":<cart rows>,"status":1,"message":"Cart successfully updated.","data":{"message":"Cart successfully updated."}}` (:1703); errors carry `count` as 5th arg (`error([...], msg, 200, 0, $cart_count)`).

### 2.4 `POST /api/{slug}/cart-list` → `cart_list()` (`routes/api.php:71`; `ApiController.php:176-858`)
Request (CONFIRMED): `customer_id`, optional `coupon_code`, optional `billing_info` (JSON string or array with `delivery_country|delivery_state|delivery_city` ids, :222-236) **or** `countryId|stateId|cityId` (:238-241) for location-based tax, optional `status` (PartialPayments), `order_type` (PreOrder).
Response `data` (CONFIRMED :632-833), trimmed:
```php
'product_list' => [ [
    'cart_id','cart_created','product_id','image','name',
    'orignal_price','total_orignal_price','per_product_discount_price',
    'discount_price','final_price',          // SetNumber() strings
    'qty','variant_id','variant_name','return' => 0,
    'shipping_price',
    // + 'sale_price','apply_conditions','qty_json' when ProductPricing applies
], ... ],
'product_discount_price', 'sub_total',
'coupon_info' => ['coupon_id','coupon_name','coupon_code','coupon_discount_type',
                  'coupon_discount_number','coupon_discount_amount','coupon_final_amount'],
'tax_price','total_tax_price','tax_id','tax_rate','tax_type' => 'Percentage','tax_name',
'cart_total_product','cart_total_qty','original_price','total_final_price','final_price',
'total_sub_price',        // cart total after coupon, shipping and tax  (:717-722)
'total_coupon_price','shipping_original_price','coupon_code',
// optional: 'deposite_amount','pending_amount' (PartialPayments), 'order_type' (PreOrder)
```
Empty cart still returns `status:1` with `product_list: []` because `$cart_array` is never empty (:853-857). Stock problems abort the whole list with `Product has out of stock.` / `Please Select a variant in a product.` (:264-321 etc.). `tax_info` is **not** produced here, although `place_order` reads `$cartlist['tax_info']` (two reads just after :2990, inside the `if (!empty($request->customer_id))` block) → always `''` (INFERRED: the API order never writes `order_tax_details` rows from `place_order`; see §7.1).

### 2.5 `POST /api/{slug}/cart-check` → `cart_check()` (`routes/api.php:72`; :5366-5418)
Request: `customer_id` required (always). Calls `cart_list()`, then compares each line's `qty` with `ProductVariant.stock` or `Product.product_stock` (:5396-5405). Response `{"status":1,"message":"Cart is ready.","data":{"message":"Cart is ready."}}` or `{"status":0,...,"data":{"message":"<name> insufficient stock."}}`.

### 2.6 `POST /api/{slug}/cart-check-guest` → `cart_check_guest()` (`routes/api.php:73`; :5420-5470)
Request: the body is an array of lines (any top-level keys whose value is an array): `[{product_id, varient_id, qty}, ...]` — note the spelling `varient_id` (:5439). Response `data.cart` = same lines plus `status` (bool), `message` (`Product have stock.` | `Product have out of stock.` | `Product have N in stock.` | `Product no found.`), `product_qty` (available). Still requires a bearer (route carries `custom.auth`).

### 2.7 `POST /api/{slug}/check-variant-stock` (`routes/api.php:86`; :5735-5770)
Request: `product_id`, `variant_sku`. Response `data`: `{id, variant, stock, original_price, discount_price, final_price}` or `Product variant not found.`.

### 2.8 `POST /api/{slug}/variant-list` → `variant_list()` (`routes/api.php:131`; :7293-7440)
Request: `product_id`, `variant` (string like `"Color:Red,Size:M"` or array; parsed to `Color-Red...` joined with `-` to match `product_variants.variant`, :7322-7384), `quantity`, `customer_id`. Response for a matched variant: `{price, sale_price, currency_name, currency, product_stock, stock_order_status, description}` or `{status:'error', variant_id, message:'Product has been reached max quantity.'}` inside a `status:1` envelope (:7398-7402). For a non-variant product the computed `$return` is thrown away and `Variant not found.` is returned (:7365 — CONFIRMED bug).

---

## 3. Coupons

### 3.1 Model and schema
- `coupons`: `coupon_name`, `coupon_code`, `coupon_type` (`percentage` | `flat` | `fixed product discount`), `applied_product`, `exclude_product`, `applied_categories`, `exclude_categories` (comma lists), `minimum_spend`, `maximum_spend` (int), `coupon_limit_user`, `coupon_limit_x_item`, `coupon_limit` (total uses), `coupon_expiry_date`, `discount_amount`, `sale_items`, `free_shipping_coupon`, `status`, `store_id` (`2023_12_29_092412_create_coupons_table.php`). `Coupon::$fillable` is narrower (`app/Models/Coupon.php:13-15`) but controllers assign properties directly (`CouponController.php:90-110`).
- Usage tracking: `user_coupons` rows (`UserCoupon::$fillable = user_id, coupon_id, amount, order_id, date_used`, `app/Models/UserCoupon.php:13-19`); total uses = `Coupon::UsesCouponCount()` (:22-25); per-user uses are derived from earlier orders that used the coupon (`PerUsesCouponCount()` :27-36; called at `ApiController.php:3573-3586`).
- Per-order snapshot: `order_coupon_details` (`2024_02_07_090758`), written by all three writers (§7).

### 3.2 `POST /api/{slug}/apply-coupon` → `apply_coupon()` (`routes/api.php:62`; `ApiController.php:3546-4388`)
Request (CONFIRMED): `coupon_code` (trimmed, matched `BINARY` and `store_id` scoped, :3564-3565), a cart subtotal plus whatever `cart_list` needs (`customer_id`, `billing_info`...). The handler re-reads the cart through `cart_list()` or `Cart::cart_list_cookie()` depending on the caller (:3621-3630).
Refusals (all `status:0`, HTTP 200): invalid code → `Invalid coupon code.` (:4387); expired or `coupon_limit` reached → `This coupon has expired.` (:3589); per-user limit → `Sorry, you've exceeded the usage limit...` (:3585); below `minimum_spend` / above `maximum_spend` (:3882, :3885); `fixed product discount` not applicable (:3879); all cart items are flash-sale items when `sale_items != 0` (:3637).
Response `data` (CONFIRMED :4330-4385), trimmed:
```php
'amount' (discount), 'discount_amount_currency', 'shipping_total_price',
'shipping_method', 'CURRENCY', 'product_list' => [],
'total_tax_price','tax_price','tax_id','tax_rate','tax_type' => 'Percentage','tax_name',
'cart_total_product','cart_total_qty','original_price',
'total_final_price', 'final_price',      // cart final - total_coupon_price
'total_sub_price','sub_total','total_coupon_price','shipping_original_price','coupon_code',
'id' => coupon id,
'coupon_info' => ['coupon_id','coupon_name','coupon_code','coupon_discount_type',
                  'coupon_discount_number','coupon_discount_amount','coupon_final_amount'],
```
`message` = `Coupon code applied successfully.`
Input validation: details withheld from the public repository (D-023).

### 3.3 Coupon in checkout
- `place_order()` and `ordersave()` accept `coupon_info` (array with at least `coupon_code`, and for the persisted snapshot `coupon_id`, `coupon_name`, `coupon_discount_type`, `coupon_discount_number`, `coupon_discount_amount`, `coupon_final_amount`), re-run `apply_coupon()` with `coupon_code` + `sub_total` (:3008-3024, :6841-6857) and write `OrderCouponDetail` + `UserCoupon` (:3313-3338, :7231-7276).
- Admin coupon API: `GET /api/admin/couponlist` (`routes/api.php:185`), `POST addcoupon` (:193), `POST updatecoupon` (:194), `DELETE deletecoupon` (:195), `POST generatecode` (:196), `GET view-used-coupon` (:328). Bodies not read in this pass (UNKNOWN); handlers `Api/DashboardController.php:1346-1489, 4063`.

---

## 4. Shipping

### 4.1 Model
- Three tables: `shippings` = **shipping classes** (`name, description, slug, store_id`, `app/Models/Shipping.php:14-16`) attached to products via `products.shipping_id`; `shipping_zones` (`zone_name, country_id, state_id, shipping_method, store_id`, `ShippingZone.php:13-15`); `shipping_methods` (`method_name, zone_id, cost, product_cost (JSON per class), calculation_type, shipping_requires, store_id`, `ShippingMethod.php:13-15`). CONFIRMED.
- Method names are a fixed vocabulary: `'Delivery Syria' | 'Flat Rate' | 'Free shipping' | 'Local pickup'` (`ShippingZone::modules()` :17-26). `shipping_requires` 1-5 encodes free-shipping conditions (`ShippingMethod::freeShipping()` :18-28).
- Orders store the chosen **shipping_method id** in `orders.delivery_id` (`Order::ShippingMethod()` belongsTo `ShippingMethod`, `Order.php:762-769`; `order_detail` resolves `shipping_method` name from it, :352-359). But `Order::getDeliveredImageAttribute()` and `confirm_order` look the same id up in the `Shipping` (class) table (`Order.php:119-127`, `ApiController.php:6170`) — a stock WorkDo inconsistency (CONFIRMED).
- Shipping is only applied when the plan feature `shipping_method` is `on` (`Plan` model); a Store Syria adapter relies on the store's own plan for this switch.

### 4.2 `POST /api/{slug}/delivery-list` and alias `POST /api/{slug}/shipping` → `delivery_list()` (`routes/api.php:87-88`; :4981-4995)
No request fields. Returns the methods of the **first** `ShippingZone` of the store (`->first()`, :4989) regardless of the customer's country/state. Response `data` = array of `shipping_methods` rows (`id, method_name, zone_id, cost, product_cost, calculation_type, shipping_requires, store_id, timestamps`). INFERRED: a store with several zones never exposes zones 2..n to the app; the web storefront uses the zone-aware `CartController::get_shipping_data()` (`CartController.php:558-700`) instead. (`ApiController::shipping()` at :5350-5364, which lists `Shipping` classes, is **unrouted**.)

### 4.3 `POST /api/{slug}/delivery-charge` → `delivery_charge()` (:4997-5095)
Request: `method_id`, `country_id`, `state_id` (required; the last two are **not used** in the body), `customer_id` (:5014-5024).
Computation: `Flat Rate` → `calculateFlaterate()` per product class (:5052, :5097-5177); `Local pickup` → `cost`; anything else → `cost` (:5056-5064). **The `Delivery Syria` weight rule is not applied here** — it exists only in `CartController::get_shipping_method()` (:423-442), which is what `place_order`/`ordersave` call. INFERRED: the quote the app shows from `delivery-charge` can differ from what the order is charged.
Response `data`: `{original_price, charge_price, final_price}` (SetNumber strings) or `Shipping not found.`.

### 4.4 Charge used at order time
`place_order()`/`ordersave()` call `CartController::get_shipping_method($request, $slug)` when `method_id` is present. It reads `method_id` and (for customers) `billing_address_id` (`CartController.php:401-412`) and returns the shipping quote (shipping cost, shipping tax and totals; `CartController.php:483-537`).

### 4.5 Delivery Syria shipping method
`CartController.php:423-442`: `totalWeight = Σ (product.product_weight || 1) × qty`; the shipping cost is `totalWeight × shippingMethods->cost`. Enabled per zone from the merchant's Delivery Syria settings: `SettingController::saveDeliverySyria()` verifies the merchant's token with Delivery Syria (endpoint withheld from the public repository (D-023)) and then writes `shipping_zones.shipping_method`. Credential storage: details withheld from the public repository (D-023).

---

## 5. Tax

- Tables: `taxes` (`name, store_id`), `tax_methods` (`name, tax_rate, tax_id, country_id, state_id, city_id, priority, enable_shipping`), `tax_options` (`price_type` inclusive/exclusive, `shop_price` including/excluding) (`app/Models/Tax.php`, `TaxMethod.php:12-14`, `TaxOption.php:13-15`). Products carry `tax_id`.
- `Tax::TaxCount($data)` (`Tax.php:43-126`) returns `{original_price, tax_info[], total_tax_price, final_price, currency_name, currency, tax_name, tax_rate, tax_type:'percentage'}`; only the methods sharing the top `priority` are applied (`tax_methods()` :128-136); inclusive pricing uses `price × rate / (100 + rate)` (:82).
- Location-aware tax in the cart: `Cart::getProductTaxAmount($taxId, $sub_total, $storeId, $city, $state, $country, $flag=true)` (`Cart.php:877-955`) matches country/state/city rows in order, falls back to the unscoped row.
- `POST /api/{slug}/tax-guest` → `tax_guest()` (`routes/api.php:112`; :6349-6379): request `sub_total` (required), optional `slug`; **no product/tax id is passed**, so `TaxCount` runs with `product_tax_id = 0` → `Tax::find(0)` → no methods → `total_tax_price = 0` always (CONFIRMED code at :6373-6377 and `Tax.php:46-49`; INFERRED result). Response `data` = the `TaxCount` array above.

---

## 6. Payment methods

### 6.1 `POST /api/{slug}/payment-list` → `payment_list()` (`routes/api.php:90`; :1870-2942)
Request: cart-list fields (it calls `cart_list()` or `cart_list_cookie()` depending on the caller, :1879-1887) to decide whether COD is offered (COD is omitted when the cart contains a digital product, :1903-1922); optional `type` (PartialPayments).
Response `data` = a **positionally indexed array** (indices 0-51; gaps are possible, e.g. `[0]` absent for digital carts — JSON then becomes an object keyed by index, INFERRED). Each entry has `status` (`'on'|'off'`), `name_string`, `name`, `image`, `detail`, plus gateway-specific fields. CONFIRMED index map (`:1911-2925`):
`0 cod` · `1 bank_transfer` · `2 Other Payment (always off)` · `3 stripe` (+ the client-safe publishable key field `stripe_publishable_key`) · `4 paystack` · `5 mercado` · `6 skrill` · `7 paymentwall` · `8 Razorpay` · `9 paypal` · `10 flutterwave` · `11 paytm` · `12 mollie` · `13 coingate` · `14 Sspay` · `15 toyyibpay` · `16 Paytabs` · `17 iyzipay` · `18 payfast` · `19 benefit` · `20 cashfree` · `21 aamarpay` · `22 telegram` · `23 whatsapp` · `24 paytr` · `25 yookassa (forced off, RetiredGateways)` · `26 Xendit` · `27 midtrans` · `28 Nepalste` · `29 khalti` · `30 PayHere (forced off)` · `31 AuthorizeNet` · `32 Tap` · `33 PhonePe` · `34 Paddle` · `35 Paiementpro` · `36 FedPay` · `37 CinetPay` · `38 SenagePay` · `39 CyberSource` · `40 Ozow` · `41 easebuzz` · `42 NMI` · `43 payu` · `44 sofort` · `45 esewa` · `46 myfatoorah` · `47 Paynow` · `48 DPOPay` · `49 braintree` · `50 powertranz` · `51 sslcommerz`.
**No `paymera` entry.** Note the `name`/`name_string` swap on index 2 and on several entries (`name_string` is sometimes the slug and sometimes the label).
A Store Syria adapter reads only `status`, `name`, `name_string`, `image`, `detail` and, for Stripe, the publishable key; the remaining gateway-specific fields are out of scope for the app and are not catalogued here.

### 6.2 `POST /api/{slug}/payment-sheet` → `payment_sheet()` (`routes/api.php:124`; :6457-6488)
Stripe PaymentIntent for the mobile Payment Sheet. Request: `price` (minor units as Stripe expects), `currency`. Uses the store's own Stripe settings (the publishable key is the client-safe part). Response is a **raw JSON string** `{"clientSecret": "..."}` (not the envelope, :6480-6483); on error it `echo`es `{"error":...}` with HTTP 500 (:6484-6488). The app is expected to call `order-save` afterwards with `payment_type=stripe`.

### 6.3 Payment status derivation (shared seam)
`app/Services/PaymentVerificationService.php` (CONFIRMED):
- The `payment_type` keys the backend classifies as offline and as cash-on-delivery: `OFFLINE_PAYMENT_TYPES = ['cod','bank_transfer','whatsapp']` (:74-78); `COD_PAYMENT_TYPES = ['cod','cash_on_delivery','cash']` (:88).
- `resolveOrderPaymentStatus(type, verification, total, site)` (:171-258) maps a `payment_type` plus its verification evidence to the stored `payment_status` (`Paid` | `Unpaid` | `Pending`). For example: COD → `Paid` unless `services.cod.settlement == 'delivery'` → `Pending`; `paymera` → `Paid` only with a matching single-use session record (`recordVerification`/`consumeVerification`, :130-166), else `Pending`. A Store Syria adapter treats the `payment_status` returned by the server as authoritative.
- Used by `ordersave()` (:7166-7171), `PaymentController::getProductStatus()` (:2336-2341), `PaymentService` (register says :2539).
- COD on-delivery settlement: `codShouldSettleOnDelivery()` (:541-553) called from `OrderController::order_status_change()` (:907-920). Default off (`config/services.php:156-158`).

### 6.4 `config/payments.php`
Governs **plan activation only** (`plan_activation` map, :51-64; `plan_activation_provider_verified` :591; `plan_activation_platform_approved` :651). Its own header says it does not touch storefront order payments (:12-19). All entries default `false` via env. Not consulted by anything in this document's flows. CONFIRMED.

### 6.5 Paymera (web checkout only)
- Initiation: `PaymentService::processPaymera()` (`app/Services/PaymentService.php:379-483`): credentials from per-store settings `PAYMERA_TERMINAL_ID` / `PAYMERA_USERNAME` (:382-383, names only); amount formatted per the gateway contract (:387-388); POST to the gateway's create-payment endpoint (:392) with `callbackURL`/`triggerURL` (:393-401; hosts withheld from the public repository (D-023)); stores a `paymera_pending_{id}` cache record with `expected_total` and `amount_sent` (:443-467); returns the gateway URL (:466).
- Return paths: `GET /store/paymera/callback/{orderId}` (`routes/web.php:374`) and `POST /store/paymera/trigger/{orderId}` (:514) → `PaymentController::handlePaymeraCallback()` (:595-804) / `handlePaymeraTrigger()` (:952-1053): poll `{status_base_url}/api/payment-status/{paymentId}` with the per-store credential (:537-593), require `status == 'A'`, then `verifyPaymeraPayment()` (signature and amount checks, fail-closed), lock + re-check, `recordVerification()`, then `getProductStatus()` writes the order. Register rows: `NEW-CALLBACK-IDEMPOTENCY` (closed), `NEW-CALLBACK-DEAD-ENTRYPOINTS` (three unrouted copies at :910, :1055, :1083), `NEW-PAYMERA-CREDENTIAL-SOURCE`, `NEW-PROVIDER-VERIFICATION` (BLOCKED — external).
- INFERRED for the mobile app: there is **no API endpoint** that starts a Paymera payment or consumes its result; the only mobile-compatible route is to open the web checkout or a payment URL in a browser/webview.

### 6.6 Bank transfer and COD
- Bank transfer on the web path requires a `payment_receipt` image (`PaymentController.php:2087-2100`, stored on `orders.payment_receipt`, column added by `2024_10_22_103923`). **The API order writers never read or store `payment_receipt`** (grep in `ApiController.php` → no match; INFERRED feature gap: the mobile app cannot submit a bank-transfer receipt through the API; see `GAP-106`).
- Merchant toggles: `POST /api/admin/cod-payment` (`is_cod_enabled`, `cod_info`, `cod_image`, `CURRENCY`, `CURRENCY_NAME`, `store_id`; `Api/DashboardController.php:3405-3477`), `bank-payment` (`is_bank_transfer_enabled`, `bank_transfer`, `bank_transfer_image`; :3502-3573), `stripe-payment` (`is_stripe_enabled`, `stripe_unfo`, `publishable_key`, `stripe_secret`; :3598-3674); getters `get-cod-payment`, `get-bank-payment`, `get-stripe-payment`. All resolve the store through `resolveOwnedStore()`.
- `GET /api/admin/getActivePaymentMethods?store_id=` (:5713-5786) iterates `PaymentSettingController::getPaymentGateways()` ids (`cod, bank_transfer, stripe, Paymera, paystack, …`, `PaymentSettingController.php:179-439`) and returns `{store_id, active_methods:[{key,name}]}`. INFERRED: `Paymera` appears here (admin app) but never in the customer `payment-list`.

---

## 7. Order placement

### 7.1 `POST /api/{slug}/place-order` and `place-order-guest` → `place_order()` (`routes/api.php:104-105`; `ApiController.php:2944-3457`)
Request (CONFIRMED :2967-2971 + body reads): `customer_id` (required), `billing_info` (required; JSON string or array), `payment_type` (required, string key), optional `coupon_info{coupon_code, coupon_id, coupon_name, coupon_discount_type, coupon_discount_number, coupon_discount_amount, coupon_final_amount}`, `method_id` (shipping method), `payment_comment`, `delivery_comment`, `additional_note`, `user_id`.
`billing_info` keys read (:3291-3307, :3256-3283): `firstname, lastname, email, billing_user_telephone, billing_address, billing_postecode (sic), billing_country, billing_state, billing_city (name, resolved to a cities row), delivery_address, delivery_city, delivery_postcode, delivery_country, delivery_state`.
Flow: `cart_list()` (:2986-3000) → `apply_coupon()` if `coupon_info` (:3008-3024) → shipping via `CartController::get_shipping_method()` when `method_id` is present and the plan feature `shipping_method` is on → order persistence (stock update with low-stock / out-of-stock e-mail+SMS hooks, cart clearing, and the `Order` insert at :3213) with `product_order_id = customer_id . YmdHis`, `product_json = json_encode(product_list)`, `payment_status = 'Unpaid'`, `delivered_status = 0`; `delivery_id` is stored as 0, i.e. the chosen `method_id` is not persisted by this writer and `order-detail` returns `shipping_method: null` for such orders → `Utility::paymentWebhook()` → `OrderBillingDetail` (:3291-3308), `OrderCouponDetail` + `UserCoupon` (:3313-3338), `OrderTaxDetail` (not populated by this writer, see §2.4), `ActivityLog`, e-mails `Order Created` / `Order Created For Owner`, `OrderNote` rows `Stock Manage` and `Order Created`, SMS (:3372-3449).
Response: `{"status":1,"message":"successfull","data":{"order_id":<orders.id>,"slug":"<slug>"}}` (:3453).

### 7.2 `POST /api/{slug}/confirm-order` → `confirm_order()` (`routes/api.php:103`; :5929-6182) — preview, no writes
Request: `payment_type`, `delivery_id` (required, :5938-5948; `delivery_id` is looked up in `Shipping` classes only for an image, :6170-6176), `customer_id`, `billing_info` array with all 14 keys **mandatory** (:5981-6022, each missing key is its own error message), optional `coupon_info`, `method_id`.
Response `data` (CONFIRMED :6145-6181):
```php
'coupon_info' => null | ['message','status', 'code','discount','discount_string','discount_string2','price','discount_amount'],
'coupon'      => ['code','discount_string','price'],
'tax' => ['tax_id','tax_name','tax_price','tax_rate'],
'product' => <cart product_list>,
'billing_information'  => ['name','address','email','phone','country','state','city','postecode'],
'delivery_information' => ['name','address','email','phone','country','state','city','postecode'],
'paymnet' (sic) => <image url>, 'delivery' => <image url>,
'delivery_charge','subtotal','final_price'
```
The preview's `name` fields are composed from the first name twice (`firstname firstname`), so an adapter composes the display name from the submitted `billing_info` instead.

### 7.3 `POST /api/{slug}/order-save` → `ordersave()` (`routes/api.php:129`; :6734-7291) — the writer the register calls "the public order-save path"
Request: as `confirm_order` (`payment_type`, `delivery_id`, 14 billing keys, `customer_id`) plus `method_id`, `coupon_info`, `payment_comment`, `shipping_comment`, `delivered_status`, `additional_note`.
Flow: `cart_list()` → `apply_coupon()` (:6841-6857) → shipping (:6863-6876) → order persistence (stock update, cart clearing and the `Order` insert at :7124).
Order fields (CONFIRMED :7124-7180): `product_order_id = '0' . YmdHis` (the order-number format of this writer; it carries no customer prefix); `product_id` holds a single product id, so use `product_json` for the order lines; `product_json`; `product_price = final_price` (already coupon-adjusted); `coupon_price`, `delivery_price`, `tax_price`, `final_price`; `payment_status` derived (§6.3); `delivery_id = method_id ?? 0`; `delivered_status`; `store_id`. Customer attribution and the guest flag of API-placed orders: details withheld from the public repository (D-023).
Then `OrderBillingDetail` (:7210-7227; city/delivery_city stored as **ids** after name lookup), `OrderCouponDetail` + `UserCoupon` when a coupon is applied (:7231-7276), `OrderTaxDetail` (:7278-7287; this writer writes the row with placeholder values — `tax_id 0`, `tax_name 'Tax'`, amounts 0 — so read the order's tax from `tax_price` / `order-detail`). No `OrderNote`, no e-mail, no SMS, no webhook on this path (CONFIRMED by absence).
Response: the `confirm_order`-shaped `order_array` plus `order_id => product_order_id` (a string like `"020261020113045"`, not the row id), message `Order added successfully.` (:7288-7290).

### 7.4 Web/storefront writer for reference
`PaymentController::processOrder()` (`:1117-1181`) → `processPayment()` → gateway → `getProductStatus()` (`:1778-2746`): pre-flight `assertCartAvailable()` (:1163), atomic decrements with compensation (:2076, :2101, :2158, `decrementStockOrFail()` :110), derived `payment_status` (:2336-2341), `product_order_id` `'0'.YmdHis` for guests / `customer_id.YmdHis` for customers (:2262-2266), PartialPayments / RewardClubPoint branches, cart cleared by `cookie_session_id` (:2735-2736), redirect to `order.complete` (:2740). This is the path all gateway return handlers funnel into (`routes/customer.php:172-190`).

### 7.5 Merchant-side writers
- `POST /api/admin/createOrderViaApi?store_id=` (`routes/api.php:240`; `Api/DashboardController.php:5490-5711`): validated body `customer_id, products[]{product_id, quantity, price, variant_id?}, payment_type, payment_status (Paid|Unpaid), delivery_price?, tax_price?, first_name, last_name, email, telephone, address, city_id?, state_id?, country_id?, postcode?, additional_note?`; stock check + decrement when `track_stock == 1` (:5562-5570, :5587-5594) inside `DB::beginTransaction()` (:5525); `product_order_id = 'ORD-'.uniqid.'-'.rand` (:5615); creates `OrderNote` rows `note_type: system|customer`; HTTP 201 `{status:'success', data:{order_id, order_number, store_id, currency_symbol, products[], product_price, delivery_price, tax_price, final_price, payment_type, payment_status}}`.
- Web `OrderController::store()` (`:68-419`) is the atomic/ reconciled version (register `NEW-INVENTORY-STORE`).

### 7.6 Order model (CONFIRMED `app/Models/Order.php`)
`$fillable` :15-51 (`product_order_id, order_date, customer_id, is_guest, product_json, product_id, product_price, coupon_price, delivery_price, currency_code, currency_symbol, tax_price, final_price, return_price, payment_comment, payment_type, payment_status, product_order_status, lottery_code, delivery_id, delivery_comment, delivered_status, delivery_date, return_status, return_date, cancel_date, reward_points, additional_note, deliveryboy_id, store_id, created_by`); `$casts` float for the 7 money columns (:76-84); `$appends` `demo_field, delivered_status_string, delivered_image, order_id_string ('#'.product_order_id), return_date, delivery_date, user_name` (:86-94); `booted()` fills `currency_code`/`currency_symbol` from settings on create (:100-117). Extra date columns `confirmed_date, picked_date, shipped_date` exist in the migration but not in `$fillable` (set by property). `payment_receipt`, `product_order_status`, `lottery_code`, `deliveryboy_id` added by later migrations.
`product_json` line shape (what `order_detail` normalises, :297-330): `{product_id, image, name, orignal_price, total_orignal_price, final_price, qty (or quantity for POS/admin writers), variant_id, variant_name, return, sale_price?}`.

### 7.7 Reading orders (customer API)
- `POST /api/{slug}/order-list` → `order_list()` (:6184-6223): paginated (10) `select id, order_date, delivery_date, product_order_id, date, amount (CAST final_price AS DOUBLE), delivery_id, delivered_status, return_status, reward_points` for `customer_id` + `store_id`; `data` = Laravel paginator object (`current_page, data[], first_page_url, from, last_page, ..., total`) — each row also carries the `$appends` above.
- `POST /api/{slug}/return-order-list` (:6225-6264): same, filtered `delivered_status = 3 OR return_price > 0`.
- `POST /api/{slug}/order-detail` (:6266-6289): request `order_id` (row id). `data` = `Order::order_detail()` (`Order.php:279-531`):
```php
'id','is_guest','order_id' => '#'.product_order_id,'delivery_date','order_reward_point',
'return_price','return_status_message' (always null — no accessor),'return_date',
'payment_comment','additional_note',
'order_status_text' (Pending|Comfirmed|Picked Up|Shipped|Delivered|Cancel|Return request processing|Return|Return cancelled),
'order_status' => delivered_status,'order_status_message','payment_status','payment_receipt',
'deliveryboy_id','delivery_id','shipping_method' (method_name|null),
'coupon_price','product' => [...normalised lines...],'is_review' => 0,
'currency_code','currency_symbol',
'billing_informations'  => ['name','address','state','country','city','post_code','email','phone'],
'delivery_informations' => [same keys],
'paymnet_type' (label from Utility::payment_data),'paymnet' (image),'delivery' (image),'delivered_charge',
'coupon_info' => null | ['status','message','code','discount_string','price','discount_string2','discount_amount','discount'],
'tax' => [ {tax_string}, ..., 'amountstring' => last tax_final_amount ],
'sub_total_formatted','final_price_formatted','tax_price_formatted',
'sub_total','final_price','tax_price','tax_name','tax_rate','tax_type' => 'Percentage','tax_id'
```
Billing `state/country/city` names are resolved by FK relations (`OrderBillingDetail.php:33-61`) — the `place_order` writer stores **names** in `city` (:3302) so `BillingCity->name` resolves only if the name happens to be numeric (INFERRED: city usually blank for `place-order` orders, correct for `order-save` orders which store ids).

### 7.8 Status changes, cancellation, return (customer API)
- `POST /api/{slug}/order-status-change` (:6291-6305): request `order_id`, `order_status` (the customer-relevant values are `cancel` and `return`) → `Order::order_status_change()` (`Order.php:533-635`): `cancel` only from `delivered_status 0`, sets `payment_status = 'Unpaid'` and `delivered_status 2`; `return` only after delivery → `delivered_status 3, return_status 1`; each transition fires `OrderPaymentStatus` (an event with **no listeners**, `app/Providers/EventServiceProvider.php:31-40`) — wallet effects come from `OrderObserver::updated()` on `payment_status` changes (`app/Observers/OrderObserver.php:26-42` → `OrderFinancialService::syncFromOrder`). Response `{"status":1,"message":"Order status changed.","data":{"message":"Order status changed."}}`.
- `POST /api/{slug}/product-return` (:6307-6321): request `product_id`, `variant_id`, `order_id` → `Order::product_return()` (`Order.php:637-712`): requires `delivered_status == 1`, marks the line `return = 1`, restocks the returned quantity, recomputes `return_price` and `final_price`.
- `POST /api/{slug}/order-cancel` → `DashboardController::orderCancel()` (`routes/api.php:130`; `Api/DashboardController.php:4749-4798`): request `order_id`, optional `user_id` (delivery boy); only pending orders; resolution via `resolveChangeableOrder()` — merchant owner, super admin, or the assigned delivery boy. A customer token gets `Order not found.` (INFERRED, §0 item 9).

### 7.9 Order notes
- Table `order_notes` (`order_id, customer_id (FK customers), notes, note_type, status, store_id`; `2024_01_26_100237`). `OrderNote::order_note_data()` composes system notes for `Order Created`, `Stock Manage`, `Order status change` (`OrderNote.php:23-48`).
- Admin API: `POST /api/admin/orders/notes/create` (`store_id, order_id, note ≤5000, note_type in private_note|to_customer`; `Api/DashboardController.php:136-230`; response `data.note{id, order_id, customer_id, note, note_type, status, created_at}`), `DELETE /api/admin/orders/notes/delete` (`store_id, order_id, note_id`; :232-303). Both tenant-scoped via `resolveOwnedStore()` (403 on foreign store).
- `GET /api/admin/vieworder` (:1861-1970) returns `order_detail` + `notes[]` + `currency_code/symbol`; `GET /api/admin/customer/orders?id=&store_id=` (:7160-7341) returns each order's detail with `notes`.
- **No customer-facing notes endpoint** exists; `to_customer` notes are not surfaced by `order_detail()` (CONFIRMED by reading `Order.php:279-531`).

### 7.10 Invoices / receipts / tracking
- Web only: `order-receipt/{encrypted id}` (`routes/web.php:1265`, `OrderController::order_receipt()` :630-645 renders `order.receipt` view), `shippinglabel/pdf/{id}` (:1178, :596-628). Storefront track: `POST {slug}/order-track` and page `GET {slug}/track-order` (web only). No API counterpart; the app would have to open these URLs in a webview (INFERRED).

### 7.11 Refunds
- Tables `order_refunds` (`order_id, refund_status, refund_reason, custom_refund_reason, attachments, product_refund_id (JSON lines {product_refund_id, return_price, quantity}), product_refund_price, refund_amount, store_id`; `2024_02_07_071800`), `order_refund_settings` (reasons per store). `OrderRefund::RefundReason()` list (`OrderRefund.php:27-38`).
- State machine (`OrderRefundController.php:145-161`): `Processing → Accept|Cancel`, `Accept → Refunded|Cancel`, terminal `Refunded`, `Cancel`; restock allowed in `Accept|Refunded` (`RefundStock` :481-726 with lock + `order_notes` marker `refund_stock_restored`); `RefundAmonut` caps the amount through `RefundIntegrityService` (:817-868). Register `NEW-INVENTORY-REFUNDSTOCK` (closed).
- Customer request is web-only: `POST {slug}/order-refund-request/{id}` (`routes/customer.php:332`, `AccountProfileController.php:923-983`) with the refunded product lines (`product_refund_id[]`, `quantity[]`), `order_id` and reason fields. No `/api` route; a mobile refund flow needs a Store Syria API (`GAP-104`). Server-side handling of a submitted request: details withheld from the public repository (D-023). CONFIRMED.

---

## 8. Stock decrement — who does what, documented paths (CONFIRMED unless marked)

| Writer | Route | Mechanism | Transaction | Restore on failure |
|---|---|---|---|---|
| `PaymentController::getProductStatus` (web + all gateway returns) | `/{slug}/get-payment-status` etc. | `ProductStockService::decrement*` via `decrementStockOrFail()` (:2076, :2101, :2158), pre-flight `assertCartAvailable()` in `processOrder()` (:1159) | per register `NEW-TX-BOUNDARY-SURVEY` | `restoreStockDecrements()` (:422) |
| `OrderController::store` (web admin manual order) | web | `ProductStockService` with `requireAvailability` (:200-240) | `DB::beginTransaction` (:95) | rollback |
| `DashboardController::createOrderViaApi` (admin API) | `POST /api/admin/createOrderViaApi` | `stock < qty` check then decrement (:5562-5570, :5587-5594) | `DB::beginTransaction` (:5525) | rollback |
| Cancel restock | web `status_cancel` (:1029-1176) | `restoreProductStock/VariantStock` increments | yes (loop only) | — |
| Return restock | web `order_return_request` (:665-757) | increments, idempotent on `return_status` | yes | — |
| Refund restock | web `RefundStock` | increments + lock + note marker | yes | — |

The customer-API (`/api/{slug}/…`) writers are intentionally not listed in this table (D-023); see the note at the top of this file.

---

## 9. Delivery-boy app routes (all `/api/admin/*`, `routes/api.php:333-349`)

| Route | Handler | Request | Response (data) |
|---|---|---|---|
| `POST delivery-login` (`throttle:auth`) | `deliveryLogin` (:4289-4331) | `email`, `password` | `{currency, currency_name, id, name, email, image, contact, token, token_type:'Bearer'}` |
| `GET delivery-order-list?type=` | `DeliveryBoyOrderList` (:4333-4366) | `type` in `pending` (statuses 0,4,5,6) / `complete` (1) / `cancel` (2) | paginator of `{id, product_order_id, date, amount, delivered_status, delivery_date, payment_status, billing_data{...}}` |
| `GET order-detail?order_id=` | `orderDetail` (:4368-4391) | `order_id` | `Order::order_detail()` (§7.7) |
| `POST status-change` | `statusChange` (:4393-4459) | `id`, `delivered` in `cancel|confirmed|pickedup|shipped|return|delivered` | `{status, message, order_status}` — note the label map is shifted (`4 → 'pickedup'`, `5 → 'shipped'`, `6 → 'delivered'`, :4441-4448) versus the model (4 Confirmed, 5 Picked Up, 6 Shipped) — CONFIRMED mismatch |
| `GET Home` | `deliveryHome` (:4461-4531) | — | `{is_commission_enabled, commission_message, pending, complete, cancel, total_earning, today_earning, transaction[5 latest]}` |
| `GET delivery-transaction` | `deliveryTransaction` (:4533-4633) | — | `{is_commission_enabled, commission_message, total_earning, today_earning, transaction[], pagination{}}` from `delivery_earnings` (table has **no migration**, register `SCHEMA-01`) |
| `POST order-cancel` | `orderCancel` (:4749-4798) | `order_id`, `user_id` | releases assignment + status 2 |
| `POST register-device`, `GET notifications`, `POST notifications/mark-as-read`, `GET notifications/mark-all-as-read` | `DeliveryBoyNotificationController` | `fcm_token`; `notification_id` | — |
| Admin side: `POST assignOrders?store_id=` (:8124-8254) | `order_id`, `delivery_boy` → sets `deliveryboy_id`, creates `DeliveryEarning` only for `Local pickup` + commission enabled (:8208-8224) | | |
| `deliveryboysIndex/Store/Update/Destroy/Reset-password` | `DeliveryBoyApiController` | `name, email, password, contact, commission_percentage, is_commission_enabled` | |

Merchant order admin: `GET /api/admin/orderlist` (`store_id`, filters `delivered_status`, `payment_status`, `from_date`, `to_date`, `per_page`; :1026-1119, returns paginator + `currency_code/symbol`), `POST /api/admin/orders/update-status` (`product_order_id`, `delivered_status` 0-6 and/or `payment_status Paid|Unpaid`, `note`; store from `getCurrentStore()` of the token user, :305-545), `DELETE deleteorder` (:2581).

---

## 10. Delivery Syria integration (CONFIRMED)

| Piece | Where | Contract |
|---|---|---|
| Inbound order-status webhook | `POST /api/delivery-syria/orders/update-status` → `Api/DeliverySyriaOrderController::updateStatus()` | Authenticated per store (mechanics withheld from the public repository (D-023)); body `product_order_id` (string), `status` int 0-6, `note?` (:85-101). Idempotent on same status (:210-221). Sets the matching date column, `return_status = 2` for status 3 (:265), `delivery_comment = note`. 200 `{success:true, message, data:{order_id, product_order_id, previous_status, previous_status_name, status, status_name, updated_at}}`; 404; 422 `Validation failed.`; 500. Register `NEW-DS-ROUTE-SHADOW-01` (the web.php shadow closure was removed). |
| Inbound Zid sync webhook | `POST /api/delivery-syria/status` (`routes/api.php:403-406`, `throttle:60,1`) → `DeliverySyriaStatusController::updateStatus()` | Authenticated like the row above (mechanics withheld from the public repository (D-023)); body `product_order_id` like `ZID-<digits>`, `status`; maps 6→`indelivery`, 1→`delivered` and POSTs to `https://api.zid.sa/v1/managers/store/orders/{id}/change-order-status` (:162-230). Gating note: the endpoint is rejected until the platform's authentication is configured. |
| Outbound shipping quote | `CartController::get_shipping_method()` :423-442 | weight × cost (no API call) |
| Merchant parcels page | `GET /delivery-syria` (`routes/web.php:523-526`) → `DeliverySyriaController::index()` | GET on a Delivery Syria parcel-list endpoint with merchant credentials (:40-59); URL withheld from the public repository (D-023). |
| Merchant activation | `POST /delivery-syria/update` (`routes/web.php:519`) → `SettingController::saveDeliverySyria()` | Verifies the merchant's token with Delivery Syria (endpoint withheld from the public repository (D-023)) and enables the Delivery Syria shipping method for the zone; credential storage: details withheld from the public repository (D-023). |

No outbound "create parcel" call to Delivery Syria exists in this repo (grep for the Delivery Syria host / `parcel` → only the calls above). UNKNOWN how parcels get created on the DS side (presumably DS pulls, or it is manual).

---

## 11. Known defects recorded in `docs/STABILIZATION-REGISTER.md` that touch these flows (cited, not re-audited)

| Register row | Flow | State per register |
|---|---|---|
| `SEC-R1-01 / R2-01 / R2-02` (`CustomAuth` docblock :21-44) | all API | closed — bearer verified on every API route (this is why `-guest` routes need a token) |
| `SEC-R1-02 / R2-07` | all API | throttle 120/min |
| `NEW-CONTRACT-STALE-01` | admin order notes / update-status | closed — Flutter manifest regenerated (92 endpoints) |
| `NEW-CALLBACK-IDEMPOTENCY`, `NEW-CALLBACK-DEAD-ENTRYPOINTS` | Paymera web | closed / N-A |
| `NEW-PROVIDER-VERIFICATION` | withheld (D-023) | **BLOCKED — external** |
| `NEW-PAYMERA-CREDENTIAL-SOURCE` | withheld (D-023) | fixed-not-fully-verified |
| `NEW-COD-OFF` | COD settlement default | closed (default `order`) |
| `NEW-PAID-LITERAL-GATEWAYS` | withheld (D-023) | **OPEN** |
| `NEW-INVENTORY-STORE`, `NEW-TX-BOUNDARY-SURVEY`, `NEW-INVENTORY-REFUNDSTOCK`, `NEW-CANCEL-RESTOCK-01`, `NEW-RETURN-RESTOCK-01..04`, `NEW-MODELCACHE-ROLLBACK-01` | web order/return/refund stock | closed |
| `NEW-TX-ORDER-ASSIGN` | withheld (D-023) | **OPEN** |
| `SCHEMA-01` | `delivery_earnings`, wallet tables have **no migration** | **BLOCKED** |
| `NEW-STALE-ALLOWLIST-STATUS-CANCEL-01` | web `status_cancel` now customer-scoped | closed |
| `NEW-NOTIFYUSER-ONBEHALF-01` | withheld (D-023) | **OPEN** |
| `NEW-DS-ROUTE-SHADOW-01` | Delivery Syria webhook | closed |
| `R4-04` | authorization (withheld (D-023)) | ADVANCED, NOT CLOSED |
| `plan.order.refund`, `order.approve`, `order.reject` | plan (subscription) orders, not storefront | closed |
| Prior audit rows still applicable | rows of `docs/discovery/03-FEATURE-MATRIX.md` for the customer API (details withheld from the public repository (D-023)) | not re-audited |

---

## 12. Observations not found in the register (INFERRED severity; owner to confirm)

1. `-guest` routes require a bearer; no API customer login route; guest checkout over API impossible (§0 items 2-3).
2. `payment-sheet` returns a non-enveloped body (§6.2).
3. `ordersave`: `product_order_id` is always `'0'+timestamp`; `product_id` holds a single product id; the `OrderTaxDetail` row is written with placeholder values (§7.3).
4. `place_order`: `delivery_id` is stored as 0; no tax detail rows are written (§7.1, §2.4).
5. `delivery-list` returns the first zone only; `delivery-charge` ignores the Delivery Syria weight rule and the submitted country/state (§4.2-4.3).
6. `tax-guest` always yields zero tax (§5).
7. `variant-list` returns `Variant not found.` for simple products after computing the price (§2.8).
8. The `confirm-order` preview composes `name` from the first name twice (§7.2).
9. Delivery-boy `statusChange` label map is shifted by one status (§9).
10. Security-relevant observations on the customer API (areas: authentication, authorization, input validation, payment verification, secrets handling, logging/privacy, availability, configuration) were handed to the owner out of band: details withheld from the public repository (D-023).

---

## 13. Mapping hints for Repo A (6Valley customer app) — INFERRED, Repo A not read beyond `lib/utill/app_constants.dart`

| Repo A constant (`repo-A lib/utill/app_constants.dart`) | Store Syria equivalent | Classification hint |
|---|---|---|
| `getCartDataUri /api/v1/cart` (:141), `addToCartUri` (:142), `updateCartQuantityUri` (:143), `removeFromCartUri` (:144) | `POST /api/{slug}/cart-list`, `add-cart`, `cart-qty` (`increase|decrease|remove`) | PARTIAL — shapes differ; needs `customer_id` plumbing |
| `mergeGuestCart` (:209), `guestCartId` (:300) | none (no cookie cart over API; all routes need a token) | AWAITING_STORE_SYRIA |
| `couponUri /api/v1/coupon/apply?code=` (:132), `couponListApi` (:179), `availableCoupon` (:238) | `POST /api/{slug}/apply-coupon` (code + sub_total); no customer coupon list endpoint | PARTIAL / AWAITING_STORE_SYRIA |
| `shippingUri`, `getShippingMethod`, `chooseShippingMethod`, `chosenShippingMethod` (:131-148) | `delivery-list` (+ `method_id` passed at order time), `delivery-charge` | PARTIAL |
| `orderPlaceUri /api/v1/customer/order/place` (:107), `offlinePayment` (:176), `digitalPayment` (:182) | `confirm-order` (preview) then `order-save` (or legacy `place-order`); `payment-list` for methods; `payment-sheet` for Stripe; Paymera web-only | PARTIAL / SECURITY_SENSITIVE |
| `orderUri` (:104), `orderDetailsUri` (:105), `getOrderFromOrderId` (:174) | `order-list`, `order-detail` | EXISTING_UNVERIFIED |
| `cancelOrderUri /api/v1/order/cancel-order` (:161) | `order-status-change {order_status:'cancel'}` ; `order-cancel` is merchant/driver-only | PARTIAL |
| `trackingUri`, `orderTrack`, `orderDetailsTrack` (:111, :229, :210) | web `POST {slug}/order-track` only | AWAITING_STORE_SYRIA (webview possible) |
| `refundRequestUri`, `refundRequestPreReqUri`, `refundResultUri` (:158-160) | web `order-refund-request/{id}` only; API has `return-order-list` + `product-return` | AWAITING_STORE_SYRIA / PARTIAL |
| `generateInvoice` (:246) | web `order-receipt/{encrypted id}` only | AWAITING_STORE_SYRIA |
| `walletTransactionUri`, `walletPayment`, `addFundToWallet`, `loyaltyPointUri` (:165-168, :178, :230) | no customer wallet API; `loyality-program-json` / `loyality-reward` exist (`routes/api.php:113-114`, not read here) | OLD_BACKEND_DEPENDENT / AWAITING_STORE_SYRIA |
| `duePaymentBy*` edit-order (:259-266) | PartialPayments module hooks in `cart_list`/`payment_list` only when the plan has the module | AWAITING_STORE_SYRIA |

---

## 14. Open questions

1. Is a customer login route intended to be `POST /api/{slug}/login` → `AuthController::login` (exists, unrouted)? Without it the mobile client has no documented login path. UNKNOWN.
2. Which writer is the mobile contract: `place-order` (legacy, `Unpaid`, e-mails/notes) or `order-save` (derived status, no notifications)? The register treats `order-save` as "the public order-save path". UNKNOWN which one the previous Flutter admin app or any customer app calls.
3. Should Paymera be offered to mobile customers at all, and if so through which endpoint (none exists)? Depends on `NEW-PROVIDER-VERIFICATION` (BLOCKED).
4. Which `payment-list` fields form the stable client contract (`status`, `name`, `name_string`, `image`, `detail` and the Stripe publishable key)? To be confirmed by the backend owner; the app ignores all other fields.
5. Intended semantics of `delivered_status` 4/5/6 labels in the delivery-boy `statusChange` response (shifted) versus the model.
6. How parcels are created on the Delivery Syria side (no outbound create-parcel call found). UNKNOWN.
