# API contract matrix: domain `customer_account` (Flutter customer app vs Store Syria)

- Flutter repo A: `/home/user/app-unlock` @ `9b4206c0` (client-side contract read from `lib/`; the legacy 6Valley backend at `API_BASE_URL` is in neither repo, so legacy request/response shapes are "client-observed": what the Dart code sends and reads).
- Store Syria repo B: `/home/user/syriastore98` @ `1eebc721463c85aaf527ff7f669371e9fa1d050f` (HEAD re-confirmed with `git rev-parse`; read-only; `git fetch` was NOT run because it writes to `.git`, so the drift check against `origin/main` is NOT done by this file).
- Written 2026-10-21 by the matrix_customer_account agent. Inputs: the eight reader reports under `scratchpad/storesyria/` (mainly `customers_auth.md`, `engagement.md`, `commerce.md`), the sibling matrices `matrix_auth.md` (format, cross-cutting facts C1-C12) and `matrix_cart_coupon_shipping.md` (overlapping rows), and my own re-read of `routes/api.php` (full), `Api/ApiController.php` (`wishlist`, `wishlist_list`, `address_list`, `add_address`, `update_address`, `country_list`, `state_list`, `city_list`, `profile_update`, `user_detail`, `change_password`, `change_address`, `delete_address`, `update_user_image`, `notify_user`), `Middleware/CustomAuth.php`, `Middleware/APILog.php`, `Traits/ApiResponser.php`, `Models/{Wishlist,DeliveryAddress,NotifyUser,Customer,Country,State,City}.php`, the wishlists / delivery_addresses / notify_users / product_compares / SMS-notifications migrations, `AccountProfileController.php`, `WishlistController.php`, `packages/workdo/ProductCompare/src/{routes,app/Http/Controllers}`, `Services/FirebaseNotificationService.php`, `Helper/helper.php` (`getStore`, `upload_theme_image`), `config/filesystems.php`, `config/auth.php`, `config/tenancy.php`, `bootstrap/app.php`, `ProductController.php:1606-1625`.
- Evidence labels: **CONFIRMED** (read in code at the commit above), **INFERRED** (deduced; `vendor/` is not installed so Laravel/Sanctum/Eloquent framework internals could not be read), **UNKNOWN**. Paths prefixed `SS:` are in repo B, `FL:` in repo A. No secret values appear here (the `.env` was not opened).

## 0. Verdict

Of 25 Flutter constants in this domain: **0 EXISTS_COMPATIBLE, 5 EXISTS_DIFFERENT_SHAPE, 2 EXISTS_DIFFERENT_SEMANTICS, 4 PARTIAL, 10 MISSING, 2 WEB_ONLY, 2 UNKNOWN.**

1. **Profile, address book and wishlist exist on the Store Syria API, but as `POST /api/{slug}/<action>` handlers.** Identity model and authorization of these handlers (D2): details withheld from the public repository (D-023). CONFIRMED.
2. **The Flutter client never sends a customer id; it learns its own numeric id from `GET /customer/info`** (`FL:profile_contrroller.dart:33-34`). On Store Syria the profile read (`user-detail`) takes the identity field described in D2, so an adapter must keep the `data.id` returned by `register` (the only id source on the API, because `login` is unrouted; see `matrix_auth.md` section 0). CONFIRMED.
3. **Business errors come back as HTTP 200 with `status:0`**; Flutter treats every 200 as success (`statusCode == 200` in each controller). Concretely: a duplicate wishlist add, an unknown product, a failed address validation and an address-not-found delete all look successful to the client, and an HTTP 401 on a business path makes `ApiErrorHandler` clear the stored session (`FL:api_error_handler.dart:51-60`). CONFIRMED on both sides.
4. **The address book cannot hold what the app collects.** `add-address` persists only `title, country_id, state_id, city_id, address, postcode, default_address, customer_id, store_id` (`SS:ApiController.php:3525-3537`); it never writes `full_name`, `phone`, `delivery_instructions` or `type`, and the table has no latitude, longitude, e-mail or billing flag (`SS:database/migrations/2023_12_18_062620_create_delivery_addresses_table.php`). The app sends contact name, phone, e-mail, free-text country/city, lat/lng and a billing flag. `country`/`state` must be ids, `delivery_addresses.city_id` is a foreign key to `cities`, and `postcode` is an INTEGER column. CONFIRMED.
5. **Four whole features have no customer API at all: notifications (list/seen), product compare, restock-request list/delete and the maps proxy (geocode, autocomplete, place details).** Compare exists only as session-guarded storefront routes; notification code exists only for merchants and couriers; the restock subscription table is keyed to the merchant `users` table. CONFIRMED by route read and grep.
6. **Two of the missing endpoints are called on every cold path:** the notification list is requested from all three home screens whether or not the user is logged in (`FL:home_screens.dart:150`, `fashion_theme_home_screen.dart:121`, `aster_theme_home_screen.dart:135`), and the add-address screen requests both restricted lists on open (`FL:add_new_address_screen.dart:104-107`). A route that does not exist will be hit on those paths (404, INFERRED). Recorded as a risk fact; no client change is proposed here.
7. **The web storefront already contains fuller implementations to look at**: `saveAddress` stores `full_name`/`phone` (`SS:AccountProfileController.php:277-344`), `product_wishlist` (`SS:WishlistController.php:171`); they are references for field coverage, not security blueprints (see D2 and C3). Note the coupling in the other direction: web `add_address` and `update_addressbook_data` call the API handlers (`AccountProfileController.php:229-243,389-402`), so changing the API handlers changes web behaviour too.

## 1. Scope: Flutter constants included

All from `FL:lib/utill/app_constants.dart` (line numbers there). 25 constants, 25 rows.

| # | Constant | Path | Line | Basis for inclusion |
|---|---|---|---|---|
| 1 | `customerUri` | `/api/v1/customer/info` | 95 | prefix |
| 2 | `updateProfileUri` | `/api/v1/customer/update-profile` | 94 | prefix |
| 3 | `addressListUri` | `/api/v1/customer/address/list` | 96 | prefix |
| 4 | `addAddressUri` | `/api/v1/customer/address/add` | 98 | prefix |
| 5 | `updateAddressUri` | `/api/v1/customer/address/update` | 214 | prefix |
| 6 | `removeAddressUri` | `/api/v1/customer/address` | 97 | prefix |
| 7 | `deliveryRestrictedCountryList` | `/api/v1/customer/get-restricted-country-list` | 170-171 | prefix |
| 8 | `deliveryRestrictedZipList` | `/api/v1/customer/get-restricted-zip-list` | 172-173 | prefix |
| 9 | `geocodeUri` | `/api/v1/mapapi/geocode-api` | 215 | judged: address picker backend (sits in the `//address` block, line 213; `matrix_cart_coupon_shipping.md` section 1 leaves it to the address/maps domain) |
| 10 | `searchLocationUri` | `/api/v1/mapapi/place-api-autocomplete` | 216-217 | judged, same |
| 11 | `placeDetailsUri` | `/api/v1/mapapi/place-api-details` | 218 | judged, same |
| 12 | `distanceMatrixUri` | `/api/v1/mapapi/distance-api` | 219 | judged, same (no call site) |
| 13 | `chatWithDeliveryMan` | `/api/v1/mapapi/distance-api` | 220 | judged: same path as row 12 (no call site) |
| 14 | `getWishListUri` | `/api/v1/customer/wish-list` | 99 | prefix |
| 15 | `addWishListUri` | `/api/v1/customer/wish-list/add?product_id=` | 90-91 | prefix |
| 16 | `removeWishListUri` | `/api/v1/customer/wish-list/remove?product_id=` | 92-93 | prefix |
| 17 | `getCompareList` | `/api/v1/customer/compare/list` | 268 | prefix |
| 18 | `addToCompareList` | `/api/v1/customer/compare/product-store` | 269-270 | prefix |
| 19 | `removeAllFromCompareList` | `/api/v1/customer/compare/clear-all` | 271-272 | prefix |
| 20 | `replaceFromCompareList` | `/api/v1/customer/compare/product-replace` | 273-274 | prefix |
| 21 | `productRestockRequest` | `/api/v1/cart/product-restock-request` | 194-195 | judged: creates the restock request that rows 22-23 list and delete |
| 22 | `productRestockList` | `/api/v1/customer/restock-requests/list?` | 196-197 | prefix |
| 23 | `productRestockDelete` | `/api/v1/customer/restock-requests/delete` | 198-199 | prefix |
| 24 | `notificationUri` | `/api/v1/notifications` | 139 | prefix |
| 25 | `seenNotificationUri` | `/api/v1/notifications/seen` | 140 | prefix |

The golden `FL:test/goldens/legacy_endpoints.txt` pins these paths (lines 35, 51-54, 61-67, 88-89, 95, 98-100, 112-115 for the four `mapapi` paths, 116-117).

**Judged to belong elsewhere (listed so no matrix orphans them):**
- `tokenUri` (`/customer/cm-firebase-token`), `deleteCustomerAccount`, `setCurrentLanguage`, `getGuestIdUri`: auth matrix rows 23-26 (`matrix_auth.md`).
- `attributeUri` (`/api/v1/attributes`, line 237): catalog matrix row 40; its only caller is the compare repository (`FL:compare_repository.dart:59`) but the matrix owner already classified it (MISSING).
- `mergeGuestCart`, `reorder`, order/refund/digital-download/invoice constants: cart / orders matrices. Note `reorder` is called from `restock_repository.dart:14-16` but is an order action, not a restock request.
- `walletTransactionUri`, `walletBonusList`, `loyaltyPointUri`, `loyaltyPointConvert`, chat (`messageUri`...), support tickets, `contactUsUri`: engagement domain.
- Cart/coupon/shipping rows that overlap: **rows 7, 8, 21, 22, 23 here are the same constants as rows 18, 19, 7, 20, 21 of `matrix_cart_coupon_shipping.md`.** Statuses agree; dedupe by constant name when merging.

## 2. Cross-cutting contract deltas (apply to every row; rows repeat only what is row-specific)

| # | Aspect | Flutter (client-observed) | Store Syria (CONFIRMED unless marked) |
|---|---|---|---|
| D1 | Path and verbs | `{API_BASE_URL}/api/v1/customer/<group>/<action>`; GET for lists, POST for writes, HTTP DELETE for wishlist remove, several writes carry `_method: put/delete` in the body (`FL:wishlist_repository.dart:52-53`, `address_repository.dart:79-81`, `compare_repository.dart:36-37`, `profile_repository.dart:52,60`) | Every customer route is `POST {host}/api/{slug}/<action>` (`SS:routes/api.php:74-75,94-102,116`); no version segment; `{slug}` = `stores.slug` (mutable, see `matrix_auth.md` C1). GET or DELETE to these paths is 405 (INFERRED). A `_method` field in a POST may be honoured by Laravel's method override and turn the call into a DELETE/PUT that no route matches (INFERRED; affects rows 2, 6, 19). |
| D2 | Identity model | Bearer token only; the app does not send a customer id (some calls add a legacy `guest_id`, `"1"` or the guest token, which Store Syria never reads) | Identity model and authorization of these handlers: details withheld from the public repository (D-023). A missing/invalid bearer is 401 (`:56-64`). |
| D3 | Success envelope | Reads fields at the top level of `response.data` (flat maps and bare JSON arrays) | `{max_price:0, [count:N], status:1, message, data:<payload>}` (`SS:ApiResponser.php:26-44`). `count` appears only when a handler passes one; on wishlist routes it is the CART count (`SS:ApiController.php:1772,1833`). Lists are `data` = a Laravel paginator object (`data.data[]`) where `paginate()` is used. |
| D4 | Error envelope | Failure = non-2xx; `ApiErrorHandler` reads `errors[0].message` or `message`; 401 clears the stored session (`FL:api_error_handler.dart:51-60`) | `{status:0, message, data:{message}}` with HTTP **200** for validation and business errors (`SS:ApiResponser.php:54-66`); HTTP 401 only from `custom.auth` and on some business paths. Net effect on the unchanged client: business errors read as success, and a 401 on a business path reads as "session expired". |
| D5 | Store resolution and tenancy | Fixed `API_BASE_URL`, no store segment | `getStore($slug)` = `Store::where('slug')->first()` (`SS:helper.php:2404-2409`), null for an unknown slug. Authorization (tenant isolation) of these routes: details withheld from the public repository (D-023). |
| D6 | Logging / PII | n/a | logging/privacy: withheld (D-023) |
| D7 | Rate limit | n/a | rate limiting (availability): withheld (D-023) |
| D8 | Headers and locale | Sends `lang`, `X-Platform`, `X-App-Version`, `X-Client-Id` on every Dio call (`FL:dio_client.dart:62-70`); the multipart profile update sends only `Authorization` (`FL:profile_repository.dart:43`) | None of those headers is read by any customer handler (`matrix_auth.md` C6); messages are produced with `__()` but no locale is set in the API group (INFERRED), so response text language is not controllable from the client. |
| D9 | Caching | `DioClient.get` caches only the endpoints in `_cacheableEndpoints` (`FL:dio_client.dart:121-136`); none of the rows here is in that list, so all are live reads | `Wishlist`, `DeliveryAddress`, `Customer` use GeneaLabs `Cachable` (`SS:Wishlist.php:11`, `DeliveryAddress.php:11`); invalidation behaviour is UNKNOWN (vendor absent). |
| D10 | Pagination | `limit=10&offset=N` (1-based page index) on notifications and restock list only; wishlist and address list are read in one go as bare arrays | Laravel `page` parameter: wishlist-list `paginate(10)` (`:1825`), address-list `paginate(1000)` (`:1861`); no `limit`/`offset` anywhere in this domain. |

## 3. Summary table

| # | Flutter constant | Flutter call | Store Syria endpoint | Status |
|---|---|---|---|---|
| 1 | `customerUri` | GET `/api/v1/customer/info` | POST `/api/{slug}/user-detail` | PARTIAL |
| 2 | `updateProfileUri` | POST (multipart) `/api/v1/customer/update-profile` | POST `/api/{slug}/profile-update` + `update-user-image` + `change-password` | PARTIAL |
| 3 | `addressListUri` | GET `/api/v1/customer/address/list` | POST `/api/{slug}/address-list` | EXISTS_DIFFERENT_SHAPE |
| 4 | `addAddressUri` | POST `/api/v1/customer/address/add` | POST `/api/{slug}/add-address` | PARTIAL |
| 5 | `updateAddressUri` | POST `/api/v1/customer/address/update` | POST `/api/{slug}/update-address` | PARTIAL |
| 6 | `removeAddressUri` | POST `/api/v1/customer/address?address_id=` (+`_method=delete`) | POST `/api/{slug}/delete-address` | EXISTS_DIFFERENT_SHAPE |
| 7 | `deliveryRestrictedCountryList` | GET `/api/v1/customer/get-restricted-country-list` | POST `/api/{slug}/country-list` | EXISTS_DIFFERENT_SEMANTICS |
| 8 | `deliveryRestrictedZipList` | GET `/api/v1/customer/get-restricted-zip-list` | NONE | MISSING |
| 9 | `geocodeUri` | GET `/api/v1/mapapi/geocode-api` | NONE | MISSING |
| 10 | `searchLocationUri` | GET `/api/v1/mapapi/place-api-autocomplete` | NONE | MISSING |
| 11 | `placeDetailsUri` | GET `/api/v1/mapapi/place-api-details` | NONE | MISSING |
| 12 | `distanceMatrixUri` | (no call site) `/api/v1/mapapi/distance-api` | NONE | UNKNOWN |
| 13 | `chatWithDeliveryMan` | (no call site) `/api/v1/mapapi/distance-api` | NONE | UNKNOWN |
| 14 | `getWishListUri` | GET `/api/v1/customer/wish-list?search=` | POST `/api/{slug}/wishlist-list` | EXISTS_DIFFERENT_SHAPE |
| 15 | `addWishListUri` | POST `/api/v1/customer/wish-list/add?product_id=` | POST `/api/{slug}/wishlist` (`wishlist_type=add`) | EXISTS_DIFFERENT_SHAPE |
| 16 | `removeWishListUri` | DELETE `/api/v1/customer/wish-list/remove?product_id=` | POST `/api/{slug}/wishlist` (`wishlist_type=remove`) | EXISTS_DIFFERENT_SHAPE |
| 17 | `getCompareList` | GET `/api/v1/customer/compare/list` | GET `/{slug}/product-compare-list` (web, session) | WEB_ONLY |
| 18 | `addToCompareList` | POST `/api/v1/customer/compare/product-store` | GET `/{storeSlug}/product_compare/{product_slug}?product_id=` (web, session) | WEB_ONLY |
| 19 | `removeAllFromCompareList` | POST `/api/v1/customer/compare/clear-all` (+`_method=delete`) | NONE (web has remove-by-id only) | MISSING |
| 20 | `replaceFromCompareList` | GET `/api/v1/customer/compare/product-replace` | NONE | MISSING |
| 21 | `productRestockRequest` | POST `/api/v1/cart/product-restock-request` | POST `/api/{slug}/notify_user` | EXISTS_DIFFERENT_SEMANTICS |
| 22 | `productRestockList` | GET `/api/v1/customer/restock-requests/list?` | NONE | MISSING |
| 23 | `productRestockDelete` | POST `/api/v1/customer/restock-requests/delete` | NONE | MISSING |
| 24 | `notificationUri` | GET `/api/v1/notifications` | NONE | MISSING |
| 25 | `seenNotificationUri` | GET `/api/v1/notifications/seen` | NONE | MISSING |

Status rules (same as `matrix_auth.md`): COMPATIBLE = only a base-URL change needed; DIFFERENT_SHAPE = same purpose and behaviour, mechanically translatable (path, method, field names, envelope); DIFFERENT_SEMANTICS = endpoint exists but behaves materially differently (identity model, side effects, wrong table), so a mechanical adapter would change user-visible behaviour; PARTIAL = covers only part of the function (fields or sub-operations that the app needs cannot be expressed); WEB_ONLY = exists only as a storefront web route; MISSING = no route and no handler; UNKNOWN = contract not derivable (no call site). The authorization class (D2; details withheld from the public repository (D-023)) is recorded as a risk on each row that has a Store Syria handler, not used to change a status, except where the handler operates on the wrong entity (row 21).

## 4. Per-row detail

Conventions: "FL" = what the Flutter code sends and reads; "SS" = the Store Syria counterpart. C/D references are to the cross-cutting table above.

### 1. `customerUri` (PARTIAL)
- **FL:** GET `/api/v1/customer/info`, no parameters (`FL:profile_repository.dart:20`). `ProfileController.getUserInfo` reads `response.data` as one flat map into `ProfileModel` (`FL:profile_contrroller.dart:30-37`, `profile_model.dart`): `id, name, f_name, l_name, phone, image, image_full_url{...}, email, email_verified_at, created_at, updated_at, wallet_balance, loyalty_point, referral_code, referral_user_count, orders_count, email_verification_token, is_phone_verified`. `userID`, `balance` and `loyaltyPoint` are derived from it. Called once per session for a logged-in user (`FL:home_screens.dart:155`).
- **SS:** POST `/api/{slug}/user-detail` body: the identity field (D2) -> `ApiController@user_detail` (`SS:routes/api.php:97`; `ApiController.php:5302-5348`). Success `data`: `id, first_name, last_name, image, name, email, mobile, defaulte_address_id (sic), country_id (the country NAME), state_id (the state NAME), city (always ''), address, postcode`. CONFIRMED. `city` is read from a `DeliveryAddress->city` attribute that does not exist (the column is `city_id`, `SS:DeliveryAddress.php:21-54`), so it is always `''` (CONFIRMED by schema, INFERRED value).
- **Missing from the SS payload:** `wallet_balance, loyalty_point, referral_code, referral_user_count, orders_count, email_verified_at, created_at, updated_at, is_phone_verified, image_full_url`. The model tolerates absence (all optional) but the wallet, loyalty and referral widgets would show zero. Renames: `f_name`/`l_name` -> `first_name`/`last_name`, `phone` -> `mobile`. `image` is a relative path or a `Storage::url('uploads/avtar.png')` default (`:5331`), not an object.
- **Envelope/errors:** payload under `data`; a 401 on a business path makes the client clear the session (D4).
- **Auth:** `custom.auth`. Authorization: details withheld from the public repository (D-023).
- **Backend impl:** `ApiController@user_detail`.
- **Reusable:** `App\Models\Customer` (`name` accessor, `SS:Customer.php:89-92`), `DeliveryAddress` default-address lookup; caveats withheld (D-023).
- **Risks:** chicken-and-egg id (finding 2); a nested call from `profile_update` and `change_address` reuses this handler (`:5294,5857`).
- **Required future SS work:** a "me" read (authorization per D2); add wallet/loyalty/referral/orders counters only when those features exist (they do not, see `engagement.md` sections 3-4); return an image object or absolute URL; correct `city`.
- **Evidence:** `FL:profile_repository.dart:18-25`; `FL:profile_contrroller.dart:28-42`; `SS:routes/api.php:97`; `SS:ApiController.php:5302-5348`.

### 2. `updateProfileUri` (PARTIAL)
- **FL:** `http.MultipartRequest` POST (not through `DioClient`) to `{baseUrl}/api/v1/customer/update-profile`; headers: only `Authorization: Bearer <token>`; fields `_method=put, f_name, l_name, phone, email` plus `password` when the user typed one; optional file part `image` (`FL:profile_repository.dart:39-74`). Reads: HTTP 200 -> `map["message"]`; otherwise `errors[0].message` or the reason phrase (`FL:profile_contrroller.dart:75-90`). On success the screen refetches the profile (`FL:profile_screen.dart:123-127`).
- **SS:** three separate handlers (all `custom.auth`, POST):
  - `profile-update` (`routes/api.php:94`; `ApiController.php:5245-5300`): updates `first_name, last_name, email`, and **`telephone` -> `mobile`** (`:5278-5289`). Authorization and input validation: details withheld from the public repository (D-023).
  - `update-user-image` (`:102`; `:5888-5927`): the identity field (D2) + `image`, an uploaded file part (**not** base64, correcting the earlier reader note); file upload helper `upload_theme_image` (`SS:helper.php:297-330`). Input validation and file handling: details withheld from the public repository (D-023).
  - `change-password` (`:95`; `:5772-5811`): `password` (min 8).
  - Authentication of the three handlers: details withheld from the public repository (D-023).
- **Deltas:** field names (`f_name`/`l_name`/`phone` vs `first_name`/`last_name`/`telephone`, so the `phone` the app sends would be silently dropped); one call vs three; `_method=put` is meaningless (D1); the app's `password` rides in the profile call.
- **Response:** `{status:1, message:'User updated successfully.', data:{message, data:<user_detail or its error payload>}}` (`:5296`). The nested `user_detail` result can carry an error payload in `data.data` while the outer response is still success (INFERRED from `:5292-5295`).
- **Risks (image):** input validation and file handling on the upload path: details withheld from the public repository (D-023).
- **Reusable:** web `AccountProfileController@profile_update` (`:93-116`, requires `first_name` and `email`, session customer); the file upload helper `upload_theme_image`.
- **Required future SS work:** one profile update (authorization per D2) that accepts `phone`, `image` and an optional password change; a password change must re-authenticate the user (current password plus a confirmed new password); e-mail/phone uniqueness per store with verification (ties to `matrix_auth.md` row 14); and a storage policy for customer uploads.
- **Evidence:** `FL:profile_repository.dart:39-74`; `FL:profile_contrroller.dart:66-95`; `SS:routes/api.php:94,95,102`; `SS:ApiController.php:5245-5300,5772-5811,5888-5927`; `SS:AccountProfileController.php:93-116`.

### 3. `addressListUri` (EXISTS_DIFFERENT_SHAPE)
- **FL:** GET `/api/v1/customer/address/list?guest_id=<guest token or "1">` (`FL:address_repository.dart:67-69`). Response `data` is a bare array; each element -> `AddressModel.fromJson`: `id, contact_person_name, address_type, address, city, zip, phone, created_at, updated_at, state, country, latitude, longitude, is_billing, email` (`FL:address_service.dart:21-22`; `address_model.dart`). The `isShipping/isBilling/all` flags passed by the controller are ignored by the service.
- **SS:** POST `/api/{slug}/address-list` body: the identity field (D2) -> `ApiController@address_list` (`SS:routes/api.php:99`; `ApiController.php:1839-1868`): a `DeliveryAddress` list, `paginate(1000)`. Envelope `data` = paginator `{current_page, data:[...], per_page:1000, total, ...}`. Row keys: `id, customer_id, full_name, phone, title, address, country_id, state_id, city_id, postcode, delivery_instructions, default_address, type, store_id, created_at, updated_at` plus appended `country_name, state_name, city_name` (`SS:DeliveryAddress.php:18-54`; migration).
- **Mapping:** `contact_person_name` <- `full_name` (never written by the API, see row 4), `address_type` <- `type` (int 0/1/2) or `title`, `city` <- `city_name`, `state` <- `state_name`, `country` <- `country_name`, `zip` <- `postcode` (int). No source for `latitude`, `longitude`, `is_billing`, `email`.
- **Errors:** HTTP 401 on some business paths (D4); an empty book is success with an empty `data.data` (the `!empty($paginator)` test is always true, `:1863`).
- **Risks:** authorization: details withheld from the public repository (D-023); fixed page size 1000.
- **Reusable:** `DeliveryAddress` with appended names; web `AccountProfileController@address` (`:245-260`, session customer, newest first).
- **Required future SS work:** authorization per D2; expose `type`/`title` consistently; columns for latitude, longitude, billing flag, contact e-mail if the product keeps them; optional store filter.
- **Evidence:** `FL:address_repository.dart:65-74`; `FL:address_service.dart:12-26`; `SS:routes/api.php:99`; `SS:ApiController.php:1839-1868`.

### 4. `addAddressUri` (PARTIAL)
- **FL:** POST `/api/v1/customer/address/add`, JSON = `AddressModel.toJson()` (`FL:address_repository.dart:92`): `id(null), contact_person_name, address_type ('home'|'office'|'others'), address, city (free text), zip (string), phone (dial code + number), created_at(null), updated_at(null), state (not set by the add screen), country (country name text), latitude, longitude (strings), is_billing (bool), guest_id, email` (`FL:add_new_address_screen.dart:704-745`). Reads `data["message"]` for the snackbar and treats 200 as success (`FL:address_controller.dart:118-135`).
- **SS:** POST `/api/{slug}/add-address` -> `ApiController@add_address` (`SS:routes/api.php:98`; `ApiController.php:3459-3544`). Required: `title, address, country (an id), state (an id), city, postcode, default_address`; the identity field is covered by D2. Persists `title, country_id, state_id, city_id, customer_id, address, postcode, default_address, store_id`. It never writes `full_name, phone, delivery_instructions, type`.
- **Why a mechanical adapter fails:** `title` is not sent; `country` is a name not an id; `state` is empty; `city` is text but `delivery_addresses.city_id` is a FK to `cities` (a non-id or unknown id is a DB error, 500, INFERRED); `postcode` is an INTEGER column so alphanumeric or leading-zero postcodes cannot be stored; contact name, phone, e-mail, latitude, longitude and the billing flag have no storage. A validation failure is HTTP 200 `status:0`, which the client shows as success (D4).
- **Bug:** the "unset previous default" step (`:3541`) does not always clear the previous default, so a second default row can exist.
- **Response:** `{status:1, message:'successfull', data:{message:'Address added success.'}}` (`:3543`): the human text is under `data.message`; the top-level `message` the client reads is the literal default `successfull`. The created id is not returned.
- **Reusable:** web `AccountProfileController@saveAddress` (`:277-344`) validates `address_type, full_name, phone, address, city_id, state_id, postcode, country_id` and mass-assigns them (so `full_name`/`phone` are stored), binds to `auth('customers')->id()`; web `add_address` (`:229-243`) delegates to this API handler.
- **Required future SS work:** persist contact name, phone, instructions, type and (if kept) e-mail, latitude, longitude, billing flag; make `postcode` a string; accept names or ids with server-side resolution and validate that the city belongs to the state and country; return the created row; fix the default reset; authorization per D2.
- **Evidence:** `FL:address_repository.dart:89-98`; `FL:add_new_address_screen.dart:704-745`; `SS:routes/api.php:98`; `SS:ApiController.php:3459-3544`; `SS:database/migrations/2023_12_18_062620_create_delivery_addresses_table.php`; `SS:AccountProfileController.php:229-243,277-344`.

### 5. `updateAddressUri` (PARTIAL)
- **FL:** POST `/api/v1/customer/address/update`, JSON = the same `AddressModel.toJson()` with `id` set (`FL:address_repository.dart:104`; `FL:address_controller.dart:137-155`). On 200 it pops the screen, refreshes and shows `data["message"]`.
- **SS:** POST `/api/{slug}/update-address` -> `ApiController@update_address` (`SS:routes/api.php:101`; `ApiController.php:4390-4441`). Required body: `address_id`, `title, address, country, state, city, postcode, default_address` and the identity field (D2). Authorization: details withheld from the public repository (D-023). Does not update `full_name, phone, type, delivery_instructions`.
- **Deltas:** `id` vs `address_id`; `customer_id`, `title`, `default_address` absent from the app payload; names vs ids (as row 4).
- **Coupling:** web `update_addressbook_data` calls this handler (`SS:AccountProfileController.php:389-402`).
- **Response:** `{status:1, message:'Address update successfully.', data:{message}}` (`:4437`); not found -> HTTP 200 `status:0`.
- **Required future SS work:** authorization per D2; the same field set as row 4.
- **Evidence:** `FL:address_repository.dart:100-109`; `SS:ApiController.php:4390-4441`.

### 6. `removeAddressUri` (EXISTS_DIFFERENT_SHAPE)
- **FL:** POST `/api/v1/customer/address?address_id={id}&guest_id={g}` with body `{"_method":"delete"}` (`FL:address_repository.dart:79-81`). Reads `data['message']` for a snackbar, then reloads (`FL:address_controller.dart:104-116`).
- **SS:** POST `/api/{slug}/delete-address` -> `ApiController@delete_address` (`SS:routes/api.php:100`; `ApiController.php:5865-5886`): identifies the address by `address_id` (query or body, INFERRED). Identity model and authorization: details withheld from the public repository (D-023). Response `{status:1, message:'Address deleted successfully.', data:{message}}`; not found -> HTTP 200 `status:0`.
- **Deltas:** the `_method=delete` body may be treated as a method override and 405 the POST route (D1, INFERRED); `guest_id` ignored.
- **Reusable:** storefront handlers exist; not a blueprint (see D2).
- **Required future SS work:** authorization per D2; ignore or accept the method override.
- **Evidence:** `FL:address_repository.dart:76-86`; `SS:routes/api.php:100`; `SS:ApiController.php:5865-5886`.

### 7. `deliveryRestrictedCountryList` (EXISTS_DIFFERENT_SEMANTICS; same finding as `matrix_cart_coupon_shipping.md` row 18)
- **FL:** GET `/api/v1/customer/get-restricted-country-list?guest_id={id}` and `...?search={name}&guest_id={id}` (`FL:address_repository.dart:22,57`). Requested on every open of the add-address screen (`FL:add_new_address_screen.dart:104-105`); used as the country choices and, when `config.delivery_country_restriction == 1`, index 0 becomes the default country (`:196-201`). Response is read as a bare array whose elements are appended to a `List<String>` (`FL:address_controller.dart:34-37,77-80`).
- **SS:** POST `/api/{slug}/country-list` -> `ApiController@country_list` (`SS:routes/api.php:91`; `ApiController.php:5179-5191`): `Country::select('id','name')->get()` for **every** row of the platform-global `countries` table; no `search`, no restriction. Companions `state-list` (`country_id`, `:5193-5217`) and `city-list` (`state_id`, `:5219-5243`). The store-level serviceability fact exists only as `shipping_zones.country_id`/`state_id` (`matrix_cart_coupon_shipping.md` row 18) and no endpoint lists it.
- **Deltas:** elements are `{id,name}` objects, not strings: a map cannot be appended to a `List<String>` unless translated (client-observed); unrestricted vs restricted; no `search`; envelope.
- **Auth:** `custom.auth` (so a guest with no token gets 401).
- **Reusable:** `Country`/`State`/`City` models (`SS:app/Models/{Country,State,City}.php`), `ShippingZone`.
- **Required future SS work:** a store-scoped "serviceable countries/states" endpoint derived from `shipping_zones`, with optional name search.
- **Evidence:** `FL:address_repository.dart:18-27,52-62`; `SS:ApiController.php:5179-5243`; `SS:routes/api.php:91-93`.

### 8. `deliveryRestrictedZipList` (MISSING; same as `matrix_cart_coupon_shipping.md` row 19)
- **FL:** GET `/api/v1/customer/get-restricted-zip-list?guest_id={id}[&search={zip}]` (`FL:address_repository.dart:33,45`); bare array of `{id, zipcode}` (`FL:restricted_zip_model.dart`; `address_controller.dart:43-55`). Requested on every open of the add-address screen (`add_new_address_screen.dart:106-107`).
- **SS:** NONE. No route, and no zip concept in shipping: zones are `(country_id, state_id)` only; `delivery_addresses.postcode` is an unconstrained nullable integer (`SS:database/migrations/2023_12_18_062620_create_delivery_addresses_table.php`). A grep for `restricted|zip` over `app/` and `routes/` finds no delivery-restriction code (the hits are payment-gateway buyer zip codes and store settings).
- **Required future SS work:** a product decision on postcode-level serviceability; if wanted, a table, an endpoint and a string postcode column.
- **Evidence:** `FL:address_repository.dart:29-50`; grep over `SS:app routes`.

### 9. `geocodeUri` (MISSING)
- **FL:** GET `/api/v1/mapapi/geocode-api?lat={lat}&lng={lng}` (`FL:location_repository.dart:19`). The controller expects a raw Google Geocoding payload: `data['status'] == 'OK'` and `data['results'][0]['formatted_address']` (`FL:location_controller.dart:243-253`). Called when the map pin moves.
- **SS:** NONE. A grep for `geocode|place-api|maps.googleapis|distancematrix|mapapi|places/autocomplete` over `app/`, `routes/`, `config/` and `packages/workdo/*/src` finds only the WorkDo `mapApiRoutes()` provider method names and no customer-facing maps proxy. A per-merchant Maps key setting exists in the StoreLocator add-on (see C2; secrets handling: withheld, D-023). CONFIRMED absent as a customer endpoint.
- **Reusable:** none server-side. (The app also holds client-side geocoding packages; not analysed here.)
- **Required future SS work:** either a server-side proxy to the Maps/Places APIs (per-store server key, quota, cache, limits) or an explicit decision that the app calls the provider directly; a merchant setting for the key either way.
- **Evidence:** `FL:location_repository.dart:15-25`; `FL:location_controller.dart:243-253`; grep over repo B.

### 10. `searchLocationUri` (MISSING)
- **FL:** GET `/api/v1/mapapi/place-api-autocomplete?search_text={text}` (`FL:location_repository.dart:30`); response parsed with `PredictionListModel.fromJson` into `suggestions`, and ignored if the body is a JSON list (`FL:location_controller.dart:256-270`). **SS:** NONE (as row 9). **Required work:** as row 9.

### 11. `placeDetailsUri` (MISSING)
- **FL:** GET `/api/v1/mapapi/place-api-details?placeid={id}` (`FL:location_repository.dart:41`); `PlaceDetailsModel.fromJson` -> lat/lng (`FL:location_controller.dart:188-200`). **SS:** NONE (as row 9). **Required work:** as row 9.

### 12. `distanceMatrixUri` (UNKNOWN) and 13. `chatWithDeliveryMan` (UNKNOWN)
- Both are declared with the same path `/api/v1/mapapi/distance-api` (`FL:app_constants.dart:219-220`). `grep AppConstants.distanceMatrixUri|chatWithDeliveryMan` over `lib/` finds no call site, so request and response contracts are not derivable. **SS:** NONE (as row 9). **Required work:** none until a Flutter call site exists.

### 14. `getWishListUri` (EXISTS_DIFFERENT_SHAPE)
- **FL:** GET `/api/v1/customer/wish-list?search={urlencoded}` (`FL:wishlist_repository.dart:17-18,30-31`). Response `data` is a bare array; each element -> `WishlistModel.fromJson`: `id, customer_id, product_id, created_at, updated_at, product_full_info` (a full 6Valley `Product`: price, discount, reviews, thumbnail object, clearance sale...) (`FL:wishlist_controller.dart:55-78`; `wishlist_model.dart`). Loaded at dashboard start for logged-in users (`FL:dashboard_screen.dart:63`), on opening the wishlist screen, after each removal, and for the search box.
- **SS:** POST `/api/{slug}/wishlist-list` body: the identity field (D2) -> `ApiController@wishlist_list` (`SS:routes/api.php:75`; `ApiController.php:1803-1837`): a `Wishlist::with('ProductData')` list, `paginate(10)`. Envelope `{count:<cart count>, max_price:0, status:1, message:'Wishlist get successfully.', data:<paginator>}`. Row keys: `id, customer_id, product_id, variant_id, status, store_id, created_at, updated_at`, appended `demo_field, product_name, product_image, variant_name, original_price, final_price` (`SS:Wishlist.php:17-87`) and the relation as `product_data` (a `products` row; Eloquent serialises `ProductData` as snake case, INFERRED).
- **Deltas:** no `product_full_info` (the nested product is the catalog adapter's problem, see `matrix_catalog.md`); no `search`; paginated 10 per page while the app reads one response as the whole list; top-level `count` is the cart count.
- **Errors:** HTTP 401 on some business paths (D4); empty wishlist is success with an empty `data.data` (`!empty($paginator)` is always true, `:1832`).
- **Risks:** authorization: details withheld from the public repository (D-023); each row's appended attributes run `Product::find` several times (N+1, `Wishlist.php:24-87`).
- **Reusable:** `Wishlist` model; web `WishlistController@wishlist` (`:378-409`, session customer; returns rendered HTML) and `@product_wishlist` (`:159-`).
- **Required future SS work:** authorization per D2; `search`; page-size control; embedded product summary compatible with the catalog contract; eager loading.
- **Evidence:** `FL:wishlist_repository.dart:12-36`; `SS:routes/api.php:75`; `SS:ApiController.php:1803-1837`; `SS:Wishlist.php`.

### 15. `addWishListUri` (EXISTS_DIFFERENT_SHAPE)
- **FL:** POST `/api/v1/customer/wish-list/add?product_id={id}` with no body (`FL:wishlist_repository.dart:41-42`). The controller adds the id to its local set before the call, then shows "added" on HTTP 200 and an error snackbar otherwise (`FL:wishlist_controller.dart:20-35`). Guests are blocked by the UI before the call (`FL:favourite_button_widget.dart:31-47`).
- **SS:** POST `/api/{slug}/wishlist` body `{<identity field (D2)>, product_id (required), wishlist_type: "add"}` plus optional `variant_id` -> `ApiController@wishlist` (`SS:routes/api.php:74`; `ApiController.php:1707-1776`). Success: `{count:<cart count>, status:1, message:'<product> added successfully.', data:{message, count:<wishlist count>}}`. Writes a `wishlists` row (`store_id` from the slug) and an `ActivityLog` row (`:1746-1762`).
- **Deltas:** path, `wishlist_type` discriminator, the identity field in the body (D2), `product_id` moves from query to body (the handler reads `$request->product_id`, which also sees the query string, so either works, INFERRED).
- **Errors that look like success:** already added -> HTTP 200 `status:0` "Product already added in Wishlist." (`:1741-1744`); product missing -> HTTP 200 `status:0` (`:1735-1738`); HTTP 401 on some business paths (D4).
- **Risks:** authorization: details withheld from the public repository (D-023).
- **Reusable:** `Wishlist`, `ActivityLog`; web `WishlistController@product_wishlist` takes the customer from the session (`:171`).
- **Required future SS work:** authorization per D2; idempotent success on duplicate.
- **Evidence:** `FL:wishlist_repository.dart:38-47`; `SS:ApiController.php:1707-1776`.

### 16. `removeWishListUri` (EXISTS_DIFFERENT_SHAPE)
- **FL:** HTTP **DELETE** `/api/v1/customer/wish-list/remove?product_id={id}` (`FL:wishlist_repository.dart:52-53`); on 200 it reloads the list and shows "removed" (`FL:wishlist_controller.dart:37-53`).
- **SS:** the same `POST /api/{slug}/wishlist` with `wishlist_type=remove` (`ApiController.php:1777-1797`): deletes the matching `wishlists` row, writes an `ActivityLog`, returns `{count:<cart count>, status:1, message:'<product> removed successfully to wishlist.', data:{message, count:<wishlist count>}}`. Removing a product that is not in the list is still success. A DELETE to this path is 405 (INFERRED).
- **Required future SS work:** as row 15.
- **Evidence:** `FL:wishlist_repository.dart:49-58`; `SS:ApiController.php:1777-1800`.

### 17. `getCompareList` (WEB_ONLY)
- **FL:** GET `/api/v1/customer/compare/list`, no parameters (`FL:compare_repository.dart:14`). Expects `{compare_lists:[{id, user_id, product_id, created_at, updated_at, product:{...}}]}` (`FL:compare_controller.dart:32-47`; `compare_model.dart`). Called when the compare screen opens (`FL:compare_product_screen.dart:27`).
- **SS:** only a storefront route: `GET {slug}/product-compare-list` -> `Workdo\ProductCompare\...\ProductCompareController@product_compare` (`SS:packages/workdo/ProductCompare/src/routes/web.php:21`; `...ProductCompareController.php:50-66`). It needs `auth()->guard('customers')->user()`; that guard is a **session** guard (`SS:config/auth.php:43-46`) and the route carries only the `web` middleware, so a Sanctum Bearer does not authenticate (INFERRED). It returns `{html: <rendered blade>}` for the latest 2 rows (`->latest()->take(2)`, `ProductCompareController.php:58`), not data. The module's `api.php` is the WorkDo stub `GET v1/productcompare` returning `$request->user()` (`.../src/routes/api.php:14-18`).
- **Schema:** `product_compares(product_id string, customer_id string, store_id)` (`.../2024_09_10_061552_create_product_compares_table.php`); model `Workdo\ProductCompare\app\Models\ProductCompare`.
- **Required future SS work:** a JSON compare list for the authenticated customer, embedding the product summary and attributes (attribute dictionary is itself missing, `matrix_catalog.md` row 40), with a configurable limit.
- **Evidence:** `FL:compare_repository.dart:12-22`; the SS files above.

### 18. `addToCompareList` (WEB_ONLY)
- **FL:** POST `/api/v1/customer/compare/product-store` JSON `{product_id}` (`FL:compare_repository.dart:24-25`); reads `data['message']` and then reloads (`FL:compare_controller.dart:14-30`). Invoked from search results and the compare screen (`FL:search_product_controller.dart:281`; `compare_product_screen.dart:252`).
- **SS:** `GET /{storeSlug}/product_compare/{product_slug}?product_id=` (`web.php:22`) -> `addProductCompare` (`ProductCompareController.php:16-48`): requires the product slug and id to match, a session customer; no cap; a duplicate answers `{success:false, message}`. Returns `{success, message}` (not the ApiResponser envelope).
- **Required future SS work:** as row 17 (a JSON endpoint by product id for the authenticated customer).

### 19. `removeAllFromCompareList` (MISSING)
- **FL:** POST `/api/v1/customer/compare/clear-all` body `{"_method":"delete"}` (`FL:compare_repository.dart:36-37`); reads `data['message']`.
- **SS:** NONE. The only removal is a session-bound storefront route; it redirects back. There is no clear-all.
- **Required work:** clear and single remove for the authenticated customer.

### 20. `replaceFromCompareList` (MISSING)
- **FL:** GET `/api/v1/customer/compare/product-replace?compare_id={id}&product_id={pid}` (`FL:compare_repository.dart:49`); reads `data['message']`.
- **SS:** NONE; replace presupposes a capped list, but the web add path has no cap (it only displays the latest 2). **Required work:** decide the cap, then replace semantics.

### 21. `productRestockRequest` (EXISTS_DIFFERENT_SEMANTICS; same finding as `matrix_cart_coupon_shipping.md` row 7)
- **FL:** POST `/api/v1/cart/product-restock-request`, body built from the cart line: `id, guest_id, variant, quantity, buy_now, shipping_method_exist, shipping_method_id`, the selected choice options by name, `color`, `variant_key`, `digital_variation_price` (`FL:cart_repository.dart:86-123`). Reads `data['message']`, `data['status']` (0 -> error styling) and **`data['topic']`**, an FCM topic the app then subscribes to (`FL:cart_controller.dart:175-190`).
- **SS:** POST `/api/{slug}/notify_user` -> `ApiController@notify_user` (`SS:routes/api.php:116`; `ApiController.php:6490-6537`). Body `user_id` (required), `product_id` (required). It resolves `user_id` against the **merchant** `users` table (`:6516`) and inserts `notify_users(user_id, product_id, store_id)` if absent (`:6523-6530`). Success `{status:1, message:'User notify successfully.', data:{point:'User notify successfully.'}}`.
- **Why different semantics:** the identity is a merchant user, `notify_users.user_id` is a FK to `users` (`SS:database/migrations/2024_03_21_084240_create_notify_users_table.php`); there is no variant, no topic, no `status` in `data`. A customer id would resolve to an unrelated merchant or fail with "User not found."
- **Delivery side:** the only consumer is the product-update path: for each `NotifyUser` row of the product it loads `User::find(user_id)->firebase_token` and sends a legacy-FCM message via `Utility::sendFCM`, then deletes the row (`SS:ProductController.php:1607-1624`); gated on the `firebase_enabled` and `fcm_Key` store settings. The `users` table has no `firebase_token`, so no push is sent (`engagement.md` section 2.4, INFERRED). Customer tokens are stored in `customers.firebase_token` and never read for sending.
- **Reusable:** `NotifyUser` (`BelongsToStore`, enforced-scoped; `SS:NotifyUser.php`), email template `Stock Status` (`engagement.md` 2.5), `FirebaseNotificationService::sendToToken` (FCM v1, merchant project; `SS:app/Services/FirebaseNotificationService.php:12-72`).
- **Required future SS work:** a customer-keyed restock subscription (with `variant_id`), an endpoint for the authenticated customer, and a delivery mechanism the client can use (token push or a topic name returned in the response); a customer-capable FCM v1 sender (project decision, `engagement.md` section 18 Q3).
- **Evidence:** `FL:cart_repository.dart:86-128`; `FL:cart_controller.dart:154-195`; `SS:ApiController.php:6490-6537`; `SS:ProductController.php:1607-1624`.

### 22. `productRestockList` (MISSING; same as `matrix_cart_coupon_shipping.md` row 20)
- **FL:** GET `/api/v1/customer/restock-requests/list?[limit=10&]offset={page}` (`FL:restock_repository.dart:27-28`). Response `{data:[{id, product_id, variant, created_at, updated_at, fcm_topic, restock_product_customers_count, product}], total_size, limit, offset}` (`FL:restock_product_model.dart`). At dashboard start (`getAll=true`, no limit) the app subscribes to **every** returned `fcm_topic` (`FL:restock_controller.dart:41-72`; `dashboard_screen.dart:68-69`).
- **SS:** NONE: no read route over `notify_users`; the table is keyed to merchant `users` (row 21). **Required work:** customer-keyed subscriptions, a paginated list with product summary, and a topic/token mechanism.
- **Evidence:** `SS:database/migrations/2024_03_21_084240_create_notify_users_table.php`; `SS:routes/api.php` (no matching route).

### 23. `productRestockDelete` (MISSING; same as `matrix_cart_coupon_shipping.md` row 21)
- **FL:** POST `/api/v1/customer/restock-requests/delete` body `{type, id}` where `type == 'all'` clears the list (`FL:restock_repository.dart:39-40`; `restock_controller.dart:74-92`). Only the status code is used; the local list is edited on 200.
- **SS:** NONE. The only deletion of `notify_users` rows is the push path above (`ProductController.php:1619`). **Required work:** delete by id and delete-all for the authenticated customer.

### 24. `notificationUri` (MISSING)
- **FL:** GET `/api/v1/notifications?limit=10&guest_id=1&offset={n}` (`FL:notification_repository.dart:15-16`). Response `{total_size, limit, offset, new_notification, notification:[{id, sent_by, sent_to, title, description, notification_count, image, image_full_url, status, created_at, updated_at, notification_seen_by:{id, user_id, notification_id, created_at}}]}` (`FL:notification_model.dart`). **Requested from all three home screens on load whether or not the user is logged in** (`FL:home_screens.dart:150`; `fashion_theme_home_screen.dart:121`; `aster_theme_home_screen.dart:135`) and from the notification screen; errors surface through `ApiChecker` (`FL:notification_controller.dart:15-36`).
- **SS:** NONE. There is no customer notification table, route or service (`customers_auth.md` 4.9; `engagement.md` 2.3). What exists is merchant/courier only: `GET /api/admin/notification` (`SS:routes/api.php:171`) lists `StoreNotification` rows for the merchant's store, and the courier `register-device`/`notifications*` routes (`:346-349`). `customers.firebase_token` is written at register (`AuthController.php:84`) and never read for sending. `Customer` uses `Notifiable` (`SS:Customer.php:21`) but there is no database-notification table: the only `Schema::create('notifications')` in the tree is the SMS addon's merchant template table `(module, action, permissions, created_by)` (`SS:packages/workdo/SMS/src/database/migrations/2024_04_08_045951_create_notifications_table.php:15-22`), guarded by `hasTable`, which would collide with Laravel's database-notification schema if both were needed.
- **Reusable:** `StoreNotification` / `store_notifications` as a schema pattern (title, message, type, reference, data, is_read, push_sent; `SS:app/Models/StoreNotification.php`, `engagement.md` 2.1); `FirebaseNotificationService` (merchant FCM v1 project); the pagination style of `DashboardController@noti` (`paginate(20)`).
- **Risks:** the legacy notification model is a store-level broadcast (`sent_to`, `notification_count`, per-user `notification_seen_by`); Store Syria has per-recipient merchant rows only. Which Firebase project would serve customers is an open question (`engagement.md` section 18 Q3).
- **Required future SS work:** a customer notification store (store, customer or broadcast, title, body, image, type, data, read state), a list for the authenticated customer with limit/offset (or page) and an unread counter, a customer FCM v1 sender and token registration endpoint; collision-free table naming.
- **Evidence:** `FL:notification_repository.dart:12-28`; `SS:routes/api.php:171,346-349`; `SS:Customer.php:21`; the SMS migration above.

### 25. `seenNotificationUri` (MISSING)
- **FL:** GET `/api/v1/notifications/seen?id={id}&guest_id=1` (`FL:notification_repository.dart:26-27`): a state-changing GET; only HTTP 200 is used, after which the list is reloaded (`FL:notification_controller.dart:39-47`). Called when a notification item is tapped (`FL:notification_item_widget.dart:23`).
- **SS:** NONE. Merchant/courier equivalents exist for the courier only (`POST /api/admin/notifications/mark-as-read`, `GET .../mark-all-as-read`, `SS:routes/api.php:348-349`; guard `deliveryboy`); the merchant list has no mark-as-read (`engagement.md` 2.1). **Required work:** with row 24, a mark-seen (POST) endpoint for the authenticated customer.

## 5. Reusable Store Syria services and models (for a future adapter, even where no API exists)

| Asset | Where | What it offers | Caveat |
|---|---|---|---|
| `Customer` | `SS:app/Models/Customer.php` | identity, `name` accessor, Sanctum tokens, `profile_image`, `firebase_token`, `mobile` | caveats withheld (D-023) |
| `DeliveryAddress` | `SS:app/Models/DeliveryAddress.php` | address row with appended country/state/city names | `postcode` integer, `city_id` FK, no lat/lng/e-mail/billing columns |
| `Country`, `State`, `City` | `SS:app/Models/` | global geo dictionary, `country-list`/`state-list`/`city-list` | not store-restricted |
| `ShippingZone` | `SS:app/Models/ShippingZone.php` | per-store `(country_id, state_id)` serviceability | no endpoint lists it |
| `Wishlist` | `SS:app/Models/Wishlist.php` | per-store wishlist rows with product summary attributes | appended attributes are N+1 |
| `ProductCompare` | `SS:packages/workdo/ProductCompare/src/app/Models` | `(product_id, customer_id, store_id)` rows | web only, string columns |
| `NotifyUser` | `SS:app/Models/NotifyUser.php` | back-in-stock subscription storage and push trigger (`ProductController.php:1607-1624`) | keyed to merchant `users`; legacy FCM sender |
| `FirebaseNotificationService` | `SS:app/Services/FirebaseNotificationService.php` | FCM HTTP v1 send-to-token | wired to the merchant Firebase project (`config/services.php`) |
| `StoreNotification` | `SS:app/Models/StoreNotification.php` | notification row/state pattern | merchant principal only |
| Web `AccountProfileController` | `SS:app/Http/Controllers/AccountProfileController.php` | `profile_update`, `saveAddress` (full_name/phone) | session guard, redirects/HTML; `add_address`/`update_addressbook_data` call the API handlers |
| Web `WishlistController` | `SS:app/Http/Controllers/WishlistController.php` | session-bound add/remove/list | returns HTML for the list |
| `upload_theme_image` | `SS:app/Helper/helper.php:297-330` | file upload helper | caveats withheld (D-023) |

## 6. Consolidated future Store Syria development (backend work only; nothing here changes the Flutter app)

P0 (security / correctness, needed before any customer-account adapter is safe):
1. Authorization of the handlers in this domain (D2): details withheld from the public repository (D-023).
2. Return a proper status for business errors or document the `status` contract (D4).
3. Logging/privacy of these routes (D6): details withheld from the public repository (D-023).

P1 (functional gaps blocking parity):
4. Address model: persist contact name, phone, instructions, type; add latitude/longitude, billing flag and contact e-mail if the product keeps them; string postcode; server-side name->id resolution and city/state/country consistency; return the created row; fix default-address reset.
5. Profile: a "me" read (authorization per D2) with image object and (when the features exist) wallet/loyalty/referral/order counters; single update call accepting phone and image; password change that re-authenticates the user (current password plus a confirmed new password); e-mail/phone uniqueness and verification.
6. Wishlist: authorization per D2, idempotent add, `search`, page size, product summary shaped for the catalog contract.
7. Customer notification store, list, unread count, mark-seen, token registration and a customer FCM v1 sender.
8. Customer-keyed restock subscriptions with variant, list and delete, plus a delivery mechanism the client can subscribe to.

P2 (decisions / lower urgency):
9. Store-scoped serviceable countries/states (and a decision on postcode-level serviceability).
10. Maps proxy or a documented "client calls the provider" decision, with a per-store key setting.
11. JSON compare API (list, add, remove, clear) with an agreed cap.

## 7. Open questions (UNKNOWN)

1. Is the `_method` override honoured for JSON POST bodies on Store Syria (rows 2, 6, 19)? `vendor/` is absent, so Laravel/Symfony request internals cannot be read.
2. Does production have the same `wishlists`, `delivery_addresses`, `notify_users` and `product_compares` schemas as the tree (the `_gate_f_pending/README.md` list shows other live tables with no migration)? No database dump is available.
3. What `GeneaLabs` cache invalidation does for `Wishlist`/`DeliveryAddress` writes performed through raw `update()` / `delete()` calls (`:3541,4434,5879`)?
4. Which Firebase project and sender will serve customer push (rows 21, 24)? Only merchant and courier projects are configured by env key.
5. A file-handling question on the `update-user-image` upload path (input validation): details withheld from the public repository (D-023).
6. Whether the app's legacy `guest_id` semantics (signed-out address and wishlist use) are in scope: Store Syria has no guest model (`matrix_auth.md` finding 2), so every row here requires a customer token.

## 8. Evidence index

- Flutter: `lib/utill/app_constants.dart:90-99,139-140,170-173,194-199,213-220,268-274`; repositories `lib/features/{wishlist,profile,address,notification,restock,compare,location}/domain/repositories/*_repository.dart` and `lib/features/cart/domain/repositories/cart_repository.dart:85-128`; controllers `lib/features/{wishlist,profile,address,notification,restock,compare,location,cart}/controllers/*.dart`; models `lib/features/*/domain/models/*.dart` (profile, address, restricted_zip, wishlist, notification, restock_product, compare); screens `add_new_address_screen.dart:85-120,196-201,690-760`, `profile_screen.dart:100-135`, `favourite_button_widget.dart:28-85`, `dashboard_screen.dart:55-70`, the three home screens; `lib/data/datasource/remote/dio/dio_client.dart:62-70,121-136`; `lib/data/datasource/remote/exception/api_error_handler.dart:51-60`; `lib/helper/api_checker.dart`; `test/goldens/legacy_endpoints.txt`.
- Store Syria: `routes/api.php:74-75,91-102,116,125-126,171,346-349`; `app/Http/Controllers/Api/ApiController.php:1707-1868,3459-3544,4390-4441,5179-5348,5772-5927,6490-6537`; `app/Http/Middleware/{CustomAuth,APILog}.php`; `app/Traits/ApiResponser.php:26-66`; `app/Models/{Wishlist,DeliveryAddress,NotifyUser,Customer,Country,State,City,StoreNotification}.php`; `app/Http/Controllers/{AccountProfileController,WishlistController,ProductController}.php` (`AccountProfileController.php:93-157,229-260,277-354,389-407`; `WishlistController.php:159-200,378-409`; `ProductController.php:1607-1624`); `app/Services/FirebaseNotificationService.php:12-72`; `app/Helper/helper.php:297-330,2404-2409`; `packages/workdo/ProductCompare/src/{routes/web.php,routes/api.php,app/Http/Controllers/ProductCompareController.php,database/migrations/2024_09_10_061552_create_product_compares_table.php}`; `packages/workdo/SMS/src/database/migrations/2024_04_08_045951_create_notifications_table.php`; `database/migrations/{2023_12_18_062620_create_delivery_addresses_table,2024_01_22_040531_create_wishlists_table,2024_03_21_084240_create_notify_users_table}.php`; `config/{auth,filesystems,tenancy}.php`; `bootstrap/app.php:50-54`.
- Sibling reports: `customers_auth.md` (sections 0, 1.2, 3.1-3.4, 4.5-4.9, 10-11), `engagement.md` (sections 0, 2, 12, 15, 17-18), `matrix_auth.md` (C1-C12), `matrix_cart_coupon_shipping.md` (rows 7, 18-21), `matrix_catalog.md` (row 40).

## Skeptic review (independent)

- Reviewer: independent skeptic pass, 2026-10-21. Repo B read at `1eebc721463c85aaf527ff7f669371e9fa1d050f` (`git rev-parse HEAD` re-run, read-only; nothing was edited, staged or executed there; `.env` not opened). Repo A read at `9b4206c0`. `vendor/` is absent, so every statement about Laravel/Sanctum/Eloquent internals below is labelled INFERRED.
- Method: I tried to refute, not to confirm. I re-read `routes/api.php` (all of it), `CustomAuth.php`, `APILog.php`, `ApiResponser.php`, every handler the matrix cites in `Api/ApiController.php`, the four models and three migrations, the ProductCompare and StoreLocator addon routes/controllers/migrations, `AccountProfileController`/`WishlistController`, `routes/customer.php:196-312`, `config/{auth,tenancy,filesystems}.php`, `bootstrap/app.php`; on the Flutter side `app_constants.dart` (all 25 constants), the seven repositories, the controllers/screens behind each call site, `api_response.dart`, `api_error_handler.dart`, `dio_client.dart` and `test/goldens/legacy_endpoints.txt`. All 25 rows were touched; rows 1-8, 14-25 were checked line by line against handler code.
- **Verdict: MINOR_CORRECTIONS.** The load-bearing claims survive: every Store Syria route named exists with the stated verb and middleware, every MISSING / WEB_ONLY row is genuinely unrouted for the API, the response-shape claims match the controller code, every Flutter constant/verb/path/line is right, the 25-row status tally adds up (5+2+4+10+2+2), and 0 EXISTS_COMPATIBLE is correct. I found 8 corrections (none flips a MISSING/EXISTS verdict; one re-label recommended for row 3), listed in section B.

### A. Re-verified and CONFIRMED (attempted refutation failed)

| Matrix claim | Evidence I re-read | Result |
|---|---|---|
| All customer routes are `POST /api/{slug}/<action>` with `custom.auth` + `APILog`; `/api` prefix | `SS:routes/api.php:74,75,91-102,116` (only `wishlist`, line 74, lists `APILog` before `custom.auth`; the order does not matter to any claim); prefix at `SS:app/Providers/RouteServiceProvider.php:62`; aliases `SS:bootstrap/app.php:19-23` | CONFIRMED |
| `custom.auth`: missing/invalid bearer is 401 | `SS:CustomAuth.php:51-57` (Sanctum `findToken`; default guard stays `web`, `SS:config/auth.php:16-18`) | CONFIRMED |
| Envelope `{max_price, [count], status, message, data}`; errors are HTTP 200 `status:0` unless a 401 is passed | `SS:ApiResponser.php:26-44,54-66` (`max_price` always emitted because `isset(0)` is true) | CONFIRMED |
| Customer `login` is not routed on the API | `SS:routes/api.php` has only `adminlogin` (47,134, `DashboardController::login`, `User` only, `DashboardController.php:666-687`) and `delivery-login` (333); `AuthController::login` exists (`AuthController.php:137`) but no route points at it | CONFIRMED |
| Row 1 `user-detail` payload keys, `city` always `''`, 401 on unknown id | `SS:ApiController.php:5302-5348` (keys 5328-5340; `$DeliveryAddress->city` read at 5338; no `city` column or accessor, `SS:DeliveryAddress.php`, migration) | CONFIRMED |
| Row 2 three separate handlers; `telephone`->`mobile`; `password` min 8; image is an uploaded file | `SS:ApiController.php:5245-5300` (5278-5289), `5772-5811`, `5888-5927`; `SS:helper.php:297-330` (file upload helper; handling details withheld, D-023) | CONFIRMED |
| Row 3 `address-list`: `paginate(1000)`, always-true `!empty($paginator)` | `SS:ApiController.php:1839-1868` (1861, 1863) | CONFIRMED |
| Row 4 `add-address` rules and persisted columns; default-reset bug | `SS:ApiController.php:3466-3544` (rules 3468-3509, persisted 3525-3537, reset 3541 can leave a second default, INFERRED from builder semantics); `postcode` INTEGER, `city_id` FK: migration `2023_12_18_062620_create_delivery_addresses_table.php:24,30-33` | CONFIRMED |
| Row 5 `update-address`: does not write `full_name/phone/type/delivery_instructions` (see D2) | `SS:ApiController.php:4390-4441` (4437) | CONFIRMED |
| Row 6 `delete-address`: request and response shape (see D2) | `SS:ApiController.php:5865-5886` | CONFIRMED |
| Row 7 `country-list`: every row of the platform-global `countries`; `state-list`/`city-list` | `SS:ApiController.php:5179-5243`; `SS:Country.php` has no `store_id`; `ShippingZone` is `(country_id, state_id, store_id)`, migration `2023_12_19_055003_create_shipping_zones_table.php:17-20`; `delivery-list` (`ApiController.php:4981-4992`) returns shipping methods of the first zone, not countries, so "no endpoint lists it" holds | CONFIRMED |
| Row 8 no zip/postcode serviceability | grep for `pincode|pin_code|zipcode|zip_code|postal_code` over `app database packages routes config`: only payment gateways, POS print, the merchant's own `store_zipcode` setting (`DashboardController.php:5845,7529`) and `StoreLocator.pincode` (the store's own address) | CONFIRMED |
| Rows 14-16 wishlist: add/remove through one handler with `wishlist_type`; duplicate add = HTTP 200 `status:0`; remove of absent item = success; `count` is the cart count | `SS:ApiController.php:1707-1800` (1741-1744, 1746-1776, 1777-1797); list `1803-1837` (1825, 1833); `SS:Wishlist.php:9-11` (`Cachable` only); migration `2024_01_22_040531_create_wishlists_table.php` | CONFIRMED |
| Rows 17-20 compare is storefront-only | `SS:packages/workdo/ProductCompare/src/routes/web.php:20-24` (`web` group only; list 21, add 22, remove 23; the merchant `auth` group at 17-18 is a resource with no customer use), `routes/api.php:17-18` is the stub `GET v1/productcompare` returning `$request->user()`; controller `ProductCompareController.php:16-48,50-66` (`->latest()->take(2)` at 58); `SS:config/auth.php:43-46` customers guard is `session`; `customer_id`/`product_id` are strings (migration) | CONFIRMED (bearer not accepted = INFERRED) |
| Row 21 `notify_user` keyed to merchant `users` | `SS:ApiController.php:6490-6537` (`Product::find` 6511, merchant `users` lookup 6516, raw insert 6527-6529, success body 6533); migration `2024_03_21_084240_create_notify_users_table.php` (`user_id` FK to `users`); `users` has no `firebase_token`, only `customers` does (`2023_12_15_112855_create_customers_table.php:32,64`); sender is legacy FCM (`SS:Utility.php:3323,3330` `fcm.googleapis.com/fcm/send`) | CONFIRMED |
| Rows 24-25 notifications: no customer route/table | `GET admin/notification` is merchant (`routes/api.php:171`, `DashboardController::noti` 590-608, filters by merchant `current_store`); courier routes 347-349; `store_notifications` has `store_id`/nullable `user_id`, no customer column (`2026_08_03_123739_create_store_notifications_table.php`); no `->notify(` on customers except password reset (`Customer.php:187`) | CONFIRMED |
| Reusable class names are real | `Customer`, `DeliveryAddress`, `Country`, `State`, `City`, `ShippingZone`, `ActivityLog`, `Wishlist`, `NotifyUser`, `StoreNotification` in `SS:app/Models/`; `SS:app/Services/FirebaseNotificationService.php:12-72` (`sendToToken`, FCM v1); `Workdo\ProductCompare\app\Models\ProductCompare`; `AccountProfileController`, `WishlistController`; `upload_theme_image` is a helper function (`helper.php:297`) | CONFIRMED |
| Tenancy facts D5 | withheld (D-023) | CONFIRMED |
| Flutter: all 25 constants, paths and line numbers | `FL:lib/utill/app_constants.dart:90-99,139-140,170-173,194-199,214-220,268-274`; golden lines `test/goldens/legacy_endpoints.txt:35,51-54,61-67,88-89,95,98-100,112-117` | CONFIRMED |
| Flutter verbs and bodies | GET `customer/info` (`profile_repository.dart:20`); multipart POST with only `Authorization`, `_method=put`, `f_name/l_name/phone/email[/password]`, `image` part (`:39-74`); address list GET with `guest_id` (`address_repository.dart:67-69`); delete = POST + `{_method: delete}` (`:78-80`); add/update POST `AddressModel.toJson()` (`:92,104`; `address_model.dart:55-74`); wishlist GET `?search=`, POST add with no body, HTTP DELETE remove (`wishlist_repository.dart:17,41-42,52-53`); compare GET / POST `{product_id}` / POST `{_method: delete}` / GET `?compare_id=&product_id=` (`compare_repository.dart:14,24-25,35-37,48-49`); restock GET `?[limit=10&]offset=` and POST `{type,id}` (`restock_repository.dart:27-28,39-40`); notifications GET `?limit=10&guest_id=1&offset=` and GET `seen?id=&guest_id=1` (`notification_repository.dart:15-16,26-27`); mapapi GETs (`location_repository.dart:18-19,29-30,40-41`); restock request POST (`cart_repository.dart:86-128`) and `subscribeToTopic(data['topic'])` (`cart_controller.dart:175-190`) | CONFIRMED |
| Flutter cold-path claims | notification list requested before any login check in `home_screens.dart:150`, `fashion_theme_home_screen.dart:121`, `aster_theme_home_screen.dart:135`; add-address screen requests both restricted lists on open (`add_new_address_screen.dart:104-107`); wishlist and restock loaded at dashboard start only when logged in (`dashboard_screen.dart:61-69`); 401 clears the session (`api_error_handler.dart:51-60`); headers `dio_client.dart:62-70`; no row is in `_cacheableEndpoints` | CONFIRMED |
| Rows 12-13 have no call site | `grep distanceMatrixUri\|chatWithDeliveryMan\|distance-api` over `lib/` and `test/`: only the two declarations (`app_constants.dart:219-220`) | CONFIRMED |
| Cross-matrix consistency | rows 7, 8, 21, 22, 23 agree with `matrix_cart_coupon_shipping.md` rows 18, 19, 7, 20, 21; rows 9-13 agree with `matrix_config_theme_seller_misc.md` rows 10-14 (that file notes the duplication at its line 58); rows 24-25 are cross-referenced from `matrix_engagement.md:50` | CONFIRMED (dedupe by constant name when merging) |

### B. Corrections and additions

**C1. `notify_users` has two consumers, not one (rows 21 and 23, section 5 `NotifyUser` row). Minor; no status change.**
- Matrix: "the only consumer is the product-update path ... `ProductController.php:1607-1624`" (row 21) and "the only deletion of `notify_users` rows is the push path above (`ProductController.php:1619`)" (row 23).
- Code: the same loop exists in `SS:packages/workdo/AuctionProduct/src/app/Http/Controllers/AuctionProductController.php:1467-1475` (`NotifyUser::where('product_id')->get()`, `User::find($value->user_id)`, `Utility::sendFCM`, `NotifyUser::...->delete()` at 1475). Same keying (merchant `users` id, no `firebase_token`), so "delivered to nobody" still holds, but a customer-keyed redesign has two call sites to change and one of them lives in an addon. CONFIRMED.

**C2. A per-merchant Maps key setting and a server-side geocode call exist in the StoreLocator add-on (rows 9-11, row 9 "Required future SS work", section 6 item 10). Statuses stay MISSING.**
- Matrix row 9: the grep "finds only the WorkDo `mapApiRoutes()` provider method names, no maps proxy or key setting". As worded this is imprecise: a per-merchant Maps key setting exists in the StoreLocator add-on (secrets handling: details withheld from the public repository (D-023)).
- What it is not: it geocodes the store's own address for the merchant, with no customer route and no reverse-geocode/autocomplete/place-details. The Flutter calls (`geocode-api` lat/lng, Places autocomplete, place details) still have no Store Syria counterpart, so MISSING is right.
- Planning effect: the "merchant setting for the key" in the required-work text is partly already there (unrelated to any customer API), so the design question is "reuse or replace the key store", not "invent one". CONFIRMED.

**C3. The web storefront handlers are not drop-in blueprints for section 0 item 7 and the rows 2 and 4 "Reusable" lines. Moderate for planning; no status change.**
- (a) Authorization of the web address handlers: details withheld from the public repository (D-023).
- (b) The web `saveAddress` does not persist the address label: the form posts `address_type` (`SS:resources/views/front_end/pages/address-form.blade.php:11`), validated at `AccountProfileController.php:281`, but `DeliveryAddress::$fillable` has `type`, not `address_type` (`SS:DeliveryAddress.php:13-16`), so `create($data)` (:328) drops it silently; no strict-mode switch exists (grep for `preventSilentlyDiscardingAttributes|shouldBeStrict|unguard` in `app/Providers` is empty). `address.blade.php:50` prints `$address->address_type`, which is not a column. INFERRED (Eloquent mass assignment).
- (c) The storefront also has a combined web handler for more than one profile operation that the matrix does not list; it is the only web handler that combines them like the Flutter single call. Authentication and authorization of the web handlers: details withheld from the public repository (D-023).
- Net: the web handlers need review before they are used as blueprints (details withheld from the public repository (D-023)).

**C4. Wishlist rows will not round-trip `variant_id` (row 14, "Row keys"). Minor; INFERRED.**
- `variant_id` is a real column (migration `2024_01_22_040531_create_wishlists_table.php`) and the add handler stores `$request->variant_id ?? 0` (`SS:ApiController.php:1749`), but `Wishlist` also defines `getVariantIdAttribute()` returning `Product::find(...)->default_variant_id` or `''` (`SS:Wishlist.php:44-52`). Eloquent applies a get-accessor to a serialised attribute that is present in the row, so the JSON `variant_id` is the product's default variant, not the stored one (framework behaviour, vendor absent). Variant-level wishlist state cannot be read back through `wishlist-list`.

**C5. `change-address` nested call in the row 1 risk line (not one of the 25 rows; no status impact).**
- Row 1 "a nested call from `profile_update` and `change_address` reuses this handler (`:5294,5857`)": `profile_update` passes `$slug` (5294) and works; `change_address` calls `$this->user_detail($request)` with no slug (5857), so `getStore('')` (`SS:helper.php:2406-2409`: `'' ?? route()` is `''`) resolves no store and the nested payload is "Store not found." (INFERRED).

**C6. Status-label consistency (judgement call, flagged for the owner).**
- By the file's own rule (`PARTIAL` = "fields or sub-operations that the app needs cannot be expressed"), row 3 `addressListUri` should be `PARTIAL`, not `EXISTS_DIFFERENT_SHAPE`: the matrix itself says "No source for `latitude`, `longitude`, `is_billing`, `email`" and that `contact_person_name` is never written (rows 3 and 4). It is the same gap that makes rows 4 and 5 PARTIAL. Recommended: row 3 -> PARTIAL. If applied, the tally becomes 4 DIFFERENT_SHAPE, 2 DIFFERENT_SEMANTICS, 5 PARTIAL, 10 MISSING, 2 WEB_ONLY, 2 UNKNOWN (still 25).
- Row 14 `getWishListUri` has the same shape of gap (no `search`, no `product_full_info`, C4's `variant_id`); I would keep `EXISTS_DIFFERENT_SHAPE` only because the matrix explicitly hands the nested product to the catalog adapter. Owner's call.

**C7. Input validation differences between add and update address (rows 4, 5). Minor precision.**
- Details withheld from the public repository (D-023). Rows 4 and 5 keep the shared adapter requirement: `country`/`state` are ids, so names must be resolved server-side.

**C8. Flutter-side availability behaviour when an absent route is called (rows 9, 10, 22). Risk facts only; no client change proposed here.**
- Details withheld from the public repository (D-023).

### C. Things I tried to refute and could not
- A hidden customer-capable route for compare, restock, notifications or maps in any `packages/workdo/*/src/routes/api.php` (all are 1-2 line stubs; `Api` and `ProductCompare` stubs are `auth:sanctum` `v1/...` returning `$request->user()`; the SMS, RewardClubPoint, RecentOrders, StoreLocator and Subscribe stubs are `auth:api` and return the user). None serves customer data.
- A zip/postcode restriction table or endpoint (row 8): none.
- A customer notification table or database-notification usage (rows 24-25): none; `store_notifications` is merchant-only.
- The count of 25 constants and the golden-file line numbers: exact.
- Any other `/api/v1/customer/*` constant that this matrix orphaned: every `customer/*` golden entry (lines 50-100) is claimed here or by the auth, engagement or orders matrices.

### D. Not verifiable from the tree (stays UNKNOWN or INFERRED)
- Whether a JSON-body `_method` is honoured (open question 1): Laravel normally copies a JSON body into `$request->request` and enables method override, which would make rows 2, 6, 19 resolve to a DELETE/PUT with no route, but the framework source is not in the tree.
- Whether GET to a `POST`-only path is 405 or reaches a web catch-all route (D1): not traced.
- GeneaLabs cache invalidation for raw `update()`/`delete()` (open question 3), and production schema drift (open question 2).
- Anything about the live `[legacy:host_api]` backend: neither repo contains it.

### E. Net effect on the matrix
- Statuses: no MISSING, WEB_ONLY, UNKNOWN or EXISTS_DIFFERENT_SEMANTICS verdict changes. One recommended re-label (row 3 -> PARTIAL, C6).
- Text to amend when the matrix is next regenerated: C1 (two `notify_users` consumers), C2 (existing StoreLocator key setting and server-side geocode), C3 (do not call the web handlers safe blueprints), C4 (`variant_id` accessor), C5 (`change-address` nested call), C7 and C8 (withheld, D-023).
