# Store Syria customer/storefront mobile API surface and auth — domain read `api_surface_auth`

Repo B: `/home/user/syriastore98` @ `1eebc721463c85aaf527ff7f669371e9fa1d050f` (read-only; nothing executed, no vendor/).
Written 2026-10-20 by the `api_surface_auth` domain reader. All `path:line` cites are relative to the repo root at that commit.

Evidence labels used throughout:
- **CONFIRMED** = read in code at 1eebc721 (file:line given).
- **DOC** = stated by the WorkDo API documentation JSON (`packages/workdo/Api/src/documentation/theme.json` / `admin.json`), which is vendor sample data, NOT this fork's behaviour unless also CONFIRMED.
- **INFERRED** = deduced (usually Laravel 11 / Sanctum 4 framework semantics; vendor/ is not installed so framework code could not be read here).
- **UNKNOWN** = could not be established from the repo.

---

## 0. Headline findings

1. **There is no customer login endpoint on the API.** `routes/api.php` at 1eebc721 declares `{slug}/register` (:46) and three `forgot-password-*` routes (:50-52) but **no `{slug}/login`**. `AuthController::login()` still exists (`app/Http/Controllers/Api/AuthController.php:137-211`) but nothing routes to it. CONFIRMED. History: `git show 3c39c160:routes/api.php` line 43 had `Route::post('{slug}/login', [AuthController::class, 'login'])->middleware(['APILog']);`; it was deleted in commit `f33e8525` (2026-10-11, "Update: Controllers, DataTables and Helper adjustments on server") — `git show f33e8525 -- routes/api.php` shows `-Route::post('{slug}/login', ...)`. The vendor docs still document `POST /api/:store_slug/login` (theme.json `authentication.customer-login`). A customer mobile app can therefore only obtain a bearer token by **registering** (`/register` returns a token) or by the forgot-password OTP flow (which also returns a token). Whether the removal was deliberate is UNKNOWN (no commit message detail, no doc entry found).
2. **Every "guest" variant still requires a bearer token.** All `*-guest` routes carry `custom.auth` (e.g. `routes/api.php:61,64,66,73,77,80,83,85,105,118,120`), and `custom.auth` now returns 401 when no bearer is present (`app/Http/Middleware/CustomAuth.php:56-58`). The only anonymous customer endpoints are `{slug}/register`, `{slug}/forgot-password-send-otp|verify-otp|save` and `{slug}/` (base_url) (`routes/api.php:46,50-53`). CONFIRMED. What "guest" means in controller logic: see §4.
3. **Authorization:** details withheld from the public repository (D-023).
4. **Token model = Laravel Sanctum personal access tokens, custom-verified.** Issued with `$user->createToken('auth_token')->plainTextToken` (`AuthController.php:127, 207, 369`; admin: `Api/DashboardController.php:687`), wire format `Authorization: Bearer {id}|{secret}` (`CustomAuth.php:38-43` docblock). Verified by `PersonalAccessToken::findToken()` + `expires_at` check + `last_used_at` write (`CustomAuth.php:60-88`). Session/token lifetime configuration: details withheld from the public repository (D-023).
5. **Response envelope is `{status, message, data}` with HTTP 200 for almost everything, including business errors.** `app/Traits/ApiResponser.php:26-67`. Only "Unauthenticated" paths send 401. Every `success()` also emits a top-level `max_price` key (bug: `isset($max_price)` is always true because the default is `0`, :39-42) and a `count` key when a cart/wishlist count is passed. CONFIRMED.
6. **No API versioning and no locale negotiation.** Paths are `/api/{slug}/<action>` (`RouteServiceProvider.php:60-63`; `bootstrap/app.php:8-14`). Nothing in the API path calls `App::setLocale` (grep over `app/Http/Controllers/Api/*`, `app/Http/Middleware/*`: only `SetLocate` (web group only, `bootstrap/app.php:36`), `ThemeLanguage`, `ViewServiceProvider`). `__()` therefore renders in `config('app.locale')` = `APP_LOCALE` env, default `en` (`config/app.php:81`). CONFIRMED by absence. Store resolution is `getStore($slug)`, a lookup of `stores.slug` (`app/Helper/helper.php:2406-2409`).
7. **Rate limiting:** throttling is configured (availability); HTTP 429 on exceed, which a client must handle with back-off. Limits, key composition and per-route assignment: details withheld from the public repository (D-023). CONFIRMED.
8. **Logging:** `APILog`/`AdminApiLog` are pass-through request-logging middlewares (`app/Http/Middleware/APILog.php`, `AdminApiLog.php`). Logging/privacy details: withheld from the public repository (D-023).
9. **Pagination** is Laravel `paginate(N)` with N hard-coded per endpoint (10 for lists, 6 for bestseller/home-category, 1000 for address-list) and `page` taken from the request; response `data` is the standard LengthAwarePaginator object (`current_page, data[], first_page_url, from, last_page, last_page_url, links[], next_page_url, path, per_page, prev_page_url, to, total`). CONFIRMED (`ApiController.php:4502, 4562, 5486, 5594, 1861, 6217…`; shape DOC-confirmed in theme.json samples).
10. **Authentication / authorization:** details withheld from the public repository (D-023).

---

## 1. Transport conventions

| Aspect | Finding | Evidence |
|---|---|---|
| Base path | `/api/{slug}/<action>`; `{slug}` is `stores.slug`. The `api` group is registered with prefix `api` in `app/Providers/RouteServiceProvider.php:60-63` **and** `routes/api.php` is also given to `withRouting(api: …)` in `bootstrap/app.php:8-14`. Whether this double registration duplicates every route (harmless, first match wins) is INFERRED/UNKNOWN — not executed. | CONFIRMED (both files) |
| HTTP verb | Every customer route is `POST`, including pure reads (`category`, `country-list`, `landingpage`…). | CONFIRMED `routes/api.php:46-131, 408` |
| Versioning | None. No `/v1/`. | CONFIRMED |
| Store resolution | `getStore($slug)` → `Store::where('slug', …)->first()`; controllers return `{"status":0,"message":"Store not found.","data":{"message":"Store not found."}}` HTTP 200 when null. Handling of an unknown slug is not uniform across handlers (input validation / availability): details withheld from the public repository (D-023). | CONFIRMED |
| Slug ambiguity | Route declaration order matters (Laravel first-match) where `{slug}/…` and `admin/…` declarations overlap (configuration): details withheld from the public repository (D-023). | INFERRED (Laravel first-match) |
| Content type | Controllers read `$request->…`; JSON or form bodies both work. `billing_info` may be a JSON **string** or an array (`ApiController.php:226, 3001`). `image` on `update-user-image` is a multipart file (`:5909-5914`). | CONFIRMED |
| Locale | No `Accept-Language`/`lang` handling on the API; messages come from `__()` under `APP_LOCALE`. The `theme_id` field the docs send on every request is read by **no** handler (grep `theme_id` in ApiController: only `$store->theme_id` at :4909 and :4938, never `$request->theme_id`; 0 hits in AuthController). | CONFIRMED by grep |
| CORS | No `config/cors.php` in the repo (`ls config \| grep cors` empty) → Laravel 11 framework defaults apply. Irrelevant to native mobile. | INFERRED |
| CSRF | API group has no CSRF (Laravel default). | INFERRED |
| Logging | `APILog` on every customer route; `AdminApiLog` on admin routes (§0.8). Logging/privacy details: withheld from the public repository (D-023). | CONFIRMED |
| Rate limit | Throttling is configured (availability); HTTP 429 on exceed (framework). Limits, key composition and per-route assignment: details withheld from the public repository (D-023). | CONFIRMED |

---

## 2. Response envelope — `App\Traits\ApiResponser` (CONFIRMED, quoted)

`app/Traits/ApiResponser.php:26-67`:

```php
protected function success($data = [], $message = "successfull", int $code = 200, $count_data = '', $max_price = 0)
{
    $res_array = ['status' => 1, 'message' => $message, 'data' => $data];
    if($count_data != '') { $count_data_ARRAY['count'] = $count_data; $res_array = array_merge($count_data_ARRAY, $res_array); }
    if(isset($max_price)) { $count_data_ARRAY['max_price'] = $max_price; $res_array = array_merge($count_data_ARRAY, $res_array); }
    return response()->json($res_array, $code);
}

protected function error($data = [], $message = 'fail', int $code = 200, $status = 0 , $count_data = '')
{
    $res_array = ['status' => $status, 'message' => $message, 'data' => $data];
    if($count_data != '') { $count_data_ARRAY['count'] = $count_data; $res_array = array_merge($count_data_ARRAY, $res_array); }
    return response()->json($res_array, $code);
}
```

Resulting wire shapes:

- Success: `{"count"?: int, "max_price": number, "status": 1, "message": "...", "data": <array|object|paginator>}` — HTTP 200. `max_price` is always present on success (default `0`; real value only from `category-list`, `ApiController.php:4486`). `count` is the caller's **cart item count** on catalogue/cart endpoints (`:4565, :4712, :5495, :5606, :1539, :1833, :6690`) or wishlist count.
- Error: `{"count"?: int, "status": 0, "message": "...", "data": {"message": "..."}}` — HTTP **200** unless the handler passes 401. Validation failures: `data.message` = first validator message, HTTP 200 (e.g. `:192-198`). Some handlers call `error([...])` with no message, yielding `"message":"fail"` (`:93-96, 1853-1855, 2977-2979, 3517-3519, 6466`).
- 401 paths: `CustomAuth::unauthenticated()` → `{"status":0,"message":"Unauthenticated.","data":{"message":"Unauthenticated."}}` HTTP 401 (`CustomAuth.php:98-105`); controllers' "customer not found" also 401 (`ApiController.php:190, 915, 1567, 1732 (wishlist, message differs), 1823, 1859, 2983, 3523, 4415, 5028, 5273, 5323, 5387, 5788, 5907, 5956, 6211, 6251, 6762, 7320`; `AuthController.php:242`).
- Non-envelope outliers: `payment_sheet` returns a bare JSON **string** `json_encode(['clientSecret'=>…])` (not a JsonResponse) or echoes `{"error":…}` with `http_response_code(500)` (`ApiController.php:6479-6487`); `order_detail` on failure passes a string as `data` (`:6285` → `"data":"<message>"`).
- Note the `ApiResponser` default success message is the misspelt `"successfull"` (`:26`), visible on `address-list`, `payment-list`, `place-order`, `add-address`.

---

## 3. Authentication and tokens

### 3.1 Issuance (CONFIRMED)
- Model: `App\Models\Customer` uses `Laravel\Sanctum\HasApiTokens` (`app/Models/Customer.php:13, 21`), guard `customers` (`:23`; `config/auth.php:43-45, 75-77, 116-117`). Merchants (`User`) and `DeliveryBoy` also mint Sanctum tokens via `Api/DashboardController::login` (:651-691) and `deliveryLogin` (:4289).
- `register` → `auth('customers')->login($user); $token = $user->createToken('auth_token')->plainTextToken;` and returns the full `Customer` row `toArray()` plus `token`, `token_type: "Bearer"`, `image` (`AuthController.php:126-134`).
- `login` (unrouted) → `$user->tokens()->delete(); createToken('auth_token')` → single active token per customer (`:205-209`).
- `forgot_password_verify_otp` → after OTP match, mints a token and returns it (`:332-373`); authentication details withheld from the public repository (D-023).
- `logout` → deletes all tokens of the signed-in customer (`:239`).
- Sanctum config: `database/migrations/2019_12_14_000001_create_personal_access_tokens_table.php` present; `composer.json:34` `laravel/sanctum: ^4.0`. Token lifetime and ability configuration (session): details withheld from the public repository (D-023).

### 3.2 Verification — `custom.auth` = `App\Http\Middleware\CustomAuth` (CONFIRMED, `bootstrap/app.php:23` alias)
`CustomAuth.php:47-91`:
1. `$bearer = $request->bearerToken()`; missing → 401 envelope (:51-58).
2. `PersonalAccessToken::findToken($bearer)` (Sanctum: split on `|`, find by id, `hash_equals(sha256)`) ; null → 401 (:60-64).
3. `expires_at` in the past → 401 (:66-68).
4. `$tokenable` null → 401 (:70-74).
5. Principal resolution and guard selection (authorization): details withheld from the public repository (D-023).
6. `last_used_at` written (:88).
Tests pinning this: `tests/Feature/Security/CustomAuthMiddlewareTest.php:46-257` (no-header, wrong-secret and expired-token rejection, and further cases) — CONFIRMED test names exist; not run here.

### 3.3 Login-adjacent flows (CONFIRMED)
| Flow | Route | Behaviour | Notes |
|---|---|---|---|
| Register | `POST {slug}/register` (`routes/api.php:46`, APILog only) | `register_type` defaults to `email`; email path validates `email required\|unique:customers,email`, then `password required\|min:6`, `mobile required` (`AuthController.php:31-53, 91-102`). Social register types (`google`/`apple`/`facebook`) are accepted; authentication details withheld from the public repository (D-023). Saves `firebase_token` from `token`, `device_type`, `created_by = store.created_by`, `store_id` (`:79-89`). Returns token. | `unique:customers,email` is global, not per store, so one email cannot register in two stores. |
| Login | **not routed** (see §0.1) | `AuthController::login` (:137-211): password and social paths, updates `firebase_token`, returns profile + default `DeliveryAddress` fields + token. Authentication details withheld from the public repository (D-023). | Web storefront login remains at `routes/customer.php:101-104` (session). |
| Forgot pwd 1 | `POST {slug}/forgot-password-send-otp` (:50) | Finds `Customer` by email, refuses social accounts, stores an OTP + timestamp, mails via the **store's** SMTP settings (`AuthController.php:246-295`). | — |
| Forgot pwd 2 | `POST {slug}/forgot-password-verify-otp` (:51) | 10-minute window, then returns profile + **token** (`:297-374`). Authentication details withheld from the public repository (D-023). | — |
| Forgot pwd 3 | `POST {slug}/forgot-password-save` (:52) | Password-reset step (`:376-410`); its semantics differ from the app's reset step (`docs/integration/API-CONTRACT-MATRIX.md`, Authentication and identity, row 12, `EXISTS_DIFFERENT_SEMANTICS`). Authentication details withheld from the public repository (D-023). | — |
| Logout | `POST {slug}/logout` (:54, custom.auth) | §3.1. | Docs call it `/logOut` (theme.json) — actual path is lowercase `logout`. |

### 3.4 Admin/merchant & courier login (for contrast; CONFIRMED)
- `POST /api/adminlogin` and `POST /api/admin/adminlogin` → `DashboardController::login` (`routes/api.php:47-48, 134`; `DashboardController.php:651-691`): `email required|email`, `password`, `Auth::attempt` on `web` guard, revokes prior tokens, returns `{id,name,email,image,mobile,current_store,token,token_type}`.
- `POST /api/admin/adminlogout` → `logouto` verifies `{id}|{secret}` itself with `hash_equals` then deletes that one token (`:697-745`); now also behind `custom.auth` (`routes/api.php:156-157`).
- `POST /api/admin/delivery-login` → `deliveryLogin` (`:4289`).

---

## 4. Guest handling — what `-guest` really means (CONFIRMED)

- Route level: every `-guest` route has `custom.auth` → **requires a valid bearer**. There is no cookie/session guest cart on the API; `Cart::cart_list_cookie()` (`app/Models/Cart.php:193-205`) is only reached from `payment_list` (`ApiController.php:1879-1881`) and `apply_coupon` (`:3621-3623`) when `auth('customers')->guest()`, since a missing bearer never reaches the controller.
- Handler level, the `-guest` twins differ only by (a) not computing the cart `count` and (b) `product_detail_guest` using a lighter variant shape (`:4718-4802` vs `:4597-4716`). `search-guest`, `featured-products-guest`, `place-order-guest`, `recent-product-guest`, `releted-product-guest` point at the **same** method as the non-guest route (`routes/api.php:61, 85, 105, 118, 120`).
- Identity fallback (the "guest" mechanism in controller logic): authorization details and the code excerpt are withheld from the public repository (D-023).
- `place_order`/`place-order-guest` (`:2944-3457`) and `ordersave` (`:6734-7291`) create orders; authorization details withheld from the public repository (D-023).
- Consequence for the Flutter customer app: a "browse before login" experience is **not** possible against this surface without a token. INFERRED options (not recommendations): register-on-first-launch, or a server change adding token-free guest routes.

---

## 5. Route catalogue — customer/storefront surface (`routes/api.php`)

Legend: MW = authentication and logging middleware in declaration order (rate-limit middleware is not listed, see §0.7). "Req" fields are validator-`required` or hard-required by code; "Opt" are read if present. The request fields are listed where a handler reads them. Per-endpoint authorization and input-handling notes are not recorded in this public file for any row (D-023); an empty Notes cell implies nothing, and findings tracked by ID elsewhere (for example SEC-22, input validation) are deliberately not mapped to individual rows. `$store` = resolved from `{slug}` via `getStore()` unless noted. All paths are prefixed `/api/`. Response column describes the `data` member; the envelope of §2 wraps it. `(P)` = LengthAwarePaginator object. Lines cite `app/Http/Controllers/Api/ApiController.php` unless prefixed `Auth:` (`AuthController.php`) or `Dash:` (`DashboardController.php`).

### 5.1 Auth & bootstrap

| # | Method | Path | Handler | MW (route line) | Purpose | Request fields | Response `data` | Notes |
|---|---|---|---|---|---|---|---|---|
| 1 | POST | `{slug}/register` | `AuthController@register` | `APILog` (:46) | Create customer, issue token | Req (email type): `email`, `password`(min 6), `mobile`; Opt: `first_name`, `last_name`, `token` (FCM), `device_type`, `register_type` ∈ email\|google\|apple\|facebook, `google_id`/`apple_id`/`facebook_id` (required for the matching type), `mobile` | Full `customers` row + `token`, `token_type:"Bearer"`, `image` (`Auth:131-134`) | `created_by`, `store_id` set from store. |
| 2 | POST | `{slug}/forgot-password-send-otp` | `AuthController@forgot_password_send_otp` | `APILog` (:50) | Email OTP | `email` | `{message, infomation}` | Uses store SMTP settings (`Auth:268-282`). |
| 3 | POST | `{slug}/forgot-password-verify-otp` | `AuthController@forgot_password_verify_otp` | `APILog` (:51) | Verify OTP, issue token | `email`, `otp` | `{id, first_name, last_name, image, name, email, mobile, company_name, country_id, state_id, city, address, postcode, token, token_type, message}` (`Auth:355-373`) | |
| 4 | POST | `{slug}/forgot-password-save` | `AuthController@forgot_password_save` | `APILog` (:52) | Password-reset step | See `docs/integration/API-CONTRACT-MATRIX.md` (Authentication and identity, row 12) | `{message}` | Semantics differ from the app's reset step (`EXISTS_DIFFERENT_SEMANTICS`). |
| 5 | POST | `{slug}/` | `ApiController@base_url` | `APILog` (:53) | Discover URLs | — | `{base_url: url('/api/'.slug), image_url: <prefix before 'themes' of get_file('themes')>, payment_url: url('/')}` (:4443-4449) | Anonymous. |
| 6 | POST | `{slug}/logout` | `AuthController@logout` | `custom.auth, APILog` (:54) | Sign out (token revocation) | Opt `customer_id` | `{message, logout: <deleted count>}` | Docs say `/logOut`. |
| 7 | POST | `{slug}/currency` | `ApiController@currency` | `custom.auth, APILog` (:408) | Store currency | Opt `store_id` (ignored when store resolves) | `{currency: "$", currency_name: "USD"}` from `Utility::GetValByName('CURRENCY'/'CURRENCY_NAME', store)` (:4451-4463) | |

### 5.2 Home / theme / navigation

| # | Method | Path | Handler | MW | Purpose | Request fields | Response `data` | Notes |
|---|---|---|---|---|---|---|---|---|
| 8 | POST | `{slug}/landingpage` | `landingpage` | `custom.auth, APILog` (:56) | Home JSON | Opt `limit` (reviews, default 10) | `{them_json: <AppSetting page 'main' theme_json_api, or theme homepage.json defaults keyed section_slug→field_slug>, loyality_section: 'on'\|'off', reviews: Testimonial[] with UserData{id,profile_image,name}, ProductData{id,name,cover_image_path}}`; envelope `count` = cart count (:4881-4923) | Error `Theme not found.` |
| 9 | POST | `{slug}/product_banner` | `product_banner` | same (:57) | Product page banner | — | `{them_json: {...}}` from AppSetting `product_banner` or theme/global `product-banner.json` (:4925-4961) | Path uses underscore. |
| 10 | POST | `{slug}/navigation` | `navigation` | same (:111) | Flat nav | — | `[{image, icon_img_path, name, id, sub_category: []}]` (:6323-6347) | sub_category always empty. |
| 11 | POST | `{slug}/extra-url` | `extra_url` | same (:113) | Footer/social links | — | `{terms, contact_us, return_policy, insta, youtube, messanger, twitter}` — the last four are **hard-coded WorkDo/Rajodiya URLs** (:6390-6396) | White-label blocker on the server side. |
| 12 | POST | `{slug}/loyality-program-json` | `loyality_program_json` | same (:114) | Loyalty copy + points | — | `{<section_slug>: {<field_slug>: text}, point: "0.00", reward_history: (P) orders}` (:6400-6445) | Uses token customer when present. |
| 13 | POST | `{slug}/loyality-reward` | `loyality_reward` | same (:115) | Points total | `user_id` | `{point: "n.nn"}` (:6447-6455) | |
| 14 | POST | `{slug}/subscribe` | `subscribe` | same (:126) | Newsletter | Req `email` (unique:newsletters) | `{message}` (:6631-6664) | |

### 5.3 Categories

| # | Path | Handler | MW line | Request | Response `data` | Notes |
|---|---|---|---|---|---|---|
| 15 | `{slug}/category` | `category` | :58 | — | `Category[]` (all columns + `product_count`) (:4963-4979) | |
| 16 | `{slug}/category-list` | `main_category` | :59 | — | `Category[]` desc by id; envelope `max_price` = max product/variant price (:4465-4490) | Only producer of a real `max_price`. Message "Tag list get successfully." |
| 17 | `{slug}/home-category` | `home_category` | :81 | — | (P, 6/page) categories with `children` (id,name,image_path,icon_path,parent_id) + aliases `category_id`, `image`; envelope `count` (:5582-5610) | |
| 18 | `{slug}/tranding-category` | `tranding_category` | :78 | — | `Category[]` where trending=1, max 4 (:5524-5538) | |
| 19 | `{slug}/sub-category` / `-guest` | `sub_category` / `sub_category_guest` | :82/:83 | `category_id` | `{product: (P)\|[], subcategory: Category[] prepended with synthetic "All Products" (id 0) and "Trending Products" (id 'trending')}` (:5612-5671, :5673-5734) | If `category_id` unknown → products of that id paginated instead. |
| 20 | `{slug}/featured-products` / `-guest` | `featured_products` (both) | :84/:85 | — | **`Category[]` limit 3** (not products) (:860-885) | Misnamed. |

### 5.4 Products & search

| # | Path | Handler | MW line | Request | Response `data` | Notes |
|---|---|---|---|---|---|---|
| 21 | `{slug}/search` / `search-guest` | `search` (both) | :60/:61 | `type` ∈ `product_search` (needs `name`) \| `product_filter`; Opt `name`, `tag` (csv category ids), `rating` (int), `min_price`+`max_price` | (P, 10) `Product` rows (:4492-4541) | If `type` is neither value → error "Product not found." |
| 22 | `{slug}/categorys-product` / `-guest` | `categorys_product` / `_guest` | :63/:64 | Opt `category_id` | (P, 10) Product with explicit select list (:4556, :4580); envelope `count` on non-guest | |
| 23 | `{slug}/product-detail` / `-guest` | `product_detail` / `_guest` | :65/:66 | `id` | `{product_info: Product, product_image: ProductImage[], product_Review: [{product_image,title,sub_title,rating,review,user_image,user_name,…}], variant: [{variant_name, variant_list_data:[{id,name}]}] (guest: [{name,type,value}]), releted_products: Product[] (≤20), product_instruction}` (:4597-4716, :4718-4802) | `$option` undefined when attribute loop is empty (:4694) — potential notice. |
| 24 | `{slug}/variant-list` | `variant_list` | :131 | Req `product_id`, `variant` (string `"[{KG: 1}]"`/csv of `name:value` pairs, or array), `quantity`, `customer_id` | `{variant_id?, message?, price, sale_price, currency_name, currency, product_stock, stock_order_status, description}` (:7293-7442) | |
| 25 | `{slug}/check-variant-stock` | `check_variant_stock` | :86 | Req `product_id`, `variant_sku` | `{id, variant, stock, original_price, discount_price, final_price}` (:5735-5770) | |
| 26 | `{slug}/bestseller` / `-guest` | `bestseller` / `_guest` | :76/:77 | Opt `category_id` | (P, **6**) Product where product_type null (:5472-5522) | |
| 27 | `{slug}/tranding-category-product` / `-guest` | `tranding_category_product` / `_guest` | :79/:80 | Opt `main_category_id` | (P, 10) Product trending=1 (:5540-5580) | |
| 28 | `{slug}/recent-product` / `-guest` | `recent_product` (both) | :117/:118 | — | (P, 10) newest products (:6539-6554) | |
| 29 | `{slug}/releted-product` / `-guest` | `releted_product` (both) | :119/:120 | Req `product_id` | (P, 10) same-category products (:6556-6590) | |
| 30 | `{slug}/random-product` | `random_product` | :122 | — | — | **Method does not exist** in `ApiController` (not in method list) → runtime error (HTTP 500) when called. CONFIRMED by grep. |
| 31 | `{slug}/discount-products` | `discountProducts` | :127 | — | (P, 10) products whose **id ∈ FlashSale ids** (:6681-6687 uses `pluck('id')` of flash_sales, not product ids — likely bug) | |
| 32 | `{slug}/product-rating` | `product_rating` | :67 | Req `id` (product), `user_id`, `rating_no`, `title`, `description` | `{message}` (:4804-4861) | One review per user/product. |
| 33 | `{slug}/add-review` | `add_review` | :128 | Req `category_id`, `product_id`, `rating_no`, `title`, `description`, `status` | `{message}` (:6696-6732) | |
| 34 | `{slug}/random_review` | `random_review` | :68 | Opt `limit` (10) | `Testimonial[]` (:4872) | |
| 35 | `{slug}/notify_user` | `notify_user` | :116 | Req `user_id`, `product_id` | `{point: "User notify successfully."}` (:6490-6537) | Back-in-stock notify. |

### 5.5 Cart & wishlist

| # | Path | Handler | MW line | Request | Response `data` | Notes |
|---|---|---|---|---|---|---|
| 36 | `{slug}/add-cart` | `addtocart` | :69 | Req `product_id`, `qty`, `customer_id`; Opt `variant_id`, `attribute_id`, `size_data`, `order_type` | `{message, count}`; envelope `count` (:887-1543) | Stock/threshold checks. |
| 37 | `{slug}/cart-qty` | `cart_qty` | :70 | Req `customer_id`, `product_id`, `variant_id`, `quantity_type` ∈ increase\|decrease\|remove | `{message}`; envelope `count` (:1545-1705) | |
| 38 | `{slug}/cart-list` | `cart_list` | :71 | `customer_id`; Opt `billing_info` (JSON string or object with `delivery_country`,`delivery_state`,`delivery_city`) or `countryId`/`stateId`/`cityId`, `shipping_final_price`, `coupon_code`, `status` (PartialPayments), `order_type` (PreOrder) | `{product_list: [{cart_id, cart_created, product_id, image, name, orignal_price, total_orignal_price, per_product_discount_price, discount_price, final_price, qty, variant_id, variant_name, return: 0, shipping_price, sale_price?, apply_conditions?, qty_json?}], product_discount_price, sub_total, coupon_info: {coupon_id, coupon_name, coupon_code, coupon_discount_type, coupon_discount_number, coupon_discount_amount, coupon_final_amount}, tax_price, total_tax_price, tax_id, tax_rate, tax_type: 'Percentage', tax_name, cart_total_product, cart_total_qty, original_price, total_final_price, final_price, total_sub_price, total_coupon_price, shipping_original_price, coupon_code, deposite_amount?, pending_amount?, order_type?}` (:657-686, :800-851) | Money fields are **strings** from `SetNumber()` (`helper.php:129-135`, `number_format(…,2)`), except `sub_total`, `total_coupon_price`, `shipping_original_price` (numbers). |
| 39 | `{slug}/cart-check` | `cart_check` | :72 | Req `customer_id` | `{message: 'Cart is ready.'}` or error `<name> insufficient stock.` (:5366-5418) | |
| 40 | `{slug}/cart-check-guest` | `cart_check_guest` | :73 | Body = array of `{product_id, varient_id, qty}` (any top-level array values) | `{cart: [{…input, status: bool, message, product_qty}]}` (:5420-5470) | Note key `varient_id`. |
| 41 | `{slug}/wishlist` | `wishlist` | :74 | Req `customer_id`, `product_id`, `wishlist_type` ∈ add\|remove; Opt `variant_id` | `{message, count: <wishlist count>}`; envelope `count` = cart count (:1707-1801) | |
| 42 | `{slug}/wishlist-list` | `wishlist_list` | :75 | Req `customer_id` | (P, 10) Wishlist with `ProductData` (:1803-1837) | |

### 5.6 Checkout: shipping, tax, coupon, payment

| # | Path | Handler | MW line | Request | Response `data` | Notes |
|---|---|---|---|---|---|---|
| 43 | `{slug}/delivery-list` and `{slug}/shipping` | `delivery_list` (both) | :87/:88 | — | `ShippingMethod[]` of the **first** ShippingZone of the store (:4981-4995) | The separate `shipping()` method (:5350-5364, reads `$request->slug`) is unrouted. |
| 44 | `{slug}/delivery-charge` | `delivery_charge` | :89 | Req `method_id`, `country_id`, `state_id`; Opt `customer_id` | `{original_price, charge_price, final_price}` (:4997-5092) | |
| 45 | `{slug}/tax-guest` | `tax_guest` | :112 | Req `sub_total`; Opt `slug` | `Tax::TaxCount` array: `{original_price, tax_info: [{tax_name,tax_rate,tax_amount,id,tax_price}], total_tax_price, final_price, currency_name, currency, tax_name, tax_rate, tax_type}` (DOC shape; code :6349-6378, `app/Models/Tax.php` TaxCount) | |
| 46 | `{slug}/apply-coupon` | `apply_coupon` | :62 | `coupon_code`; Opt `sub_total`, `final_sub_total`, `billing_address_id` | `{product_list, total_tax_price, tax_price, tax_id, tax_rate, tax_type, tax_name, cart_total_product, cart_total_qty, original_price, total_final_price, final_price, total_sub_price, sub_total, total_coupon_price, shipping_original_price, coupon_code, id, coupon_info{…}, coupon_discount_amount, shipping_total_price, …}` (:4355-4385) | 844-line method; reads `\Session::get('shipping_method')` (:3555) — session is not started on the api group (INFERRED), so that branch is dead on the API. |
| 47 | `{slug}/payment-list` | `payment_list` | :90 | Opt `type` (`pending_amount`), plus whatever `cart_list` reads | Object keyed by numeric index `1..51` → `{status:'on'\|'off', name_string, name, image, detail, …}` (:1870-2941) | |
| 48 | `{slug}/payment-sheet` | `payment_sheet` | :124 | `price` (minor units), `currency` | raw `{"clientSecret": …}` string (not enveloped) (:6457-6488) | Creates a Stripe PaymentIntent with the store's Stripe settings. |
| 49 | `{slug}/country-list` | `country_list` | :91 | — | `[{id,name}]` (:5179-5191) | |
| 50 | `{slug}/state-list` | `state_list` | :92 | Req `country_id` | `[{name,id,country_id}]` (:5193-5217) | |
| 51 | `{slug}/city-list` | `city_list` | :93 | Req `state_id` | `[{name,id,state_id,country_id}]` (:5219-5243) | |

### 5.7 Orders

| # | Path | Handler | MW line | Request | Response `data` | Notes |
|---|---|---|---|---|---|---|
| 52 | `{slug}/confirm-order` | `confirm_order` | :103 | Req `payment_type`, `delivery_id`, `customer_id`; `billing_info` object with required keys `firstname, lastname, email, billing_user_telephone, billing_address, billing_postecode, billing_country, billing_state, billing_city, delivery_address, delivery_postcode, delivery_country, delivery_state, delivery_city` (:5981-6022); Opt `coupon_info{coupon_code,…}`, `method_id` | Preview: `{coupon_info, coupon?, tax{tax_id,tax_name,tax_price,tax_rate}, product: [...cart product_list], billing_information{name,address,email,phone,country,state,city,postecode}, delivery_information{…}, paymnet, delivery, delivery_charge, subtotal, final_price}` (:6033-6181) | Read-only preview (no DB write). `$plan` undefined unless store owner type is admin (:6054-6058). |
| 53 | `{slug}/place-order` and `{slug}/place-order-guest` | `place_order` (both) | :104/:105 | Req `customer_id`, `billing_info`, `payment_type`; Opt `coupon_info{coupon_code}`, `method_id`, `payment_comment`, `delivery_comment`, `additional_note`, `user_id` | `{order_id: <orders.id>, slug}` (:3453) | Creates Order (`payment_status = 'Unpaid'`, :3243), billing detail, order note, SMS; `$plan` comes from the cached first `type='admin'` user (:2961-2966). |
| 54 | `{slug}/order-save` | `ordersave` | :129 | Req `payment_type`, `delivery_id`, `customer_id`; `billing_info` as #52; Opt `coupon_info`, `method_id`, `payment_comment`, `shipping_comment`, `additional_note` | Same preview object as #52 plus `order_id: <product_order_id>` (:7288-7290) | Second order-creating path; `payment_status` is derived server-side from the payment type (cash on delivery: Paid or Pending by store policy). |
| 55 | `{slug}/order-list` | `order_list` | :106 | `customer_id` | (P, 10) `{id, order_date, delivery_date, product_order_id, date, amount(double), delivery_id, delivered_status, return_status, reward_points}` + model appends (DOC: `delivered_status_string, delivered_image, order_id_string, return_date, user_name`) (:6184-6223) | Store-scoped. |
| 56 | `{slug}/return-order-list` | `return_order_list` | :107 | same | (P, 10) same columns where `delivered_status = 3 OR return_price > 0` (:6225-6264) | |
| 57 | `{slug}/order-detail` | `order_detail` | :108 | Req `order_id` | `Order::order_detail()` array: `{id, is_guest, order_id:'#…', delivery_date, order_reward_point, return_price, return_status_message, return_date, payment_comment, additional_note, order_status_text, order_status, order_status_message, payment_status, payment_receipt, deliveryboy_id, delivery_id, shipping_method, tax_price, coupon_price, product[], is_review, currency_code, currency_symbol, billing_informations{name,address,state,country,city,post_code,email,phone}, delivery_informations{…}, …}` (`app/Models/Order.php:279-424`) | |
| 58 | `{slug}/order-status-change` | `order_status_change` | :109 | `order_id`, `order_status` | `{message}` (:6291-6305 → `Order::order_status_change`, `Order.php:533-`) | |
| 59 | `{slug}/product-return` | `product_return` | :110 | `order_id`, `product_id`, `variant_id` | `{message}` (:6307-6321 → `Order::product_return`, `Order.php:637-`) | |
| 60 | `{slug}/order-cancel` | `DashboardController@orderCancel` | :130 | Req `order_id`; Opt `user_id` | `{message}` (`Dash:4749-4799`) | |

### 5.8 Account & addresses

| # | Path | Handler | MW line | Request | Response `data` | Notes |
|---|---|---|---|---|---|---|
| 61 | `{slug}/user-detail` | `user_detail` | :97 | Req `customer_id` | `{id, first_name, last_name, image, name, email, mobile, defaulte_address_id, country_id (= country NAME), state_id (= state NAME), city, address, postcode}` (:5302-5348) | Message "User address updated successfully." on a read. |
| 62 | `{slug}/profile-update` | `profile_update` | :94 | `customer_id`; Opt `first_name`, `last_name`, `email`, `telephone` (→ `mobile`) | `{message, data: <user_detail payload>}` (:5245-5300) | |
| 63 | `{slug}/change-password` | `change_password` | :95 | Req `password` (min 8), `customer_id` | `{message}` (:5772-5811) | |
| 64 | `{slug}/update-user-image` | `update_user_image` | :102 | Req `customer_id`, `image` (file) | `{message: <stored path>}` (:5888-5927) | `message` arg of envelope = path. |
| 65 | `{slug}/user-delete` | `user_delete` | :125 | Req `user_id` | `{message}` (:6592-6629) | Account deletion with a data cascade over addresses, orders, wishlist and reviews. Semantics differ from the app's account-delete call (`docs/integration/API-CONTRACT-MATRIX.md`, Authentication and identity, row 25, `EXISTS_DIFFERENT_SEMANTICS`). |
| 66 | `{slug}/add-address` | `add_address` | :98 | Req `title`, `address`, `country` (exists:countries,id), `state` (exists:states,id), `city`, `postcode`, `default_address`, `customer_id` | `{message}` (:3459-3544) | `city` stored as `city_id` (:3530). |
| 67 | `{slug}/address-list` | `address_list` | :99 | Req `customer_id` | (P, 1000) `DeliveryAddress[]` (+ appends `country_name,state_name,city_name` per DOC) (:1839-1868) | |
| 68 | `{slug}/update-address` | `update_address` | :101 | Req `address_id`, `customer_id`, `title`, `address`, `country`, `state`, `city`, `postcode`, `default_address` | `{message}` (:4390-4441) | |
| 69 | `{slug}/delete-address` | `delete_address` | :100 | Req `address_id` | `{message}` (:5865-5886) | |
| 70 | `{slug}/change-address` | `change_address` | :96 | Req `customer_id`; Opt `country`, `state`, `city`, `address`, `postcode`, `default_address` | `{message, data: <user_detail payload>}` (:5813-5863) | Upserts the address titled `main`. |

Route count on the customer surface: 81 declarations (`routes/api.php:46-131` minus blank line 121, plus `:408`), mapping to 70 distinct handler/purpose rows above (guest/alias duplicates collapsed).

### 5.9 Everything else in `routes/api.php` (for completeness; outside the customer-app brief)

- `POST /api/delivery-syria/orders/update-status` → `Api\DeliverySyriaOrderController@updateStatus` (:35-38); the controller enforces the `X-Platform: deliverysyria` header and a per-store bearer secret, answering 403 (not 401) on failure (`DeliverySyriaOrderController.php:25-68`). `POST /api/delivery-syria/status` → `DeliverySyriaStatusController@updateStatus` (:394-397); the controller compares the bearer secret with the store's stored secret in constant time (`DeliverySyriaStatusController.php:136-146`). Any further authentication detail of these two webhooks: withheld from the public repository (D-023).
- `POST /api/adminlogin` (:47-48) and the `admin` prefix group (:133-387, name prefix `admin.`): ~110 merchant/courier routes, all `custom.auth` + `AdminApiLog` except the anonymous `admin/adminlogin`, `admin/delivery-login` and `Route::any('admin/base_url')`. Handlers: `Api\DashboardController` (dashboard, catalogue CRUD, orders, coupons, shipping, taxes, reviews, brands/labels, settings, payments config, currency, languages, customers, store switch/create/delete, courier app endpoints `delivery-order-list`, `order-detail`, `status-change`, `Home`, `delivery-transaction`, `change-profile`, `logOut`, `delete-user`, `order-cancel`), `Api\ApiController@saveStoreFcmToken` (`admin/store/fcm-token`, :165-168; validates `store_id`, `fcm_token`, `device_id?`, `platform?` and binds to `Auth::user()`-owned stores, `ApiController.php:81-173`), `DeliveryBoyNotificationController` (register-device, notifications, mark-as-read), `Api\DeliveryBoyApiController` (index/store/update/destroy/reset-password), `StoreFinanceController` (`wallet/transactions`, `wallet/add-balance`, `wallet/deduct-balance`). Mixed verbs (GET/POST/PUT/DELETE) unlike the customer surface. Duplicates: `updateStoreLanguage` and `getAvailableLanguages` are declared twice (:217-218 and :283-287).
- Package-level API files: 68 `packages/workdo/*/src/routes/api.php` exist; the ones inspected are Laravel stubs behind an authentication guard that fails closed (authentication, configuration; already `NEW-LANDINGPAGE-AUTH-API-GUARD-01` in `docs/STABILIZATION-REGISTER.md:435`). Not enumerated further here.

---

## 6. Vendor documentation vs code (`packages/workdo/Api/src/documentation/`)

`theme.json` (425 KB) and `admin.json` (114 KB) are dictionaries `section → endpoint-name → {method, endpoints, header, request, success_response, error_response, status_code}` (CONFIRMED structure). `theme.json` sections: `authentication, my-account, homepage, category, products, cart, general-detail, orders` (72 entries). `admin.json`: `authentication, basic-settings, general-detail, deliveryBoy, products, shipping, coupons, orders, settings`. A trimmed dump of the vendor documentation is kept outside the repository.

Deltas found (DOC vs CONFIRMED code):
| Doc entry | Doc says | Code at 1eebc721 |
|---|---|---|
| `authentication.customer-login` | `POST /api/:store_slug/login` with `{email,password,device_type,google_id,facebook_id,apple_id,token,theme_id}` → `{…, token, token_type}` | Route absent (§0.1). |
| `authentication.customer-logout` | `POST /api/:store_slug/logOut` | Route is `{slug}/logout` (:54). |
| every request | sends `theme_id` | ignored by all handlers. |
| `customer-register` sample | `register_type: "email"`, sample token (value omitted) | matches `AuthController@register`; response is the raw customers row. |
| `status_code` on every entry | success 200 / error 401 | errors are HTTP 200 with `status: 0` except the 401 paths listed in §2. |
| `products.recent-product` | request `{product_id, variant_sku}` | handler takes no input (copy-paste in docs). |
| `orders.order-cancel` | success_response has `"status": 0` | code returns `success()` (status 1) (`Dash:4787, 4791`). |
| `general-detail.shipping` | documented as a distinct call | same handler as `delivery-list` (:88). |
| Not documented at all | — | `{slug}/random-product` (broken), `{slug}/add-review` is documented, `{slug}/discount-products` documented; `{slug}/currency` documented as `theme-currency`. |
| Absent from docs | — | `/api/admin/store/fcm-token`, `delivery-syria/*`, wallet, notifications, currency-rate, language endpoints — this fork's additions. |

`admin.json` documents a `base-url` endpoint under `/api/admin/base_url` returning `{image_url, payment_url}` (matches `Dash:613-619`) and the merchant login (`Dash:651-691`). Not read further; out of brief.

---

## 7. Cross-cutting observations relevant to a customer mobile app

1. **Session:** details withheld from the public repository (D-023).
2. **Authorization:** details withheld from the public repository (D-023).
3. **Server-side price trust.** `place_order`/`ordersave`/`confirm_order` recompute from the server cart via `cart_list`. Input validation: details withheld from the public repository (D-023).
4. **Push token field name.** The customer `register` stores FCM in `customers.firebase_token` from a body field literally named `token` (`Auth:84`), colliding semantically with the returned auth `token`.
5. **Images are relative paths** (`themes/…/uploads/…`, `storage/…`), to be prefixed with `base_url.image_url` from `{slug}/` (:4448) — matches the WorkDo app convention.
6. **Money is mostly `"123.45"` strings** (`SetNumber`), with some numeric exceptions inside the same object (§5.5 row 38). A Dart client must parse both.
7. **Hard-coded vendor URLs** in `extra_url` (:6393-6396) and placeholder image paths (`themes/style/uploads/require/user.png`, `Auth:133, 194, 359`) are server-side white-label debts.
8. **Pagination page size is not client-controllable**; page number only.

---

## 8. Open questions / UNKNOWN

1. Was the deletion of `{slug}/login` in `f33e8525` intentional (e.g. replaced by an OTP/SMS flow elsewhere), or a server-sync accident? No doc, test or route references it. The committed contract manifest `tests/Support/ApiContract/manifests/server-api-routes.json` lists only `/api/adminlogin`, `/api/admin/adminlogin` and `/api/admin/delivery-login` as login URIs (lines 19, 51, 131) — no customer login — and it **does** list `/api/{slug}/random-product` (line 189) even though `ApiController::random_product` does not exist (grep `function random_product` over `app/` and `packages/`: 0 definitions). So the manifest snapshot mirrors the route file, not working handlers.
2. Does the double registration of `routes/api.php` (`bootstrap/app.php:10` and `RouteServiceProvider.php:60-63`) actually duplicate routes at boot? Harmless if so, but it affects route-count claims elsewhere in the register.
3. `payment_list`: the per-gateway field sets returned to the app were not enumerated here — UNKNOWN.
4. `Order::order_status_change` (`Order.php:533-`) and `Order::product_return` (`:637-`) — allowed transitions were not fully read; only the entry points were confirmed.
5. `{slug}/order-cancel` (row 60): behaviour of a customer-initiated cancel (permitted order states, response shape) was not traced — UNKNOWN.
6. Token lifetime configuration (session): details withheld from the public repository (D-023).
7. Session handling: details withheld from the public repository (D-023).
8. The `add_on_managers`-driven loading of the 68 package `routes/api.php` files (`app/Providers/PackageServiceProvider.php:20-35`) was not traced; whether any active addon adds customer-facing API routes beyond the stubs seen is UNKNOWN.
