# API contract matrix: domain `checkout_order_payment` (Flutter customer app vs Store Syria)

- Flutter repo A: `/home/user/app-unlock` @ `9b4206c0d2fded6249a7e23be4da537e27e04d8e` (client-side contract read from `lib/`; the legacy 6Valley-style backend at `API_BASE_URL` is in neither repo, so request/response shapes marked **FL** are "client-observed": what the Dart code sends and parses).
- Store Syria repo B (**SS**): `/home/user/syriastore98` @ `1eebc721463c85aaf527ff7f669371e9fa1d050f`. `git rev-parse HEAD` re-confirmed that commit and `git status --short` was empty; `git fetch` was NOT run (it writes to `.git`), so the drift check against `origin/main` is not performed by this file. Repo B was only read and grepped; nothing was executed, no `.env` was opened, no `vendor/` exists, so Laravel/Sanctum/Eloquent framework behaviour is INFERRED.
- Written 2026-10-21 by the `matrix_checkout_order_payment` agent. Inputs: the eight reader reports (kept in this directory as `reader_api_surface_auth.md`, `reader_tenancy_store_identity.md`, `reader_catalog.md`, `reader_commerce.md`, `reader_customers_auth.md`, `reader_engagement.md`, `reader_platform_theme_settings.md`, `reader_existing_docs_digest.md`), the sibling matrices `matrix_auth.md` and `matrix_catalog.md` (for consistent wording of shared facts), the lead's dossier `docs/discovery/evidence/features/checkout_payment_shipping.md`, and my own re-read of `routes/api.php`, `routes/customer.php`, `routes/web.php`, `Api/ApiController.php` (order, payment, shipping handlers), `Api/DashboardController.php` (`orderCancel`, `resolveChangeableOrder`), `Models/Order.php`, `Services/PaymentVerificationService.php`, `Middleware/CustomAuth.php`, `Middleware/EnsureCustomerAuthenticated.php`, `AccountProfileController.php` (refund, download), `HomeController.php` (`order_track`), `CartController.php` (`get_shipping_method`), `PartialPayments` package routes/controller, and the `orders` migrations.
- Evidence labels: **CONFIRMED** (read in code at the commit above, `path:line`), **INFERRED** (deduced; framework behaviour or a consequence of confirmed code), **UNKNOWN** (not decidable from the two repositories). Paths prefixed `FL` are in repo A under `lib/`, paths prefixed `SS` are in repo B (when a row says `ApiController.php` it is `app/Http/Controllers/Api/ApiController.php`).
- No secret value appears here. The deployed `.env` was not read.
- No Flutter change is proposed anywhere in this file. "Required future Store Syria development" entries are backend-side only and are candidates for `docs/integration/BACKEND-GAP-REGISTER.md`.

Status vocabulary (same as the sibling matrices): `EXISTS_COMPATIBLE` | `EXISTS_DIFFERENT_SHAPE` (same purpose, data obtainable, representation differs) | `EXISTS_DIFFERENT_SEMANTICS` (an endpoint exists but means something else) | `PARTIAL` (part of the capability exists, key elements missing or the route is broken) | `MISSING` | `WEB_ONLY` (exists only as a storefront web route, not under `/api`) | `UNKNOWN`.

## 0. Verdict

Of **34** Flutter constants in this domain: **0 EXISTS_COMPATIBLE**, **5 EXISTS_DIFFERENT_SHAPE**, **1 EXISTS_DIFFERENT_SEMANTICS**, **4 PARTIAL**, **17 MISSING**, **6 WEB_ONLY**, **1 UNKNOWN**.

1. **Nothing in this domain is compatible, and nothing can be used by a signed-out shopper.** Every SS API route carries `custom.auth` (401 without a Sanctum bearer, `SS:app/Http/Middleware/CustomAuth.php:51-58`), no customer login route is registered (`SS:routes/api.php:46-54`) and no guest identity exists, so the guest checkout, guest order tracking and guest invoice paths of the app have no server counterpart. CONFIRMED (same finding as `matrix_auth.md` section 0).
2. **Order creation exists twice on the SS API and neither writer matches the app.** `place-order` (`ApiController.php:2944`) and `order-save` (`ApiController.php:6734`) both exist; they disagree on returned id, side effects and required fields (table in section 5.1; integrity-relevant differences are withheld, D-023). The app sends a GET with a saved-address id and expects `data.order_ids`; SS expects a POST with inline `billing_info` and returns `data.order_id`. Because SS answers business errors with HTTP 200 and the app treats any HTTP 200 as success, a refused order (for example `Cart is empty.`) would be shown to the customer as placed. CONFIRMED code, consequence INFERRED.
3. **SS has no order-line table.** Lines live only inside `orders.product_json` with no line id (no `order_items` migration or model). Every app feature keyed by `order_details_id` (order detail rows, refund request/info/result, delivery-man review, digital download, reviews) therefore has no key to bind to. CONFIRMED (`SS:database/migrations`, `SS:app/Models` listings; `SS:app/Models/Order.php:297-330`).
4. **Payments: there is no mobile payment-initiation API.** The only gateway flow is the session/CSRF web checkout (`SS:routes/customer.php:172`); Paymera is absent from `payment-list` and web-only. Secrets handling and payment integrity in this domain: details withheld from the public repository (D-023). CONFIRMED.
5. **There is no customer wallet.** Wallet payment, add-fund, wallet transactions, wallet bonus list and due-payment-by-wallet (5 rows) are MISSING; only a MERCHANT `StoreWallet` exists (and its tables have no migration, register `SCHEMA-01`). Payment integrity: details withheld from the public repository (D-023).
6. **Refund, invoice, tracking and digital download are storefront-web or merchant-only.** Customer refund request/info/status and the digital-download e-mail are customer-SESSION web routes returning redirects, Blade or `{html}`; order tracking is a storefront Blade page; the only receipt/PDF routes are merchant-admin (`SS:routes/web.php:1265`, inside the `auth` group). That makes 5 WEB_ONLY rows here (3 refund, order-track, digital download) plus `digitalPayment` (item 4) = 6; the invoice row is MISSING for customers. CONFIRMED.
7. **Authorization on the customer order API**: details withheld from the public repository (D-023). `order-cancel` has merchant/driver semantics only (a customer token gets "Order not found"). CONFIRMED.
8. **Vocabulary and numeric types differ everywhere**: integer `delivered_status` (0..6, 8) and capitalised `Paid/Unpaid/Pending` versus the app's strings (`pending`, `delivered`, `canceled`, lower-case `paid`); money as `"123.45"` strings versus the app's `.toDouble()` on non-null numbers; numeric precision of money values (integrity): details withheld from the public repository (D-023). CONFIRMED code.
9. **Several SS routes in this domain have open findings** (availability, input validation, integrity): details withheld from the public repository (D-023).

## 1. Scope: constants included

Source: `FL:lib/utill/app_constants.dart` (line numbers there). Selection rule from the brief: every constant whose path starts with `/api/v1/customer/order/`, `/api/v1/order/`, `/api/v1/digital-payment`, `/api/v1/edit-order/` or `/api/v1/add-to-fund` (**27 constants**), plus **7 judged to belong here** because they are the pay/ship step of checkout or the wallet cluster owned by the same repositories. The caller of each was located with `grep AppConstants.<name>` over `lib/` and the repository code was read (METHOD, request fields, response model).

**A. By prefix (27)**
- `/api/v1/customer/order/` (17): `orderUri` (104), `orderDetailsUri` (105-106), `orderPlaceUri` (107), `refundRequestUri` (158), `refundRequestPreReqUri` (159), `refundResultUri` (160), `getOrderFromOrderId` (174-175), `offlinePayment` (176-177), `walletPayment` (178), `offlinePaymentList` (183-184), `getDeliveryManReview` (205-206), `submitDeliveryManReview` (207-208), `reorder` (231), `downloadDigitalProduct` (239-240), `otpVResendForDigitalProduct` (241-242), `otpVerificationForDigitalProduct` (243-244), `generateInvoice` (246-247)
- `/api/v1/order/` (4): `trackingUri` (111), `cancelOrderUri` (161), `orderDetailsTrack` (210-211), `orderTrack` (229)
- `/api/v1/digital-payment` (1): `digitalPayment` (182)
- `/api/v1/edit-order/` (4): `duePaymentByCodUri` (259-260), `duePaymentByDigitalPayment` (261-262), `duePaymentByWallet` (263-264), `duePaymentByOfflinePayment` (265-266)
- `/api/v1/add-to-fund` (1): `addFundToWallet` (230)

**B. Judgement additions (7)**
- `referralAmountUri` (256-257, `/api/v1/cart/get-referral-discount-redeem`): path is under `/cart` but its only caller is `CheckoutRepository` and the `cart_coupon` dossier marks it "owned by checkout".
- `getShippingMethod` (145), `chooseShippingMethod` (146-147), `chosenShippingMethod` (148), `getSelectedShippingTypeUri` (162-163): the shipping step of the checkout bundle (`checkout_payment_shipping`); `matrix_catalog.md` row 29 defers `shippingUri` to the "checkout domain".
- `walletTransactionUri` (165) and `walletBonusList` (232): the wallet repository that owns `addFundToWallet`; included so the wallet cluster is judged as a whole (overlap with a possible wallet/loyalty matrix is intentional; the verdict is the same).

**C. Deliberately NOT included (adjacent, left to their own matrices; facts that bear on this domain are cross-referenced)**
- Coupons `couponUri`, `couponListApi`, `availableCoupon`, `sellerWiseCouponListApi` and cart endpoints (`/api/v1/cart*`): `cart_coupon` bundle. SS facts used here: coupons are applied by `POST {slug}/apply-coupon` and re-applied inside both order writers from `coupon_info.coupon_code`.
- `shippingUri` (`/api/v1/products/shipping-methods`): already row 29 of `matrix_catalog.md` (no caller in `lib/`); the SS alias is the same `delivery-list` handler analysed in row 29 here.
- Address and restriction endpoints (`/api/v1/customer/address*`, `deliveryRestricted*`), loyalty (`/api/v1/customer/loyalty*`), `deleteCustomerAccount`, support-ticket and chat paths.

## 2. Result

| Status | Rows |
|---|---|
| `EXISTS_COMPATIBLE` | 0 |
| `EXISTS_DIFFERENT_SHAPE` | 5 |
| `EXISTS_DIFFERENT_SEMANTICS` | 1 |
| `PARTIAL` | 4 |
| `MISSING` | 17 |
| `WEB_ONLY` | 6 |
| `UNKNOWN` | 1 |
| **Total** | **34** |

## 3. Cross-cutting contract differences (evidence once, here; rows reference the tags)

### CC-A Transport, verbs, store identity
- FL: `GET`/`POST` to `AppConstants.baseUrl + /api/v1/<resource>`; JSON headers `Content-Type`, `Authorization`, `Accept`, `X-Platform`, `X-App-Version`, `X-Client-Id`, `lang` (`FL:data/datasource/remote/dio/dio_client.dart` `_headers`). Several state-changing calls are GETs with their parameters in the query string; secrets handling: details withheld from the public repository (D-023). There is no store slug in any path. CONFIRMED.
- SS: every customer route is `POST /api/{slug}/<action>`, reads included; no `/v1`; a wrong verb is a 405 (INFERRED); the `lang` header is ignored (nothing on the API path calls `App::setLocale`, `reader_api_surface_auth.md` section 0.6). Store identity is the slug: `getStore($slug)` = `Store::where('slug', ...)->first()` (`SS:app/Helper/helper.php:2404-2409`); `stores.slug` is renameable; no customer route accepts a store id (`reader_tenancy_store_identity.md`; `matrix_catalog.md` section 3.1). CONFIRMED.

### CC-B Authentication and guests
- FL: always sends `Authorization: Bearer <token>` (the literal `null` when signed out) and appends `guest_id` (a stored id or the literal `1`) to most order/shipping calls; a 401 from any call clears the session (`FL:data/datasource/remote/exception/api_error_handler.dart:51-61`). CONFIRMED.
- SS: `custom.auth` on every row's route: no bearer, bad bearer or expired token returns `401 {status:0,message:'Unauthenticated.',data:{message:...}}` (`SS:app/Http/Middleware/CustomAuth.php:51-74,98-105`). The `-guest` routes (`place-order-guest`, ...) still carry `custom.auth` (`SS:routes/api.php:105`). There is no `{slug}/login` route (`SS:routes/api.php:46-54`; removed in `f33e8525`), so a customer token comes only from `register` or the forgot-password OTP flow (`matrix_auth.md`). SS also uses HTTP 401 for "customer not found" inside order handlers (`ApiController.php:6211`), which the app would turn into a logout (INFERRED). CONFIRMED unless marked.
- SS web routes used by WEB_ONLY rows are session-based: `EnsureCustomerAuthenticated` checks `auth('customers')->check()` on the session guard (`SS:app/Http/Middleware/EnsureCustomerAuthenticated.php`), plus CSRF; a bearer-only mobile client cannot call them. CONFIRMED.

### CC-C Identity binding and ownership
- Authorization (identity binding and ownership of orders): details withheld from the public repository (D-023). CONFIRMED.

### CC-D Envelope and error semantics
- SS success: `{status:1,message,data,max_price:0[,count]}`; error: `{status:0,message,data:{message}}`, HTTP **200** for business errors; 401 only for unauthenticated; the default messages `fail` / `successfull` appear when handlers omit them (`SS:app/Traits/ApiResponser.php:26-67`). Outliers: `payment_sheet` returns a bare JSON string, `order_detail` failure puts a string in `data` (`ApiController.php:6283-6285`). CONFIRMED.
- FL: success is decided by HTTP 2xx (Dio default `validateStatus`; non-2xx throws and goes to `ApiErrorHandler`, which reads `errors[0].message` (6Valley shape) for 400/401/403 and `message` otherwise; 404 yields an empty message; `FL:api_error_handler.dart:34-98`). For a 2xx it parses fields from the ROOT of `response.data`. Result: every SS business error would be parsed as data, and every SS body would need unwrapping of `data` first. INFERRED consequence of two CONFIRMED behaviours.

### CC-E Pagination
- FL: `limit=10` plus `offset` which is a 1-based PAGE number (`getOrderList(1, ...)`), response keys `total_size`, `limit`, `offset`. SS: Laravel `paginate(N)` with N fixed per endpoint, page from `page`, standard paginator object under `data` (`reader_api_surface_auth.md` section 0.9). CONFIRMED.

### CC-F Status vocabularies
See section 5.2 (tables). SS integers and capitalised payment states versus the app's strings.

### CC-G Money and numeric types
- SS: money fields are mostly 2-decimal STRINGS (`"1250.00"`); `orders` money columns are `float` (`create_orders_table.php:26`, `Order.php:76-84`). An adapter must define an explicit numeric money contract (JSON numbers, exact decimals). Numeric precision and rounding of money values on the order writers and read models (integrity): details withheld from the public repository (D-023). CONFIRMED code.
- FL: models call `.toDouble()` on `json['x']` for required money fields (`order_model.dart:158,168,173,200`, `order_details_model.dart:137-140`, `wallet_transaction_model.dart:119-125`); `String` has no `toDouble`, so string money throws. CONFIRMED.

### CC-H Order writers
See section 5.1 (comparison table).

### CC-I No order-line entity
SS stores lines as JSON in `orders.product_json` (written at `ApiController.php:3218` and `:7130`); there is no `order_items`/`order_details` table or model and no line id (`SS:database/migrations` listing; `SS:app/Models` listing). Line shape: `{product_id,image,name,orignal_price,total_orignal_price,final_price,qty,variant_id,variant_name,return[,sale_price]}` (`Order.php:297-330`); POS-created lines use the key `quantity` instead of `qty` (`Order.php:309`). CONFIRMED.

### CC-J Payment status and verification
Payment-status handling on the API order writers (payment integrity) and secrets handling: details withheld from the public repository (D-023). Reference behaviour of the shared status service `PaymentVerificationService::resolveOrderPaymentStatus` (`:171-258`), used by the web path: the offline types (`cod`, `bank_transfer`, `whatsapp`) are resolved at order time without gateway verification, and COD is held `Pending` when the store setting `services.cod.settlement=delivery`; the gateway type `paymera` is resolved from a single-use verification record that the service keeps in the web SESSION (`PaymentVerificationService.php:139,157`). The stateless API group provides no session, so a mobile gateway flow needs a server-held verification record per gateway, with a verification seam that every offered gateway plugs into (INFERRED). The status vocabulary is in section 5.2. CONFIRMED unless marked.

### CC-K Wallet
SS has no customer wallet: no model, table, column, route or controller (grep `customer_wallet|CustomerWallet|wallet_balance` over `app/ packages/ routes/ database/ config/` = 0 hits at this commit; `Customer::$fillable` has no balance). The wallet that exists is the merchant `StoreWallet`/`StoreWalletTransaction` credited by `OrderObserver` -> `OrderFinancialService` when an order becomes `Paid` (`SS:app/Observers/OrderObserver.php`, registered at `AppServiceProvider.php:30`). CONFIRMED.

## 4. Matrix

### 4.1 Summary table

| # | Flutter constant | Flutter call | Store Syria endpoint | Status |
|---|---|---|---|---|
| 1 | `orderUri` | GET /api/v1/customer/order/list?limit=10&offset={page}&status={ongoing\|delivered\|canceled}[&type=reorder] | POST /api/{slug}/order-list | `EXISTS_DIFFERENT_SHAPE` |
| 2 | `orderDetailsUri` | GET /api/v1/customer/order/details?order_id={id} | POST /api/{slug}/order-detail | `EXISTS_DIFFERENT_SHAPE` |
| 3 | `orderPlaceUri` | GET /api/v1/customer/order/place?address_id&coupon_code&coupon_discount&billing_address_id&order_note&guest_id&is_guest&is_check_create_account&password&bring_change_amount&current_currency_code (cash on delivery) | POST /api/{slug}/place-order (also /place-order-guest; competing writer POST /api/{slug}/order-save) | `PARTIAL` |
| 4 | `trackingUri` | GET /api/v1/order/track?order_id={id}&guest_id={guestToken} | POST /api/{slug}/order-detail (status subset only); as a storefront web page only: POST /{storeSlug}/order-track (routes/customer.php:85) | `EXISTS_DIFFERENT_SHAPE` |
| 5 | `refundRequestUri` | POST (multipart via package:http) /api/v1/customer/order/refund-store  fields order_details_id, amount, refund_reason, images[] | POST /{storeSlug}/order-refund-request/{id} (web session route, routes/customer.php:332; NOT under /api) | `WEB_ONLY` |
| 6 | `refundRequestPreReqUri` | GET /api/v1/customer/order/refund?order_details_id={lineId} | GET /{storeSlug}/order-refund/{id} (web session route returning JSON {html}, routes/customer.php:331) | `WEB_ONLY` |
| 7 | `refundResultUri` | GET /api/v1/customer/order/refund-details?id={orderDetailsId} | GET /{storeSlug}/order-return-list (web HTML, routes/customer.php:316) and GET /{storeSlug}/order-refund/{id} (JSON {html}) | `WEB_ONLY` |
| 8 | `cancelOrderUri` | GET /api/v1/order/cancel-order?order_id={id} | POST /api/{slug}/order-cancel (merchant/driver semantics); related route POST /api/{slug}/order-status-change {order_status:'cancel'}; web: POST /{storeSlug}/status-cancel | `EXISTS_DIFFERENT_SEMANTICS` |
| 9 | `getOrderFromOrderId` | GET /api/v1/customer/order/get-order-by-id?order_id={id}&guest_id={guestToken} | POST /api/{slug}/order-detail (same endpoint as row 2) | `EXISTS_DIFFERENT_SHAPE` |
| 10 | `offlinePayment` | POST /api/v1/customer/order/place-by-offline-payment  JSON {method_informations(base64 of JSON of customer inputs),method_name,method_id,payment_note,address_id,coupon_code,coupon_discount,billing_address_id,order_note,guest_id,is_guest,is_check_create_account,password} | POST /api/{slug}/place-order with payment_type='bank_transfer' (alt order-save) | `PARTIAL` |
| 11 | `walletPayment` | GET /api/v1/customer/order/place-by-wallet?address_id&coupon_code&coupon_discount&billing_address_id&order_note&guest_id&is_guest&is_check_create_account&password | NONE | `MISSING` |
| 12 | `digitalPayment` | POST /api/v1/digital-payment  JSON {order_note,customer_id,address_id,billing_address_id,coupon_code,coupon_discount,payment_platform:'app',payment_method,callback:null,payment_request_from:'app',guest_id,is_guest,is_check_create_account,password} | POST /{storeSlug}/process-order (web session route, routes/customer.php:172) -> gateway redirect; related API only: POST /api/{slug}/payment-list, /payment-sheet (Stripe) | `WEB_ONLY` |
| 13 | `offlinePaymentList` | GET /api/v1/customer/order/offline-payment-method-list?guest_id={g}&is_guest={true\|false} | POST /api/{slug}/payment-list (entries bank_transfer [1] and cod [0] only) | `PARTIAL` |
| 14 | `getDeliveryManReview` | GET /api/v1/customer/order/deliveryman-review?order_id={id} | NONE | `MISSING` |
| 15 | `submitDeliveryManReview` | POST /api/v1/customer/order/deliveryman-review/update?order_id={id}  JSON {comment,rating} | NONE | `MISSING` |
| 16 | `orderDetailsTrack` | GET /api/v1/order/track-order-details?order_id={id}&guest_id={g} | POST /api/{slug}/order-detail (status int + delivery_date/return_date only); no timeline endpoint | `PARTIAL` |
| 17 | `orderTrack` | POST /api/v1/order/track-order  JSON {order_id,phone_number} | POST /{storeSlug}/order-track (web, HTML; routes/customer.php:85) | `WEB_ONLY` |
| 18 | `addFundToWallet` | POST /api/v1/add-to-fund  JSON {payment_platform:'app',payment_method,payment_request_from:'app',amount,current_currency_code} | NONE | `MISSING` |
| 19 | `reorder` | POST /api/v1/customer/order/again  JSON {order_id} | NONE | `MISSING` |
| 20 | `downloadDigitalProduct` | GET /api/v1/customer/order/digital-product-download/{orderDetailsId}?guest_id={g} | POST /{storeSlug}/downloadable_prodcut (web, customer session; routes/customer.php:330) | `WEB_ONLY` |
| 21 | `otpVResendForDigitalProduct` | POST /api/v1/customer/order/digital-product-download-otp-resend  JSON {order_details_id} | NONE | `MISSING` |
| 22 | `otpVerificationForDigitalProduct` | GET /api/v1/customer/order/digital-product-download-otp-verify?order_details_id={id}&otp={otp}&guest_id=1 (then the download is opened in the external browser) | NONE | `MISSING` |
| 23 | `generateInvoice` | GET /api/v1/customer/order/generate-invoice?order_id={id} | NONE for customers. Merchant-only web page GET /order-receipt/{encryptedId} (routes/web.php:1265, auth+verified session) | `MISSING` |
| 24 | `duePaymentByCodUri` | POST /api/v1/edit-order/due-payment-by-cod  JSON {order_id,payment_method,bring_change_amount} | NONE. Related but different: PartialPayments addon web routes GET /{storeSlug}/customerpayment/{id} and POST /{storeSlug}/make-payment (packages/workdo/PartialPayments/src/routes/web.php:27-28) | `MISSING` |
| 25 | `duePaymentByDigitalPayment` | POST /api/v1/edit-order/due-payment-by-digital-payment  JSON {order_id,payment_method,guest_id,payment_platform:'app',order_due_payment_note,payment_request_from:'app',current_currency_code} | NONE. Related but different: PartialPayments addon web routes GET /{storeSlug}/customerpayment/{id} and POST /{storeSlug}/make-payment (packages/workdo/PartialPayments/src/routes/web.php:27-28) | `MISSING` |
| 26 | `duePaymentByWallet` | POST /api/v1/edit-order/due-payment-by-wallet  JSON {order_id,payment_method} | NONE. Related but different: PartialPayments addon web routes GET /{storeSlug}/customerpayment/{id} and POST /{storeSlug}/make-payment (packages/workdo/PartialPayments/src/routes/web.php:27-28) | `MISSING` |
| 27 | `duePaymentByOfflinePayment` | POST /api/v1/edit-order/due-payment-by-offline-payment  JSON {order_id,payment_method,order_due_payment_note,method_id} | NONE. Related but different: PartialPayments addon web routes GET /{storeSlug}/customerpayment/{id} and POST /{storeSlug}/make-payment (packages/workdo/PartialPayments/src/routes/web.php:27-28) | `MISSING` |
| 28 | `referralAmountUri` | POST /api/v1/cart/get-referral-discount-redeem  JSON {coupon_discount,guest_id} | NONE | `MISSING` |
| 29 | `getShippingMethod` | GET /api/v1/shipping-method/by-seller/{sellerId}/{type}?guest_id={g}   (sellerId=1,type='admin' for in-house) | POST /api/{slug}/delivery-list (alias POST /api/{slug}/shipping) | `EXISTS_DIFFERENT_SHAPE` |
| 30 | `chooseShippingMethod` | POST /api/v1/shipping-method/choose-for-order  JSON {id,guest_id,cart_group_id} | NONE (shipping is chosen per request: method_id on place-order/order-save/confirm-order; quote via POST /api/{slug}/delivery-charge) | `MISSING` |
| 31 | `chosenShippingMethod` | GET /api/v1/shipping-method/chosen?guest_id={g} | NONE | `MISSING` |
| 32 | `getSelectedShippingTypeUri` | (no caller in lib/) GET /api/v1/shipping-method/check-shipping-type | NONE | `UNKNOWN` |
| 33 | `walletTransactionUri` | GET /api/v1/customer/wallet/list?offset={n}&limit=10[&filter_by][&start_date][&end_date][&transaction_types=<json>] | NONE | `MISSING` |
| 34 | `walletBonusList` | GET /api/v1/customer/wallet/bonus-list | NONE | `MISSING` |

### 4.2 Per-row detail

#### 1. `orderUri`: `EXISTS_DIFFERENT_SHAPE`

- **Flutter call:** GET /api/v1/customer/order/list?limit=10&offset={page}&status={ongoing|delivered|canceled}[&type=reorder]
- **Store Syria endpoint:** POST /api/{slug}/order-list
- **Request format:** FL: query only; offset is a 1-based page number, status is the tab filter. SS: customer identity (details withheld, D-023) and Laravel page; limit and status are ignored.
- **Response envelope / shape:** FL: bare {total_size,limit,offset,orders[]}; Orders.fromJson calls .toDouble() on order_amount, discount_amount, shipping_cost, extra_discount (null throws) and needs string order_status/payment_status. SS: {status,message,data:<paginator>} whose rows are {id,order_date,delivery_date,product_order_id,date,amount,delivery_id,delivered_status(int),return_status,reward_points}+model appends; no lines, no order_amount/shipping_cost/discount_amount [CC-D].
- **Authentication:** SS custom.auth (routes/api.php:106); rows filtered by customer_id and store_id; identity binding: details withheld (D-023) [CC-B][CC-C].
- **Pagination:** SS paginate(10) fixed, page param, no orderBy so default DB order (oldest first, INFERRED) [CC-E]; FL sends limit=10&offset=n.
- **Error semantics:** SS: unknown store -> HTTP 200 status:0; unknown customer -> HTTP 401; empty result still status:1 [CC-D].
- **Backend implementation:** Api\ApiController@order_list (ApiController.php:6184-6223)
- **Reusable service:** App\Models\Order ($appends Order.php:86-94, delivered_status_string :131-150)
- **Compatibility risks:** Ongoing/Delivered/Canceled tabs cannot be served (no status filter); int delivered_status vs FL string vocabulary [CC-F]; missing numeric fields crash Orders.fromJson; unsorted; fixed page size; business errors are HTTP 200 so FL parses them as data.
- **Required future Store Syria development:** Add status filter (ongoing={0,4,5,6,8}, delivered={1}, canceled={2}), newest-first ordering, limit/page, order totals (order_amount, discount_amount, shipping_cost, line count) and a stable status string vocabulary.
- **Evidence:** FL order_repository.dart:15-25; order_controller.dart:23-105; order_model.dart:139-236. SS routes/api.php:106; ApiController.php:6184-6223; Order.php:86-94,131-150.

#### 2. `orderDetailsUri`: `EXISTS_DIFFERENT_SHAPE`

- **Flutter call:** GET /api/v1/customer/order/details?order_id={id}
- **Store Syria endpoint:** POST /api/{slug}/order-detail
- **Request format:** FL: query order_id. SS: body order_id (orders.id row id, required); slug not used.
- **Response envelope / shape:** FL: JSON ARRAY of order LINES; each OrderDetailsModel needs product_details/product, qty, price, tax, discount (non-null .toDouble()), delivery_status, refund_request, order{}, seller, digital_variation, reviewData (order_details_model.dart:126-185; controller .forEach at order_details_controller.dart:79-82). SS: ONE object {id,is_guest,order_id:'#<product_order_id>',payment_status,order_status(int),order_status_text,product:[{product_id,image,name,orignal_price,total_orignal_price,final_price,qty,variant_id,variant_name,return}],billing_informations{},delivery_informations{},coupon_info,tax,sub_total,final_price,tax_price,currency_code,...} (Order.php:279-531).
- **Authentication:** SS custom.auth (routes/api.php:108); authorization of the order read: details withheld from the public repository (D-023) [CC-C].
- **Pagination:** none.
- **Error semantics:** SS not found: error($order['message'],$order['message']) where the message is a string, so data is a STRING (not {message}); HTTP 200 status:0 (ApiController.php:6279-6285; Order.php:527-531) [CC-D]. FL then calls .forEach on a String/Map.
- **Backend implementation:** Api\ApiController@order_detail (ApiController.php:6266-6289) -> Order::order_detail() (Order.php:279-531)
- **Reusable service:** Order::order_detail(); OrderBillingDetail, OrderCouponDetail, OrderTaxDetail; Utility::payment_data()
- **Compatibility risks:** Object vs array of lines. SS has no order-line table: lines exist only inside orders.product_json with no line id [CC-I], so everything FL keys on order_details_id (refund, review, digital download) has no key. Numeric integrity of line-level money values in product[]: details withheld from the public repository (D-023) [CC-G]. return_status_message reads a non-existent attribute (null). is_review always 0.
- **Required future Store Syria development:** Stable order-line ids (order-items table or deterministic line keys); numeric line-level price/tax/discount (exact decimals as JSON numbers); error data as {message}; decide which seller/product/refund/review sub-blocks the customer API exposes.
- **Evidence:** FL order_details_repository.dart:18-26; order_details_controller.dart:71-91; order_details_model.dart:126-185. SS routes/api.php:108; ApiController.php:6266-6289; Order.php:279-531; database/migrations (no order_items table).

#### 3. `orderPlaceUri`: `PARTIAL`

- **Flutter call:** GET /api/v1/customer/order/place?address_id&coupon_code&coupon_discount&billing_address_id&order_note&guest_id&is_guest&is_check_create_account&password&bring_change_amount&current_currency_code (cash on delivery)
- **Store Syria endpoint:** POST /api/{slug}/place-order (also /place-order-guest; competing writer POST /api/{slug}/order-save)
- **Request format:** FL: every field in the QUERY STRING of a GET; cart is server-side; address by saved-address id (checkout_repository.dart:32-51). SS: body customer_id (required), billing_info (required; JSON string or object with 14 inline keys firstname,lastname,email,billing_user_telephone,billing_address,billing_postecode,billing_country,billing_state,billing_city,delivery_address,delivery_city,delivery_postcode,delivery_country,delivery_state), payment_type (required), optional coupon_info{coupon_code,...}, method_id (shipping), payment_comment, delivery_comment, additional_note, user_id. No address_id, guest_id, is_guest, is_check_create_account, password, bring_change_amount, current_currency_code (ApiController.php:2944-3025,3291-3307).
- **Response envelope / shape:** FL: on HTTP 200 reads data['order_ids'] (list -> comma string) and, for guests, data['new_user'] (checkout_controller.dart:229-275). SS: {status:1,message:'successfull',data:{order_id:<orders.id>,slug}} (ApiController.php:3453); order_ids and new_user do not exist.
- **Authentication:** SS custom.auth (routes/api.php:104-105); every route needs a bearer, no guest token issuer, no customer login route (routes/api.php:46-54), so signed-out/guest checkout is impossible [CC-B][CC-C].
- **Pagination:** none.
- **Error semantics:** SS: refusals are HTTP 200 status:0 ('Cart is empty.' :2994; validation returns message 'fail' :2972-2979); unknown customer HTTP 401. FL treats HTTP 200 as success, so a refused order is reported as placed with order ids 'null' [CC-D].
- **Backend implementation:** Api\ApiController@place_order (ApiController.php:2944-3457)
- **Reusable service:** ApiController@cart_list and @apply_coupon (server totals); CartController::get_shipping_method (CartController.php:398-540); Order, OrderBillingDetail, OrderCouponDetail, UserCoupon; ProductStockService::decrementProductStock/decrementVariantStock; PaymentVerificationService::resolveOrderPaymentStatus; OrderFinancialService via OrderObserver (AppServiceProvider.php:30)
- **Compatibility risks:** the API order writers do not yet produce complete tax/shipping totals, so neither can serve as the mobile contract unchanged (integrity, availability: details withheld from the public repository, D-023) [CC-H]; guest checkout, create-account-with-order, change amount, multi-seller order_ids list unsupported.
- **Required future Store Syria development:** One canonical customer order-creation endpoint (decide place-order vs order-save) that accepts a saved DeliveryAddress id or an address snapshot, computes totals server-side, decrements stock through ProductStockService inside a DB transaction with an idempotency key, derives payment_status through PaymentVerificationService, and returns order id(s) plus payment/redirect info (further security and integrity requirements withheld, D-023); plus guest identity and optional account creation if guest checkout is wanted.
- **Evidence:** FL checkout_repository.dart:19-56; checkout_controller.dart:120-283. SS routes/api.php:104-105,129; ApiController.php:2944-3457; CartController.php:398-540; AppServiceProvider.php:30.

#### 4. `trackingUri`: `EXISTS_DIFFERENT_SHAPE`

- **Flutter call:** GET /api/v1/order/track?order_id={id}&guest_id={guestToken}
- **Store Syria endpoint:** POST /api/{slug}/order-detail (status subset only); as a storefront web page only: POST /{storeSlug}/order-track (routes/customer.php:85)
- **Request format:** FL: query order_id + guest_id (guest ownership scoping, order_repository.dart:30-37). SS: body order_id (row id); no guest concept.
- **Response envelope / shape:** FL: Orders.fromJson(data) = full order model with the same non-null numerics as row 1 (order_controller.dart:107-116). SS: the row-2 object; carries order_status(int), order_status_text, delivery_date, payment_status but none of order_amount/shipping_cost/discount_amount.
- **Authentication:** SS custom.auth [CC-C]; FL signed-out users send 'Bearer null' -> 401 [CC-B].
- **Pagination:** none.
- **Error semantics:** As row 2: not found -> HTTP 200 status:0 with string data [CC-D].
- **Backend implementation:** Api\ApiController@order_detail -> Order::order_detail()
- **Reusable service:** Order::order_detail(); status columns delivered_status, confirmed_date, picked_date, shipped_date, delivery_date, cancel_date, return_date (2024_01_23_061635_create_orders_table.php:33-40)
- **Compatibility risks:** Tracking by order id for signed-out users is impossible; status vocabulary differs [CC-F].
- **Required future Store Syria development:** Customer-scoped order status/timeline endpoint (see row 16); optional guest tracking token if signed-out tracking is wanted.
- **Evidence:** FL order_repository.dart:27-38; order_controller.dart:107-116; tracking_result_screen.dart:29. SS routes/api.php:108; Order.php:279-531; HomeController.php:855-877.

#### 5. `refundRequestUri`: `WEB_ONLY`

- **Flutter call:** POST (multipart via package:http) /api/v1/customer/order/refund-store  fields order_details_id, amount, refund_reason, images[]
- **Store Syria endpoint:** POST /{storeSlug}/order-refund-request/{id} (web session route, routes/customer.php:332; NOT under /api)
- **Request format:** FL: multipart, Bearer header only (no guest_id), one order LINE per request (refund_repository.dart:20-46). SS web form: order_id, product_refund_id[], quantity[], return_price[], reason fields, attachments[]; customer session cookie + CSRF.
- **Response envelope / shape:** FL: success = HTTP 200 (refund_controller.dart:73-82). SS: redirect with flash message (HTML), no JSON (AccountProfileController.php:923-983).
- **Authentication:** SS web: EnsureCustomerAuthenticated = auth('customers')->check() on the SESSION guard (customer.php:306; EnsureCustomerAuthenticated.php); a bearer-only mobile client cannot call it [CC-B].
- **Pagination:** none.
- **Error semantics:** SS: validation -> redirect back with flash; not-logged-in AJAX -> HTTP 403 JSON {status:false,...}.
- **Backend implementation:** AccountProfileController@order_refund_request (AccountProfileController.php:923-983) -> OrderRefund; state machine OrderRefundController.php:145-161
- **Reusable service:** OrderRefund, OrderRefundSetting; RefundIntegrityService::cappedRefundAmount/resolveRefundStatus (RefundIntegrityService.php:118,170); ProductStockService::restoreProductStock/restoreVariantStock (:231,242)
- **Compatibility risks:** No API. Granularity differs: FL per order-detail line with free-text reason; SS per order with JSON lines and enumerated reasons (OrderRefund::RefundReason, OrderRefund.php:27-38) [CC-I]. Integrity and authorization of the refund/return handlers: details withheld from the public repository (D-023). Closest API (product-return, Order.php:637-712) is an instant, amount-less return.
- **Required future Store Syria development:** Customer refund-request API with token auth (JSON/multipart): compute the refundable amount server-side, create the OrderRefund in Processing, accept attachments, address lines by stable ids [CC-I]; further requirements withheld (D-023).
- **Evidence:** FL refund_repository.dart:20-46; refund_controller.dart:66-92. SS routes/customer.php:306,332; AccountProfileController.php:923-983; OrderRefundController.php:145-161; OrderRefund.php:27-38.

#### 6. `refundRequestPreReqUri`: `WEB_ONLY`

- **Flutter call:** GET /api/v1/customer/order/refund?order_details_id={lineId}
- **Store Syria endpoint:** GET /{storeSlug}/order-refund/{id} (web session route returning JSON {html}, routes/customer.php:331)
- **Request format:** FL: query order_details_id (refund_repository.dart:48-57). SS: path id = order id (with ?refund=true) or refund id.
- **Response envelope / shape:** FL: RefundInfoModel{already_requested,expired,refund{product_price,quntity,product_total_discount,product_total_tax,subtotal,coupon_discount,refund_amount,referral_discount}}; HTTP 202 + message is shown as a warning (refund_controller.dart:94-111; refund_info_model.dart:9-55). SS: {html:'<rendered blade>'} - markup, no data (AccountProfileController.php:901-920).
- **Authentication:** SS web: customer session guard [CC-B].
- **Pagination:** none.
- **Error semantics:** SS: aborts/redirects as web; no machine-readable error contract.
- **Backend implementation:** AccountProfileController@order_refund (AccountProfileController.php:901-920)
- **Reusable service:** Order::order_detail(); OrderRefundSetting (per-store reason flags); OrderRefund::RefundReason()
- **Compatibility risks:** No refundable-amount computation, no 'already requested' flag, no 'expired' window exists server-side (order_refund_settings holds only name+is_active, 2024_02_07_090422); per-line amounts do not exist [CC-I].
- **Required future Store Syria development:** JSON endpoint returning, per order line, refundable quantity/amount, already_requested and an expiry rule (needs a refund-window setting that does not exist today).
- **Evidence:** FL refund_repository.dart:48-57; refund_controller.dart:94-111; refund_info_model.dart:9-55. SS routes/customer.php:331; AccountProfileController.php:901-920; 2024_02_07_090422_create_order_refund_settings_table.php.

#### 7. `refundResultUri`: `WEB_ONLY`

- **Flutter call:** GET /api/v1/customer/order/refund-details?id={orderDetailsId}
- **Store Syria endpoint:** GET /{storeSlug}/order-return-list (web HTML, routes/customer.php:316) and GET /{storeSlug}/order-refund/{id} (JSON {html})
- **Request format:** FL: query id = order-detail line id (refund_repository.dart:59-68).
- **Response envelope / shape:** FL: RefundResultModel with product amounts, refund_request[] each carrying status, approved_note/rejected_note, images_full_url and a refund_status[] change log (refund_result_model.dart:24-184). SS: HTML/Blade only; OrderRefund.refund_status is one of Processing|Accept|Refunded|Cancel with no change-log table.
- **Authentication:** SS web customer session [CC-B].
- **Pagination:** none (SS web list is a Blade page).
- **Error semantics:** n/a (no API).
- **Backend implementation:** AccountProfileController@order_return_list / @order_refund (AccountProfileController.php)
- **Reusable service:** OrderRefund model (order_id, refund_status, refund_reason, custom_refund_reason, attachments, product_refund_id JSON, refund_amount); OrderNote (marker rows)
- **Compatibility risks:** No JSON API for refund status; no status history, approved/rejected note fields or images list in the schema; state vocabulary differs (Processing/Accept/Refunded/Cancel) [CC-F].
- **Required future Store Syria development:** JSON refund-status endpoint (status, reason, attachments, amount) and, if the app's change-log UI is to be kept, a refund status-history table.
- **Evidence:** FL refund_repository.dart:59-68; refund_controller.dart:113-124; refund_result_model.dart:24-184. SS routes/customer.php:316,331; OrderRefundController.php:145-161; OrderRefund.php.

#### 8. `cancelOrderUri`: `EXISTS_DIFFERENT_SEMANTICS`

- **Flutter call:** GET /api/v1/order/cancel-order?order_id={id}
- **Store Syria endpoint:** POST /api/{slug}/order-cancel (merchant/driver semantics); related route POST /api/{slug}/order-status-change {order_status:'cancel'}; web: POST /{storeSlug}/status-cancel
- **Request format:** FL: GET with query order_id; button shown only when orderStatus == 'pending' (cancel_and_support_center_widget.dart:97). SS: POST body order_id (+ optional user_id of a delivery boy).
- **Response envelope / shape:** FL: only the HTTP status is used (order_controller.dart:118-132). SS: {status:1,message:'Order cancel Successfully.',data:{message}} or status:0 'You cannot cancel this order.'/'Order not found.' (DashboardController.php:4786-4798).
- **Authentication:** SS order-cancel: resolveChangeableOrder() accepts only the assigned delivery boy or the merchant who owns the store (DashboardController.php:3917-3947); a CUSTOMER token resolves to 'Order not found.' (INFERRED from default guard 'web', config/auth.php:17). order-status-change authorization: details withheld (D-023) [CC-C].
- **Pagination:** none.
- **Error semantics:** SS: HTTP 200 status:0 for every refusal [CC-D].
- **Backend implementation:** Api\DashboardController@orderCancel (DashboardController.php:4749-4798); Api\ApiController@order_status_change (ApiController.php:6291-6305) -> Order::order_status_change (Order.php:533-635)
- **Reusable service:** Order::order_status_change() (cancel -> delivered_status 2, payment_status 'Unpaid', merchant-wallet reversal through OrderObserver -> OrderFinancialService::syncFromOrder); ProductStockService::restoreProductStock/restoreVariantStock (used by the web status_cancel, OrderController.php:1029-1176)
- **Compatibility risks:** The same-named path means something else (merchant/driver). Authorization and integrity of the status-change path (authorization, input validation): details withheld from the public repository (D-023). Cancellable-state rule differs (SS: delivered_status 0 only).
- **Required future Store Syria development:** Customer-scoped cancel API: cancel only while pending, stock restore (ProductStockService), payment/wallet reversal, reason capture; keep merchant order-cancel separate.
- **Evidence:** FL order_repository.dart:40-49; order_controller.dart:118-132. SS routes/api.php:109,130; DashboardController.php:3917-3947,4749-4798; Order.php:533-635; OrderController.php:1029-1176; routes/customer.php:164.

#### 9. `getOrderFromOrderId`: `EXISTS_DIFFERENT_SHAPE`

- **Flutter call:** GET /api/v1/customer/order/get-order-by-id?order_id={id}&guest_id={guestToken}
- **Store Syria endpoint:** POST /api/{slug}/order-detail (same endpoint as row 2)
- **Request format:** FL: query order_id + guest_id. SS: body order_id.
- **Response envelope / shape:** FL: Orders.fromJson(data) feeding the order-details header (payment status, totals, edit-due amounts; order_details_controller.dart:139-147). SS: row-2 object without order_amount, paid_amount, shipping_cost, discount_amount, edited_status, edit_due_amount, bring_change_amount, seller, delivery_man.
- **Authentication:** As row 2 [CC-C].
- **Pagination:** none.
- **Error semantics:** As row 2 [CC-D].
- **Backend implementation:** Api\ApiController@order_detail
- **Reusable service:** Order::order_detail()
- **Compatibility risks:** Same as rows 2 and 4; payment_status 'Paid'/'Unpaid'/'Pending' (capitalised) vs FL lower-case 'paid' comparisons (order_details_screen.dart:335) [CC-F].
- **Required future Store Syria development:** Add the order summary block (totals, paid amount, payment status in a stable vocabulary) to the customer order read model.
- **Evidence:** FL order_details_repository.dart:28-37; order_details_controller.dart:139-147; order_details_screen.dart:317-335. SS routes/api.php:108; Order.php:279-531.

#### 10. `offlinePayment`: `PARTIAL`

- **Flutter call:** POST /api/v1/customer/order/place-by-offline-payment  JSON {method_informations(base64 of JSON of customer inputs),method_name,method_id,payment_note,address_id,coupon_code,coupon_discount,billing_address_id,order_note,guest_id,is_guest,is_check_create_account,password}
- **Store Syria endpoint:** POST /api/{slug}/place-order with payment_type='bank_transfer' (alt order-save)
- **Request format:** FL: JSON body as listed (checkout_repository.dart:58-106). SS: row-3 body; the customer-input fields (transaction reference, sender name, ...) and the payment note have no structured home except payment_comment; no receipt upload on the API path.
- **Response envelope / shape:** FL: same as row 3 (order_ids). SS: {order_id,slug} (place-order) or the confirm-order-shaped array with order_id=product_order_id (order-save, ApiController.php:7288-7290).
- **Authentication:** As row 3 [CC-B][CC-C].
- **Pagination:** none.
- **Error semantics:** As row 3 [CC-D].
- **Backend implementation:** Api\ApiController@place_order / @ordersave
- **Reusable service:** PaymentVerificationService; Order.payment_receipt column (2024_10_22_103923) used by the web path PaymentController.php:2087-2100
- **Compatibility risks:** Payment-status handling of the API order writers (payment integrity): details withheld from the public repository (D-023) [CC-J]. Offline method id/name from FL (legacy offline-method ids) do not exist in SS.
- **Required future Store Syria development:** API support for offline payment submission: receipt/attachment upload, customer-input fields, status Pending until a merchant confirms, and a deterministic payment_status for it (further payment-status requirements withheld, D-023).
- **Evidence:** FL checkout_repository.dart:58-106; checkout_controller.dart:163-178. SS ApiController.php:2944-3457,6734-7291; PaymentController.php:2087-2100.

#### 11. `walletPayment`: `MISSING`

- **Flutter call:** GET /api/v1/customer/order/place-by-wallet?address_id&coupon_code&coupon_discount&billing_address_id&order_note&guest_id&is_guest&is_check_create_account&password
- **Store Syria endpoint:** NONE
- **Request format:** FL: GET query (checkout_repository.dart:119-121).
- **Response envelope / shape:** FL: same as row 3 (order_ids).
- **Authentication:** n/a. SS has no customer wallet: no model, table, column, route or controller (grep customer_wallet|CustomerWallet|wallet_balance = 0 hits over app/ packages/ routes/ database/ config/); only the MERCHANT StoreWallet/StoreWalletTransaction exist [CC-K].
- **Pagination:** n/a
- **Error semantics:** n/a
- **Backend implementation:** none
- **Reusable service:** OrderFinancialService / OrderObserver (merchant ledger pattern only); StoreWallet and StoreWalletTransaction as design reference, not as customer balance
- **Compatibility risks:** Payment integrity: details withheld from the public repository (D-023) [CC-J][CC-K]. Merchant wallet tables have no migration (SCHEMA-01).
- **Required future Store Syria development:** Customer wallet (balance, ledger, transactional debit at order time, refunds back to wallet), a wallet payment_type handled in the order writer, and customer wallet API endpoints.
- **Evidence:** FL checkout_repository.dart:108-126; checkout_controller.dart:184-194. SS app/Models/StoreWallet.php; OrderObserver.php; _gate_f_pending README.

#### 12. `digitalPayment`: `WEB_ONLY`

- **Flutter call:** POST /api/v1/digital-payment  JSON {order_note,customer_id,address_id,billing_address_id,coupon_code,coupon_discount,payment_platform:'app',payment_method,callback:null,payment_request_from:'app',guest_id,is_guest,is_check_create_account,password}
- **Store Syria endpoint:** POST /{storeSlug}/process-order (web session route, routes/customer.php:172) -> gateway redirect; related API only: POST /api/{slug}/payment-list, /payment-sheet (Stripe)
- **Request format:** FL: JSON (checkout_repository.dart:139-177). SS web: form fields incl. payment_type, billing_info, session cart; session + CSRF.
- **Response envelope / shape:** FL: expects data['redirect_link'] -> WebView; the app derives the payment outcome (success / fail / cancel) from the WebView's final URL (checkout_controller.dart:668-674; digital_payment_order_place_screen.dart:80-86). SS: HTTP redirect to the gateway page, then redirect()->route('order.complete') with a session flash (PaymentController.php:2740) - no JSON, no redirect_link, and the final URL does not follow the app's result convention.
- **Authentication:** SS web: session (guest or customer) + CSRF; API bearer not used [CC-B].
- **Pagination:** none.
- **Error semantics:** FL: only HTTP 200 vs 403/other (checkout_controller.dart:675-713). SS: redirect-with-flash.
- **Backend implementation:** PaymentController@processOrder (PaymentController.php:1117-1181) -> processPayment() -> gateway arm; PaymentService (Paymera: PaymentService.php:379-483)
- **Reusable service:** PaymentService, PaymentVerificationService (incl. Paymera verification), PaymentController gateway return handlers, ApiController@payment_list (gateway catalogue), ApiController@payment_sheet (Stripe PaymentIntent)
- **Compatibility risks:** No API starts a hosted/gateway payment for a token client. Secrets handling: details withheld from the public repository (D-023). Paymera is absent from payment-list and is web-only. payment-sheet returns a non-enveloped string [CC-J]. FL success detection cannot match SS return URLs.
- **Required future Store Syria development:** A mobile payment-initiation API (order/intent creation + payment URL or SDK token + server-confirmed result and webhook reconciliation), a result/return URL contract whose final URL carries an explicit, server-confirmed result, and a server-side verification seam that every offered gateway plugs into.
- **Evidence:** FL checkout_repository.dart:139-177; checkout_controller.dart:609-718; digital_payment_order_place_screen.dart:80-140. SS routes/customer.php:172,176; PaymentController.php:1117-1181,2740; PaymentService.php:379-483; ApiController.php:1870-2942,6457-6488.

#### 13. `offlinePaymentList`: `PARTIAL`

- **Flutter call:** GET /api/v1/customer/order/offline-payment-method-list?guest_id={g}&is_guest={true|false}
- **Store Syria endpoint:** POST /api/{slug}/payment-list (entries bank_transfer [1] and cod [0] only)
- **Request format:** FL: query guest_id + is_guest. SS: body optional type ('pending_amount') plus whatever cart_list reads; the list also depends on the cart (COD is omitted for carts with a digital product, ApiController.php:1903-1922).
- **Response envelope / shape:** FL: {offline_methods:[{id,method_name,method_fields[{input_name,input_data}],method_informations[{customer_input,customer_placeholder,is_required}],status,created_at,updated_at}]} with int.parse(status) (offline_payment_model.dart:1-86). SS: data = positionally indexed array/object keyed 0..51; [1] = {status:'on'|'off',name_string:'Bank Transfer',name:'bank_transfer',image,detail:<free text from settings key bank_transfer>} (ApiController.php:1922-1944); no id, no structured merchant account fields, no customer input definitions.
- **Authentication:** SS custom.auth (routes/api.php:90) [CC-B][CC-C].
- **Pagination:** none, and the data is not a list (index-keyed; a digital-only cart drops index 0 so JSON may turn into an object, INFERRED).
- **Error semantics:** SS: unknown store -> HTTP 200 status:0; cart_list failures propagate as HTTP 200/401 [CC-D].
- **Backend implementation:** Api\ApiController@payment_list (ApiController.php:1870-2942)
- **Reusable service:** Utility::GetValueByName settings (is_bank_transfer_enabled, bank_transfer, bank_transfer_image, is_cod_enabled, cod_info); PaymentSettingController::getPaymentGateways (PaymentSettingController.php:179-439); admin writers cod-payment/bank-payment (DashboardController.php:3405-3573)
- **Compatibility risks:** Only ONE static bank-transfer text exists, not a list of configurable offline methods with customer inputs. Secrets handling: details withheld from the public repository (D-023). name/name_string are swapped on several entries.
- **Required future Store Syria development:** Structured offline-methods read model (id, name, merchant account fields, customer input fields with required flag, enabled flag) per store; return a proper array.
- **Evidence:** FL checkout_repository.dart:128-137; checkout_controller.dart:503-523; offline_payment_model.dart:1-86. SS routes/api.php:90; ApiController.php:1870-1944.

#### 14. `getDeliveryManReview`: `MISSING`

- **Flutter call:** GET /api/v1/customer/order/deliveryman-review?order_id={id}
- **Store Syria endpoint:** NONE
- **Request format:** FL: query order_id (review_repository.dart:104-113).
- **Response envelope / shape:** FL: ReviewModel.fromJson(data) (review_controller.dart:162-174).
- **Authentication:** n/a (SS has no delivery-man review entity; grep deliveryman_review|delivery_boy_review|DeliveryBoyReview over app/ packages/ database/ routes/ = 0 hits).
- **Pagination:** n/a
- **Error semantics:** n/a
- **Backend implementation:** none
- **Reusable service:** DeliveryBoy model and orders.deliveryboy_id (2024_03_28_034154_add_deliveryboy_id_to_orders_table.php); product review handlers (product_rating/add_review, ApiController.php:4804-4861,6696-6732) as a pattern only
- **Compatibility risks:** Feature has no backend; the courier side exists only as the merchant/courier API (/api/admin/delivery-*, routes/api.php:333-349).
- **Required future Store Syria development:** delivery_boy_reviews storage (order_id, deliveryboy_id, customer_id, rating, comment) and customer read endpoint with ownership + delivered-state checks.
- **Evidence:** FL review_repository.dart:104-113; review_controller.dart:162-174. SS grep over app/ packages/ database/ routes/ (0 hits); routes/api.php:333-349.

#### 15. `submitDeliveryManReview`: `MISSING`

- **Flutter call:** POST /api/v1/customer/order/deliveryman-review/update?order_id={id}  JSON {comment,rating}
- **Store Syria endpoint:** NONE
- **Request format:** FL: JSON comment + rating (string) (review_repository.dart:115-130).
- **Response envelope / shape:** FL: only HTTP status read (review_controller.dart:176-205).
- **Authentication:** n/a
- **Pagination:** n/a
- **Error semantics:** n/a
- **Backend implementation:** none
- **Reusable service:** as row 14
- **Compatibility risks:** As row 14.
- **Required future Store Syria development:** Customer write endpoint for a delivery-man review (one per order, only for the customer's delivered order).
- **Evidence:** FL review_repository.dart:115-130; review_controller.dart:176-205. SS none.

#### 16. `orderDetailsTrack`: `PARTIAL`

- **Flutter call:** GET /api/v1/order/track-order-details?order_id={id}&guest_id={g}
- **Store Syria endpoint:** POST /api/{slug}/order-detail (status int + delivery_date/return_date only); no timeline endpoint
- **Request format:** FL: query order_id + guest_id (order_details_repository.dart:98-107). SS: body order_id.
- **Response envelope / shape:** FL: TrackOrderDetailsModel{history{order_placed,order_confirmed,preparing_for_shipment,order_is_on_the_way,order_canceled,order_delivered,order_returned,order_failed each {label,status,date_time,key}},is_digital_order} (track_order_details_model.dart:9-131). SS: order-detail exposes order_status/order_status_text, delivery_date and return_date only; confirmed_date, picked_date, shipped_date, cancel_date are stored but not returned.
- **Authentication:** As row 2 [CC-C].
- **Pagination:** none.
- **Error semantics:** As row 2 [CC-D].
- **Backend implementation:** Api\ApiController@order_detail -> Order::order_detail()
- **Reusable service:** orders DATE columns confirmed/picked/shipped/delivery/return/cancel_date (create_orders_table.php:34-40; date only, no time) + order_date
- **Compatibility risks:** Timeline data is only partly stored (dates without time; no 'failed' or 'preparing' state; the delivery-boy status labels are shifted by one vs the model, DashboardController.php:4441-4448) [CC-F].
- **Required future Store Syria development:** Customer order-timeline endpoint (stage, timestamp, label) derived from the date columns/notes.
- **Evidence:** FL order_details_repository.dart:98-107; order_details_controller.dart:212-233; track_order_details_model.dart. SS Order.php:279-531; 2024_01_23_061635_create_orders_table.php:33-40.

#### 17. `orderTrack`: `WEB_ONLY`

- **Flutter call:** POST /api/v1/order/track-order  JSON {order_id,phone_number}
- **Store Syria endpoint:** POST /{storeSlug}/order-track (web, HTML; routes/customer.php:85)
- **Request format:** FL: JSON order_id + phone_number (order_details_repository.dart:75-85). SS web form (field details withheld, D-023).
- **Response envelope / shape:** FL: JSON array of OrderDetailsModel (order_details_controller.dart:196-206). SS: Blade view front_end.pages.order-status (HomeController.php:855-877).
- **Authentication:** SS: storefront web route with no bearer-token API counterpart [CC-B].
- **Pagination:** none.
- **Error semantics:** SS: unknown order -> same view without data; no JSON error.
- **Backend implementation:** HomeController@order_track (HomeController.php:855-877) -> Order::order_detail()
- **Reusable service:** Order::order_detail()
- **Compatibility risks:** No API. Authorization and privacy of the storefront order-tracking page: details withheld from the public repository (D-023).
- **Required future Store Syria development:** Guest tracking API returning status/timeline as JSON; security requirements withheld (D-023).
- **Evidence:** FL order_details_repository.dart:75-85; order_details_controller.dart:188-210; guest_track_order_screen.dart:235-243. SS routes/customer.php:85; HomeController.php:855-877.

#### 18. `addFundToWallet`: `MISSING`

- **Flutter call:** POST /api/v1/add-to-fund  JSON {payment_platform:'app',payment_method,payment_request_from:'app',amount,current_currency_code}
- **Store Syria endpoint:** NONE
- **Request format:** FL: JSON (wallet_repository.dart:59-78).
- **Response envelope / shape:** FL: data['redirect_link'] -> payment WebView; HTTP 202 with minimum_amount/maximum_amount shown as a warning (wallet_controller.dart:92-116).
- **Authentication:** n/a. SS has no customer wallet [CC-K]; /api/admin/wallet/add-balance (routes/api.php:379-384) credits a MERCHANT store wallet (StoreFinanceController.php:1348) and is not a customer top-up.
- **Pagination:** n/a
- **Error semantics:** n/a
- **Backend implementation:** none
- **Reusable service:** PaymentService/gateway arms for top-up payments (web), StoreWallet ledger pattern
- **Compatibility risks:** Feature needs a customer balance first; payment redirect would face the same web-only gateway limitation as digitalPayment (row 12). Merchant wallet tables lack migrations (SCHEMA-01).
- **Required future Store Syria development:** Customer wallet + top-up payment API (amount limits returned as in the HTTP 202 contract, gateway selection, redirect URL, server-confirmed credit).
- **Evidence:** FL wallet_repository.dart:59-78; wallet_controller.dart:92-116. SS routes/api.php:379-384; StoreFinanceController.php:1348.

#### 19. `reorder`: `MISSING`

- **Flutter call:** POST /api/v1/customer/order/again  JSON {order_id}
- **Store Syria endpoint:** NONE
- **Request format:** FL: JSON order_id; three call sites share it (order_details_repository.dart:87-96, re_order_repository.dart:12-21, restock_repository.dart:12-21).
- **Response envelope / shape:** FL: reads data['message'] then opens the cart (re_order_controller.dart).
- **Authentication:** n/a (no endpoint).
- **Pagination:** n/a
- **Error semantics:** n/a
- **Backend implementation:** none (grep reorder|order_again|buy_again = no order-again feature in app/ or routes/)
- **Reusable service:** orders.product_json lines {product_id,variant_id,qty} (Order.php:297-330); Cart model; ApiController@addtocart stock/variant rules (ApiController.php:887-1543) and @cart_check (:5366-5418)
- **Compatibility risks:** Re-adding lines would have to replay add-cart rules per line (stock, variants, wholesale/pre-order); lines have no stable ids [CC-I]; lines of place-order orders hold a cart snapshot (stdClass JSON).
- **Required future Store Syria development:** Customer re-order endpoint (ownership, availability check per line, partial-success report, current prices).
- **Evidence:** FL order_details_repository.dart:87-96; re_order_repository.dart:12-21; restock_repository.dart:12-21. SS grep reorder in ApiController/AccountProfileController/Order (only PreOrder matches); Order.php:297-330.

#### 20. `downloadDigitalProduct`: `WEB_ONLY`

- **Flutter call:** GET /api/v1/customer/order/digital-product-download/{orderDetailsId}?guest_id={g}
- **Store Syria endpoint:** POST /{storeSlug}/downloadable_prodcut (web, customer session; routes/customer.php:330)
- **Request format:** FL: path = order-detail LINE id; triggers an OTP e-mail/SMS (order_details_repository.dart:39-48). SS web form: order_id + download_product.
- **Response envelope / shape:** FL: reads data['time_count_in_second'] as the OTP resend timer (order_details_controller.dart:235-248). SS: JSON {status:'success',msg:'Please check your email',message:'successfully send'} after e-mailing ProdcutMail to the order's billing e-mail; only when delivered_status == 1 (AccountProfileController.php:834-899).
- **Authentication:** SS: EnsureCustomerAuthenticated on the session guard [CC-B].
- **Pagination:** none.
- **Error semantics:** SS: HTTP 200 JSON with status text; 403 JSON when not logged in via the middleware.
- **Backend implementation:** AccountProfileController@downloadable_prodcut (AccountProfileController.php:834-899); DigitalProduct addon stores products.downloadable_product
- **Reusable service:** Product.downloadable_product / ProductVariant.downloadable_product (Product.php:41,638); ProdcutMail; DigitalProduct addon (packages/workdo/DigitalProduct)
- **Compatibility risks:** Different semantics: SS e-mails a link on request, no OTP, no in-app download, order-level not line-level [CC-I]; DigitalProduct addon has no customer API (its routes/api.php is a dead auth:api stub); module activation per plan UNKNOWN.
- **Required future Store Syria development:** Customer digital-delivery API (entitlement check by order+line, signed download URL or OTP-gated flow, delivery history); decide whether the OTP step exists.
- **Evidence:** FL order_details_repository.dart:39-48; order_details_controller.dart:235-248. SS routes/customer.php:330; AccountProfileController.php:834-899; ProdcutMail.php; Product.php:41,638.

#### 21. `otpVResendForDigitalProduct`: `MISSING`

- **Flutter call:** POST /api/v1/customer/order/digital-product-download-otp-resend  JSON {order_details_id}
- **Store Syria endpoint:** NONE
- **Request format:** FL: JSON order_details_id (order_details_repository.dart:50-60).
- **Response envelope / shape:** FL: HTTP status only (order_details_controller.dart:250-261).
- **Authentication:** n/a
- **Pagination:** n/a
- **Error semantics:** n/a
- **Backend implementation:** none
- **Reusable service:** OTP pattern in AuthController (Utility.php:3291-3301; mail through the store SMTP) as a pattern only
- **Compatibility risks:** No OTP concept for downloads; FL download-OTP length is determined by the legacy backend (UNKNOWN).
- **Required future Store Syria development:** OTP issue/resend endpoint for digital downloads, if the OTP step is retained.
- **Evidence:** FL order_details_repository.dart:50-60; order_details_controller.dart:250-261. SS none; Utility.php:3291-3301.

#### 22. `otpVerificationForDigitalProduct`: `MISSING`

- **Flutter call:** GET /api/v1/customer/order/digital-product-download-otp-verify?order_details_id={id}&otp={otp}&guest_id=1 (then the download is opened in the external browser)
- **Store Syria endpoint:** NONE
- **Request format:** FL: GET query (order_details_repository.dart:62-73).
- **Response envelope / shape:** FL: HTTP 200 -> pops the dialog and launches the download externally (order_details_controller.dart:263-278).
- **Authentication:** n/a
- **Pagination:** n/a
- **Error semantics:** n/a
- **Backend implementation:** none
- **Reusable service:** as row 21
- **Compatibility risks:** Secrets handling: details withheld from the public repository (D-023); no SS counterpart.
- **Required future Store Syria development:** OTP-verify endpoint returning a short-lived signed download URL, if retained.
- **Evidence:** FL order_details_repository.dart:62-73; order_details_controller.dart:263-278. SS none.

#### 23. `generateInvoice`: `MISSING`

- **Flutter call:** GET /api/v1/customer/order/generate-invoice?order_id={id}
- **Store Syria endpoint:** NONE for customers. Merchant-only web page GET /order-receipt/{encryptedId} (routes/web.php:1265, auth+verified session)
- **Request format:** FL: query order_id (order_details_repository.dart:133-142).
- **Response envelope / shape:** FL: expects response.data iterable of ints = PDF bytes, saved to device storage and opened (order_details_controller.dart:99-136); no responseType is configured anywhere in lib/ (grep = 0), so how the legacy backend returns the PDF is UNKNOWN. SS: Blade HTML view order.receipt (OrderController.php:630-645).
- **Authentication:** SS order-receipt/shippinglabel are inside the merchant ['auth','xss','setlocate','verified'] group (routes/web.php:400..1278; the 'brace move' comment :1158-1171,1300-1307) - not customer facing [CC-B].
- **Pagination:** none.
- **Error semantics:** n/a
- **Backend implementation:** OrderController@order_receipt (OrderController.php:630-645)
- **Reusable service:** Order::order_detail(); resources/views/order/receipt.blade.php; barryvdh/laravel-dompdf (composer.json:16; used in packages/workdo/PDFVouchers MailSettingController.php:132)
- **Compatibility risks:** No customer invoice, no PDF output path for orders.
- **Required future Store Syria development:** Customer invoice endpoint (ownership check, PDF via dompdf or signed URL) returning bytes or a download URL.
- **Evidence:** FL order_details_repository.dart:133-142; order_details_controller.dart:99-136. SS routes/web.php:400,1158-1171,1265,1278; OrderController.php:630-645; composer.json:16.

#### 24. `duePaymentByCodUri`: `MISSING`

- **Flutter call:** POST /api/v1/edit-order/due-payment-by-cod  JSON {order_id,payment_method,bring_change_amount}
- **Store Syria endpoint:** NONE. Related but different: PartialPayments addon web routes GET /{storeSlug}/customerpayment/{id} and POST /{storeSlug}/make-payment (packages/workdo/PartialPayments/src/routes/web.php:27-28)
- **Request format:** FL: JSON (order_details_repository.dart:155-169).
- **Response envelope / shape:** FL: HTTP 200 -> reload order details (order_details_controller.dart:537-554).
- **Authentication:** n/a [CC-B]
- **Pagination:** n/a
- **Error semantics:** n/a
- **Backend implementation:** none
- **Reusable service:** Order, OrderNote; PartialPayments addon models (OrderPartialPayments) for the deposit concept only
- **Compatibility risks:** FL models an order EDITED after placement that leaves a due or return amount (edited_status, edit_due_amount, edit_return_amount, latest_edit_history: order_model.dart:229-235, order_details_model.dart:184-186,409-441). SS has no order-edit/history model. The PartialPayments addon is a different concept (deposit at checkout + pending balance rows) and is web-only (the pay-the-balance entry is a web route), and its routes/api.php is a dead auth:api stub. Module activation per plan is UNKNOWN.
- **Required future Store Syria development:** A due-payment concept for edited orders (order edit history, due/return amounts, payment against the due amount) plus customer payment endpoints (COD / gateway / wallet / offline) that reconcile it; or a decision to map it onto PartialPayments with a real API.
- **Evidence:** FL order_details_repository.dart:155-169; order_details_controller.dart:537-554. SS packages/workdo/PartialPayments/src/routes/web.php:27-28,api.php; PartialPaymentsController.php.

#### 25. `duePaymentByDigitalPayment`: `MISSING`

- **Flutter call:** POST /api/v1/edit-order/due-payment-by-digital-payment  JSON {order_id,payment_method,guest_id,payment_platform:'app',order_due_payment_note,payment_request_from:'app',current_currency_code}
- **Store Syria endpoint:** NONE. Related but different: PartialPayments addon web routes GET /{storeSlug}/customerpayment/{id} and POST /{storeSlug}/make-payment (packages/workdo/PartialPayments/src/routes/web.php:27-28)
- **Request format:** FL: JSON (order_details_repository.dart:171-193).
- **Response envelope / shape:** FL: data['redirect_link'] -> DigitalPaymentScreen(orderId) with pushReplacement (order_details_controller.dart:556-590).
- **Authentication:** n/a [CC-B]
- **Pagination:** n/a
- **Error semantics:** n/a
- **Backend implementation:** none
- **Reusable service:** PaymentService / PaymentController gateway arms (web-only, see row 12)
- **Compatibility risks:** FL models an order EDITED after placement that leaves a due or return amount (edited_status, edit_due_amount, edit_return_amount, latest_edit_history: order_model.dart:229-235, order_details_model.dart:184-186,409-441). SS has no order-edit/history model. The PartialPayments addon is a different concept (deposit at checkout + pending balance rows) and is web-only (the pay-the-balance entry is a web route), and its routes/api.php is a dead auth:api stub. Module activation per plan is UNKNOWN. Gateway redirect has the same web-only limitation as digitalPayment (row 12).
- **Required future Store Syria development:** A due-payment concept for edited orders (order edit history, due/return amounts, payment against the due amount) plus customer payment endpoints (COD / gateway / wallet / offline) that reconcile it; or a decision to map it onto PartialPayments with a real API.
- **Evidence:** FL order_details_repository.dart:171-193; order_details_controller.dart:556-590. SS as row 24.

#### 26. `duePaymentByWallet`: `MISSING`

- **Flutter call:** POST /api/v1/edit-order/due-payment-by-wallet  JSON {order_id,payment_method}
- **Store Syria endpoint:** NONE. Related but different: PartialPayments addon web routes GET /{storeSlug}/customerpayment/{id} and POST /{storeSlug}/make-payment (packages/workdo/PartialPayments/src/routes/web.php:27-28)
- **Request format:** FL: JSON (order_details_repository.dart:212-222).
- **Response envelope / shape:** FL: HTTP 200 -> reload order details (order_details_controller.dart:592-609).
- **Authentication:** n/a [CC-B]
- **Pagination:** n/a
- **Error semantics:** n/a
- **Backend implementation:** none
- **Reusable service:** none (no customer wallet, see row 11)
- **Compatibility risks:** FL models an order EDITED after placement that leaves a due or return amount (edited_status, edit_due_amount, edit_return_amount, latest_edit_history: order_model.dart:229-235, order_details_model.dart:184-186,409-441). SS has no order-edit/history model. The PartialPayments addon is a different concept (deposit at checkout + pending balance rows) and is web-only (the pay-the-balance entry is a web route), and its routes/api.php is a dead auth:api stub. Module activation per plan is UNKNOWN. Also needs the customer wallet [CC-K].
- **Required future Store Syria development:** A due-payment concept for edited orders (order edit history, due/return amounts, payment against the due amount) plus customer payment endpoints (COD / gateway / wallet / offline) that reconcile it; or a decision to map it onto PartialPayments with a real API. Requires the customer wallet (row 11).
- **Evidence:** FL order_details_repository.dart:212-222; order_details_controller.dart:592-609. SS as row 24.

#### 27. `duePaymentByOfflinePayment`: `MISSING`

- **Flutter call:** POST /api/v1/edit-order/due-payment-by-offline-payment  JSON {order_id,payment_method,order_due_payment_note,method_id}
- **Store Syria endpoint:** NONE. Related but different: PartialPayments addon web routes GET /{storeSlug}/customerpayment/{id} and POST /{storeSlug}/make-payment (packages/workdo/PartialPayments/src/routes/web.php:27-28)
- **Request format:** FL: JSON (order_details_repository.dart:195-210).
- **Response envelope / shape:** FL: HTTP 200 -> reload order details (order_details_controller.dart:611-629).
- **Authentication:** n/a [CC-B]
- **Pagination:** n/a
- **Error semantics:** n/a
- **Backend implementation:** none
- **Reusable service:** Order.payment_receipt column (2024_10_22_103923) for receipts
- **Compatibility risks:** FL models an order EDITED after placement that leaves a due or return amount (edited_status, edit_due_amount, edit_return_amount, latest_edit_history: order_model.dart:229-235, order_details_model.dart:184-186,409-441). SS has no order-edit/history model. The PartialPayments addon is a different concept (deposit at checkout + pending balance rows) and is web-only (the pay-the-balance entry is a web route), and its routes/api.php is a dead auth:api stub. Module activation per plan is UNKNOWN.
- **Required future Store Syria development:** A due-payment concept for edited orders (order edit history, due/return amounts, payment against the due amount) plus customer payment endpoints (COD / gateway / wallet / offline) that reconcile it; or a decision to map it onto PartialPayments with a real API.
- **Evidence:** FL order_details_repository.dart:195-210; order_details_controller.dart:611-629. SS as row 24.

#### 28. `referralAmountUri`: `MISSING`

- **Flutter call:** POST /api/v1/cart/get-referral-discount-redeem  JSON {coupon_discount,guest_id}
- **Store Syria endpoint:** NONE
- **Request format:** FL: JSON coupon_discount (amount string) + guest_id (checkout_repository.dart:179-192). Judged in this domain because its only caller is CheckoutRepository (owner: checkout bundle).
- **Response envelope / shape:** FL: ReferralAmount{amount} (cart_model.dart:344-358; checkout_controller.dart:794-806).
- **Authentication:** n/a [CC-B]
- **Pagination:** n/a
- **Error semantics:** n/a
- **Backend implementation:** none (grep referral|refer_and_earn|referal over app/ routes/ database/migrations = 0 hits)
- **Reusable service:** RewardClubPoint addon, AddRewardClubPoint event, orders.reward_points, ApiController@loyality_reward (ApiController.php:6447-6455)
- **Compatibility risks:** No customer referral/redeem program exists (only marketplace descriptions of the ProductAffiliate and RewardClubPoint addons mention it); loyalty reward points are a different mechanism (loyality_reward sums orders.reward_points).
- **Required future Store Syria development:** Referral/redeem discount service and endpoint (eligibility, amount, one-time redemption) feeding the order writer; or an explicit decision that referral stays unsupported.
- **Evidence:** FL checkout_repository.dart:179-192; checkout_controller.dart:794-806; cart_model.dart:344-358. SS grep (0 hits); ApiController.php:6447-6455.

#### 29. `getShippingMethod`: `EXISTS_DIFFERENT_SHAPE`

- **Flutter call:** GET /api/v1/shipping-method/by-seller/{sellerId}/{type}?guest_id={g}   (sellerId=1,type='admin' for in-house)
- **Store Syria endpoint:** POST /api/{slug}/delivery-list (alias POST /api/{slug}/shipping)
- **Request format:** FL: path sellerId/type + guest_id (shipping_repository.dart:14-25). SS: no fields; returns the methods of the store's FIRST shipping zone.
- **Response envelope / shape:** FL: List<ShippingMethodModel{id,creator_type,title,cost,duration,created_at,updated_at}> (shipping_controller.dart:58-60,102-104). SS: data = ShippingMethod[] rows {id,method_name,zone_id,cost,product_cost(JSON per class),calculation_type,shipping_requires,store_id,timestamps} (ApiController.php:4981-4995); no title, creator_type or duration.
- **Authentication:** SS custom.auth (routes/api.php:87-88) [CC-B].
- **Pagination:** none.
- **Error semantics:** SS: no zone -> HTTP 200 status:0 'Shipping not found.' [CC-D].
- **Backend implementation:** Api\ApiController@delivery_list (ApiController.php:4981-4995)
- **Reusable service:** ShippingZone, ShippingMethod models (ShippingZone::modules(): 'Delivery Syria','Flat Rate','Free shipping','Local pickup'); CartController::get_shipping_data (zone-aware, CartController.php:558-700, web); CartController::get_shipping_method (:398-540)
- **Compatibility risks:** Zone-blind (->first()): stores with several zones expose only zone 1. Names come from a fixed vocabulary, no localisation, no ETA. No seller concept (single store), so the per-seller/in-house split in FL collapses. Cost semantics (Delivery Syria = total weight x cost, Flat Rate per class) are not expressed in the payload.
- **Required future Store Syria development:** Zone-aware shipping-options endpoint (by destination address), localised titles, computed cost per cart, optional ETA, store-scoped.
- **Evidence:** FL shipping_repository.dart:14-25; shipping_controller.dart:36-110. SS routes/api.php:87-88; ApiController.php:4981-4995; ShippingZone.php:17-26; CartController.php:398-540,558-700.

#### 30. `chooseShippingMethod`: `MISSING`

- **Flutter call:** POST /api/v1/shipping-method/choose-for-order  JSON {id,guest_id,cart_group_id}
- **Store Syria endpoint:** NONE (shipping is chosen per request: method_id on place-order/order-save/confirm-order; quote via POST /api/{slug}/delivery-charge)
- **Request format:** FL: JSON (shipping_repository.dart:27-43).
- **Response envelope / shape:** FL: HTTP 200 only; the app then re-reads the cart (shipping_controller.dart:155-180).
- **Authentication:** n/a. delivery-charge: custom.auth [CC-B][CC-C].
- **Pagination:** n/a
- **Error semantics:** n/a
- **Backend implementation:** none; related Api\ApiController@delivery_charge (ApiController.php:4997-5095)
- **Reusable service:** delivery_charge quote logic; CartController::get_shipping_method
- **Compatibility risks:** No server-side persisted shipping selection, so cart totals cannot reflect a chosen method; the delivery-charge quote needs method_id+country_id+state_id.
- **Required future Store Syria development:** Server-side shipping selection tied to the cart (or a whole-cart shipping quote endpoint, including the Delivery Syria weight rule).
- **Evidence:** FL shipping_repository.dart:27-43; shipping_controller.dart:155-180. SS routes/api.php:89; ApiController.php:4997-5095; CartController.php:398-540.

#### 31. `chosenShippingMethod`: `MISSING`

- **Flutter call:** GET /api/v1/shipping-method/chosen?guest_id={g}
- **Store Syria endpoint:** NONE
- **Request format:** FL: query guest_id (shipping_repository.dart:45-54).
- **Response envelope / shape:** FL: List<ChosenShippingMethodModel{id,cart_group_id,shipping_method_id(int.parse),shipping_cost(double.parse),created_at,updated_at,is_check_item_exist}> (shipping_controller.dart:133-135).
- **Authentication:** n/a
- **Pagination:** n/a
- **Error semantics:** n/a
- **Backend implementation:** none
- **Reusable service:** none (no persisted selection)
- **Compatibility risks:** Depends on row 30; no table stores a per-cart shipping choice.
- **Required future Store Syria development:** Same as row 30 (persisted selection read-back).
- **Evidence:** FL shipping_repository.dart:45-54; shipping_controller.dart:128-141. SS none.

#### 32. `getSelectedShippingTypeUri`: `UNKNOWN`

- **Flutter call:** (no caller in lib/) GET /api/v1/shipping-method/check-shipping-type
- **Store Syria endpoint:** NONE
- **Request format:** Unreferenced constant (grep AppConstants.getSelectedShippingTypeUri over lib/ = 0); request/response shape cannot be read from the app.
- **Response envelope / shape:** UNKNOWN
- **Authentication:** n/a
- **Pagination:** n/a
- **Error semantics:** n/a
- **Backend implementation:** none
- **Reusable service:** Plan.shipping_method on/off switch (ApiController.php:3030) and zone/method tables
- **Compatibility risks:** Dead constant in the pinned legacy catalogue (test/goldens/legacy_endpoints.txt); SS has no 'shipping type' (order-wise/product-wise/seller-wise) concept.
- **Required future Store Syria development:** None unless the feature is revived; then define how shipping mode is exposed.
- **Evidence:** FL app_constants.dart:162-163 (no references). SS ApiController.php:3030.

#### 33. `walletTransactionUri`: `MISSING`

- **Flutter call:** GET /api/v1/customer/wallet/list?offset={n}&limit=10[&filter_by][&start_date][&end_date][&transaction_types=<json>]
- **Store Syria endpoint:** NONE
- **Request format:** FL: query (wallet_repository.dart:19-47). Judged in this domain because the wallet repository also owns add-to-fund.
- **Response envelope / shape:** FL: WalletTransactionModel{limit,offset,total_size,filter_by,start_date,end_date,transaction_types[],total_wallet_balance,wallet_transaction_list[{id,user_id,transaction_id,credit,debit,admin_bonus,balance,transaction_type,reference,created_at,updated_at,payment_method}]}; credit/debit/admin_bonus/balance use .toDouble() (wallet_transaction_model.dart:15-130).
- **Authentication:** n/a. Admin GET /api/admin/wallet/transactions (routes/api.php:379; StoreFinanceController@walletTransactionsApi :1164) lists the MERCHANT store wallet and needs store_id [CC-K].
- **Pagination:** n/a (FL expects offset/limit + total_size).
- **Error semantics:** n/a
- **Backend implementation:** none
- **Reusable service:** StoreWalletTransaction model / StoreFinanceController ledger code as a design reference only
- **Compatibility risks:** No customer balance or ledger exists; merchant wallet tables have no migration (SCHEMA-01); transaction_type vocabulary in FL (add_fund_by_admin, loyalty_point, order_place, order_refund, added_via_payment_method, earned_by_referral, due_payment_for_order, return_order_amount_by_admin: app_constants.dart:354-363) has no SS equivalent.
- **Required future Store Syria development:** Customer wallet ledger table + paginated list endpoint with filters and balance total.
- **Evidence:** FL wallet_repository.dart:19-47; wallet_controller.dart:34-90; wallet_transaction_model.dart. SS routes/api.php:379-384; StoreFinanceController.php:1164; grep customer_wallet (0 hits).

#### 34. `walletBonusList`: `MISSING`

- **Flutter call:** GET /api/v1/customer/wallet/bonus-list
- **Store Syria endpoint:** NONE
- **Request format:** FL: no parameters (wallet_repository.dart:80-88). Judged in this domain with the wallet repository.
- **Response envelope / shape:** FL: WalletBonusModel{bonus_list[{id,title,description,bonus_type,bonus_amount,min_add_money_amount,max_bonus_amount,start_date_time,end_date_time,is_active}]} (wallet_bonus_model.dart:7-59).
- **Authentication:** n/a
- **Pagination:** n/a
- **Error semantics:** n/a
- **Backend implementation:** none
- **Reusable service:** none (RewardClubPoint and SpinToWinReward addons are separate loyalty mechanisms)
- **Compatibility risks:** No wallet top-up bonus campaigns exist.
- **Required future Store Syria development:** Bonus campaign storage and a read endpoint, only if wallet top-up bonuses are kept.
- **Evidence:** FL wallet_repository.dart:80-88; wallet_bonus_model.dart:7-59. SS none.

## 5. Notes

### 5.1 The two order writers (and the preview) side by side (CONFIRMED unless marked)

| Aspect | `place-order` / `place-order-guest` (`ApiController.php:2944-3457`) | `order-save` (`ApiController.php:6734-7291`) | `confirm-order` (`:5929-6182`) |
|---|---|---|---|
| Writes an order | yes | yes | **no** (preview, returns the totals array) |
| Identity | withheld (D-023) | withheld (D-023) | withheld (D-023) |
| Required fields | `customer_id`, `billing_info`, `payment_type` | `payment_type`, `delivery_id`, 14 mandatory `billing_info` keys as an ARRAY | same as order-save |
| Returned id | `{order_id: orders.id, slug}` (`:3453`) | confirm-shaped array + `order_id = product_order_id` string (`:7288-7290`) | n/a |
| Billing storage | `OrderBillingDetail` with names (`:3256-3308`) | ids after name lookup (`:7210-7227`) | n/a |
| Coupon rows | `OrderCouponDetail` + `UserCoupon` (`:3313-3338`) | only when `coupon_info.coupon_id` is present (`:7231-7276`) | previews only |
| Notifications | e-mails, `OrderNote` rows, SMS, `Utility::paymentWebhook` (`:3372-3449`) | none | none |
| Integrity-relevant aspects | withheld (D-023) | withheld (D-023) | withheld (D-023) |

Which of the two the mobile contract should adopt is an open question (`reader_commerce.md` section 14, item 2) and is not decided here. Neither API writer yet produces complete tax/shipping totals, so neither can serve as the mobile contract unchanged (details withheld from the public repository, D-023). The web storefront writer is `PaymentController::processOrder` -> `getProductStatus` (`PaymentController.php:1117-2746`); it runs inside a database transaction with stock compensation (`ProductStockService`, `restoreStockDecrements`).

### 5.2 Status vocabularies

**Order status** (FL strings at `FL:utill/app_constants.dart:302-310`, compared at `cancel_and_support_center_widget.dart:97,122,137-139`; SS integers at `Order.php:131-150,366-390`)

| FL `order_status` | SS `delivered_status` (+ `return_status`) | SS text (`order_status_text`) |
|---|---|---|
| `pending` | 0 | Pending |
| `confirmed` | 4 | Comfirmed (sic) |
| `processing` / `processed` | 5 | Picked Up |
| `out_for_delivery` | 6 | Shipped |
| `delivered` | 1 | Delivered |
| `canceled` | 2 | Cancel |
| `returned` | 3 (+ `return_status` 1 request / 2 approved / 3 cancelled) | Return request processing / Return / Return cancelled |
| `failed`, `fail_to_delivered` | no equivalent | - |
| (none) | 8 (PreOrder module) | module text |

The correspondences above are nearest-match judgements (the app's `processing`/`processed` have no exact SS equivalent), not server definitions. Tab filters the app needs: ongoing = {0,4,5,6,8}, delivered = {1}, canceled = {2}. The delivery-boy API (`DashboardController.php:4441-4448`) labels 4/5/6 shifted by one relative to this table (CONFIRMED; `reader_commerce.md` sections 9 and 14).

**Payment status**: FL compares lower-case `paid` (`order_details_screen.dart:335`); SS stores `Paid` | `Unpaid` | `Pending` (`PaymentVerificationService.php:43`). **Payment type**: FL uses gateway `key_name` values from its own config model; SS `payment_type` values include `cod|bank_transfer|stripe|paymera|...` (52 values are listed on the web path, `PaymentController::getValidPaymentTypes`).

### 5.3 Fields whose absence crashes the app's order models (client side facts)
- `Orders.fromJson`: `order_amount`, `discount_amount`, `shipping_cost`, `extra_discount` (`.toDouble()` on null throws) (`order_model.dart:158,168,173,200`).
- `OrderDetailsModel.fromJson`: `price`, `tax`, `discount` (`order_details_model.dart:137-140`).
- `RefundInfoModel` / `RefundResultModel`: `product_price`, `product_total_discount`, `product_total_tax`, `subtotal`, `coupon_discount`, `refund_amount` (`refund_info_model.dart:48-54`, `refund_result_model.dart:24-30`).
- `WalletTransactionModel`: `credit`, `debit`, `admin_bonus`, `balance` (`wallet_transaction_model.dart:122-125`).
- `OfflineMethods.fromJson`: `int.parse(json['status'].toString())` (`offline_payment_model.dart:50`).
- Checkout success path reads `data['order_ids']` and `data['new_user']` (`checkout_controller.dart:246-275`); the app also reads `data['redirect_link']` (digital payment, add-fund, due digital payment) and `data['time_count_in_second']` (digital download OTP). None of these keys exist anywhere in SS.

### 5.4 Routed-but-broken or surprising SS behaviour that touches this domain
1. `order-cancel` (customer route): reaches `DashboardController@orderCancel`, which resolves the order only for the assigned delivery boy or the owning merchant (`DashboardController.php:3917-3947`); with the default guard `web` (`config/auth.php:17`) a customer token authenticates only the `customers` guard, so the lookup returns null (INFERRED).
2. Further handlers and routes in this domain (authorization, input validation, availability, payment integrity, privacy): details withheld from the public repository (D-023).

### 5.5 Security-sensitive items for the register (SECURITY_SENSITIVE; none exercised)
- Secrets handling: details withheld from the public repository (D-023).
- Authorization and payment integrity: details withheld from the public repository (D-023).
- Payment integrity / input validation: details withheld from the public repository (D-023).
- Logging/privacy: details withheld from the public repository (D-023).
- Secrets handling and logging/privacy (client side, not changed here): details withheld from the public repository (D-023).

### 5.6 Candidate entries for `docs/integration/BACKEND-GAP-REGISTER.md` (backend-side, not decided)
| Id (proposed) | Gap | Rows |
|---|---|---|
| CO-01 | Customer order creation (one canonical writer: transactional stock via `ProductStockService`, idempotency key, server-computed totals, derived payment status, returns order id(s); further security and integrity requirements withheld, D-023) | 3, 10 |
| CO-02 | Guest identity for storefront-style flows (guest token, guest checkout, guest tracking) or an explicit decision to require sign-in | 3, 4, 9, 16, 17 |
| CO-03 | Order read model: filter/sort/limit, line ids (order-items entity), totals, status strings | 1, 2, 4, 9, 16 |
| CO-04 | Customer cancel with stock restore and payment reversal; keep merchant/driver cancel separate | 8 |
| CO-05 | Mobile payment initiation (intent/URL/SDK token), server-confirmed result, verification seam for more gateways | 12, 13, 25 |
| CO-06 | Offline/bank-transfer methods with customer-input fields, receipt upload and Pending-until-confirmed status (further payment-status requirements withheld, D-023) | 10, 13, 27 |
| CO-07 | Customer wallet (balance, ledger, top-up, wallet payment, bonus campaigns, refunds to wallet) | 11, 18, 26, 33, 34 |
| CO-08 | Customer refund/return API with approval workflow, status history, refundable-amount computation | 5, 6, 7 |
| CO-09 | Customer invoice (PDF via dompdf or signed URL) | 23 |
| CO-10 | Delivery-man review entity and endpoints | 14, 15 |
| CO-11 | Re-order endpoint | 19 |
| CO-12 | Digital delivery (entitlement, OTP or signed URL) | 20, 21, 22 |
| CO-13 | Order-edit / due-payment concept (or an explicit mapping onto PartialPayments with a working API) | 24-27 |
| CO-14 | Referral/redeem discount | 28 |
| CO-15 | Zone-aware shipping options and quote; persisted shipping selection or whole-cart quote with the Delivery Syria weight rule | 29, 30, 31, 32 |

### 5.7 What this file does NOT establish
- Nothing was executed: no PHP, no HTTP, no database. Route behaviour, 405/500 outcomes, Eloquent behaviour on missing attributes, session availability in the API group and Sanctum semantics are INFERRED from source.
- The deployed `.env`, the production schema (for example whether `payment_receipt`, PartialPayments or DigitalProduct tables exist), plan-module activation (`module_is_active(...)`) and payment-related deployed configuration are UNKNOWN.
- The legacy backend's real behaviour (for example how `generate-invoice` delivers a PDF, OTP length for digital download, `new_user` semantics) is only known from what the Dart code sends and parses.
- `git fetch` was not run; drift after `1eebc721` is not checked here.
- Open questions inherited from the readers and still unresolved: which order writer is the intended mobile contract; whether Paymera is to be offered to mobile customers; whether a customer login route is to be restored.


---

## Skeptic review (independent)

- **Reviewer / date:** independent skeptic agent, 2026-10-21. The matrix text above was reduced for this public copy (D-023); the review below is additive to it.
- **Pins checked:** repo B `git rev-parse HEAD` = `1eebc721463c85aaf527ff7f669371e9fa1d050f` (re-confirmed). Repo A working tree is now `503d8a1`, not the `9b4206c` named in the header: `git diff 9b4206c..HEAD` touches `lib/utill/app_constants.dart` (identity constants only) and `lib/data/.../api_error_handler.dart` (+6 lines) among 23 files, but nothing under `lib/features/{checkout,order,order_details,shipping,refund,wallet,review,reorder,restock}`. The 34 constants and their line numbers (`app_constants.dart:104-266`) are unchanged.
- **Method:** I tried to refute, not to confirm. For each row I re-opened the route, the controller/model code, the migration, the Flutter repository and the Flutter model, and grepped the whole of repo B (`app/ packages/ routes/ database/ resources/`) for features the matrix says are absent. Repo B was only read (`sed`/`grep`/`git cat-file|show|log`); `.env` was not opened; no secret value is quoted below. To test PHP language semantics I ran standalone `php -n -r` snippets (PHP 8.3.6 CLI) in the scratchpad on hand-copied code fragments; no repo file was executed or included.
- **Coverage:** 29 of 34 rows re-verified in depth (1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15, 16, 17, 19, 20, 23, 24-27, 28, 29, 30, 32, 33), plus the cross-cutting blocks CC-A..CC-K and sections 5.1, 5.2, 5.4. Rows 18, 21, 22, 31, 34 follow from the same absent-feature greps (no customer wallet, no download OTP, no persisted shipping choice).

### S0. Verdict

**MINOR_CORRECTIONS.** No endpoint, verb, middleware, class or migration cited by the matrix is invented, and no MISSING row is actually served by SS. The row tally (5 / 1 / 4 / 17 / 6 / 1 = 34) is arithmetically correct. What needs fixing:

| # | Where | Type | Effect on status |
|---|---|---|---|
| C1 | Row 3 risk text, section 5.1, section 0 item 9 | order-writer integrity and availability (details withheld, D-023) | none (stays PARTIAL) |
| C2 | Row 10 evidence | wrong file in a citation; "no structured home" overstated | none (stays PARTIAL) |
| C3 | Row 13 request/auth text | authentication (details withheld, D-023) | none |
| C4 | Row 28 evidence and "Reusable service" | the "0 hits" grep used the wrong vocabulary; a customer referral program exists in the web code | none (stays MISSING for this endpoint) |
| C5 | Rows 5, 7, 8; sections 0.6, 5.4, CO-04, CO-08; section 1 inventory | an API-reachable return REQUEST and a return listing route were not inventoried | **recommend row 5 WEB_ONLY -> PARTIAL**; row 7 keeps WEB_ONLY with a cross-reference |
| C6 | Row 8 response text | top-level envelope message is wrong; super admin also accepted | none |
| C7 | Section 0 item 4, row 12 | "no mobile payment-initiation API" is overstated (Stripe PaymentSheet intent exists) | none (FL contract still unmet) |
| C8 | Row 3 "Reusable service", section 5.1 closing paragraph | cod / bank_transfer web writer is `PaymentService::getProductStatus`, not only the `PaymentController` one; both are transactional | none |
| C9 | CC-G / row 2 | money value handling (integrity; details withheld, D-023) | none |
| C10 | Rows 24-27 | PartialPayments is partly API-visible; "web-only" is too strong | none |
| C11 | Provenance / minor citations | see S3 | none |

If C5 is accepted the tally becomes `EXISTS_DIFFERENT_SHAPE` 5, `EXISTS_DIFFERENT_SEMANTICS` 1, `PARTIAL` 5, `MISSING` 17, `WEB_ONLY` 5, `UNKNOWN` 1 (= 34). This is a judgement against the file's own vocabulary ("PARTIAL: part of the capability exists, key elements missing"), flagged as such.

### S1. Corrections with evidence

**C1. `place-order` (integrity, availability).**
- Details withheld from the public repository (D-023); the passage covered the row 3 and section 5.1 text that is withheld above.
- Status impact: none (PARTIAL stands).

**C2. Row 10: the receipt handling is cited in the wrong file, and a structured "customer input" home exists conditionally. (CONFIRMED)**
- `PaymentController.php:2087-2100` contains no `payment_receipt` at all (`grep -n payment_receipt app/Http/Controllers/PaymentController.php` = 0 hits). The web-path receipt handling is in `app/Services/PaymentService.php` inside `PaymentService::getProductStatus` (`:2083`); `process()` routes `cod` and `bank_transfer` to that method (`PaymentService.php:315-318`). `BankTransferController.php:21-105` also handles `payment_receipt` but that is the SaaS PLAN purchase (`PlanOrder`), unrelated to storefront orders; do not cite it.
- Row 10 says the customer-input fields "have no structured home except payment_comment". Both API writers fire `event(new AddAdditionalFields($order, $request->all(), $store))` (`ApiController.php:3240`, `:7153`). When the `AdditionalFieldInCheckout` module is active and `enable_additional_field = 'on'`, its listener persists `custom_field[]` entries `{field_name, field_value, visible_option}` into `CheckoutAdditionalField` keyed by `product_order_id` (`packages/workdo/AdditionalFieldInCheckout/src/app/Listeners/AddAdditionalFieldsLis.php:22-40`, registered in `.../Providers/EventServiceProvider.php:22-23`). So a structured per-order key/value channel exists on the API path, conditional on module activation (UNKNOWN per store/plan). The `CheckoutAttachment` hook, by contrast, is called only by the web writer (`PaymentService.php:2658`) and is absent from `ApiController.php` (grep = 0), so "no receipt/attachment upload on the API path" is CONFIRMED.

**C3. Row 13: request/authentication text. (CONFIRMED)**
- Authentication and cart resolution (identity binding): details withheld from the public repository (D-023). The row 13 text above already reflects the correction.

**C4. Row 28 (referralAmountUri): status MISSING stands, but the evidence and reuse notes are wrong. (CONFIRMED)**
- Row 28 greps `referral|refer_and_earn|referal` and concludes "No customer referral/redeem program exists (only marketplace descriptions ... mention it)". That vocabulary misses the WorkDo module that implements exactly this idea under the name "affiliate". `ProductAffiliate` ships migrations (`packages/workdo/ProductAffiliate/src/database/migrations/2024_09_18_033247_create_affiliate_settings_table.php`, `..._033309_create_transaction_orders_table.php`, `..._033330_create_affiliate_transactions_table.php`, `..._033433_add_affiliate_code_to_customers_table.php`), and the core app consumes it: `Customer::$fillable` has `affiliate_code`, `used_affiliate_code` (`app/Models/Customer.php:52-53`); web registration issues a code and stores the referrer's code (`app/Http/Controllers/Customer/Auth/CustomerLoginController.php:591-597,655-657,708-723`); web order writers call `Utility::affiliateTransaction($order)` (`PaymentController.php:2725,3819`; `PaymentService.php:2945`), which records an `AffiliateTransaction` and adds a percentage commission to the referrer's `customers.commission_amount` (`app/Models/Utility.php:3461-3490`).
- What it is NOT: it is commission accrual for the referrer, not a checkout "redeem discount", and it has no API (`ApiController.php`, `Api/AuthController.php`, `routes/api.php` contain no `affiliate`; `packages/workdo/ProductAffiliate/src/routes/api.php` is a dead `auth:api` stub; the API `place_order`/`ordersave` never call `affiliateTransaction`). So `POST /api/v1/cart/get-referral-discount-redeem` is still unserved.
- Fix: row 28 "Reusable service" should list `ProductAffiliate` (`AffiliateSetting`, `AffiliateTransaction`, `Customer.affiliate_code/used_affiliate_code/commission_amount`, `Utility::affiliateTransaction`) as the nearest existing mechanism and the "Compatibility risks" sentence should say "a web-only affiliate (commission) program exists; there is no redeem-at-checkout discount and no API". CO-14 should reference it.

**C5. Rows 5-8 and the inventory: an API-reachable return REQUEST exists and `return-order-list` is not mentioned anywhere. (CONFIRMED)**
- `POST {slug}/return-order-list` (`routes/api.php:107`, `custom.auth`) -> `ApiController@return_order_list` (`ApiController.php:6225-6264`): lists the customer's orders with `delivered_status = 3 OR return_price > 0`, `paginate(10)`. `grep return-order-list|return_order_list` over the matrix = 0 hits.
- `POST {slug}/order-status-change {order_id, order_status:'return'}` (`routes/api.php:109`; `Order.php:594-607`) records a whole-order return REQUEST (`return_status = 1`, "Return request processing", shown by `order_detail` at `Order.php:375-378`); the merchant approves or rejects in the web admin (`routes/web.php:1266`, `OrderController::order_return_request`).
- The matrix mentions only `product-return` ("instant, amount-less") as "closest API" for row 5 and never mentions the `'return'` branch of `order-status-change`. So "WEB_ONLY" for row 5 is too strong: part of the capability (request a return of a delivered order, observe its state through `order_status_text`/`return-order-list`) is available on the API path. Missing elements stay missing (per-line, amount, reason, images, refund status history). **Recommended re-label: row 5 `WEB_ONLY` -> `PARTIAL`.** Row 6 stays WEB_ONLY. Row 7 stays WEB_ONLY for the app's per-line refund-result model (OrderRefund state Processing/Accept/Refunded/Cancel is web-only) but should cross-reference `return-order-list` and `order_status_text`. Add both routes to section 1 inventory (adjacent) and to CO-08.

**C6. Row 8 response text. (CONFIRMED)**
- `DashboardController@orderCancel` calls `$this->success(['message' => __('Order cancel Successfully.')])` with no second argument (`DashboardController.php:4787,4791`) and `$this->error(['message' => ...])` (`:4794,4797`), so the envelope `message` is the trait default (`'successfull'` / `'fail'`, `ApiResponser.php:26,54`) and the text sits only in `data.message`. The matrix writes `{status:1,message:'Order cancel Successfully.',data:{message}}`; correct to `{status:1,message:'successfull',data:{message:'Order cancel Successfully.'}}`. (`order_status_change` DOES pass the text in both places, `ApiController.php:6301,6303`.)
- `resolveChangeableOrder` also accepts `super admin` (`DashboardController.php:3938`), not only the assigned boy and the store owner. FL only reads the HTTP status, so no status impact.

**C7. Section 0 item 4 and row 12: "there is no mobile payment-initiation API" / "No API starts a hosted/gateway payment for a token client". (CONFIRMED, wording)**
- `POST {slug}/payment-sheet` (`routes/api.php:124`, `ApiController.php:6457-6488`) creates a Stripe `PaymentIntent` and returns `{clientSecret}` for Stripe's mobile PaymentSheet. That is a token-client payment initiation (Stripe only, non-enveloped `json_encode` string). It is not usable by the app (which expects `redirect_link`), so WEB_ONLY for `digitalPayment` stands, but the headline should say "no generic, order-bound mobile payment-initiation API; only a Stripe PaymentSheet intent helper exists".
- Independent corroboration of the route inventory: WorkDo's own API documentation `packages/workdo/Api/src/documentation/theme.json` (group `orders`) lists only request shapes for order-save / place-order / order-list / order-detail / order-status-change / product-return / order-cancel, i.e. no hidden wallet, refund, invoice or tracking API.

**C8. Web order writer naming (row 3 "Reusable service", section 5.1 last paragraph). (CONFIRMED)**
- The matrix names `PaymentController::processOrder -> getProductStatus (PaymentController.php:1117-2746)` as the web storefront writer. There are two web writers: `PaymentController::getProductStatus` (`PaymentController.php:1778-2745`, transaction `:2413-2598`) and `PaymentService::getProductStatus` (`PaymentService.php:2083`, `DB::beginTransaction()` at `:2651`, commit at `:2833`), and the latter is the one that runs for `cod` and `bank_transfer` (`PaymentService.php:315-318`) - the two types that matter most for an offline-first mobile checkout. Both use `decrementStockOrFail` with compensation (`PaymentService.php:118-190,2344,2369,2426`). Both classes exist and the cited methods exist; `PaymentController::processOrder` is at `:1117` as stated.

**C9. CC-G / row 2: money value handling (integrity).**
- Details withheld from the public repository (D-023); the passage covered the money-value finding summarised in CC-G and row 2. The one non-sensitive shape fact it carried (POS lines use the key `quantity` instead of `qty`) is now in CC-I.
- Status impact: none.

**C10. Rows 24-27: PartialPayments is partly API-visible. (CONFIRMED)**
- The matrix says the addon "is web-only". Its deposit logic is reachable from the API: `cart_list` computes `deposite_amount`/`pending_amount` when `$request['status'] == true` (`ApiController.php:826-840` via `PartialPaymentsController::ManageDeposit`, `PartialPaymentsController.php:538`), `payment_list` filters gateways to the deposit methods (`ApiController.php:2927-2937` via `PaymentList`, `PartialPaymentsController.php:681`), and `order_detail`/`order_status_change` call `ManageOrderStatusValue`/`ManageOrderStatus` (`Order.php:389-390,622-623`; both return early unless `auth()->user()` is a merchant on the default guard, `PartialPaymentsController.php:702-735`). The API order writers never create `OrderPartialPayments` rows (no reference in `ApiController.php`), and the only pay-the-balance entry is a web route (`packages/workdo/PartialPayments/src/routes/web.php:28`). The MISSING status of rows 24-27 stands; the wording should be "web-only for paying the balance; deposit amounts are computable via cart-list but no API order is ever split".

### S2. Claims I tried to refute and could not (CONFIRMED against code)

| Row / block | Claim re-checked | Evidence |
|---|---|---|
| all SS rows | every customer route is `POST /api/{slug}/<action>` with `custom.auth` + `APILog` | `routes/api.php:87-90,103-110,124,129-130`; `bootstrap/app.php:10` (API prefix); no `{slug}/login` since `f33e8525` (`git show f33e8525 -- routes/api.php`) |
| CC-B | 401 on missing/bad/expired token; customer logged into guard `customers` only | `CustomAuth.php:51-86`; `config/auth.php:17,40,44,48` (all three guards are `session` drivers; default guard `web`) |
| CC-D | business errors are HTTP 200 `{status:0,message:'fail',data}`; success default message `'successfull'` | `ApiResponser.php:26-67` (`$code = 200` default for `error()`) |
| 1 | order-list: `store_id` filter, fixed `paginate(10)`, no orderBy, columns `id,order_date,delivery_date,product_order_id,date,amount,delivery_id,delivered_status,return_status,reward_points` + appends; `amount` is `CAST(final_price AS DOUBLE)` (numeric, not a string); unknown customer -> HTTP 401 | `ApiController.php:6184-6223`; `Order.php:86-94,131-150` |
| 2, 4, 9, 16 | order-detail: one object, not a line array; `order_status` int + `order_status_text`; only `delivery_date`/`return_date` of the stored dates returned; `is_review` hard-coded 0; `return_status_message` has no column or accessor; error path puts a STRING in `data` | `ApiController.php:6266-6289`; `Order.php:279-531` (esp. `:340,365-395,527-531`); `2024_01_23_061635_create_orders_table.php:15-44` |
| 3 | place-order required fields, `'Cart is empty.'`, validation message `'fail'`, return `{order_id, slug}`, 14 billing keys; integrity aspects: withheld (D-023) | `ApiController.php:2944-3453` (`:2994,3291-3307,3453`) |
| 3 / 5.1 | order-save: required fields and the 14 mandatory billing keys; integrity aspects: withheld (D-023) | `ApiController.php:6734-7291` |
| CC-J | payment-status resolution and verification (payment integrity): details withheld from the public repository (D-023) | withheld (D-023) |
| CC-K, 11, 18, 33, 34 | no customer wallet: grep `customer_?wallet\|wallet_balance\|user_wallet` over `app packages routes database config` = 0; the only `wallet` hits in packages are the Paytm gateway; merchant `StoreWallet*` tables exist only as `database/migrations/_gate_f_pending/*.draft`; `OrderObserver::created/updated` -> `OrderFinancialService`; observer registered at `AppServiceProvider.php:30` | `OrderObserver.php:13-42`; `database/migrations/_gate_f_pending/README.md` |
| 12, 13 | `payment_list`: 52 entries (indices 0..51); Paymera absent; COD (index 0) only for non-digital carts; entry 1 `bank_transfer` `{status,name_string,name,image,detail}`; name/name_string swapped on entry 2 | `ApiController.php:1870-2940` (counted by script over that range) |
| 12 | web `processOrder` is session + CSRF, accepts guests, 52 valid payment types | `routes/customer.php:172`; `PaymentController.php:1117-1181,1374-1385` |
| 8 | `order-status-change cancel` -> `delivered_status 2`, `payment_status 'Unpaid'` | `Order.php:533-635` |
| 29, 30 | `delivery_list` returns the first zone's `shipping_methods` only; `delivery_charge` needs `method_id,country_id,state_id` | `ApiController.php:4981-5095`; `ShippingMethod.php` fillable; `ShippingZone.php:17-26` |
| 14, 15 | no delivery-man review anywhere (grep `deliveryman_?review\|delivery_?boy_?review\|DeliveryBoyReview\|delivery_rating` = 0; `delivery_boys` has no rating columns) | `2023_12_26_112245_create_delivery_boys_table.php:15-25` |
| 17 | web `order_track` is a storefront route rendering a Blade view | `routes/customer.php:85`; `HomeController.php:854-877` |
| 19 | no re-order feature (the grep hits for "reorder" are the case-insensitive substring of `PreOrder`) | `RecentOrders` module has no such route |
| 20 | web download is an e-mail, only when `delivered_status == 1`, returns nothing otherwise; `DigitalProduct/routes/api.php` is a dead `auth:api` stub | `AccountProfileController.php:834-899`; `routes/customer.php:330` |
| 23 | `order-receipt/{id}` is declared inside the `['auth','xss','setlocate','verified']` group that closes at `routes/web.php:1278`; `OrderController::order_receipt` renders a Blade view; `PDFVouchers` is coupon PDFs, not invoices | `routes/web.php:400,1265,1278`; `OrderController.php:630-645` |
| 5, 6 | refund web routes sit inside the `EnsureCustomerAuthenticated` group (`routes/customer.php:305-333`), which answers AJAX with 403 JSON; reasons are the fixed `OrderRefund::RefundReason()` list (`OrderRefund.php:27-38`) | `EnsureCustomerAuthenticated.php:49-60` |
| 24-27 | the PartialPayments pay-the-balance entry is a web route (`PartialPayments/src/routes/web.php:27-28`); `customerpayment` exists (`PartialPaymentsController.php:737`) | grep |
| Flutter side | all 34 constants, their verbs and paths, and the request fields of rows 3, 10, 11, 12, 13, 28, 29, 30, 31 (`checkout_repository.dart:19-192`, `shipping_repository.dart:15-54`, `order_repository.dart:15-49`, `order_details_repository.dart:21-216`, `refund_repository.dart:23-63`, `wallet_repository.dart:42-83`, `review_repository.dart:108-120`); scope count 27 + 7 = 34 (grep of the five path prefixes returns exactly 27, plus the 4 shipping, 2 wallet and 1 referral constants); `.toDouble()` crash sites (`order_model.dart:158,168,173,200`, `order_details_model.dart:137-140`, `wallet_transaction_model.dart:122-125`); success = `statusCode == 200` with root-level `order_ids`/`new_user` (`checkout_controller.dart:~225-262`); 401 clears session (`api_error_handler.dart:51-60`) | `lib/` files as cited in the claim |
| Reusable services | every named class/method exists: `Order`, `OrderBillingDetail`, `OrderCouponDetail`, `OrderTaxDetail`, `UserCoupon`, `OrderRefund`, `OrderRefundSetting`, `OrderNote`, `DeliveryBoy`, `StoreWallet`, `StoreWalletTransaction`, `ShippingZone`, `ShippingMethod`, `ProductStockService::{decrement,restore}{Product,Variant}Stock` (`:84,166,231,242`), `RefundIntegrityService::{resolveRefundStatus,cappedRefundAmount}` (`:118,170`), `PaymentVerificationService`, `OrderFinancialService`, `OrderObserver`, `OrderTotalReconciler`, `PaymentSettingController::getPaymentGateways` (starts at `:175`, not `:179`), `Utility::payment_data` (`Utility.php:1176`), `CartController::{get_shipping_method,get_shipping_data}` (`:398,558`), `ProdcutMail`, `AddRewardClubPoint` event | file listings and `grep -n "function"` |

### S3. Minor citation and provenance fixes

1. **Flutter pin vs working tree.** The header pins Flutter `@ 9b4206c`, but `api_error_handler.dart:34-98` and `:51-61` match the current working tree (`503d8a1`), where a 6-line `transformTimeout` case was added at `:28-33`. Behaviour (401 -> `clearSharedData()`) is identical in both. Re-pin the header to `503d8a1` or say "line numbers as of the working tree".
2. `Utility::paymentWebhook($order)` in `place_order` is at `ApiController.php:3252`, not inside the `:3372-3449` block cited for notifications (section 5.1 "Notifications" cell).
3. `PaymentSettingController::getPaymentGateways` starts at `:175`.
4. Status text spellings: `order_detail` says `Comfirmed` (`Order.php:367`) but the appended `delivered_status_string` on `order-list` rows says `Confirmed` (`Order.php:139`); the same status has two spellings in the two endpoints (section 5.2 lists only the first).
5. Line-shape in CC-I is the OUTPUT of `order_detail`; the STORED `product_json` for API orders is the `cart_list` row (adds `cart_id, cart_created, per_product_discount_price, discount_price, shipping_price, apply_conditions`, `ApiController.php:657-706`).

### S4. Supplementary findings (not in the matrix; INFERRED unless marked) for the gap register

- Supplementary findings (input validation, authorization, integrity): details withheld from the public repository (D-023).

### S5. Not established by this review

- Production values of per-store plan and settings flags, and the PHP runtime version used in production.
- Module activation (`module_is_active(...)`) for AdditionalFieldInCheckout, PartialPayments, ProductAffiliate, DigitalProduct, PreOrder per plan.
- Nothing was executed against repo B beyond the standalone PHP language snippets described above; Sanctum token validation, 405/500 outcomes and Eloquent coercions remain read-not-run, as in the original file.
- `git fetch` was not run (read-only constraint); drift after `1eebc721` is unchecked here as in the original.
