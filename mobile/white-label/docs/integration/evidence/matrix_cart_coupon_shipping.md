# API contract matrix: domain `cart_coupon_shipping` (Flutter customer app vs Store Syria)

- Flutter repo A: `/home/user/app-unlock` (client-side contract read from `lib/`; HEAD `9b4206c0` is taken from the shared brief `CONTEXT.md`, I did not re-verify it because the directory is not a git repository from my shell). The legacy 6Valley backend at `API_BASE_URL` is in neither repo, so Flutter shapes below are "client-observed": what the Dart code sends and parses. Nothing was executed (no `flutter`, no tests).
- Store Syria repo B: `/home/user/syriastore98` @ `1eebc721463c85aaf527ff7f669371e9fa1d050f` (re-confirmed with `git rev-parse HEAD`). Strictly read-only: only Read/Grep/`sed`/`awk` were used. `git fetch` was NOT run (it writes to `.git`), so the drift check against `origin/main` is not done by this file. `vendor/` is absent, so Laravel/Sanctum internals were not readable; anything that depends on them is marked INFERRED.
- Written 2026-10-21. Inputs: the eight reader reports under `scratchpad/storesyria/` (mainly `commerce.md`, `api_surface_auth.md`, `tenancy_store_identity.md`; sibling `matrix_auth.md` for format and for cross-cutting facts) plus my own re-read of `routes/api.php`, `routes/customer.php`, `Api/ApiController.php` (`cart_list`, `addtocart`, `cart_qty`, `apply_coupon`, `delivery_list`, `delivery_charge`, `country_list`, `state_list`, `city_list`, `cart_check`, `cart_check_guest`, `tax_guest`, `notify_user`, the coupon section of `place_order`), `Api/DashboardController.php` (`CouponList`, `ShippingList`, `AddShipping`, `AddCoupon`, `resolveOwnedStore`), `CartController.php`, `Customer/Auth/CustomerLoginController.php` (`login`), `Middleware/CustomAuth.php`, `Middleware/APILog.php`, `Traits/ApiResponser.php`, `Models/{Cart,Coupon,Shipping,ShippingZone,ShippingMethod,NotifyUser,Tax}.php`, the cart/coupon/shipping/notify_users/delivery_addresses migrations, `ProductController.php:1600-1625`, `bootstrap/app.php`, and the `CouponList`, `Api`, `RewardClubPoint`, `SkipCart` addon route files.
- Evidence labels: **CONFIRMED** (read in code at the commit above), **INFERRED** (deduced; includes anything that depends on PHP/Laravel runtime behaviour), **UNKNOWN** (not verifiable from the repo). Paths prefixed `SS:` are in repo B, `FL:` in repo A. No secret values appear in this file. Request-field lists give the contract an adapter needs; fields that belong to withheld items are not listed (D-023).
- Status definitions used (so the labels are reproducible):
  - `EXISTS_COMPATIBLE`: same operation, same contract; no adapter work beyond transport.
  - `EXISTS_DIFFERENT_SHAPE`: same operation and equivalent behaviour; a pure translation layer (path/verb/field names/envelope/types) could bridge it with no server change.
  - `EXISTS_DIFFERENT_SEMANTICS`: an endpoint exists for the nearest operation but it does something different or lacks behaviour the Flutter call relies on, so translation alone cannot reproduce the Flutter contract.
  - `PARTIAL`: covers only part of what the Flutter call needs (none used here).
  - `MISSING`: no API route anywhere in repo B for the operation.
  - `WEB_ONLY`: the capability exists only behind a storefront web route (or inside a web handler); no API route.
  - `UNKNOWN`: the Flutter contract itself cannot be derived (declared constant, zero call sites).

## 0. Verdict

Of 21 rows (17 constants matched by the requested prefixes + 4 adjacent constants I judged to belong here): **0 EXISTS_COMPATIBLE, 3 EXISTS_DIFFERENT_SHAPE, 5 EXISTS_DIFFERENT_SEMANTICS, 0 PARTIAL, 8 MISSING, 3 WEB_ONLY, 2 UNKNOWN.**

1. **Nothing in this domain is drop-in.** The three "shape-only" rows are add-to-cart, remove-from-cart and apply-coupon; every one of them still needs a customer identity that the Flutter guest flow does not have, and each is covered by outstanding backend work items in section 7 (CCS-01 to CCS-03; details withheld from the public repository, D-023). CONFIRMED.
2. **Authorization.** Weakness details withheld from the public repository (D-023); see CCS-01.
3. **Input validation.** Weakness details withheld from the public repository (D-023); see CCS-02.
4. **Input validation.** Weakness details withheld from the public repository (D-023); see CCS-02.
5. **No server-persisted selection, shipping choice or guest cart exists on the API.** `carts` has no selection column (`SS:database/migrations/2024_01_18_103138_create_carts_table.php`, `..._add_size_data_...`, `..._add_cookie_session_id_...`), no endpoint stores a chosen shipping method (the id travels as `method_id` at quote and order time: `ApiController.php:5006, 3028-3038`), and every route carries `custom.auth` (401 without a bearer: `CustomAuth.php:56-58`). The web storefront has a session-keyed guest cart (`Cart::addtocart_cookie`, `Cart.php:33-191`, rows keyed by `cookie_session_id = session()->getId()`) and merges it at web login (`CustomerLoginController`), but none of that is reachable from the API. CONFIRMED.
6. **Shipping API is single-zone and address-blind.** `delivery-list` returns the methods of the FIRST `ShippingZone` of the store regardless of the customer's address (`ApiController.php:4989`); `delivery-charge` requires `country_id`/`state_id` but never uses them (`:5006-5009` vs body `:5030-5091`) and does not apply the Delivery Syria weight rule that the order path applies (`CartController.php:423-442`). The zone-aware, free-shipping-aware list exists only as the web route `POST {storeSlug?}/get-shipping-data` (`SS:routes/customer.php:152`, `CartController.php:558-774`). CONFIRMED.
7. **Envelope and error semantics differ on every row**: Store Syria answers business errors with HTTP 200 and `{status:0, ...}` (default `message` is the literal `"fail"`, human text only in `data.message`), while Flutter treats `statusCode == 200` as success and parses top-level arrays/objects. In the other direction, Store Syria also answers some business conditions with `401 Unauthenticated.`, which would trigger Flutter's `clearSharedData()` sign-out (`FL:lib/data/datasource/remote/exception/api_error_handler.dart:51-60`). CONFIRMED on both sides.
8. **Restock requests cannot be made by a customer**: `notify_user` writes `notify_users.user_id`, which is validated against merchant `users` (`ApiController.php:6516-6519`) and is a foreign key to `users` (`SS:database/migrations/2024_03_21_084240_create_notify_users_table.php`). CONFIRMED.

## 1. Scope: Flutter constants included

All from `FL:lib/utill/app_constants.dart` (line numbers there). Prefix matches first, then the four constants I added.

| # | Constant | Path | Line | Matched by |
|---|---|---|---|---|
| 1 | `getCartDataUri` | `/api/v1/cart` | 141 | prefix `/api/v1/cart` |
| 2 | `addToCartUri` | `/api/v1/cart/add` | 142 | prefix |
| 3 | `updateCartQuantityUri` | `/api/v1/cart/update` | 143 | prefix |
| 4 | `removeFromCartUri` | `/api/v1/cart/remove` | 144 | prefix |
| 5 | `mergeGuestCart` | `/api/v1/cart/get-merge-guest-cart` | 209 | prefix |
| 6 | `selectCartItemsUri` | `/api/v1/cart/select-cart-items` | 245 | prefix |
| 7 | `productRestockRequest` | `/api/v1/cart/product-restock-request` | 194-195 | prefix |
| 8 | `referralAmountUri` | `/api/v1/cart/get-referral-discount-redeem` | 256-257 | prefix |
| 9 | `couponUri` | `/api/v1/coupon/apply?code=` | 132 | prefix `/api/v1/coupon` |
| 10 | `couponListApi` | `/api/v1/coupon/list?limit=100&offset=` | 179 | prefix |
| 11 | `sellerWiseCouponListApi` | `/api/v1/coupons/` (+ `{slug}/seller-wise-coupons?...`) | 180 | prefix `/api/v1/coupons/` |
| 12 | `availableCoupon` | `/api/v1/coupon/applicable-list` | 238 | prefix |
| 13 | `getShippingMethod` | `/api/v1/shipping-method/by-seller` (+ `/{sellerId}/{type}`) | 145 | prefix `/api/v1/shipping-method` |
| 14 | `chooseShippingMethod` | `/api/v1/shipping-method/choose-for-order` | 146-147 | prefix |
| 15 | `chosenShippingMethod` | `/api/v1/shipping-method/chosen` | 148 | prefix |
| 16 | `getSelectedShippingTypeUri` | `/api/v1/shipping-method/check-shipping-type` | 162-163 | prefix |
| 17 | `shippingUri` | `/api/v1/products/shipping-methods` | 131 | prefix `/api/v1/products/shipping-methods` |
| 18 | `deliveryRestrictedCountryList` | `/api/v1/customer/get-restricted-country-list` | 170-171 | judged: delivery serviceability (shipping zones) |
| 19 | `deliveryRestrictedZipList` | `/api/v1/customer/get-restricted-zip-list` | 172-173 | judged: delivery serviceability |
| 20 | `productRestockList` | `/api/v1/customer/restock-requests/list?` | 196-197 | judged: companion of row 7 (same back-in-stock feature, same SS table) |
| 21 | `productRestockDelete` | `/api/v1/customer/restock-requests/delete` | 198-199 | judged: companion of row 7 |

The golden `FL:test/goldens/legacy_endpoints.txt` pins the same paths (lines 31-38 cart, 46-49 coupon, 65-66 restricted lists, 143 and 152-155 shipping). Rows 18-21 sit under `/api/v1/customer/...` and may also be picked up by an address or engagement matrix; **dedupe by constant name** when merging.

**Judged to belong elsewhere (not rows here):**
- Order placement and payment calls that carry `coupon_code`, `coupon_discount`, `address_id` and shipping context (`offlinePayment` line 176, `walletPayment` 178, `digitalPayment` 182, the `/customer/order/place` family, `reorder` 231 which actually lives in `restock_repository.dart:14-16`): orders/checkout matrix. I only describe, for context, how Store Syria consumes coupon and shipping at order time (section 5).
- `addressListUri`, `updateAddressUri`, `geocodeUri`, `distanceMatrixUri`: address/maps domain.
- `AppConstants.guestCartId` (line 300) is a SharedPreferences key, not an endpoint; its value feeds row 5's body.

**Declared but never called (zero call sites in `lib/`, VERIFIED by grep for the constant name and for the path fragments):** `shippingUri` (row 17) and `getSelectedShippingTypeUri` (row 16). Their Flutter request/response contract cannot be derived from code; the related model `SelectedShippingType` (`FL:lib/features/checkout/domain/models/selected_shipping_type.dart`) is only held in a list that nothing fills (`FL:lib/features/shipping/controllers/shipping_controller.dart:183-188`).

## 2. Cross-cutting contract deltas (apply to every row; rows only repeat what is row-specific)

| # | Aspect | Flutter (client-observed) | Store Syria (CONFIRMED unless marked) |
|---|---|---|---|
| X1 | Path and verb | `GET`/`POST {API_BASE_URL}/api/v1/<group>/<action>`; update/remove are `POST` with body `_method: put` / `delete` (`FL:cart_repository.dart:134-140, 151-156`) | `POST {host}/api/{slug}/<action>` for every customer route (`SS:routes/api.php:62-116`; `/api` prefix and `api` middleware from `SS:app/Providers/RouteServiceProvider.php:61-63`). No version segment. A GET on any of them is 405 (INFERRED, framework). Whether a `_method` body field turns a POST into a non-matching PUT is INFERRED (Laravel method override; vendor absent). |
| X2 | Success envelope | Reads fields at the top level of `response.data`; cart, shipping, chosen-shipping and available-coupon responses are bare JSON arrays | `{max_price:0, [count:N], status:1, message, data:<payload>}` (`SS:app/Traits/ApiResponser.php:26-44`). `max_price` is always present (`isset(0)` is true). `count` appears only when a handler passes it (add-cart, cart-qty, wishlist). |
| X3 | Error envelope | Failure = non-2xx; `ApiErrorHandler` unpacks `errors[0].message` or `message` (`FL:lib/data/datasource/remote/exception/api_error_handler.dart:30-100`); every controller gates on `response.statusCode == 200` | Business and validation errors are HTTP **200** `{status:0, message:'fail' (default) or custom, data:{message}}` (`ApiResponser.php:54-65`). Many handlers call `error(['message' => ...])` with one argument, so top-level `message` is the literal `fail` and the text is only in `data.message` (e.g. `ApiController.php:3585, 3589, 3879-3885`). A Flutter caller would treat all of these as success and then fail while parsing. |
| X4 | 401 behaviour | 401 clears the stored session: `ApiErrorHandler` calls `AuthController.clearSharedData()` (`api_error_handler.dart:51-60`; `FL:lib/helper/api_checker.dart:20-22`) | `401 Unauthenticated.` is returned by `custom.auth` for a missing/invalid bearer (`CustomAuth.php:56-69`) AND by some handlers for business conditions. |
| X5 | Auth header and principal | Always `Authorization: Bearer <token>`; with no token the literal `Bearer null` (`FL:dio_client.dart:62-70`). Every cart/shipping/restricted-list call also appends `guest_id` (default `"1"`, `FL:lib/features/auth/domain/repositories/auth_repository.dart:160-164`) | `custom.auth` (Sanctum `findToken`); principal-resolution details (authorization): details withheld from the public repository (D-023). `guest_id` is read by nothing in this domain. |
| X6 | Guest access | Cart, coupon-apply and shipping are all usable signed-out (guest id in query/body) | None on the API: every route (including `*-guest`) 401s without a bearer (`CustomAuth.php:56-58`); there is no guest-id or guest-token issuer (see `matrix_auth.md` section 0 item 2). |
| X7 | Number and money types | `CartModel.fromJson` calls `json['price'].toDouble()`, `json['discount'].toDouble()`, `json['tax'].toDouble()` (`FL:cart_model.dart:104, 113, 115`); a JSON string has no `toDouble()` in Dart, so it throws (INFERRED from reading, not executed) | Money fields are strings from `SetNumber()` (`SS:app/Helper/helper.php:129-137`), e.g. `"1250.00"`. `price`/`qty` columns in `carts` are integers (`..._create_carts_table.php`). |
| X8 | Tenancy | single backend, no store segment | Store identity is the `{slug}` path segment of every customer route, resolved by `getStore($slug)` (see `matrix_catalog.md` section 3.1). Authorization: details withheld from the public repository (D-023). |
| X9 | Unknown store slug | n/a | `add-cart`, `cart-qty`, `apply-coupon`, `delivery-*` answer `Store not found.` (HTTP 200, `status:0`). `cart-list` handles an unknown slug differently (details withheld from the public repository (D-023)). |
| X10 | Language | `lang` header on every request (`dio_client.dart:62-70`) | Not read by any API handler (`matrix_auth.md` C6); `__()` strings use the app default locale. |
| X11 | Logging | n/a | Logging/privacy: details withheld from the public repository (D-023). |
| X12 | Throttle | n/a | The `api` route group is rate limited (`SS:bootstrap/app.php`); the exact value is withheld from the public repository (D-023). An adapter should keep the number of calls per screen small. |
| X13 | Pagination | `limit=100&offset=N` / `limit=10&offset=N` (1-based page index) on coupon and restock lists only | No customer-facing paginated list in this domain; admin lists use `paginate(10)` (`DashboardController.php:1144, 1160`). |
| X14 | Caching | `DioClient.get` caches only the endpoints in `_cacheableEndpoints` (`dio_client.dart:121-136`); none of the cart/coupon/shipping paths is in that list, so they are always live reads | `Cart`, `Coupon`, `ShippingZone`, `ShippingMethod` use GeneaLabs `Cachable` (`Cart.php:17`, `Coupon.php:11`); staleness behaviour is UNKNOWN (vendor absent). |

## 3. Summary table

| # | Flutter constant | Flutter call | Store Syria endpoint | Status |
|---|---|---|---|---|
| 1 | `getCartDataUri` | `GET /api/v1/cart?coupon_code=&guest_id=` | `POST /api/{slug}/cart-list` | EXISTS_DIFFERENT_SEMANTICS |
| 2 | `addToCartUri` | `POST /api/v1/cart/add` | `POST /api/{slug}/add-cart` | EXISTS_DIFFERENT_SHAPE |
| 3 | `updateCartQuantityUri` | `POST /api/v1/cart/update` (`_method=put`) | `POST /api/{slug}/cart-qty` (`increase`/`decrease`) | EXISTS_DIFFERENT_SEMANTICS |
| 4 | `removeFromCartUri` | `POST /api/v1/cart/remove` (`_method=delete`) | `POST /api/{slug}/cart-qty` (`remove`) | EXISTS_DIFFERENT_SHAPE |
| 5 | `mergeGuestCart` | `POST /api/v1/cart/get-merge-guest-cart` | NONE (web login re-assigns guest rows) | WEB_ONLY |
| 6 | `selectCartItemsUri` | `POST /api/v1/cart/select-cart-items` | NONE | MISSING |
| 7 | `productRestockRequest` | `POST /api/v1/cart/product-restock-request` | `POST /api/{slug}/notify_user` | EXISTS_DIFFERENT_SEMANTICS |
| 8 | `referralAmountUri` | `POST /api/v1/cart/get-referral-discount-redeem` | NONE | MISSING |
| 9 | `couponUri` | `GET /api/v1/coupon/apply?code=` | `POST /api/{slug}/apply-coupon` | EXISTS_DIFFERENT_SHAPE |
| 10 | `couponListApi` | `GET /api/v1/coupon/list?limit=100&offset=` | NONE (web `GET /{storeSlug}/coupons`) | WEB_ONLY |
| 11 | `sellerWiseCouponListApi` | `GET /api/v1/coupons/{slug}/seller-wise-coupons?limit=100&offset=` | NONE (same web page) | WEB_ONLY |
| 12 | `availableCoupon` | `GET /api/v1/coupon/applicable-list` | NONE | MISSING |
| 13 | `getShippingMethod` | `GET /api/v1/shipping-method/by-seller/{sellerId}/{type}?guest_id=` | `POST /api/{slug}/delivery-list` (alias `/shipping`) | EXISTS_DIFFERENT_SEMANTICS |
| 14 | `chooseShippingMethod` | `POST /api/v1/shipping-method/choose-for-order` | NONE | MISSING |
| 15 | `chosenShippingMethod` | `GET /api/v1/shipping-method/chosen?guest_id=` | NONE | MISSING |
| 16 | `getSelectedShippingTypeUri` | no call site | NONE | UNKNOWN |
| 17 | `shippingUri` | no call site | NONE (nearest `delivery-list`) | UNKNOWN |
| 18 | `deliveryRestrictedCountryList` | `GET /api/v1/customer/get-restricted-country-list?guest_id=[&search=]` | `POST /api/{slug}/country-list` | EXISTS_DIFFERENT_SEMANTICS |
| 19 | `deliveryRestrictedZipList` | `GET /api/v1/customer/get-restricted-zip-list?guest_id=[&search=]` | NONE | MISSING |
| 20 | `productRestockList` | `GET /api/v1/customer/restock-requests/list?[limit=10&]offset=` | NONE | MISSING |
| 21 | `productRestockDelete` | `POST /api/v1/customer/restock-requests/delete` | NONE | MISSING |

## 4. Per-row detail

Conventions: "FL" = the Flutter call as the Dart code issues it; "SS" = the Store Syria counterpart. Line numbers for `ApiController.php` are `SS:app/Http/Controllers/Api/ApiController.php` unless another file is named.

### 1. `getCartDataUri` (EXISTS_DIFFERENT_SEMANTICS)

- **FL.** `GET /api/v1/cart?coupon_code={code}&guest_id={id}` from `CartRepository.getCartList` (`FL:lib/features/cart/domain/repositories/cart_repository.dart:29-38`), consumed by `CartController.getCartData` (`FL:cart_controller.dart:43-63`), which iterates `response.data` as a bare JSON array and builds `CartModel.fromJson` per element. When no coupon is applied the string interpolation sends the literal `coupon_code=null`. A second, cache-aware overload `getCartData<T>(source)` (`cart_repository.dart:20-27`) has zero callers outside the service/repository layer (grep), so it is not exercised.
- **FL response model** (`FL:cart_model.dart:5-180`): `id, product_id, name, thumbnail(_full_url), seller_id, seller_is, seller, price, discounted_price, quantity, max_quantity, variant, color, variation, discount, discount_type, tax, tax_model, tax_type, shipping_method_id, cart_group_id, shop_info, choice_options, variation_indexes, shipping_cost, shipping_type, product{minimum_order_qty,total_current_stock,thumbnail_full_url}, product_type, slug, minimum_order_amount_info, free_delivery_order_amount{status,amount,percentage,shipping_cost_saved,amount_need}, shop, is_product_available, is_checked, applied_tax, applied_tax_type, shipping_cost_tax`. Keys that throw when absent: `product_id`, `seller_id` (`int.parse(null.toString())`), `price`, `quantity`, `discount`, `tax` (`cart_model.dart:97, 101, 104, 106, 113, 115`). INFERRED from reading.
- **SS.** `POST /api/{slug}/cart-list` -> `ApiController@cart_list` (`routes/api.php:71`; `ApiController.php:176-858`). Request: optional `coupon_code`, `billing_info` (JSON string or object with `delivery_country/state/city`) or `countryId/stateId/cityId` (for tax location, `:225-240`), `status` (PartialPayments), `order_type` (PreOrder).
- **SS response** `data` (`:657-686, 739-851`): `product_list[]` with `cart_id, cart_created, product_id, image, name, orignal_price, total_orignal_price, per_product_discount_price, discount_price, final_price, qty, variant_id, variant_name, return, shipping_price` (+ `sale_price, apply_conditions, qty_json` under ProductPricing); totals `product_discount_price, sub_total, coupon_info{coupon_id, coupon_name, coupon_code, coupon_discount_type, coupon_discount_number, coupon_discount_amount, coupon_final_amount}, tax_price, total_tax_price, tax_id, tax_rate, tax_type, tax_name, cart_total_product, cart_total_qty, original_price, total_final_price, final_price, total_sub_price, total_coupon_price, shipping_original_price, coupon_code` and, with addons, `deposite_amount, pending_amount, order_type`. Envelope `Cart items get successfully.` (`:854`).
- **Request/response delta.** No `cart_group_id`, `seller_*`, `shipping_method_id/cost/type`, `is_checked`, `is_product_available`, `max_quantity`, `minimum_order_quantity`, `free_delivery_order_amount`, `thumbnail_full_url`. `final_price` is the LINE total (unit price times qty: `:616-618, 640-641, 650-651`) whereas Flutter computes `(price - discount) * quantity` itself (`FL:cart_service.dart:17-25`), so a naive field map would multiply twice. Money is string-typed. Payload sits under `data.product_list`, not a top-level array.
- **Auth / pagination.** FL: Bearer + `guest_id`. SS: `custom.auth`. No pagination on either side.
- **Error semantics.** The "Cart is empty." branch at `:853-857` is unreachable because `$cart_array['product_list'] = []` is set at `:221`, so an empty cart answers `status:1` with `product_list: []` (CONFIRMED). Out-of-stock handling exists only inside the `WholesaleProduct` branches (`:243-634`, e.g. `:262-265, 303-326`), where the first offending line aborts the WHOLE response with `status:0 Product has out of stock.` / `Please Select a variant in a product.`; when that addon is inactive the `else` at `:635-656` performs no stock check at all. Which branch applies in production is UNKNOWN (addon activation is DB/plan state). Unknown slug: see X9.
- **Backend implementation.** `ApiController@cart_list`; line pricing via `Product::ProductPrice($slug, $productId, $variantId)` (`SS:app/Models/Product.php:305`) and `ProductVariant`; tax via `Cart::getProductTaxAmount` (`SS:Cart.php:877-955`) and `Tax::TaxCount` (`SS:Tax.php:43`); coupon via `Cart::getCouponTotalAmount` (`Cart.php:957-1057`).
- **Reusable service.** `Cart` model + relations `product_data`/`variant_data` (`Cart.php:23-31`); `ApiController@cart_list` is already reused internally by `apply_coupon`, `cart_check`, `place_order`, `confirm_order` and by the web (`CartController@get_shipping_data`, `get_shipping_method`). A future adapter could call it unchanged only after the backend work items CCS-01 and CCS-02 (section 7) are delivered.
- **Risks.** (a) Authorization: details withheld from the public repository (D-023). (b) Details withheld from the public repository (D-023); see CCS-02. (c) `coupon_info.coupon_final_amount` is a per-line figure, not the cart total (CONFIRMED by reading). (d) Input validation: details withheld from the public repository (D-023). (e) Guest carts are impossible (X6). (f) `carts.price` is an integer column that is written but never read back (the list recomputes), so it can drift from displayed prices; irrelevant to the response.
- **Required future SS work.** A cart-read contract with stable numeric JSON types, per-line unit price/discount/tax, availability flags instead of aborting the list on out-of-stock, max/min quantity, and (if parity is wanted) selection state; guest cart (see rows 5-6); further work items: see CCS-01 and CCS-02 (details withheld from the public repository (D-023)).
- **Evidence.** `SS:routes/api.php:71`; `ApiController.php:176-858`; `Cart.php:17-31, 877-1057`; `ApiResponser.php:26-44`; `FL:cart_repository.dart:20-38`; `FL:cart_controller.dart:43-63`; `FL:cart_model.dart:95-180`; `FL:cart_service.dart:17-25`.

### 2. `addToCartUri` (EXISTS_DIFFERENT_SHAPE)

- **FL.** `POST /api/v1/cart/add` from `CartRepository.addToCartListData` (`cart_repository.dart:40-83`). Body: `id` (product id), `guest_id`, `variant` (variation type string), `quantity`, `buy_now` (0/1), `shipping_method_exist`, `shipping_method_id`, one key per choice option (`choiceOptions[i].name -> chosen option`), `color` (when the product has variants), and `variant_key` + `digital_variation_price` for digital products. Response use: only `data['message']` on 200 (`cart_controller.dart:131-138`); the call is made from the product bottom sheet (`FL:lib/features/product_details/widgets/cart_bottom_sheet_widget.dart:1247, 1326`) and the shipping dialog (`shipping_method_dialog.dart:174`). `buy_now: 1` is followed by navigation to checkout (`cart_bottom_sheet_widget.dart:1254-1268`).
- **SS.** `POST /api/{slug}/add-cart` -> `ApiController@addtocart` (`routes/api.php:69`; `:887-1543`). Rules: `product_id` required, `variant_id` nullable, `qty` required (`:896-912`). Optional `attribute_id`, `size_data`, `order_type`. Upsert key (customer, `product_id`, `variant_id`, store) (`:1494-1535`); an existing row has `qty` summed (`:1519`). Success: `{max_price:0, count:N, status:1, message:"<name> added successfully.", data:{message:"<name> add successfully.", count:N}}` (`:1539`, note the two different message spellings).
- **Delta.** `id` -> `product_id`; `quantity` -> `qty`; Flutter's `variant` string plus `choice_*` keys have no counterpart: Store Syria wants the `product_variants.id` in `variant_id` (a catalog-side lookup). `color`, `buy_now`, `shipping_method_exist`, `shipping_method_id`, `variant_key`, `digital_variation_price` are ignored (digital and variant pricing come from the product row, `:1086, 1410, 1478`).
- **Why not SEMANTICS.** The core operation (merge-add a product/variant/qty into the signed-in customer's per-store cart, with stock checks) is the same, and the remaining differences are mappable. Behaviour that cannot be reproduced and so degrades: `buy_now` (no per-item selection exists, so checkout would take the whole cart), and shipping-method-at-add.
- **Auth / pagination / errors.** `custom.auth`. Errors are HTTP 200 `status:0` (`Product has out of stock.`, `Please Select a variant in a product.`, `Product not found.`) except `401 Unauthenticated.` for some identity conditions. Unknown slug: `Store not found.`.
- **Backend implementation.** `ApiController@addtocart`; also called internally by the web storefront add-to-cart path.
- **Reusable service.** `Cart` model upsert block (`:1494-1535`); `Product`/`ProductVariant` stock fields (`out_of_stock_threshold` from `Utility::Setting`, `:895`).
- **Risks.** (a) Input validation: details withheld from the public repository (D-023). (b) Variant resolution is by `variant_id` and falls back to `ProductAttributeOption` lookup (`:1438-1447`), a path the catalog adapter must match. (c) No guest cart (X6). (d) An `ActivityLog` row is written per call (`:1501-1511`).
- **Required future SS work.** Optional fields (`buy_now`, shipping method) only if the product requires parity; return a typed body (`count` as number, single message). Further work items: see CCS-01 and CCS-03 (details withheld from the public repository (D-023)).
- **Evidence.** `SS:routes/api.php:69`; `ApiController.php:887-1543`; `FL:cart_repository.dart:40-83`; `FL:cart_controller.dart:117-152`; `FL:cart_bottom_sheet_widget.dart:1247-1268`.

### 3. `updateCartQuantityUri` (EXISTS_DIFFERENT_SEMANTICS)

- **FL.** `POST /api/v1/cart/update` body `{_method:'put', key:<cart row id>, quantity:<absolute int>, guest_id}` (`cart_repository.dart:130-145`). Response use: `data['message']` for a success snackbar, then a full cart refetch (`cart_controller.dart:88-115`). The controller locates the row by `row.id == key` (`:79-86`).
- **SS.** `POST /api/{slug}/cart-qty` -> `ApiController@cart_qty` (`routes/api.php:70`; `:1545-1705`). Rules (`:1552-1557`): `product_id` required, `variant_id` required, `quantity_type` in `increase,decrease,remove`. Each call moves the quantity by exactly one. Success `{max_price:0, count:N, status:1, message:"Cart successfully updated.", data:{message}}` (`:1703`).
- **Delta.** Flutter sets an absolute quantity by cart-row id; Store Syria steps by one by (customer, `product_id`, `variant_id`). Reaching quantity N from M needs `abs(N-M)` sequential calls, which is not atomic and each call re-runs stock rules (`:1598-1679`); `decrease` at quantity 1 is refused (`:1682-1684`) so there is no way to reach 0 except `remove`. The increase rules depend on the `stock_management` setting and per-variant `manage_stock` (`:1611-1656`) and can refuse (`can not increase product quantity.`), which Flutter models as a hard error.
- **Auth / errors.** Authorization and input validation: details withheld from the public repository (D-023). Errors are 200/`status:0` with `count` passed as the 5th argument (`:1596`, e.g.).
- **Backend implementation.** `ApiController@cart_qty`; the web storefront reuses it through `CartController@change_cart` (`SS:CartController.php:137-178`).
- **Reusable service.** The stock/threshold rules in `cart_qty` and the `CartQuantityControl` hook (`:1601-1609`, `:1658-1667`).
- **Required future SS work.** An absolute-quantity operation keyed by cart row id (or by product/variant) that validates against stock and returns the new line; drop the "decrease at 1" dead end for absolute set.
- **Evidence.** `SS:routes/api.php:70`; `ApiController.php:1545-1705`; `CartController.php:137-178`; `FL:cart_repository.dart:130-145`; `FL:cart_controller.dart:79-115`.

### 4. `removeFromCartUri` (EXISTS_DIFFERENT_SHAPE)

- **FL.** `POST /api/v1/cart/remove` body `{_method:'delete', guest_id, key}` (`cart_repository.dart:147-161`); only the status code is used, then a cart refetch (`cart_controller.dart:197-210`).
- **SS.** Same handler as row 3 with `quantity_type=remove`: body `product_id`, `variant_id`, `quantity_type: remove`. Success `{count:<count BEFORE delete>, status:1, message:"Cart Product Deleted.", data:{message}}`; the count is computed before the delete, so it is one too high (CONFIRMED by reading).
- **Delta.** Flutter identifies the line by `key` (cart row id); Store Syria needs `(product_id, variant_id)`. The cart-list response carries `cart_id`, `product_id`, `variant_id` for each line (`:657-683`), so the translation needs no server change. Missing row -> `status:0 Your cart is empty.`.
- **Risks.** Details withheld from the public repository (D-023); see CCS-01. A session-bound web twin (`POST {storeSlug?}/cart-remove`) exists and is WEB_ONLY.
- **Required future SS work.** Remove by cart-row id; return an accurate count.
- **Evidence.** `ApiController.php:1545-1705`; `FL:cart_repository.dart:147-161`.

### 5. `mergeGuestCart` (WEB_ONLY)

- **FL.** `POST /api/v1/cart/get-merge-guest-cart` body `{cart_guest_id: <getGuestCartId(), default "-1">}` (`cart_repository.dart:163-175`; `FL:auth_repository.dart:463-466`). Called after a login that originated on the cart screen (`FL:lib/features/cart/screens/cart_screen.dart:547`); the result is only checked for errors (`cart_controller.dart:240-248`).
- **SS.** No API route. The web login handler (`CustomerLoginController@login`) re-assigns guest cart rows to the signed-in customer as part of `POST {storeSlug?}/login/{cart?}` (`SS:routes/customer.php:102`). Guest rows are created by the web session (`session()->getId()` stored in cookie `cart`, `Cart.php:150-182`). The older `Cart::cookie_to_cart` (`Cart.php:822-860`) expects a JSON cookie and has zero call sites in the repo (grep over all `*.php`).
- **Why WEB_ONLY.** The logic exists but only as a side effect of the web login route; it cannot be called with a guest id or a bearer.
- **Risks.** The web merge does not combine quantities with an existing row for the same product/variant, so duplicates are possible (INFERRED from reading the handler). There is no API guest identity to merge from (X6).
- **Reusable service.** `Cart` rows with `cookie_session_id` (column added by `..._add_cookie_session_id_to_carts_table.php`), `Cart::addtocart_cookie` / `cart_list_cookie` / `cart_qty_cookie` (`Cart.php:33, 193, 665`).
- **Required future SS work.** A guest identity usable on the API (anonymous token or a signed guest id), guest add/list/update/remove, and an extracted merge routine with de-duplication, exposed as an authenticated endpoint.
- **Evidence.** `CustomerLoginController.php`; `Cart.php:33-191, 193, 665, 822-860`; `routes/customer.php:102`; grep for `cookie_to_cart` (no callers).

### 6. `selectCartItemsUri` (MISSING)

- **FL.** `POST /api/v1/cart/select-cart-items` body `{ids:[cart row ids], action:'checked'|'unchecked', guest_id}` (`cart_repository.dart:177-191`; `cart_controller.dart:212-231`). On 200 it refetches chosen shipping and the cart; the cart model reads `is_checked` (`cart_model.dart:163-167`).
- **SS.** No route. The `carts` table has no selection column (three migrations listed in verdict item 5). `place_order` and `confirm_order` price the customer's whole cart (`cart_list` call at `ApiController.php:2986-2991`).
- **Risks.** `buy_now` (row 2) and partial checkout cannot be expressed.
- **Reusable service.** `Cart` model (add a column later).
- **Required future SS work.** A selection flag on `carts` (migration) and an endpoint; make `cart-list`, `delivery-charge`, `place-order` honour it.
- **Evidence.** `SS:database/migrations/2024_01_18_103138_create_carts_table.php`; `ApiController.php:2986-2991`; `FL:cart_controller.dart:212-231`.

### 7. `productRestockRequest` (EXISTS_DIFFERENT_SEMANTICS)

- **FL.** `POST /api/v1/cart/product-restock-request` with the same body as row 2 (`cart_repository.dart:85-128`). Response use: `data['message']`, `data['status']` (0 -> error snackbar), and `data['topic']`, an FCM topic string the app subscribes to (`cart_controller.dart:154-195`); it also calls `ProductDetailsController.updateProductRestock`.
- **SS.** `POST /api/{slug}/notify_user` -> `ApiController@notify_user` (`routes/api.php:116`; `:6490-6537`). Body `user_id` (required), `product_id` (required). It does `User::find($request->user_id)` (merchant users table, `:6516-6519`) and inserts `notify_users(user_id, product_id, store_id)` if absent (`:6523-6532`). Success `{status:1, message:"User notify successfully.", data:{point:"User notify successfully."}}` (`:6533`). The only consumer is the product-update path, which sends a push to `User->firebase_token` when stock is updated and store firebase is enabled (`SS:app/Http/Controllers/ProductController.php:1606-1621`).
- **Delta.** Wrong identity table (merchant `users`, FK in `..._create_notify_users_table.php`), no variant, no `topic`, no `status` in `data`, push by device token not by topic. A customer id does not belong in `user_id`; passing one would either fail (`User not found.`) or register an unrelated merchant.
- **Risks.** Not safe to call with a customer id. No guest path.
- **Required future SS work.** A customer-keyed restock-subscription table (with `variant_id`), an endpoint bound to the token customer, and a delivery mechanism the client can use (token-based push or a topic name returned in the response).
- **Evidence.** `SS:routes/api.php:116`; `ApiController.php:6490-6537`; `SS:app/Models/NotifyUser.php`; `SS:database/migrations/2024_03_21_084240_create_notify_users_table.php`; `ProductController.php:1606-1621`; `FL:cart_controller.dart:154-195`.

### 8. `referralAmountUri` (MISSING)

- **FL.** `POST /api/v1/cart/get-referral-discount-redeem` body `{coupon_discount:<string number>, guest_id}`; response `{amount}` parsed by `ReferralAmount.fromJson` (`FL:checkout_repository.dart:179-192`; `FL:checkout_controller.dart:794-810`; `FL:cart_model.dart:344-358`). Called with `'0'` when checkout opens (`FL:checkout_screen.dart:88`) and after every coupon apply/remove (`FL:coupon_controller.dart:30-31, 61-63`).
- **SS.** No route and no referral program in the API. `ProductAffiliate` sets a customer `affiliate_code` during web login only (`CustomerLoginController.php:591-599`). Loyalty exposure is read-only: `loyality-program-json` and `loyality-reward` (`routes/api.php:114-115`; `ApiController.php:6400-6488`) return reward points summed from orders, with no redeem step. The `RewardClubPoint` addon `api.php` is a scaffold stub (`SS:packages/workdo/RewardClubPoint/src/routes/api.php:16`).
- **Required future SS work.** Product decision first (does Store Syria offer a referral or points-redeem concept?); if yes, a redeem-quote endpoint and the ledger behind it.
- **Evidence.** `ApiController.php:6400-6488`; `routes/api.php:114-115`; grep for `referral` in `app/`, `routes/`, `database/migrations/` finds nothing; `FL:checkout_controller.dart:794-810`.

### 9. `couponUri` (EXISTS_DIFFERENT_SHAPE)

- **FL.** `GET /api/v1/coupon/apply?code={code}` (`coupon_repository.dart:11-19`). Response use: top-level `coupon_discount` parsed with `double.parse` (`coupon_controller.dart:47-51`); on success the app shows a snackbar, refetches the cart with `coupon_code`, then posts the referral amount (row 8). On a non-200 it shows `apiResponse.response?.data` as the message (`:65-66`).
- **SS.** `POST /api/{slug}/apply-coupon` -> `ApiController@apply_coupon` (`routes/api.php:62`; `:3546-4388`). Request: `coupon_code` (trimmed, matched case-sensitively) and the address fields `cart_list` needs. The handler re-reads the cart through `cart_list`, applies the coupon rules server-side (expiry, usage limits, spend range, product applicability) and returns `Coupon code applied successfully.` (`:4385`) or `Invalid coupon code.` (`:4387`).
- **SS response** `data` (`:4312-4384`): `message, id, name, code, coupon_discount_type, tax_price, coupon_discount_amount, original_price, final_price, discount_price, amount, discount_amount_currency, shipping_total_price, shipping_method, CURRENCY, product_list:[], total_tax_price, tax_id, tax_rate, tax_type, tax_name, cart_total_product, cart_total_qty, total_final_price, total_sub_price, sub_total, total_coupon_price, shipping_original_price, coupon_code, coupon_info{...}`.
- **Delta (what an adapter must read).** The discount is in `data.coupon_discount_amount` (also `data.amount`, `data.discount_price`), all taken from the re-read cart's `total_coupon_price` (`:4320-4333`). **Do not read `data.total_coupon_price` or `data.coupon_info.coupon_final_amount`**: both are built from `$response->data->coupon_discount_amount`, a key that `cart_list` does not emit at the top level (it has `total_coupon_price` and `coupon_info.coupon_discount_amount`, `ApiController.php:806, 822`), so they are always `"0.00"` (`:4370, 4384`; CONFIRMED by reading). Error text for most refusals is in `data.message` while top-level `message` is `fail` (X3). The Flutter call is `GET` with the code in the query; Store Syria is `POST` with a body.
- **Auth / pagination.** Bearer (`custom.auth`). None.
- **Backend implementation.** `ApiController@apply_coupon`; the web twin `POST {storeSlug?}/applycoupon` -> `OrderController@applycoupon` (`SS:routes/customer.php:161`; `OrderController.php:522-538`) simply calls it.
- **Reusable service.** `Coupon` (`UsesCouponCount` `Coupon.php:22-25`, `PerUsesCouponCount` `:27-36`), `UserCoupon`, `OrderCouponDetail`, `Cart::getCouponTotalAmount`.
- **Risks.** (a)-(e) Details withheld from the public repository (D-023); see CCS-02. (f) Free-shipping coupons take a second branch (`free_shipping_coupon != 0`, `:3592` onward) that I did not trace line by line: UNKNOWN beyond the shared tail `:4339-4385`. (g) Coupon type vocabulary differs from Flutter's (`free_delivery`, `first_order`, `discount_on_purchase` in `FL:coupon_item_widget.dart:38-104`) vs Store Syria's `percentage`, `flat`, `fixed product discount` plus a `free_shipping_coupon` flag (`..._create_coupons_table.php`).
- **Required future SS work.** One response with correct totals and a numeric discount, HTTP error statuses (or a documented envelope). Further work items: see CCS-02 (details withheld from the public repository (D-023)).
- **Evidence.** `SS:routes/api.php:62`; `ApiController.php:3546-4388, 720-807`; `Cart.php:957-1057`; `Coupon.php:9-37`; `FL:coupon_repository.dart:11-19`; `FL:coupon_controller.dart:37-70`.

### 10. `couponListApi` (WEB_ONLY)

- **FL.** `GET /api/v1/coupon/list?limit=100&offset={n}` (`coupon_repository.dart:21-30`); the screen calls it with offset 1 (`FL:coupon_screen.dart:28`). Response: object `{total_size, limit, offset, coupons[]}` where each coupon has `id, added_by, coupon_type, coupon_bearer, seller_id, title, code, limit, seller, expire_date, plain_expire_date, discount, discount_type, min_purchase, order_count` (`FL:coupon_item_model.dart:3-95`).
- **SS.** No customer API. Web: `GET /{storeSlug}/coupons` from the `CouponList` addon (`SS:packages/workdo/CouponList/src/routes/web.php:22`) -> `CouponListController@couponList` (`.../CouponListController.php:23-50`): gated by the owner's plan containing the `CouponList` module and by the store setting `coupon_list_enable`; renders a Blade view with `Coupon::where('store_id', $store->id)->get()` (`:43`), i.e. every coupon of the store, unpaginated (what the view hides is UNKNOWN; blade not read). Merchant API: `GET /api/admin/couponlist` (`routes/api.php:185`; `DashboardController@CouponList`, `:1137-1151`, `paginate(10)`) requires `\Auth::user()` and ownership (`resolveOwnedStore`, `:3772-3792`), and a Customer bearer logs into the `customers` guard only (`CustomAuth.php:78-80`), so it answers 403 `Forbidden.` (`:4013-4020`).
- **Trap to document.** The addon also ships `GET /api/v1/couponlist` behind `auth:sanctum` that returns `$request->user()` (`SS:packages/workdo/CouponList/src/routes/api.php:17`), a scaffold stub, not a coupon list. Whether the addon's route provider is active at runtime is UNKNOWN (`PackageServiceProvider` boot state, vendor absent).
- **Field map if a list API is built.** `coupon_name` <- `title`, `coupon_code` <- `code`, `coupon_type`, `discount_amount` <- `discount`, `minimum_spend` <- `min_purchase`, `coupon_expiry_date` <- `expire_date`, `coupon_limit`/usage <- `limit`/`order_count`; no seller or bearer concept.
- **Reusable service.** `Coupon` model scoped by `store_id`; `UsesCouponCount()`.
- **Required future SS work.** A customer-facing coupon-list endpoint (active, unexpired, store-scoped, paginated, with remaining usage) that does not depend on the CouponList addon plan/setting, or an explicit decision to keep it addon-gated.
- **Evidence.** `CouponList/src/routes/web.php:22`; `CouponListController.php:23-50`; `CouponList/src/routes/api.php:17`; `DashboardController.php:1137-1151, 3772-3792, 4013-4020`; `routes/api.php:185`; `FL:coupon_item_model.dart`.

### 11. `sellerWiseCouponListApi` (WEB_ONLY)

- **FL.** `GET /api/v1/coupons/{slug}/seller-wise-coupons?limit=100&offset={n}` (`coupon_repository.dart:42-51`), called from the shop screen with the shop slug (`FL:shop_screen.dart:88`). Response parsed as `CouponItemModel` (same as row 10) and stored in the shared `couponItemModel` (`coupon_controller.dart:107-121`). On a non-200 the controller dereferences `apiResponse.response!.data` which is null for transport errors (INFERRED null-deref in Flutter; not a Store Syria matter).
- **SS.** Store Syria is one store per slug, so "coupons of a shop" is the same list as row 10: the web page `GET /{storeSlug}/coupons`. No API. There is no seller entity (the store is the tenant, `tenancy_store_identity.md`).
- **Risks / work.** As row 10; the Flutter `slug` would map to the store slug that is already the path segment on every Store Syria route.
- **Evidence.** As row 10; `FL:coupon_controller.dart:107-121`.

### 12. `availableCoupon` (MISSING)

- **FL.** `GET /api/v1/coupon/applicable-list` with no parameters (`coupon_repository.dart:32-40`); called when checkout opens (`FL:checkout_screen.dart:104`). Response: bare array of the `Coupons` shape (`coupon_controller.dart:89-99`).
- **SS.** No route computes coupons applicable to the current cart or customer. The web coupon page lists all store coupons (row 10) and `apply-coupon` validates one code at a time. Per-customer usage counting exists (`Coupon::PerUsesCouponCount`, `Coupon.php:27-36`).
- **Required future SS work.** An applicable-coupons endpoint over the token customer's cart (spend range, product/category rules, remaining uses, free-shipping flag), reusing the coupon rules implemented in `apply_coupon`/`getCouponTotalAmount`.
- **Evidence.** `FL:coupon_repository.dart:32-40`; `Coupon.php:22-36`; `ApiController.php:3546-4388`.

### 13. `getShippingMethod` (EXISTS_DIFFERENT_SEMANTICS)

- **FL.** `GET /api/v1/shipping-method/by-seller/{sellerId}/{type}?guest_id={id}` (`FL:shipping_repository.dart:15-25`). Called once per seller cart group when the legacy config says `shipping_method == 'sellerwise_shipping'` (`FL:shipping_controller.dart:36-90`, `FL:cart_screen.dart:203-206`), or once as `(1, 'admin')` for every other value (`shipping_controller.dart:92-126`; `cart_screen.dart:60-66`). Response: bare array of `{id, creator_type, title, cost, duration, created_at, updated_at}` (`FL:shipping_method_model.dart`); the controller then matches the chosen id from row 15 to pick an index.
- **SS.** `POST /api/{slug}/delivery-list`, alias `POST /api/{slug}/shipping` -> `ApiController@delivery_list` (`routes/api.php:87-88`; `:4981-4995`). No request fields. It returns `ShippingZone::with('shipping_methods')->where('store_id', $store->id)->first()->shipping_methods` (`:4989-4991`): the methods of the first zone only, whatever the customer's country/state. Rows are `shipping_methods` columns: `id, method_name, zone_id, cost (string), product_cost (JSON string or null), calculation_type, shipping_requires, store_id, timestamps` (`SS:database/migrations/2023_12_19_061038_create_shipping_methods_table.php`). The separate `ApiController@shipping` (`:5350-5364`, lists `Shipping` classes) is unrouted.
- **Delta.** `title` <- `method_name`; `cost` string -> number; `creator_type` and `duration` have no source; `sellerId`/`type` have no meaning on a single-store backend. Zone selection, free-shipping rules and `shipping_requires` (1-5, `ShippingMethod::freeShipping()`) are evaluated only by the web route `POST {storeSlug?}/get-shipping-data` (`routes/customer.php:152`; `CartController.php:558-774`): zone match by country+state, then country-only, then a "rest of world" zone; `Free shipping` methods appear only when `sub_total >= method.cost` (`CartController.php:606-607` and repeats), so for that method `cost` is a THRESHOLD, not a charge. That route is also gated on the owner's plan `shipping_method == 'on'` (`CartController.php:572`) and answers `{CURRENCY, shipping_method}` as a web JSON, session/CSRF-bound (WEB_ONLY).
- **Auth / errors.** `custom.auth` (Bearer required; no guest). Empty zone -> `status:0 Shipping not found.` (HTTP 200).
- **Backend implementation.** `ApiController@delivery_list`; zone-aware variant `CartController@get_shipping_data` (web).
- **Reusable service.** `ShippingZone` (`country_id`, `state_id`, `shipping_methods()` relation, `ShippingZone.php:13-45`), `ShippingMethod`, the zone and free-shipping selection code in `CartController@get_shipping_data`, `ShippingZone::modules()` (fixed method vocabulary `Delivery Syria`, `Flat Rate`, `Free shipping`, `Local pickup`, `ShippingZone.php:17-26`).
- **Risks.** Multi-zone stores expose only zone 1 (INFERRED from `->first()`; ordering unspecified). The plan flag `shipping_method` is resolved separately by the web path and by the order path (configuration; details withheld from the public repository (D-023)); production values UNKNOWN. The merchant app API manages shipping CLASSES only (`DashboardController.php:1490-1519`), not zones/methods.
- **Required future SS work.** An API version of `get_shipping_data` (address-aware, free-shipping-aware, optional cart sub-total input) returning typed numeric costs and a clear `is_free_threshold` field.
- **Evidence.** `routes/api.php:87-88`; `ApiController.php:4981-4995`; `ShippingZone.php`; `ShippingMethod.php`; `CartController.php:558-774`; `routes/customer.php:152`; `FL:shipping_controller.dart:36-126`; `FL:shipping_repository.dart:15-25`.

### 14. `chooseShippingMethod` (MISSING)

- **FL.** `POST /api/v1/shipping-method/choose-for-order` body `{id:<shipping method id>, guest_id, cart_group_id}` (`shipping_repository.dart:27-43`). On 200 the app refetches the cart (the server is expected to return per-line shipping cost), pops the bottom sheet, refetches row 15 and shows a snackbar (`shipping_controller.dart:155-181`).
- **SS.** No route persists a choice. The method id is request data: `delivery-charge` takes `method_id` for a quote (`ApiController.php:5006, 5031`), `place-order`/`order-save` take `method_id` and call `CartController@get_shipping_method` (`:3028-3038`; `CartController.php:398-557`), and `confirm-order` takes `delivery_id` (`:5938-5948` per `commerce.md`). Orders store the id in `orders.delivery_id`.
- **Reusable service.** `ShippingMethod::find`, `ApiController@delivery_charge` (quote, `:4997-5092`), `CartController@get_shipping_method` (order-time charge incl. the Delivery Syria weight rule, `:423-442`), `Cart::calculateFlatRateShippingAmount` (`Cart.php:1059-1183`).
- **Risks.** `delivery_charge` ignores `country_id/state_id` and applies a flat `cost` to any method that is not `Flat Rate` or `Local pickup` (`:5067-5079`), so a `Free shipping` method (threshold in `cost`) is quoted at its threshold and a `Delivery Syria` method is quoted without the weight multiplier; quote and order-time charge can therefore differ (INFERRED).
- **Required future SS work.** If server-side persistence is wanted: a per-cart (or per-customer) shipping-choice record and an endpoint; in any case a quote endpoint that matches the order-time charge and validates the method against the delivery address.
- **Evidence.** `ApiController.php:4997-5092, 3028-3038`; `CartController.php:398-557`; `Cart.php:1059-1183`; `FL:shipping_controller.dart:155-181`.

### 15. `chosenShippingMethod` (MISSING)

- **FL.** `GET /api/v1/shipping-method/chosen?guest_id={id}` (`shipping_repository.dart:45-54`); called at checkout (`FL:checkout_screen.dart:95`), after cart selection changes (`cart_controller.dart:222-226`) and inside both shipping loaders. Response: bare array of `{id, cart_group_id, shipping_method_id, shipping_cost, created_at, updated_at, is_check_item_exist}` with `shipping_method_id` and `shipping_cost` hard-required (`int.parse(...toString())`, `double.parse(...toString())`, `FL:chosen_shipping_method.dart:35-43`).
- **SS.** No route (see row 14: no persisted choice, no cart groups).
- **Required future SS work.** Follows row 14.
- **Evidence.** `FL:chosen_shipping_method.dart`; `FL:shipping_repository.dart:45-54`.

### 16. `getSelectedShippingTypeUri` (UNKNOWN)

- **FL.** Declared at `app_constants.dart:162-163`; zero call sites in `lib/` (grep of the constant and the path). Contract not derivable. Related dead state: `ShippingController._selectedShippingType` and `_selectedShippingTypeList` are never assigned (`shipping_controller.dart:183-188`).
- **SS.** No shipping-type concept (no seller-wise vs order-wise vs product-wise setting on the API): the plan flag `shipping_method == 'on'` is a boolean.
- **Required future SS work.** None until a Flutter call site exists.
- **Evidence.** grep results; `FL:app_constants.dart:162-163`.

### 17. `shippingUri` (UNKNOWN)

- **FL.** Declared at `app_constants.dart:131` as `/api/v1/products/shipping-methods`; zero call sites. Contract not derivable.
- **SS.** The nearest endpoint is `delivery-list` (row 13); there is no per-product shipping-methods route. Product-level shipping classes exist as data (`products.shipping_id`, `Shipping` model) but are not exposed per product on the customer API (the routed list is of methods, the unrouted `ApiController@shipping` lists classes).
- **Required future SS work.** None until a Flutter call site exists.
- **Evidence.** grep results; `FL:app_constants.dart:131`; `ApiController.php:5350-5364`.

### 18. `deliveryRestrictedCountryList` (EXISTS_DIFFERENT_SEMANTICS)

- **FL.** `GET /api/v1/customer/get-restricted-country-list?guest_id={id}` and `...?search={name}&guest_id={id}` (`FL:address_repository.dart:18-27, 52-62`). Response: bare array, each element added to a list used as country choices (`FL:address_controller.dart:29-41, 72-85`); the add-address screen picks index 0 as the default country (`FL:add_new_address_screen.dart:199-201`).
- **SS.** `POST /api/{slug}/country-list` -> `ApiController@country_list` (`routes/api.php:91`; `:5179-5191`): `[{id, name}]` for EVERY row of the platform-global `countries` table; no `search`, no restriction. `state-list` (needs `country_id`) and `city-list` (needs `state_id`) follow (`:5193-5239`). The "deliverable countries" fact exists only as `shipping_zones.country_id`/`state_id` per store (`..._create_shipping_zones_table.php`), which no endpoint lists.
- **Delta.** Strings vs `{id,name}` objects; unrestricted vs restricted; no search. Showing `country-list` as the restricted list would let customers pick countries the store does not ship to.
- **Auth.** `custom.auth` (these three routes do not require a customer).
- **Reusable service.** `ShippingZone` (`country()`, `state()` relations), `Country`/`State`/`City` models.
- **Required future SS work.** A store-scoped "serviceable countries/states" endpoint derived from `shipping_zones` (with optional search).
- **Evidence.** `routes/api.php:91-93`; `ApiController.php:5179-5239`; `ShippingZone.php:43-60`; `FL:address_repository.dart`; `FL:address_controller.dart:29-85`.

### 19. `deliveryRestrictedZipList` (MISSING)

- **FL.** `GET /api/v1/customer/get-restricted-zip-list?guest_id={id}[&search={zip}]` (`address_repository.dart:29-50`); response: bare array of `{id, zipcode}` (`FL:restricted_zip_model.dart`, `address_controller.dart:43-70`).
- **SS.** No route and no zip concept in shipping: zones are `(country_id, state_id)` only; `delivery_addresses.postcode` is an unconstrained nullable integer (`SS:database/migrations/2023_12_18_062620_create_delivery_addresses_table.php`, line with `postcode`), so leading-zero or alphanumeric postcodes cannot be stored.
- **Required future SS work.** Product decision on postcode-level serviceability; if wanted, a table and endpoint, and a column type that can hold real postcodes.
- **Evidence.** `ShippingZone.php:13-15`; `..._create_shipping_zones_table.php`; `FL:address_repository.dart:29-50`.

### 20. `productRestockList` (MISSING)

- **FL.** `GET /api/v1/customer/restock-requests/list?[limit=10&]offset={page}` (`FL:restock_repository.dart:23-33`). Response: `{data:[{id, product_id, variant, created_at, updated_at, fcm_topic, restock_product_customers_count, product}], total_size, limit, offset}` (`FL:restock_product_model.dart`). With `getAll` the app subscribes to every returned `fcm_topic` (`FL:restock_controller.dart:41-72`).
- **SS.** No read route for `notify_users`; the table is keyed to merchant `users` (row 7).
- **Required future SS work.** With row 7: customer-keyed subscriptions, a paginated list with product summary, and a topic/token mechanism.
- **Evidence.** `SS:database/migrations/2024_03_21_084240_create_notify_users_table.php`; `FL:restock_controller.dart:41-72`.

### 21. `productRestockDelete` (MISSING)

- **FL.** `POST /api/v1/customer/restock-requests/delete` body `{type, id}` where `type == 'all'` clears the list (`restock_repository.dart:35-45`; `restock_controller.dart:74-92`). Only the status code is used.
- **SS.** No route. Rows are deleted only by the product-update consumer after a push is sent (`ProductController.php:1619`).
- **Required future SS work.** With row 7.
- **Evidence.** `ProductController.php:1606-1621`; `FL:restock_repository.dart:35-45`.

## 5. Flow-level analysis

**Flutter's sequence (cart screen to checkout), as the Dart code issues it.** (1) `GET cart` (`FL:cart_screen.dart:56-59`). (2) If config `shipping_method` is `sellerwise_shipping`: one `GET shipping-method/by-seller/{id}/{type}` per cart group plus `GET shipping-method/chosen`; otherwise one `GET by-seller/1/admin` plus `GET chosen` (`cart_screen.dart:60-66, 203-206`; `shipping_controller.dart`). (3) User picks a method: `POST choose-for-order`, then `GET cart` and `GET chosen`. (4) Item tick boxes: `POST select-cart-items`, then `GET chosen` and `GET cart`. (5) Coupon: `GET coupon/apply?code=`, `GET cart?coupon_code=`, `POST cart/get-referral-discount-redeem`. (6) Checkout: `GET coupon/applicable-list`, `GET chosen`, and the order-placement calls (orders matrix). The server is expected to hold three pieces of state: which cart lines are selected, which shipping method is chosen per cart group, and (indirectly) the coupon.

**Store Syria's sequence for the same screens.** The only server-held cart state is the line items. Selection does not exist; shipping method and coupon are request parameters that must be re-sent to `cart-list` (`coupon_code`), `delivery-charge` (`method_id`), `apply-coupon` (`coupon_code`), and finally to `place-order` (`method_id` and the coupon reference; the order path re-runs `apply_coupon` and `get_shipping_method` server-side: `ApiController.php:3008-3038`). That is a client-held-state model; making Store Syria hold the same state as the legacy backend would be new backend work (rows 6, 14, 15).

**Guest handling.** Flutter works signed-out for the whole domain. Store Syria has two guest mechanisms, both web-only: the session-keyed `carts.cookie_session_id` rows (`Cart.php:150-182`) and the login-time re-assignment (`CustomerLoginController`). The API has no guest identity, so rows 1-4, 9, 13, 18-19 cannot serve a signed-out Flutter session at all. This is the same blocker recorded in `matrix_auth.md` and is not repeated per row.

**Money and totals.** Order-time totals may differ from `cart-list` totals (details withheld from the public repository (D-023); orders domain).

## 6. Reusable server assets (even though no complete API exists)

| Asset | Where | What a future adapter or API could reuse | Caveat |
|---|---|---|---|
| `Cart` model | `SS:app/Models/Cart.php` | Per-customer per-store line items; `product_data`/`variant_data`; `cookie_session_id` guest rows | `Cachable` (staleness UNKNOWN); price column integer and unused on read |
| `ApiController@cart_list` | `ApiController.php:176-858` | Authoritative server-side pricing, tax and coupon computation (already reused by 5 callers) | Backend findings (withheld, D-023); stock-abort behaviour |
| `Product::ProductPrice` | `SS:app/Models/Product.php:305` | Unit price resolution incl. variants | Read only as a callee; not audited here |
| `Cart::getProductTaxAmount`, `Tax::TaxCount` | `Cart.php:877-955`; `Tax.php:43-126` | Location-aware tax; `tax-guest` already exposes `TaxCount` (`routes/api.php:112`; `ApiController.php:6349-6377`) | withheld (D-023) |
| `Coupon`, `UserCoupon`, `OrderCouponDetail` | `Coupon.php`; migrations | Rules schema (`minimum_spend`, `maximum_spend`, `coupon_limit`, `coupon_limit_user`, `applied_*`, `exclude_*`, `free_shipping_coupon`, `status`), usage ledger (`user_coupons`, keyed to `customers`) | withheld (D-023) |
| `Cart::getCouponTotalAmount` | `Cart.php:957-1057` | Per-line coupon math | withheld (D-023) |
| `ShippingZone`, `ShippingMethod`, `Shipping` (classes) | `app/Models/` | Zone, method, class data; `ShippingZone::modules()` vocabulary | Merchant app API manages classes only |
| `CartController@get_shipping_data` | `CartController.php:558-774` | Zone-aware, free-shipping-aware method selection | Web route; plan-gated; duplicated blocks |
| `CartController@get_shipping_method`, `ApiController@delivery_charge`, `calculateFlaterate`, `Cart::calculateFlatRateShippingAmount` | `CartController.php:398-557`; `ApiController.php:4997-5177`; `Cart.php:1059-1183` | Charge computation (Delivery Syria weight rule only in the first) | Quote vs order divergence |
| `CustomerLoginController@login` merge block | `CustomerLoginController.php` | Guest-to-customer re-assignment | Reference only: no de-duplication, web-session bound; the API merge is new work (CCS-05) |
| `NotifyUser`, `notify_users` | `NotifyUser.php`; migration | Back-in-stock subscription storage and push trigger (`ProductController.php:1606-1621`) | Keyed to merchant users |
| `Country`, `State`, `City` | `ApiController.php:5179-5239` | Geo lists | Global, unrestricted |
| `CouponList` addon page | `packages/workdo/CouponList/src/app/Http/Controllers/CouponListController.php` | Store coupon listing (web) | Plan/setting gated |

## 7. Consolidated future Store Syria work for `cart_coupon_shipping` (candidates for `BACKEND-GAP-REGISTER`; none is done or started)

| ID | Priority | Work | Rows |
|---|---|---|---|
| CCS-01 | P0 | withheld (D-023) | 1-4, 9, 14 |
| CCS-02 | P0 | withheld (D-023) | 1, 9 |
| CCS-03 | P0 | withheld (D-023) | 2-4 |
| CCS-04 | P1 | withheld (D-023) | 1 |
| CCS-05 | P1 | Guest identity on the API (anonymous token or guest id) using `carts.cookie_session_id`, guest add/list/update/remove, and an extracted merge-on-login routine with de-duplication | 1-5 |
| CCS-06 | P1 | Cart read contract: numeric JSON types, per-line unit price/discount/tax, availability flags instead of aborting the list, max/min quantity; optional selection flag on `carts` plus endpoint | 1, 6 |
| CCS-07 | P1 | Address-aware shipping method list (API form of `get_shipping_data`), a quote that equals the order-time charge (zone, Delivery Syria weight rule, free-shipping threshold semantics); persisted choice only if parity with the legacy contract is required | 13-15 |
| CCS-08 | P1 | Customer-facing coupon list and applicable-list; coupon-type vocabulary mapping; one error envelope with accurate top-level `message` | 9-12 |
| CCS-09 | P2 | Restock subscriptions keyed to customers (with variant), list/delete endpoints, push mechanism | 7, 20, 21 |
| CCS-10 | P2 | Serviceable country/state (and, if wanted, postcode) endpoint derived from `shipping_zones` | 18, 19 |
| CCS-11 | P2 | Referral/points redeem quote: product decision first | 8 |
| CCS-12 | P2 | HTTP status codes for errors (or a documented envelope) and removal of the literal `fail` default message | all |
| CCS-13 | P1 (cross-cutting) | withheld (D-023) | all |

## 8. UNKNOWN / not verified

- **Addon activation.** `module_is_active(...)` for `WholesaleProduct`, `SizeGuideline`, `PreOrder`, `PartialPayments`, `ProductPricing`, `CartQuantityControl` is DB/plan state; it decides whether `cart-list` aborts on out-of-stock (row 1) and which price branch runs.
- **Plan flag.** The value of `plan.shipping_method` in the target deployment.
- **Runtime behaviour was never executed** (no vendor, no DB, no PHP run). Every statement about runtime behaviour is a static reading; the ones that depend on PHP/Laravel semantics are labelled INFERRED.
- **`free_shipping_coupon != 0` branch** of `apply_coupon` (from `ApiController.php:3592`) was read only partially (`:3846-3890` and the shared tail `:4290-4385`).
- **CouponList Blade view** filtering (what it hides of the `Coupon` list) and whether the addon's `/api/v1/couponlist` stub is registered at runtime.
- **GeneaLabs model cache** behaviour for `Cart`/`Coupon`/`Shipping*` after writes.
- **Drift check** against `origin/main` not done (`git fetch` is a write).
- **Flutter HEAD** `9b4206c0` is from the shared brief, not re-verified; Dart crash predictions (`toDouble()` on a string, `int.parse("null")`) are from reading, not from running the app or tests.
- **Legacy (6Valley) backend** contracts are inferred from the Dart client only; the legacy server is not in either repo.

## 9. Verification log

- `git -C /home/user/syriastore98 rev-parse HEAD` -> `1eebc721463c85aaf527ff7f669371e9fa1d050f` (read-only command).
- Read: `routes/api.php` (full), `routes/customer.php:76-165`, `ApiController.php` ranges listed in the header, `DashboardController.php:1137-1167, 1448-1519, 3772-3792, 4013-4020`, `CartController.php:89-178, 398-440, 558-774`, `CustomerLoginController.php`, `Cart.php:17-60, 150-215, 637-720, 822-1184`, models and migrations named above, `CouponList`/`Api`/`RewardClubPoint`/`SkipCart`/`FreeShippingPopup`/`CartQuantityControl`/`StoreLocator` route files, `bootstrap/app.php:28-80`, `RouteServiceProvider.php:36-70`.
- Greps (absence evidence): `cookie_to_cart` over `*.php` (definition only); `referral` over `app routes config database/migrations` (no match outside addon marketing strings and JS vendor files); `shippingUri|getSelectedShippingTypeUri` over `lib/` (definitions only).
- Flutter: `app_constants.dart`, the three repositories (`cart`, `coupon`, `shipping`), `address_repository.dart:1-75`, `restock_repository.dart`, `checkout_repository.dart:165-205`, controllers and models cited, `dio_client.dart:1-260`, `api_error_handler.dart`, `api_checker.dart`, `data_sync_repo.dart`.
- Nothing was written outside `scratchpad/storesyria/`; neither repo was modified. No network calls, no commands that write to either repo.

## 10. Evidence index

- `SS:routes/api.php:62` apply-coupon; `:69-73` add-cart, cart-qty, cart-list, cart-check, cart-check-guest; `:86-93` check-variant-stock, delivery-list, shipping, delivery-charge, payment-list, country/state/city; `:103-105` confirm/place order; `:112` tax-guest; `:114-116` loyalty, notify_user; `:185-186, 193-200` admin coupon/shipping.
- `SS:routes/customer.php:82, 102, 149-157, 161` web cart, login, shipping, coupon routes.
- `SS:app/Http/Controllers/Api/ApiController.php`: `cart_list` 176-858; `addtocart` 887-1543; `cart_qty` 1545-1705; `place_order` 2944 (coupon 3008-3025, shipping 3028-3040); `apply_coupon` 3546-4388; `delivery_list` 4981-4995; `delivery_charge` 4997-5092; `calculateFlaterate` 5094-5177; `country_list`/`state_list`/`city_list` 5179-5239; `shipping` (unrouted) 5350-5364; `cart_check` 5366-5418; `cart_check_guest` 5420-5470; `tax_guest` 6349-6377; `loyality_*` 6400-6488; `notify_user` 6490-6537.
- `SS:app/Models/Cart.php` 17-31, 33-191, 193-215, 637-720, 822-860, 877-955, 957-1057, 1059-1183; `Coupon.php` 9-37; `ShippingZone.php` 13-60; `ShippingMethod.php` 13-30; `NotifyUser.php`; `Tax.php` 43-136.
- `SS:app/Http/Middleware/CustomAuth.php` 51-100; `APILog.php`; `SS:app/Traits/ApiResponser.php` 26-65; `SS:bootstrap/app.php` 48-55; `SS:app/Providers/RouteServiceProvider.php` 60-66.
- `SS:database/migrations/`: `2023_12_29_092412_create_coupons_table.php`, `2023_12_29_100550_create_user_coupons_table.php`, `2024_05_29_102438_add_customers_tbale_forienkey_in_user_coupons_table.php`, `2024_01_18_103138_create_carts_table.php`, `2024_06_19_083502_add_size_data_to_carts_table.php`, `2024_11_22_052453_add_cookie_session_id_to_carts_table.php`, `2023_12_19_054936/055003/061038` (shippings, shipping_zones, shipping_methods), `2023_12_18_062620_create_delivery_addresses_table.php`, `2024_03_21_084240_create_notify_users_table.php`.
- `SS:packages/workdo/CouponList/src/routes/{web,api}.php` and `.../CouponListController.php`.
- `FL:lib/utill/app_constants.dart` 131-148, 162-163, 170-173, 179-180, 194-199, 209, 238, 245, 256-257, 300; repositories `lib/features/{cart,coupon,shipping,address,restock,checkout}/domain/repositories/*_repository.dart`; controllers `lib/features/{cart,coupon,shipping,address,restock,checkout}/controllers/*.dart`; models `cart_model.dart`, `coupon_item_model.dart`, `shipping_method_model.dart`, `chosen_shipping_method.dart`, `restock_product_model.dart`; `lib/data/datasource/remote/dio/dio_client.dart:62-70, 121-136`; `lib/data/datasource/remote/exception/api_error_handler.dart:30-100`; `lib/helper/api_checker.dart:12-45`; `test/goldens/legacy_endpoints.txt`.

## Skeptic review (independent)

Everything above this heading is unchanged. This section was written by an independent reviewer on 2026-10-21 whose job was to refute the matrix. Paths prefixed `SS:` are in `/home/user/syriastore98` and `FL:` in `/home/user/app-unlock`. Labels: **CONFIRMED** (read in code), **INFERRED** (deduced; includes anything that needs the Laravel runtime, `vendor/` is absent), **UNKNOWN**.

### K0. Scope, method, limits

- **SS commit** re-confirmed with `git rev-parse HEAD` = `1eebc721463c85aaf527ff7f669371e9fa1d050f`. Only read-only commands ran in SS (Read, grep, sed, awk, `git log`, `git show --stat`). No artisan, composer, npm or `git fetch`. No secret values were read or recorded.
- **FL commit.** The header of this file says HEAD `9b4206c0` (taken from the brief). `git -C /home/user/app-unlock rev-parse HEAD` now returns `503d8a18bfb416c75fba382b200422700752ce55`. Between the two, `git diff --stat` touches only `lib/utill/app_constants.dart` (identity constants moved to `BuildDefines`), `lib/data/datasource/remote/dio/dio_client.dart` (a debug print removed) and `lib/data/datasource/remote/exception/api_error_handler.dart` (+6 lines). No cart, coupon, shipping, address or restock file changed. Every FL line number I re-read below matches the numbers cited above at `503d8a18`.
- **PHP.** `php` 8.3 exists on this machine. I used it only for pure language-semantics snippets, saved in `scratchpad/storesyria/skeptic_php/sem.php` and `sem2.php`. They load no repository code (the 8-line `SetNumber` body was re-typed from `SS:app/Helper/helper.php:129-137` to observe behaviour). Nothing from the application, the DB or Laravel was executed. A copy of the pre-review file is in `skeptic_php/matrix_cart_coupon_shipping.before_skeptic.md`.
- **Depth.** All 21 rows were checked against code or against an absence grep. Rows 1, 2, 3, 4, 5, 7, 9, 10, 11, 13, 14 and 18 were re-verified end to end (SS route and middleware, handler body, response assembly, FL repository call, FL parser, FL call sites). Rows 6, 8, 12, 15, 16, 17, 19, 20 and 21 were re-verified by route and addon absence checks, FL call-site greps and the migrations.

### K1. Verdict

**MINOR_CORRECTIONS overall, with one status change and two material additions.**

- **Stands, could not be refuted:** the SS route table (verb, path, `custom.auth` + `APILog`, line numbers `routes/api.php:62, 69-73, 87-93, 116`), the absence of every MISSING and WEB_ONLY endpoint in `routes/api.php`, all FL paths, verbs, bodies and call sites cited, the add-cart upsert, the remove `count` off-by-one, the first-zone-only `delivery-list`, the address-blind `delivery-charge`, the unscoped `country-list`, the merchant-keyed `notify_user`, the always-`"0.00"` `total_coupon_price` / `coupon_final_amount` in the `apply-coupon` response, the real class and method names in the "Reusable service" bullets, and the 21-row tally.
- **Status change:** row 9 `couponUri` should move from `EXISTS_DIFFERENT_SHAPE` to `EXISTS_DIFFERENT_SEMANTICS` (SK-1). Proposed tally: **0 EXISTS_COMPATIBLE, 2 EXISTS_DIFFERENT_SHAPE, 6 EXISTS_DIFFERENT_SEMANTICS, 0 PARTIAL, 8 MISSING, 3 WEB_ONLY, 2 UNKNOWN** (still 21). The other 20 labels stand.
- **Material additions:** SK-1 (a static availability finding on row 9; details withheld from the public repository (D-023)), SK-2 (row 8's "no referral program / grep finds nothing" evidence is wrong; a referral-by-affiliate program and a points-redeem quote exist as web-only features), SK-4 (a reuse caveat on the web guest-cart merge that row 5 and section 6 offer as reusable; details withheld from the public repository (D-023)).

### K2. Corrections and additions

Each item gives the claim being corrected, the evidence, the effect on the matrix and the edit I recommend. "Sev" is MATERIAL (changes a status, a risk ranking or a recommendation) or MINOR (precision).

#### SK-1 (MATERIAL) Row 9 status

- **Original.** Row 9 status `EXISTS_DIFFERENT_SHAPE`, and verdict item 1 lists apply-coupon among the "shape-only" rows.
- **Finding (availability).** A static defect was found by reading; the runtime outcome is INFERRED (vendor absent) and was not executed. Mechanics: details withheld from the public repository (D-023).
- **Effect on the matrix.** The header defines `EXISTS_DIFFERENT_SHAPE` as bridgeable by a pure translation layer "with no server change". If the defect is real, row 9 needs a server fix before any adapter can work, which is the definition of `EXISTS_DIFFERENT_SEMANTICS`.
- **Recommended edits.** (a) Row 9 and summary table: `EXISTS_DIFFERENT_SEMANTICS`, with the flag "static defect, runtime unverified". (b) Verdict item 1: "three" becomes "two" shape-only rows (add-cart, remove). (c) Raise CCS-04 to P0 (details withheld from the public repository (D-023)). (d) Add a runtime feature test to section 8 (scenario withheld, D-023). Until that runs, SK-1 stays INFERRED at the runtime step.

#### SK-2 (MATERIAL) Row 8: referral and points-redeem do exist, web-only; the grep evidence is misleading

- **Original.** Row 8: "No route and no referral program in the API ... Loyalty exposure is read-only ... the `RewardClubPoint` addon `api.php` is a scaffold stub ... grep for `referral` in `app/`, `routes/`, `database/migrations/` finds nothing"; "Product decision first (does Store Syria offer a referral or points-redeem concept?)".
- **Evidence (CONFIRMED).**
  - The feature is called **affiliate**, not referral, which is why the grep missed it. `customers.affiliate_code` and `used_affiliate_code` (`SS:app/Models/Customer.php:52-53`); web route `GET {storeSlug?}/register/{ref_id?}` (`SS:routes/customer.php:105`); the code is validated when `ProductAffiliate` is active (`CustomerLoginController.php:656-660`) and written on registration (`:711-723`); the referrer is paid a commission on the referee's first order by `Utility::affiliateTransaction` (`SS:app/Models/Utility.php:3461-3490`), called from `PaymentService.php:2946`, `PaymentController.php:2726, 3820` and other gateways. `matrix_auth.md:123` already records the columns. The API has none of it: a grep for `ref_id|affiliate` over `app/Http/Controllers/Api` and `routes/api.php` finds nothing. So "no referral program **in the API**" is right; "no referral program" is wrong.
  - A checkout **points-redeem quote** exists as a web route: `POST {storeSlug}/apply-points` -> `RewardClubPointController@applyPoints` (`SS:packages/workdo/RewardClubPoint/src/routes/web.php:23`; controller `:74-97`): `save_price = total_club_point * reward_point_price / reward_points`, total floored at 0. Order-time consumption is through `club_point_is_active` in the web payment paths (`PaymentController.php:1517-1522`, `PaymentService.php:2572-2575`). **The API order path never reads `club_point_is_active`** (no hit in `ApiController.php`; only the order `reward_points` columns at `:3247, :7175`). This is the nearest SS analogue of Flutter's `get-referral-discount-redeem` quote.
  - Whether the `RewardClubPoint` addon is active in a target deployment is UNKNOWN (plan and addon state).
- **Effect.** The label `MISSING` stands (no SS feature reduces an order by referral earnings through an API). The evidence and the "product decision" paragraph must change.
- **Recommended edits.** Replace the grep sentence with the affiliate and `apply-points` evidence; add "web-only analogue: `RewardClubPoint@applyPoints`" to the SS bullet and to section 6; in the future-work paragraph, say the concepts exist (commission-based referral, points redeem) and the decision is which one the mobile contract adopts. Add `RewardClubPoint` and `ProductAffiliate` to the CCS-11 text.

#### SK-3 (MATERIAL for the claim, MINOR for impact) `cart-list` totals and number types

- **(a)** Input validation (correction to verdict item 4 and row 1 (d)): details withheld from the public repository (D-023).
- **(b) New defect: `product_discount_price` is mis-formatted for large amounts.** The value goes through a locale-style number format and is cast back to a float, which corrupts larger amounts; an adapter must not read `data.product_discount_price` and should recompute it from the lines. CONFIRMED by reading plus a language-semantics check; relevant for SYP-sized amounts.
- **(c) X7 "money fields are strings" is only partly true.** Types in the `cart-list` `data` object: strings from `SetNumber` (`final_price`, `total_final_price`, `total_sub_price`, `original_price`, `tax_price`, `total_tax_price`, all per-line money fields, `coupon_info.*` money fields); **floats** (`sub_total` `:821`, `product_discount_price` `:739`); **raw numbers** (`total_coupon_price` `:822`, `shipping_original_price` `:823`, `tax_rate`, `tax_id` which is `0` when absent). In `apply-coupon`, `data.amount` is a string for `fixed product discount` (`:4329`) and a raw number for percentage and flat (`:4332`). An adapter or Dart model must accept `num | String` per field; one `String -> double` rule is not enough.
- **(d) `SetNumber` truncates numeric strings.** PHP check: `SetNumber(12.5) = "12.50"` but `SetNumber('12.50') = "12.00"` and `SetNumber('1,250.75') = "1.00"`, because the `is_string` branch keeps only the first digit run (`helper.php:131-134`). Wherever a handler passes a numeric string through it, decimals are cut; JSON numbers avoid it, so an adapter should send amounts as JSON numbers. INFERRED reach (depends on how the client encodes), CONFIRMED function behaviour.
- **Recommended edits.** Rewrite X7 with the type list; add (b) to row 1 risks and to CCS-06; add (d) to the row 9 delta.

#### SK-4 (MATERIAL, INFERRED) Web guest-cart merge: reuse caveat

- **Original.** Row 5 and section 6 offer the web login merge block as a reusable asset ("No de-duplication; web-session bound").
- **Finding.** Details withheld from the public repository (D-023).
- **Recommended edits.** Mark the block "reference only; the API merge is new work (CCS-05)" in section 6; add a DB-level test to section 8.

#### SK-5 (MINOR) `delivery-charge` quotes only the last cart line

- **Original.** Row 14 risks: quote and order-time charge "can therefore differ (INFERRED)" because of the zone, Delivery Syria and free-shipping gaps.
- **Evidence (CONFIRMED).** Inside the per-line loop of `delivery_charge` the charge and sale price are assigned, not accumulated. The response is therefore the **last** cart line's charge and sale price, whatever the cart size. With an empty cart it answers `charge_price "0.00"` and `final_price "0.00"` rather than an error.
- **Effect.** The quote differs from the order-time charge for any multi-line cart, under every method, not only for the three cases listed. Add this as the first bullet of row 14 risks and to CCS-07.

#### SK-6 (MINOR) Coupon calculation: input validation

- Details withheld from the public repository (D-023). Row 9 risk (a)-(e) and CCS-02 refer to it.

#### SK-7 (MINOR) Row 10: an UNKNOWN can be closed

- **Original.** "what the view hides is UNKNOWN; blade not read" (row 10) and section 8.
- **Evidence (CONFIRMED).** `couponlistpage.blade.php:342-` iterates every `Coupon` of the store and labels an expired coupon "Expired" via a date comparison (`:365-366`). The controller, route (`CouponList/src/routes/web.php:22`) and gating (`CouponListController.php:23-50`, plan module plus `coupon_list_enable`) are exactly as the matrix says. The addon's `api.php` stub is mounted by its own `RouteServiceProvider::mapApiRoutes` under prefix `api` (`CouponList/src/app/Providers/RouteServiceProvider.php`), so `GET /api/v1/couponlist` returning `$request->user()` is reachable when the addon is active (activation itself stays UNKNOWN).
- **Edit.** Replace the UNKNOWN with this evidence; the `WEB_ONLY` label for rows 10 and 11 is unchanged.

#### SK-8 (MINOR) Row 7: a second consumer of `notify_users`

- **Original.** "The only consumer is the product-update path (`ProductController.php:1606-1621`)".
- **Evidence (CONFIRMED).** The `AuctionProduct` addon repeats the same push-and-delete loop over `NotifyUser` / `User->firebase_token` (`SS:packages/workdo/AuctionProduct/src/app/Http/Controllers/AuctionProductController.php:1467-1475`). Same merchant-keyed design, so the row's conclusion is unchanged. (I also checked the `Product not found.` error that row 2 lists: `add-cart` returns it from many branches, `ApiController.php:958, 1018, ... 1426, 1480`, so no null-product 500 exists there; the success line at `:1539` is only reached with a product.) Edit only the "only consumer" sentence.

#### SK-9 (MINOR) Header and X1 footnotes

- `routes/api.php` is mounted twice with the same prefix and group: `SS:bootstrap/app.php:8-14` (`withRouting(api: ...)`) and `SS:app/Providers/RouteServiceProvider.php:61-63`, which is listed in `SS:bootstrap/providers.php:7`. The X1 citation is correct; the double mount does not change the contract (INFERRED: first match wins, api routes are unnamed).
- The FL commit in the header should read `503d8a18` (see K0).
- `ApiController::cart_check` (`ApiController.php:5366-5418`, route `:72`), `cart_check_guest` (`:5420-5470`, route `:73`) and `check-variant-stock` (route `:86`) are stock-availability checks that sit next to this domain and have no FL constant. Row 1's remark that out-of-stock handling exists only in the WholesaleProduct branches should point readers to `cart-check` as the availability call a future adapter would use.

### K3. Claims re-verified without change (attempted refutation failed)

| Claim (original) | What I read | Result |
|---|---|---|
| Route table: `apply-coupon :62`, `add-cart :69`, `cart-qty :70`, `cart-list :71`, `cart-check :72`, `cart-check-guest :73`, `delivery-list :87`, `shipping :88`, `delivery-charge :89`, `country/state/city :91-93`, `notify_user :116`, all `POST`, `custom.auth` + `APILog` | `SS:routes/api.php` those lines | CONFIRMED. Also `tests/Support/ApiContract/manifests/server-api-routes.json` lists the same `/api/{slug}/...` paths and no cart merge, select, restock-list, restricted-zip, coupon-list or shipping-choice route. |
| No API route for rows 5, 6, 8, 10, 11, 12, 14, 15, 19, 20, 21 | grep of `routes/api.php` for `cart|restock|stock|merge|select|coupon|shipping|delivery`; the first `Route::` lines of all 68 addon `api.php` files; the generated manifest `tests/Support/ApiContract/manifests/server-api-routes.json` (no `restock|zip|merge|select|referral|redeem` entry) | CONFIRMED: only the admin `couponlist`/`shippinglist` routes (`:185-186, 193-200`) and addon stubs returning `$request->user()` exist. |
| `custom.auth`: Bearer required, 401 otherwise | `SS:app/Http/Middleware/CustomAuth.php:51-91` | CONFIRMED (`:56-58`). |
| X2 envelope `{max_price, [count], status, message, data}`; `max_price` always present | `SS:app/Traits/ApiResponser.php:26-52`: `isset(0)` is true; `count` merged only when `$count_data != ''` (PHP 8: `0 != ''` is true, checked) | CONFIRMED. |
| X3 business errors are HTTP 200 `status:0`, default `message` `fail` | `ApiResponser.php:54-65`; `apply_coupon` single-argument `error(...)` calls (`:3584-3589` and others) | CONFIRMED. |
| X4 401 for an unknown customer id; Flutter clears the session on 401 | `FL:api_error_handler.dart:51-60`; `FL:api_checker.dart:20-22` | CONFIRMED. |
| X5/X10 `guest_id` and `lang` are unread | grep `guest_id` in `ApiController.php` (0 hits); `SetLocate` is appended to the `web` group only (`bootstrap/app.php:36`) | CONFIRMED. |
| X9 unknown slug: `Store not found.` on `add-cart`, `cart-qty`, `apply-coupon`, `delivery-*`, `notify_user` | `:892-895, 1547-1550, 3550-3552, 4983-4986, 4999-5003, 6492-6495` | CONFIRMED statically. |
| `cart-list`: empty cart answers `status:1`; "Cart is empty." unreachable | `:221, 853-857` | CONFIRMED. |
| `cart-list`: `coupon_final_amount` is not the cart total | `cart_list` response assembly | CONFIRMED. |
| `final_price` per line is unit price times quantity | `:640-641, 650-651` | CONFIRMED. |
| `add-cart` rules, upsert key, `qty` summed, success shape, `:1485-1539` | `:887-912, 1485-1539` | CONFIRMED. |
| `cart-qty` steps by one; `decrease` at 1 refused; `remove` count is pre-delete | `:1552-1557, 1593, 1681-1703` | CONFIRMED. |
| Coupon calculation (input validation): withheld (D-023) | withheld (D-023) | CONFIRMED. |
| Tenant isolation (authorization): withheld (D-023) | withheld (D-023) | CONFIRMED. |
| `apply-coupon`: `data.total_coupon_price` and `coupon_info.coupon_final_amount` always `"0.00"` (`:4370, :4384`) because `cart_list` emits no top-level `coupon_discount_amount` | `:4320-4333, 4366-4384`; `cart_list :800-823` | CONFIRMED. |
| Coupon creation (input validation): withheld (D-023) | withheld (D-023) | CONFIRMED. |
| `delivery-list` returns first zone's methods; alias `/shipping`; columns | `:4981-4995`; `2023_12_19_061038_create_shipping_methods_table.php:15-24` | CONFIRMED. |
| `delivery-charge` requires but ignores `country_id`/`state_id` | `:5004-5009` | CONFIRMED. |
| Zone-aware, plan-gated `get_shipping_data` is web-only; Delivery Syria weight rule only at order time | `routes/customer.php:152`; `CartController.php:558-640, 572, 423-436` | CONFIRMED. |
| `country-list` returns every `{id,name}`; unscoped | `:5179-5191` | CONFIRMED. |
| `notify_user`: merchant `users` FK, no variant, no topic, no status in `data` | `:6490-6537`; migration `2024_03_21_084240_create_notify_users_table.php` | CONFIRMED. |
| Postcode is a nullable integer; zones have no zip | `2023_12_18_062620_create_delivery_addresses_table.php:24`; `create_shipping_zones_table.php` | CONFIRMED (the `order_billing_details.postcode` is a string, but that table is not the address book). |
| No selection column on `carts`; SkipCart has no selection concept | the three `carts` migrations; `SkipCartController.php:150-210` | CONFIRMED. |
| Admin-API `CouponList`: `paginate(10)`, `resolveOwnedStore`, 403 `Forbidden.` for a Customer token | `DashboardController.php:1137-1151, 3772-3792, 4013-4020`; default guard `web` (`config/auth.php:17`) | CONFIRMED. |
| Rate limiting is configured on the `api` group | `bootstrap/app.php` | CONFIRMED (value withheld, D-023). |
| Reusable names exist: `Cart::{getProductTaxAmount, getCouponTotalAmount, calculateFlatRateShippingAmount, cart_list_cookie, addtocart_cookie, cart_qty_cookie, cookie_to_cart}`, `Product::ProductPrice`, `Tax::TaxCount`, `ShippingZone::{modules, shipping_methods, country, state}`, `ShippingMethod::freeShipping`, `Coupon::{UsesCouponCount, PerUsesCouponCount}`, `UserCoupon`, `OrderCouponDetail`, `NotifyUser`, `Country/State/City`, `CartQuantityControl::checkoutValidation` | `grep -n` on each file | CONFIRMED (`cookie_to_cart` has the definition only, zero callers). |
| FL rows 1-8: repository paths, verbs, bodies (`cart_repository.dart:29-191`) and models (`cart_model.dart:97-115` `.toDouble()`, `int.parse`) | read at `503d8a18` | CONFIRMED. |
| FL rows 9-12: `GET coupon/apply?code=`; list `limit=100&offset=`; seller-wise path; applicable-list | `coupon_repository.dart:11-51`; `coupon_controller.dart:37-70, 107-121` | CONFIRMED. |
| FL rows 13-15: `by-seller/{id}/{type}?guest_id=`, `choose-for-order`, `chosen` | `shipping_repository.dart:15-54`; call sites `shipping_controller.dart:36-168`, `cart_screen.dart:206` | CONFIRMED. |
| FL rows 16-17 zero call sites; `_selectedShippingType*` never assigned | grep over `lib/`; `shipping_controller.dart:183-188` | CONFIRMED. |
| FL rows 18-21: restricted lists and restock paths; `List<String>` receives raw elements | `address_repository.dart:18-62`; `address_controller.dart:15-60`; `restock_repository.dart:23-45` | CONFIRMED. |
| Golden lines 31-38, 46-49, 65-66, 88-89, 143, 152-155 | `FL:test/goldens/legacy_endpoints.txt` | CONFIRMED (rows 20-21 are also at `:88-89`, which the original does not cite). |

### K4. Recommended checklist for the file owner

1. Row 9 and summary table: `EXISTS_DIFFERENT_SEMANTICS`; update the verdict tally to 0 / 2 / 6 / 0 / 8 / 3 / 2 and rewrite verdict item 1 (SK-1).
2. Add SK-1 to verdict item 3 or as a new item, and raise CCS-04 to P0 (SK-1; details withheld from the public repository (D-023)).
3. Row 8: replace the evidence and the "product decision" sentence; add the `apply-points` and affiliate facts to section 6 (SK-2).
4. Rewrite X7; add the `product_discount_price` defect (SK-3).
5. Section 6 and CCS-05: mark the web merge block "reference only" (SK-4); add a DB-level test to section 8.
6. Row 14 risks and CCS-07: last-line-wins quote (SK-5). Row 9 risk (a)-(e) and CCS-02: see SK-6 (details withheld from the public repository (D-023)).
7. Close the row 10 Blade UNKNOWN (SK-7); fix the "only consumer" sentence in row 7 (SK-8); update the header commit and add the X1 and `cart-check` footnotes (SK-9).
8. Section 8: add "SK-1 and SK-4 depend on Laravel runtime behaviour and were not executed; run one feature test per item before ranking them".

### K5. What I could not verify

- Any runtime behaviour: no DB, no `vendor/`, no request was executed. SK-1, SK-4 and SK-6 are static readings plus PHP language semantics.
- Whether the `CouponList` and `RewardClubPoint` providers are active in the target deployment; production values of the `shipping_method` plan flag.
- `git fetch` drift against `origin/main` (a write to `.git`) was not run; the Flutter HEAD movement was found with local `git log` only.
