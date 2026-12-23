# API contract matrix: domain `auth` (Flutter customer app vs Store Syria)

- Flutter repo A: `/home/user/app-unlock` @ `9b4206c0` (client-side contract read from `lib/`; the legacy 6Valley backend at `API_BASE_URL` is NOT in either repo, so request/response shapes below are "client-observed": what the Dart code sends and reads).
- Store Syria repo B: `/home/user/syriastore98` @ `1eebc721463c85aaf527ff7f669371e9fa1d050f` (HEAD re-confirmed with `git rev-parse`; read-only; `git fetch` was NOT run because it writes to `.git`, so the drift check against `origin/main` is NOT done by this file).
- Written 2026-10-21 by the matrix_auth agent. Inputs: the eight reader reports under `scratchpad/storesyria/` plus my own re-read of `routes/api.php`, `Api/AuthController.php`, `Api/ApiController.php` (user_delete, subscribe, base_url, profile handlers), `Middleware/CustomAuth.php`, `Traits/ApiResponser.php`, `Models/Customer.php`, `Models/Utility.php`, `Customer/Auth/CustomerLoginController.php`, `Providers/RouteServiceProvider.php`, `bootstrap/app.php`, `composer.json`, the `customers` migration, and `git show f33e8525 -- routes/api.php`.
- Evidence labels: **CONFIRMED** (read in code at the commit above), **INFERRED** (deduced; vendor/ is not installed so Laravel/Sanctum framework internals could not be read), **UNKNOWN**. Paths prefixed `SS:` are in repo B, `FL:` in repo A. No secret values appear here.

## 0. Verdict

Of 26 Flutter auth-domain constants: **0 EXISTS_COMPATIBLE, 2 EXISTS_DIFFERENT_SHAPE, 5 EXISTS_DIFFERENT_SEMANTICS, 2 PARTIAL, 17 MISSING, 0 WEB_ONLY, 0 UNKNOWN.** (Rows where a web storefront equivalent exists, such as web login and web SMS-OTP password reset, are recorded inside the row, because the API endpoint the Flutter call needs does not exist.)

1. **There is no customer login on the Store Syria API.** `AuthController@login` exists (`SS:app/Http/Controllers/Api/AuthController.php:137-211`) but is not routed; its route was deleted in `f33e8525` (2026-10-11; `git show f33e8525 -- routes/api.php` shows `-Route::post('{slug}/login', ...)`). A customer can register but cannot sign in again through the API. CONFIRMED.
2. **No anonymous/guest access.** Every `*-guest` route carries `custom.auth`, which answers 401 without a Bearer (`SS:routes/api.php:61,64,66,73,77,80,83,85,105,112,118,120`; `SS:app/Http/Middleware/CustomAuth.php:51-58`). There is no `get-guest-id` or guest-token issuer. The Flutter `guest_id` model has no server counterpart. CONFIRMED.
3. **Password reset, OTP verification and account deletion have no drop-in Store Syria counterpart.** The nearest routes (rows 12, 13, 20, 25) are not mapped to the Flutter calls; the endpoints the adapter needs are tracked as AUTH-GAP-05 and AUTH-GAP-10 (handler detail withheld from the public repository, D-023). CONFIRMED.
4. **Every phone/OTP/Firebase flow in the Flutter app has no API counterpart** (check-phone, resend, verify-phone, verify-otp for login, firebase-auth-*, registration-with-otp). Server-side phone OTP exists only in the web storefront for password reset, session-bound, and its backing table `otp_integrations` has no migration (`SS:database/migrations/_gate_f_pending/README.md:47`). CONFIRMED.
5. **Envelope and error semantics differ from what the Flutter client parses on every row**: Store Syria wraps everything as `{status, message, data}` and returns HTTP 200 for business errors; Flutter reads top-level `token`/`temporary_token`/`message` and treats HTTP 200 as success. CONFIRMED on both sides (see section 2).
6. **OTP length mismatch**: Flutter's OTP input accepts exactly 6 digits (`FL:lib/features/auth/screens/otp_verification_screen.dart:153`, `FL:lib/features/auth/controllers/auth_controller.dart:1037-1045`); the length of the Store Syria API OTP differs from that. CONFIRMED.

## 1. Scope: Flutter constants included

All from `FL:lib/utill/app_constants.dart` (line numbers there). 26 constants, 26 rows (two pairs share a path but have different payloads, so they are separate rows).

| # | Constant | Path | Line |
|---|---|---|---|
| 1 | `registrationUri` | `/api/v1/auth/register` | 44 |
| 2 | `loginUri` | `/api/v1/auth/login` | 45 |
| 3 | `logOut` | `/api/v1/auth/logout` | 69 |
| 4 | `forgetPasswordUri` | `/api/v1/auth/forgot-password` | 112 |
| 5 | `sendOtpToPhone` | `/api/v1/auth/check-phone` | 149 |
| 6 | `resendPhoneOtpUri` | `/api/v1/auth/resend-otp-check-phone` | 150 |
| 7 | `verifyPhoneUri` | `/api/v1/auth/verify-phone` | 151 |
| 8 | `socialLoginUri` | `/api/v1/auth/social-customer-login` | 152 |
| 9 | `sendOtpToEmail` | `/api/v1/auth/check-email` | 153 |
| 10 | `resendEmailOtpUri` | `/api/v1/auth/resend-otp-check-email` | 154 |
| 11 | `verifyEmailUri` | `/api/v1/auth/verify-email` | 155 |
| 12 | `resetPasswordUri` | `/api/v1/auth/reset-password` | 156 |
| 13 | `verifyOtpUri` | `/api/v1/auth/verify-otp` | 157 |
| 14 | `verifyProfileInfo` | `/api/v1/auth/verify-profile-info` | 191 |
| 15 | `firebaseAuthTokenStore` | `/api/v1/auth/firebase-auth-token-store` | 192-193 |
| 16 | `checkEmailUri` | `/api/v1/auth/check-email` | 249 |
| 17 | `checkPhoneUri` | `/api/v1/auth/check-phone?phone=` | 250 |
| 18 | `firebaseAuthVerify` | `/api/v1/auth/firebase-auth-verify` | 251 |
| 19 | `registerWithOtp` | `/api/v1/auth/registration-with-otp` | 252 |
| 20 | `verifyTokenUri` | `/api/v1/auth/verify-token` | 253 |
| 21 | `existingAccountCheck` | `/api/v1/auth/existing-account-check` | 254-255 |
| 22 | `registerWithSocialMedia` | `/api/v1/auth/registration-with-social-media` | 276-277 |
| 23 | `tokenUri` | `/api/v1/customer/cm-firebase-token` | 138 |
| 24 | `getGuestIdUri` | `/api/v1/get-guest-id` | 222 |
| 25 | `deleteCustomerAccount` | `/api/v1/customer/account-delete` | 169 |
| 26 | `setCurrentLanguage` | `/api/v1/customer/language-change` | 275 |

Rows 1-22 are the `/api/v1/auth/*` set; 23-26 are the four named non-`auth/` paths. The golden `FL:test/goldens/legacy_endpoints.txt:5-25,50,60,68,111` pins the same 25 distinct paths (rows 9 and 16 share one path).

**Judged to belong elsewhere (not rows here, listed so the other matrices pick them up):**
- `customerUri` `/api/v1/customer/info` and `updateProfileUri` `/api/v1/customer/update-profile` (`app_constants.dart:94-95`): profile domain. The client refetches the profile after sign-up and after contact verification (`FL:lib/features/auth/widgets/sign_up_widget.dart:84`, `FL:auth_controller.dart:922`); the Store Syria nearest are `user-detail` / `profile-update`, which are covered by the profile matrix (`matrix_customer_account.md`).
- `mergeGuestCart` `/api/v1/cart/get-merge-guest-cart` (`app_constants.dart:209`): cart domain; depends on the guest model missing here (row 24).
- `configUri` `/api/v1/config` (`app_constants.dart:89`): config domain; its `customer_verification{status,phone,email,firebase}` object (`FL:lib/features/splash/domain/models/config_model.dart:1018-1046`) selects which of the verification flows in rows 5-22 run. Store Syria has no equivalent (`POST {slug}/` returns only `base_url,image_url,payment_url`, `SS:ApiController.php:4443-4449`).
- SharedPreferences keys in the same file (`userLoginToken`, `guestId`, `guestCartId`, ...) are not endpoints.

## 2. Cross-cutting contract deltas (apply to every row; rows only repeat what is row-specific)

| # | Aspect | Flutter (client-observed) | Store Syria (CONFIRMED unless marked) |
|---|---|---|---|
| C1 | Path | `{API_BASE_URL}/api/v1/<group>/<action>` (`FL:app_constants.dart`) | `{host}/api/{slug}/<action>`; `{slug}` = `stores.slug`, mutable (`SS:routes/api.php:46-131,408`). No version segment. |
| C2 | HTTP verbs | GET for logout, get-guest-id, account-delete; POST for the rest, several with a `_method: put` body field | Every customer route is POST (`SS:routes/api.php:46-131`). A GET to any of them is 405 (INFERRED). `_method: put` in a JSON body may be honoured by Laravel's method override and turn a POST route into a PUT request that no route matches (INFERRED; Laravel/Symfony internals not readable, vendor/ absent). Affects rows 12, 23, 26. |
| C3 | Content type | `application/json; charset=UTF-8` for all `DioClient` calls (`FL:lib/data/datasource/remote/dio/dio_client.dart:62-70`) | JSON or form accepted (`$request->...`); no problem. |
| C4 | Success envelope | Client reads fields at the top level of `response.data` (`token`, `temporary_token`, `temp_token`, `message`, `user`, `resend_time`, `type`, `guest_id`) | `{max_price:0, status:1, message, data:{...}}` (`SS:app/Traits/ApiResponser.php:26-45`). Payload is under `data`; `max_price` is always present (`isset(0)` is true, `ApiResponser.php:39-42`). |
| C5 | Error envelope | Failure = non-2xx HTTP; `ApiErrorHandler` unpacks `errors[0].message` or `message` (`FL:lib/data/datasource/remote/exception/api_error_handler.dart:34-96`); 401 additionally clears the stored token | Business errors and validation failures are HTTP **200** with `{status:0, message, data:{message}}` (`ApiResponser.php:54-65`; `AuthController.php:47-53`). Only `custom.auth` and a few handlers send 401 (`CustomAuth.php:98-105`; `AuthController.php:242`). Throttle = 429 (INFERRED, framework). The Flutter code would treat every Store Syria business error as success (`statusCode == 200` checks throughout `auth_controller.dart`). |
| C6 | Auth header | Always sends `Authorization: Bearer <token>`; with no token the literal string `Bearer null` (`dio_client.dart:64`). Also `X-Platform`, `X-App-Version`, `X-Client-Id`, `lang` | Sanctum personal access token `{id}\|{secret}` verified by `custom.auth` (`CustomAuth.php:51-88`): missing header or `null` secret gives 401. Public routes (`register`, `forgot-password-*`, `{slug}/`) ignore the header. `X-Platform`, `X-App-Version`, `X-Client-Id` and `lang` are not read by any customer handler (grep of `app/Http/Controllers/Api` and `app/Http/Middleware` for `->header(` finds only `DashboardController.php:699` and the Delivery Syria webhook reading `X-Platform` at `DeliverySyriaOrderController.php:25`; no `setLocale` in any API controller or API-group middleware; `setLocale` only in web middleware `SetLocate.php:95`, `ThemeLanguage.php:37`, attached to the `web` group at `bootstrap/app.php:36`). |
| C7 | Field names | `f_name,l_name,phone,email_or_phone,type,temporary_token,social_id,login_medium,referral_code,unique_id,medium,cm_firebase_token,current_language,guest_id` | `first_name,last_name,mobile,email,register_type,google_id/facebook_id/apple_id,token (= FCM token),device_type`. No overlap beyond `email`, `password`. |
| C8 | Token class | One customer token | Sanctum personal access token issued on the `Customer` model; effective lifetime not determinable offline (section 8, item 4). |
| C9 | Logging | n/a | Logging/privacy item tracked as AUTH-GAP-13; details withheld from the public repository (D-023). |
| C10 | Pagination | none in this domain | none in this domain (`address-list` etc. paginate; out of domain). |
| C11 | Store resolution | Fixed `API_BASE_URL`, no store segment | The store is resolved from the `{slug}` path segment by `getStore($slug)` (`SS:app/Helper/helper.php`); a stable store key and a store-identity endpoint are AUTH-GAP-14. |
| C12 | Tenant scope | n/a | Identity on the API path is platform-global (not per store); per-store identity is AUTH-GAP-12. |

## 3. Summary table

| # | Flutter constant | Flutter call | Store Syria endpoint | Status |
|---|---|---|---|---|
| 1 | `registrationUri` | POST `/api/v1/auth/register` | POST `/api/{slug}/register` | EXISTS_DIFFERENT_SHAPE |
| 2 | `loginUri` | POST `/api/v1/auth/login` | NONE (handler `AuthController@login` unrouted) | MISSING |
| 3 | `logOut` | GET `/api/v1/auth/logout` | POST `/api/{slug}/logout` | EXISTS_DIFFERENT_SHAPE |
| 4 | `forgetPasswordUri` | POST `/api/v1/auth/forgot-password` | POST `/api/{slug}/forgot-password-send-otp` | PARTIAL |
| 5 | `sendOtpToPhone` | POST `/api/v1/auth/check-phone` | NONE | MISSING |
| 6 | `resendPhoneOtpUri` | POST `/api/v1/auth/resend-otp-check-phone` | NONE | MISSING |
| 7 | `verifyPhoneUri` | POST `/api/v1/auth/verify-phone` | NONE | MISSING |
| 8 | `socialLoginUri` | POST `/api/v1/auth/social-customer-login` | POST `/api/{slug}/register` (social branch) | EXISTS_DIFFERENT_SEMANTICS |
| 9 | `sendOtpToEmail` | POST `/api/v1/auth/check-email` | NONE | MISSING |
| 10 | `resendEmailOtpUri` | POST `/api/v1/auth/resend-otp-check-email` | NONE | MISSING |
| 11 | `verifyEmailUri` | POST `/api/v1/auth/verify-email` | NONE | MISSING |
| 12 | `resetPasswordUri` | POST `/api/v1/auth/reset-password` | POST `/api/{slug}/forgot-password-save` | EXISTS_DIFFERENT_SEMANTICS |
| 13 | `verifyOtpUri` | POST `/api/v1/auth/verify-otp` | POST `/api/{slug}/forgot-password-verify-otp` | EXISTS_DIFFERENT_SEMANTICS |
| 14 | `verifyProfileInfo` | POST `/api/v1/auth/verify-profile-info` | NONE | MISSING |
| 15 | `firebaseAuthTokenStore` | POST `/api/v1/auth/firebase-auth-token-store` | NONE | MISSING |
| 16 | `checkEmailUri` | POST `/api/v1/auth/check-email` | NONE | MISSING |
| 17 | `checkPhoneUri` | POST `{baseUrl}/api/v1/auth/check-phone?phone=<phone>` | NONE | MISSING |
| 18 | `firebaseAuthVerify` | POST `/api/v1/auth/firebase-auth-verify` | NONE | MISSING |
| 19 | `registerWithOtp` | POST `/api/v1/auth/registration-with-otp` | NONE | MISSING |
| 20 | `verifyTokenUri` | POST `/api/v1/auth/verify-token` | POST `/api/{slug}/forgot-password-verify-otp` | EXISTS_DIFFERENT_SEMANTICS |
| 21 | `existingAccountCheck` | POST `/api/v1/auth/existing-account-check` | NONE | MISSING |
| 22 | `registerWithSocialMedia` | POST `/api/v1/auth/registration-with-social-media` | POST `/api/{slug}/register` (social branch) | PARTIAL |
| 23 | `tokenUri` | POST `/api/v1/customer/cm-firebase-token` | NONE (only a side effect of `register`) | MISSING |
| 24 | `getGuestIdUri` | GET `/api/v1/get-guest-id` | NONE | MISSING |
| 25 | `deleteCustomerAccount` | GET `/api/v1/customer/account-delete/{id}` | POST `/api/{slug}/user-delete` | EXISTS_DIFFERENT_SEMANTICS |
| 26 | `setCurrentLanguage` | POST `/api/v1/customer/language-change` | NONE | MISSING |

Status rules used: COMPATIBLE = only a base-URL change needed; DIFFERENT_SHAPE = same purpose and behaviour, mechanically translatable (path/method/fields/envelope); DIFFERENT_SEMANTICS = endpoint exists but behaves materially differently (identity model, side effects, security), so a mechanical adapter would change user-visible behaviour or is unsafe; PARTIAL = covers only part of the function; WEB_ONLY = only a storefront web route; MISSING = no reachable API route.

## 4. Per-row detail

Conventions: "FL call" lists request fields and what the client reads from the response. Wire facts for the legacy backend are client-observed only. "Env" = response envelope. Cross-cutting C1-C12 apply to every row.

### 1. `registrationUri` (EXISTS_DIFFERENT_SHAPE)
- **FL call:** POST `/api/v1/auth/register`, JSON `RegisterModel.toJson()`: `email, password, f_name, l_name, phone, social_id(null), login_medium(null), referral_code` (`FL:lib/features/auth/domain/models/register_model.dart:27-37`, populated at `FL:lib/features/auth/widgets/sign_up_widget.dart:310-316`; repository `FL:lib/features/auth/domain/repositories/auth_repository.dart:31-39`). Reads: `temporary_token` (then starts verification) else `token`; `message` (`FL:auth_controller.dart:221-253`).
- **Store Syria:** POST `/api/{slug}/register` -> `Api\AuthController@register` (`SS:routes/api.php:46`; `SS:AuthController.php:27-135`). CONFIRMED.
- **Request:** `first_name,last_name` (optional), `email` (`required|email|unique:customers,email`, global), `password` (`required|min:6`), `mobile` (required for email type), `token` (FCM, optional), `device_type`, `register_type` (default `email`). `referral_code`, `social_id`, `login_medium` are never read.
- **Response (data):** the `Customer` model array (field list withheld from the public repository (D-023)) + `token, token_type:"Bearer", image` (`AuthController.php:126-134`). Token is `data.token`; the client looks at top-level `token`/`temporary_token`, finds neither, so nothing happens (no navigation, no message).
- **Auth:** public (no Bearer required).
- **Errors:** duplicate email / validation = HTTP 200 `status:0` (`AuthController.php:47-53,96-100`).
- **Backend impl:** `AuthController@register`; token via Sanctum `createToken('auth_token')` (`:127`).
- **Reusable:** `App\Models\Customer` (`HasApiTokens`, `BelongsToStore`, `SoftDeletes`; `SS:app/Models/Customer.php:21`), `getStore()` (`helper.php:2406`), web `CustomerLoginController::registerData` (`SS:...CustomerLoginController.php:665-741`) as the store-scoped, min-8, confirmed-password reference, `Newsletter` opt-in.
- **Risks:** global email uniqueness (same email cannot join two stores); no verification step so none of the config-driven OTP/email verification (rows 5-11, 16-19) can follow; referral code dropped (ProductAffiliate columns exist, `Customer.php:52-54`, but only the web register writes them, `CustomerLoginController.php` registerData); `token` in this body means FCM token, not auth token.
- **Required backend work:** per-store unique `(email, store_id)` and unique/normalised `mobile`; documented error status codes; optional pending-verification state (`temporary_token`) if OTP/email verification is wanted; referral support; further hardening (details withheld, D-023).

### 2. `loginUri` (MISSING)
- **FL call:** POST `/api/v1/auth/login` `{email_or_phone, password, type:'phone'|'email'}` (`FL:auth_repository.dart:42-53`; caller `FL:lib/features/auth/screens/login_screen.dart:625`). Reads `message, token, temporary_token, email, phone, is_phone_verified, is_email_verified`; token -> saved; `temporary_token` -> verification flow (`FL:auth_controller.dart:298-370`).
- **Store Syria:** NONE. `AuthController@login` (`SS:AuthController.php:137-211`) is complete but unrouted; route removed by `f33e8525` (2026-10-11) (CONFIRMED via `git show`). The vendor docs still list `POST /api/:store_slug/login` (`SS:packages/workdo/Api/src/documentation/theme.json` authentication section), and `tests/Support/ApiContract/manifests/server-api-routes.json` lists no customer login. Whether the removal was deliberate: UNKNOWN.
- **If it were routed:** accepts `email` + `password` (no phone, no `type`) or a social id; success `{status:1, message:"Login successfully.", data:{id,first_name,last_name,image,name,email,mobile,company_name,country_id,state_id,city,address,postcode,token,token_type}}`; failure HTTP 200 `status:0 "Invalid login details"` (`:155-210`). `$user->tokens()->delete()` makes it single-session (`:206`).
- **Required backend work:** re-register `POST {slug}/login` (hardening details withheld, D-023); accept mobile as identifier (reuse `normalizePhone`, `CustomerLoginController.php:530-552`); decide single- vs multi-session; return verification flags only if verification is adopted.

### 3. `logOut` (EXISTS_DIFFERENT_SHAPE)
- **FL call:** GET `/api/v1/auth/logout`, no body (`FL:auth_repository.dart:81-88`); only the 200 status is used (`FL:auth_controller.dart:261-265`).
- **Store Syria:** POST `/api/{slug}/logout` -> `AuthController@logout` (`SS:routes/api.php:54`; `AuthController.php:213-244`). GET would be 405 (INFERRED).
- **Env:** `{status:1, message:"User Logout", data:{message:"User Logout.", logout:<deleted token count>}}`. Auth: `custom.auth`. Unknown customer = 401 envelope.
- **Risks:** deletes **all** tokens of the customer (`:239`), not just the current device (per-device logout is AUTH-GAP-17); Flutter issues GET.
- **Required backend work:** none strictly (an adapter issues POST); recommended: revoke only the current access token.

### 4. `forgetPasswordUri` (PARTIAL)
- **FL call:** POST `/api/v1/auth/forgot-password` `{email_or_phone, type}` (`FL:auth_repository.dart:385-394`). Reads `data["message"]` and `data["type"] == 'sent_to_mail'` (`FL:auth_controller.dart:1130-1154`). When `type=='phone'` and `customerVerification.firebase==1` no API call is made (`:1112-1115`).
- **Store Syria:** POST `/api/{slug}/forgot-password-send-otp` `{email}` -> `AuthController@forgot_password_send_otp` (`SS:routes/api.php:50`; `AuthController.php:246-295`).
- **Behaviour:** looks up `Customer::where('email')` (`:252`), refuses social accounts (`:259-263`), issues an OTP, mails it via the store's SMTP settings (`:268-285`). Success `{status:1, message:"We have emailed your OTP!.", data:{message, infomation}}`; there is no `type` field.
- **Auth:** public (no Bearer required).
- **Errors:** unknown email = HTTP 200 `status:0`; SMTP/settings failure = generic status 0 (`:290-293`).
- **Reusable:** web link-based reset `CustomerLoginController::forgotPassword` (`:774-816`, `Password::broker('customers')`, store-scoped), web SMS/WhatsApp OTP `sendPasswordOtp` (`:109-339`), mailables `App\Mail\SendOTP`/`OTPVerify`, `OtpIntegration` model (`SS:app/Models/OtpIntegration.php`).
- **Risks:** phone identifier unsupported (Flutter default for this market); OTP length differs from the client's 6-digit input; `type` missing so the client sets "sent to mail" false.
- **Required backend work:** mobile identifier; 6-digit OTP to match the client input (the reset flow is AUTH-GAP-05); expose the SMS/WhatsApp OTP via JSON (needs the `otp_integrations` table to be migrated, an owner-gated item).

### 5. `sendOtpToPhone` (MISSING)
- **FL call:** POST `/api/v1/auth/check-phone` `{phone, temporary_token}` (`FL:auth_repository.dart:229-238`); reads `data["token"]` (`FL:auth_controller.dart:878-909`).
- **Store Syria:** NONE on the API. Closest logic: web `sendPasswordOtp` (`SS:routes/customer.php:118-121`, `CustomerLoginController.php:109-339`), password reset only, session-bound, redirect responses, store `otp_integrations`-driven.
- **Required backend work:** phone-OTP service for registration/login verification (JSON, stateless), pending-registration state (`temporary_token` or equivalent), migration for `otp_integrations`, rate limits per phone.

### 6. `resendPhoneOtpUri` (MISSING)
- **FL call:** POST `/api/v1/auth/resend-otp-check-phone` `{phone, temporary_token}` (`FL:auth_repository.dart:241-250`). Same as row 5; client reads nothing on success.
- **Store Syria:** NONE. Required work: resend endpoint with cooldown (client reads `resend_time` for email; see row 9).

### 7. `verifyPhoneUri` (MISSING)
- **FL call:** POST `/api/v1/auth/verify-phone` `{phone (trimmed), token: <6-digit otp>}` (`FL:auth_repository.dart:253-262`); reads `data["message"]`, `data["token"]` and stores the token (`FL:auth_controller.dart:938-969`).
- **Store Syria:** NONE (`forgot-password-verify-otp` belongs to the email password-reset flow, row 13). Required work: verify-and-issue-token endpoint bound to the pending registration.

### 8. `socialLoginUri` (EXISTS_DIFFERENT_SEMANTICS)
- **FL call:** POST `/api/v1/auth/social-customer-login` with `SocialLoginModel.toJson()`: `token` (Google access token / Facebook access token / Apple identity token), `unique_id` (provider user id; for Apple the authorization code), `medium` (`google|facebook|apple`), `email`, `name` (`FL:lib/features/auth/domain/models/social_login_model.dart:19-27`; callers `FL:lib/features/auth/widgets/social_login_widget.dart:156-250`; repository `FL:auth_repository.dart:20-28`). Reads `error_message, token, temp_token, user{email,phone,is_phone_verified,is_email_verified,...}` (`FL:auth_controller.dart:93-195`).
- **Store Syria:** no social-login route. The only social path is the social variant of `POST /api/{slug}/register` (selected by `register_type`; request fields in row 1 and C7); the matching login variant is in the unrouted login handler (row 2).
- **Behaviour:** registration only, with no sign-in counterpart. With no email supplied, a placeholder `first_name<rand>@example.com` is fabricated. The `token` field means FCM token here (`:84`), not a provider token.
- **Reusable:** `Customer.google_id/apple_id/facebook_id` columns (`customers` migration); `laravel/socialite` ^5.16 and `google/auth` ^1.53 are installed (`SS:composer.json:24,35`) and the web addons configure per-store OAuth (`SS:packages/workdo/GoogleLogin/src/...`), but those are redirect flows with no JSON variant; no Apple implementation exists anywhere (grep over app/, config/, routes/, packages/, themes/ finds only the column and the API branch).
- **Required backend work:** a dedicated social-login endpoint with server-side handling of the provider token (Google ID token, Facebook access token, Apple identity token; mechanism is design work, not present in the repo), scoped by store and returning the same envelope as password login; further requirements: details withheld from the public repository (D-023).

### 9. `sendOtpToEmail` (MISSING)
- **FL call:** POST `/api/v1/auth/check-email` `{email, temporary_token}` (`FL:auth_repository.dart:190-199`); reads `data["resend_time"]` (`FL:auth_controller.dart:396-418`).
- **Store Syria:** NONE. The only email OTP is for password reset (row 4). `Customer` does not implement `MustVerifyEmail`; nothing writes `email_verified_at` for customers (`SS:Customer.php:18`; customers_auth reader section 8).
- **Required backend work:** email-verification OTP issue/resend with a `resend_time` countdown, store SMTP reuse.

### 10. `resendEmailOtpUri` (MISSING)
- **FL call:** POST `/api/v1/auth/resend-otp-check-email` `{email, temporary_token}` (`FL:auth_repository.dart:202-211`); shares the `resend_time` read. Store Syria: NONE. Same work as row 9.

### 11. `verifyEmailUri` (MISSING)
- **FL call:** POST `/api/v1/auth/verify-email` `{email, token}` (`FL:auth_repository.dart:214-226`; the `tempToken` parameter is dropped); reads `data["token"]`, `data["message"]` (`FL:auth_controller.dart:669-696`).
- **Store Syria:** NONE. Do not substitute `forgot-password-verify-otp`, which belongs to the password-reset flow (row 13). Required work: verification endpoint that sets `email_verified_at` and returns a session token.

### 12. `resetPasswordUri` (EXISTS_DIFFERENT_SEMANTICS)
- **FL call:** POST `/api/v1/auth/reset-password` `{_method:'put', identity, otp, password, confirm_password}` (`FL:auth_repository.dart:276-291`); client only checks the 200 (`FL:auth_controller.dart:989-1010`).
- **Store Syria:** POST `/api/{slug}/forgot-password-save` (route in `SS:routes/api.php`); handler detail withheld from the public repository (D-023). Not mapped to the Flutter call; the reset flow is AUTH-GAP-05.
- **Env:** `{status:1, message:"Password changed successfully.", data:{message}}`.
- **Risks:** `_method:put` on a POST-only route may 405 (C2). Adapter rule: not called until AUTH-GAP-05 is delivered.
- **Required backend work:** tracked as AUTH-GAP-05 (hardening details withheld, D-023).

### 13. `verifyOtpUri` (EXISTS_DIFFERENT_SEMANTICS)
- **FL call:** POST `/api/v1/auth/verify-otp` `{phone, token}` (`FL:auth_repository.dart:265-273`). Two uses: phone-OTP login (`verifyPhoneForOtp`, reads `temporary_token` or `token`, `FL:auth_controller.dart:796-834`) and the reset-password verification step (`verifyOtpForResetPassword`, `:971-987`).
- **Store Syria:** POST `/api/{slug}/forgot-password-verify-otp` (route in `SS:routes/api.php`); handler detail withheld from the public repository (D-023).
- **Behaviour:** email identifier only. Not mapped to the Flutter call until the reset flow of AUTH-GAP-05 is delivered.
- **Env:** `{status:1, message:"OTP has been successfully matched.", data:{...}}` (payload withheld from the public repository (D-023)).
- **Risks:** phone/OTP-login purpose unsupported.
- **Required backend work:** a verification step for the reset flow (AUTH-GAP-05) plus a separate phone-OTP login verify (AUTH-GAP-03).

### 14. `verifyProfileInfo` (MISSING)
- **FL call:** POST `/api/v1/auth/verify-profile-info` `{email_or_phone, token, type}`, authenticated (`FL:auth_repository.dart:56-65`); reads `data['message']`, then refetches the profile (`FL:auth_controller.dart:911-936`).
- **Store Syria:** NONE. Required work: verified contact change (OTP to the new email/phone, then commit).

### 15. `firebaseAuthTokenStore` (MISSING)
- **FL call:** POST `/api/v1/auth/firebase-auth-token-store` `{identity: <phone>, token: <Firebase verificationId>}` (`FL:auth_repository.dart:68-78`; called from `FL:auth_controller.dart:543,594-597`); response ignored.
- **Store Syria:** NONE. No server concept of Firebase phone auth (no Firebase Admin/`kreait` in `SS:composer.json`; `google/auth` is used only by the merchant/courier FCM senders, `SS:app/Services/FirebaseNotificationService.php:77-80`). Required work: either implement Firebase phone-auth verification server-side or declare Firebase phone auth unsupported and use server OTP (rows 5-7).

### 16. `checkEmailUri` (MISSING)
- **FL call:** POST `/api/v1/auth/check-email` `{email}` (`FL:auth_repository.dart:418-426`); reads `data["token"]` and, when the caller is the profile/login page, opens the verification screen (`FL:auth_controller.dart:448-487`).
- **Store Syria:** NONE. Same path as row 9 on the legacy side but a different payload (no `temporary_token`); needs the same email-verification service as row 9.

### 17. `checkPhoneUri` (MISSING)
- **FL call:** POST to the **absolute URL** `${baseUrl}/api/v1/auth/check-phone?phone=<phone>` with body `{phone}` (`FL:auth_repository.dart:429-438`, built from `AppConstants.baseUrl + checkPhoneUri + phone`). Reads `data["token"]` (the literal `'inactive'` blocks the flow and shows `data["message"]`) in `checkPhone` and `checkPhoneForOtp` (`FL:auth_controller.dart:599-667`).
- **Store Syria:** NONE. Needs the phone-OTP service (row 5), plus a way to say "phone not active" and an existence check.

### 18. `firebaseAuthVerify` (MISSING)
- **FL call:** POST `/api/v1/auth/firebase-auth-verify` `{sessionInfo, phoneNumber, code, is_reset_token: 0|1}` (`FL:auth_repository.dart:294-313`); reads `token`, `temp_token` (`FL:auth_controller.dart:698-764`).
- **Store Syria:** NONE (see row 15). Required work: as row 15; if adopted, also issue a reset proof when `is_reset_token=1`.

### 19. `registerWithOtp` (MISSING)
- **FL call:** POST `/api/v1/auth/registration-with-otp` `{name, email, phone}` (`FL:auth_repository.dart:316-327`; caller `FL:lib/features/auth/screens/otp_registration_screen.dart:~220`); reads `token` (`FL:auth_controller.dart:766-794`). The pending-verification handle (`temp_token`) is not sent in the body or installed in the headers anywhere in the client; how the legacy backend ties it together is UNKNOWN (legacy backend not in the repos).
- **Store Syria:** NONE. `register` requires `password` (min 6) and `mobile` for the email type (`AuthController.php:91-100`); there is no passwordless/mobile-first account creation. Required work: passwordless account creation after OTP verification, name split into `first_name/last_name`, mobile uniqueness.

### 20. `verifyTokenUri` (EXISTS_DIFFERENT_SEMANTICS)
- **FL call:** POST `/api/v1/auth/verify-token` `{email_or_phone, reset_token}` (`FL:auth_repository.dart:397-405`); reads `data["message"]` as success (`FL:auth_controller.dart:1161-1179`). This is the non-destructive "is this reset code valid" step of the legacy flow (forgot-password, verify-token, reset-password).
- **Store Syria:** the nearest is `forgot-password-verify-otp` (same endpoint as row 13); it is not mapped to this call until the reset flow of AUTH-GAP-05 is delivered.
- **Required backend work:** as row 13.

### 21. `existingAccountCheck` (MISSING)
- **FL call:** POST `/api/v1/auth/existing-account-check` `{email, user_response: int, medium}` (`FL:auth_repository.dart:344-357`; callers `FL:lib/features/auth/widgets/existing_account_bottom_sheet.dart:117,165`); reads `token`, `temp_token` (`FL:auth_controller.dart:1181-1222`). Social-login conflict resolution: user confirms linking a social identity to an existing email account.
- **Store Syria:** NONE; the social branch of `register` has no account-link confirmation step (row 8). Required work: explicit account-link confirmation.

### 22. `registerWithSocialMedia` (PARTIAL)
- **FL call:** POST `/api/v1/auth/registration-with-social-media` `{name, email, phone}` (`FL:auth_repository.dart:330-341`; caller `otp_registration_screen.dart:~256`); reads `token`, `temp_token` (`FL:auth_controller.dart:836-874`). Completes a social sign-up that lacked phone/email.
- **Store Syria:** `POST /api/{slug}/register` can create a social customer with name/email/mobile in one call, but needs the provider id (not in this payload) and has no `temp_token` continuation. Status PARTIAL: the capability "create social customer" exists, the staged flow does not.
- **Required backend work:** as row 8, plus a pending-profile-completion state if the staged UX is kept.

### 23. `tokenUri` (MISSING)
- **FL call:** POST `/api/v1/customer/cm-firebase-token` `{_method:'put', guest_id, cm_firebase_token}` (`FL:auth_repository.dart:90-109`); called after every login/verify, on splash and from `main.dart`; response ignored except error snackbar (`FL:auth_controller.dart:386-394`). Also subscribes the device to the topic `AppConstants.topic` client-side.
- **Store Syria:** NONE. The only write path for a customer push token is the `token` field of `register` into `customers.firebase_token` (`AuthController.php:84`; the unrouted login also, `:162,179`). No update endpoint, no per-device table, no customer push sender at all (engagement reader section 0.1; `ProductController.php:1606-1625` looks the token up on the merchant `users` table). The only `fcm-token` route is merchant-only: `POST /api/admin/store/fcm-token` -> `ApiController@saveStoreFcmToken` (`SS:routes/api.php:165-168`, `ApiController.php:81-174`).
- **Reusable:** `StoreDevice::updateOrCreate` pattern (`ApiController.php:143-155`), `FirebaseNotificationService` (FCM HTTP v1, `SS:app/Services/FirebaseNotificationService.php`), `customers.firebase_token` column.
- **Required backend work:** customer device-token registration endpoint (per device, platform, unregister on logout), a customer FCM v1 sender, store-scoped; `_method` quirk (C2).

### 24. `getGuestIdUri` (MISSING)
- **FL call:** GET `/api/v1/get-guest-id` (`FL:auth_repository.dart:408-415`); reads `data['guest_id']`, saved as `guestId` and `guestCartId` (`FL:auth_controller.dart:1224-1236`). Called on splash, onboarding, logout and sign-in screens. The value is then sent as `guest_id` from 22 files under `lib/` (grep; catalog, cart, address, order, dynamic theme repositories).
- **Store Syria:** NONE. No `guest_id` anywhere in `app/` or `routes/` (grep, 0 hits); all `*-guest` routes require a Bearer (C6/verdict 2); the web guest cart uses a `cart` cookie and `carts.cookie_session_id` (`SS:app/Models/Cart.php:193-205`), which the API cannot reach without a token. `guest_id` sent by the client is an unread parameter.
- **Required backend work:** either a guest-token issuance endpoint (anonymous Sanctum token bound to a store) with a guest cart keyed to it, or an anonymous allowlist for read-only catalog routes; plus guest-to-customer cart merge (cart matrix).

### 25. `deleteCustomerAccount` (EXISTS_DIFFERENT_SEMANTICS)
- **FL call:** GET `/api/v1/customer/account-delete/{customerId}` (`FL:lib/features/profile/domain/repositories/profile_repository.dart:28-36`; id from `int.parse(customerId)` in `FL:lib/features/profile/widgets/delete_account_bottom_sheet_widget.dart:91`); reads `map['message']`; on 200 the client clears local state and routes to login (`FL:lib/features/profile/controllers/profile_contrroller.dart:44-66`).
- **Store Syria:** POST `/api/{slug}/user-delete` (route in `SS:routes/api.php`); handler detail withheld from the public repository (D-023).
- **Behaviour:** not mapped to the Flutter deletion call; the store-policy account-deletion requirement (Apple 5.1.1(v), Play) is met only by AUTH-GAP-10.
- **Reusable:** `Customer` is `SoftDeletes` (`Customer.php:21`, migration `2026_10_12_000101_add_soft_deletes_to_customers_table.php`), `Customer::tokens()`, FK-cascading `delivery_addresses.customer_id`.
- **Required backend work:** a customer self-deletion endpoint that soft-deletes or anonymises the `Customer`, revokes tokens, retains/anonymises orders for accounting (AUTH-GAP-10; hardening details withheld, D-023).

### 26. `setCurrentLanguage` (MISSING)
- **FL call:** POST `/api/v1/customer/language-change` `{current_language, guest_id, _method:'put'}` (`FL:auth_repository.dart:132-145`); called after social login (`FL:auth_controller.dart:138,159`) and when the user changes language (`FL:lib/localization/controllers/localization_controller.dart:38`); only non-200 is surfaced. The client also sends header `lang: ar|en` on every request (`dio_client.dart:69,86-89`).
- **Store Syria:** NONE. `customers` has no language column (migration `2023_12_15_112855_create_customers_table.php`); the API reads neither `lang` nor `Accept-Language` (C6), so responses are in `APP_LOCALE`. The only language routes are merchant (`/api/admin/updateStoreLanguage`, `getAvailableLanguages`, `SS:routes/api.php:217-218,283-287`), which write `stores.default_language`.
- **Required backend work:** API locale negotiation (`lang` header or a `customers.language` column plus middleware calling `App::setLocale` for the API group), translated messages; `_method` quirk (C2).

## 5. Flow-level analysis

| Flow | Flutter needs | Store Syria can do today | Verdict |
|---|---|---|---|
| Email+password sign-in | `login` | nothing routed | blocked (row 2) |
| Email sign-up | `register` (+ optional verification) | register returns a token immediately, no verification | shape differs, verification absent (rows 1, 9-11, 16) |
| Phone OTP login / sign-up | rows 5-7, 13, 17, 19 | nothing | blocked |
| Firebase phone auth | rows 15, 18 | nothing server-side | blocked |
| Forgot password | rows 4, 12, 13, 20 | email OTP request, verify and save steps (email identifier only) | adapter blocked until AUTH-GAP-05 |
| Social sign-in (Google/Facebook/Apple) | rows 8, 21, 22 | social variant of `register` (registration only) | adapter blocked until AUTH-GAP-06 |
| Guest browsing | row 24 + `guest_id` sent from 22 files | token required everywhere | blocked |
| Push token / language / delete | rows 23, 26, 25 | none / none / different semantics | blocked |
| Logout | row 3 | POST, revokes all devices | adaptable |

## 6. Reusable server assets (even though no API exists)

| Asset | Where | Use for | Caveat |
|---|---|---|---|
| `Customer` model (Sanctum `HasApiTokens`, `BelongsToStore`, `SoftDeletes`) | `SS:app/Models/Customer.php:13-23` | all identity work; `createToken`, soft delete | identity on the API path is platform-global (C12); `customers.email` has no DB unique index |
| Sanctum token plumbing + `custom.auth` | `SS:app/Http/Middleware/CustomAuth.php` | Bearer verification, `last_used_at`, `expires_at` | effective token lifetime not determinable offline (section 8, item 4) |
| Web store-scoped login/register | `SS:app/Http/Controllers/Customer/Auth/CustomerLoginController.php:568-629,665-741` | reference for correct `(email,store_id)`, `status`, min-8 rules | session/redirect based, not JSON |
| Web SMS/WhatsApp OTP + `normalizePhone` | same file `:109-339,360-425,454-528,530-552`; `SS:app/Models/OtpIntegration.php` | phone OTP gateway integration | inline in controller (not a service); `otp_integrations` has no migration |
| Web link-based reset (`Password::broker('customers')`) | same file `:774-877` | email reset | session/redirect based, not JSON |
| Mailables `SendOTP`, `OTPVerify`; per-store SMTP via `Setting` rows | `SS:app/Mail/`, `AuthController.php:268-282` | email OTP delivery | `$settings['MAIL_*']` keys assumed present |
| `google/auth`, `laravel/socialite` | `SS:composer.json:24,35` | possible basis for provider-token verification | not wired for native tokens; no Apple support |
| `StoreDevice` + merchant FCM v1 sender | `SS:ApiController.php:81-174`, `SS:app/Services/FirebaseNotificationService.php` | pattern for a customer device table and sender | merchant-only today |
| `customers.firebase_token`, `device_type`, `register_type`, `google_id/apple_id/facebook_id`, `password_otp(+_datetime)`, `status`, `mobile` | `customers` migration | storage for the above | single token per customer; `mobile` not unique |
| `getStore()` | `SS:app/Helper/helper.php:2406-2409` | slug to store | see C11 |

## 7. Consolidated future Store Syria work for `auth` (candidates for BACKEND-GAP-REGISTER; none is done or started)

| Id | Gap | Rows | Size (INFERRED) |
|---|---|---|---|
| AUTH-GAP-01 | Customer login endpoint (re-route, mobile identifier; hardening details withheld, D-023) | 2 | small (handler exists), plus hardening |
| AUTH-GAP-02 | Guest/anonymous access and guest id (guest token or anonymous allowlist) | 24 | medium-large; touches cart |
| AUTH-GAP-03 | Phone OTP service on the API (send/resend/verify, `otp_integrations` migration) | 5, 6, 7, 13, 17, 19 | medium |
| AUTH-GAP-04 | Email verification service (send/resend/verify, `email_verified_at`) | 9, 10, 11, 16 | small-medium |
| AUTH-GAP-05 | Password-reset flow on the API: request code (email and mobile), a verification step that issues a short-lived single-use reset proof, a set-new-password step that requires that proof; 6-digit code (further hardening details withheld, D-023) | 4, 12, 13, 20 | medium |
| AUTH-GAP-06 | Native social-login endpoint (Google, Facebook, Apple): accepts the provider token from the mobile SDK, validates it server-side, store-scoped, standard login envelope | 8, 21, 22 | medium-large |
| AUTH-GAP-07 | Firebase phone-auth server verification, or an explicit "unsupported" decision | 15, 18 | medium, or a decision |
| AUTH-GAP-08 | Customer device-token registration and customer FCM v1 sender | 23 | medium |
| AUTH-GAP-09 | API locale negotiation and customer language preference | 26 | small |
| AUTH-GAP-10 | Customer self-service account deletion for the authenticated customer (soft-delete or anonymise, revoke tokens, retain orders for accounting) | 25 | small-medium |
| AUTH-GAP-11 | Decide and document the HTTP status/error contract for the customer API (200+`status:0` today) | all | decision; affects every client |
| AUTH-GAP-12 | Per-store customer identity (`(email,store_id)`, unique normalised `mobile`); further items: details withheld from the public repository (D-023) | 1 | medium |
| AUTH-GAP-13 | Logging/privacy and configuration hardening: details withheld from the public repository (D-023) | all | small |
| AUTH-GAP-14 | Stable store key and a store-identity endpoint for app bootstrap | 1 | small |
| AUTH-GAP-15 | Referral code on register | 1 | small |
| AUTH-GAP-16 | Config endpoint exposing `customer_verification{status,phone,email,firebase}` (cross-domain, config matrix) | 5-22 | small |
| AUTH-GAP-17 | Token lifecycle: per-device logout (revoke only the current token) | 3 | small |

## 8. UNKNOWN / not verified

1. The legacy 6Valley backend (`https://[legacy:host_api]`) is not available; every Flutter-side shape is what the Dart code sends and reads, not a documented server contract. In particular how `temporary_token`/`temp_token` binds a follow-up call (rows 5-7, 19, 22) is not visible in the client.
2. Whether removing `{slug}/login` in `f33e8525` was intentional.
3. Whether `_method: put` inside a JSON body is honoured by this Laravel 11 stack (C2); needs a running instance.
4. Effective Sanctum token expiry (not determinable without the runtime configuration).
5. Whether production has the `otp_integrations` table (`_gate_f_pending/README.md:47`).
6. Whether addon columns (`social_id`, `social_type`, `affiliate_code`, `used_affiliate_code`) exist in production (`Customer::$fillable` assumes them).
7. HTTP 405 for GET on POST routes and 429 on throttle are framework behaviour, INFERRED.
8. No behavioural test in the Store Syria repo exercises `{slug}/register`, `forgot-password-*`, `logout` or `user-delete` (grep of `tests/`: they appear only in the route manifest `tests/Support/ApiContract/manifests/server-api-routes.json:164-169,193,210`); that manifest pins paths only, so shapes are not contract-protected.
9. Drift check against `origin/main` of repo B not run (see header).

## 9. Verification log

- Re-read in code and agree with the readers: route list and middleware for register/forgot/logout/user-delete (`routes/api.php:46-54,125`), the whole of `AuthController.php`, `user_delete`, `subscribe`, `base_url`, `profile_update`, `user_detail`, `change_password`, `CustomAuth.php`, `ApiResponser.php`, `Customer.php` (top 95 lines, fillable/hidden/casts), the web login/OTP/register methods, `RouteServiceProvider`, `bootstrap/app.php:36`, absence of `setLocale` on the API, absence of `guest_id`/`language-change`/`account-delete` routes, composer deps, `f33e8525` route deletion.
- New in this matrix (not in the readers): the 6-digit-OTP UI vs server OTP length mismatch; token-nesting (`data.token`) and HTTP-200-as-success consequences for the Dart parsers; `Bearer null` header behaviour; GET/POST verb mismatches (rows 3, 24, 25); `_method: put` risk; the absolute-URL `check-phone?phone=` call; `guest_id` pervasiveness (22 files under `lib/`); the row-by-row mapping and the consolidated gap list.
- No file in either repository was modified; the only write is this file.

## 10. Evidence index

- FL: `lib/utill/app_constants.dart:38-277`; `lib/features/auth/domain/repositories/auth_repository.dart:20-438`; `lib/features/auth/controllers/auth_controller.dart:93-1236`; `lib/features/auth/domain/models/{register,social_login,login,signup}_model.dart`; `lib/features/auth/widgets/{sign_up,social_login,existing_account_bottom_sheet}_widget.dart`; `lib/features/auth/screens/{login,otp_registration,otp_verification}_screen.dart`; `lib/features/profile/domain/repositories/profile_repository.dart:28-36`; `lib/features/profile/controllers/profile_contrroller.dart:44-66`; `lib/features/profile/widgets/delete_account_bottom_sheet_widget.dart:80-110`; `lib/data/datasource/remote/dio/dio_client.dart:46-89`; `lib/data/datasource/remote/exception/api_error_handler.dart`; `lib/helper/api_checker.dart`; `lib/features/splash/domain/models/config_model.dart:1018-1046`; `test/goldens/legacy_endpoints.txt`.
- SS (1eebc721): `routes/api.php:46-54,94-97,125-126,165-168,217-218,283-287,408`; `app/Http/Controllers/Api/AuthController.php` (whole file); `app/Http/Controllers/Api/ApiController.php` (selected ranges: store-device registration `81-174`, `base_url` `4443-4463`, and the profile, deletion and subscribe handlers); `app/Http/Middleware/CustomAuth.php`; `app/Traits/ApiResponser.php:26-65`; `app/Models/{Customer,Utility,OtpIntegration}.php`; `app/Http/Controllers/Customer/Auth/CustomerLoginController.php:109-339,360-428,459-552,568-741,774-877`; `app/Providers/RouteServiceProvider.php`; `bootstrap/app.php:8-14,36`; `bootstrap/providers.php`; `composer.json:24,34,35,53,64,65`; `database/migrations/2023_12_15_112855_create_customers_table.php`; `database/migrations/_gate_f_pending/README.md:47`; `tests/Support/ApiContract/manifests/server-api-routes.json`; git `f33e8525`.
- Reader reports: `api_surface_auth.md` (sections 0, 2, 3, 4, 5.1, 5.8), `customers_auth.md` (sections 0, 3, 4, 5, 6, 7, 10, 11), `tenancy_store_identity.md` (sections 2, 3, 4.2, 9), `engagement.md` (section 0.1, 2.1-2.4), `existing_docs_digest.md` (guest-token open question).

---

## Skeptic review (independent)

Reviewer: skeptic agent, 2026-10-21. Scope: attempt to refute the matrix above against the code in `/home/user/syriastore98` (SS) and `/home/user/app-unlock` (FL). Original text above is untouched; this section only adds corrections and evidence. Labels as above: CONFIRMED (read in code), INFERRED, UNKNOWN.

Method and limits (honest accounting):
- Read-only. I wrote only this appendix. I did not open any `.env`, did not run artisan/composer/npm, did not write to either `.git`, and did not call any live endpoint. `vendor/` is absent in SS, so Laravel/Sanctum behaviour stays INFERRED. No repository code was executed.
- SS HEAD re-confirmed `1eebc721463c85aaf527ff7f669371e9fa1d050f`, `git status --short` empty. FL HEAD is now `503d8a18` (the lead's later commits), not the `9b4206c0` named in the header. I re-read every FL citation I used against the current tree: all 26 constants and their line numbers match (`FL:lib/utill/app_constants.dart:44,45,69,112,138,149-157,169,191-193,222,249-255,275-277`), and `git diff 9b4206c0 HEAD` shows no auth path string changed (it only turns identity constants such as `baseUrl`, `appName`, `topic`, `googleServerClientId` into `BuildDefines.*`, makes a logging cleanup in `social_login_widget.dart`, and adds the golden file).
- Drift check against `origin/main` of SS was not run here either (needs `git fetch`, which writes `.git`).

### Verdict

**MINOR_CORRECTIONS.** I could not refute any endpoint-existence, HTTP-method, middleware, or envelope claim, and no row status needs to flip. All 26 rows were touched; 13 were re-verified on both sides (rows 1, 2, 3, 4, 8, 12, 13, 20, 22, 23, 24, 25, 26) and the 13 MISSING rows (5, 6, 7, 9, 10, 11, 14, 15, 16, 17, 18, 19, 21) by negative search plus a read of each Flutter call. The totals line in section 0 (0/2/5/2/17) adds up to 26 and matches the per-row statuses. However:
- two security findings (S1, S2) are carried into the gap register; details withheld from the public repository (D-023),
- one claim is overstated (S4), one test-coverage claim is wrong in detail (S6), and several citations/omissions need fixing (S3, S5, S7-S13).

### A. Claims I attacked and could not refute (CONFIRMED again)

| Row / item | What I tried | Result | Evidence |
|---|---|---|---|
| Route table (rows 1, 3, 4, 12, 13, 20, 25) | Re-read `routes/api.php` for method, path, middleware; searched all route files and all 68 addon `src/routes/api.php` files for any other auth route | Exactly five routes target `Api\AuthController`: `register`, three `forgot-password-*`, `logout`; `user-delete` is a sixth route, handled by `ApiController`. All POST. | `SS:routes/api.php:46,50-52,54,125` |
| Row 2 `login` unrouted | Looked for any second mapping of `AuthController@login`, any `/api/{slug}/login` in addons, and the history | Handler exists, unrouted. `{slug}/login` was present at `3c39c160` ("Initial commit 98") and removed in `f33e8525`, which added `adminlogin` at the same spot (`git show f33e8525 -- routes/api.php`). `tests/Support/ApiContract/manifests/server-api-routes.json` has no customer login. `adminlogin` and `delivery-login` are merchant/courier only (`SS:app/Http/Controllers/Api/DashboardController.php:651-691` queries `User`). | `SS:AuthController.php:137-211` |
| Rows 5-7, 9-11, 14-19, 21, 24, 26 MISSING | Grepped `app/ routes/ packages/` for every legacy path stem (`check-phone`, `verify-phone`, `firebase-auth`, `social-customer-login`, `existing-account-check`, `verify-token`, `get-guest-id`, `language-change`, `account-delete`, `cm-firebase-token`) | No API route and no controller for any of them. The only hits are web `reset-password` routes (`routes/customer.php:109-110,134,139`) and the one API `forgot-password-verify-otp` line. | grep, SS tree |
| WorkDo modules that might cover a MISSING row | Read the `Api`, `GoogleLogin`, `GoogleAuthentication`, `SignInWith*`, `SMS`, `Wizzchat`, `Subscribe`, `ProductAffiliate` modules | None provides a customer auth endpoint. Of the 68 addon `src/routes/api.php` files, 67 are the scaffold stub (`auth:api`/`auth:sanctum` returning `$request->user()`) and `BulkDelete`'s is empty. `SMS` is merchant notification only (`Route::resource('sms')`, settings forms; zero hits for "otp" in `SMS`, `Wizzchat`, `TawktoMessenger`). `GoogleLogin` and `SignInWithFacebook` are web redirect flows (`Socialite::driver(...)->user()` at `GoogleLoginController.php:101`, `SignInWithFacebookController.php:171`). | `packages/workdo/*/src/routes/*.php` |
| Envelope (C4, C5) | Re-read `ApiResponser` | `success()` always emits `max_price` (`isset(0)` true); `error()` defaults to HTTP 200 with `status:0`; only explicit `$code` args give 401. | `SS:app/Traits/ApiResponser.php:26-66` |
| Row 1 response/shape | Re-read `register` and `Customer` | Response is the serialized `Customer` plus `token`, `token_type`, `image` (field list withheld from the public repository (D-023), as in row 1); `mobile` required for email type; `unique:customers,email` is a DB rule (not Eloquent), so it is platform-global and ignores `deleted_at`. | `SS:AuthController.php:27-135`, `SS:app/Models/Customer.php` |
| Row 8 / 22 social variant | Traced the social variant of `register` | Re-read; behaviour as in row 8 (registration only, no sign-in counterpart). | `SS:app/Http/Controllers/Api/AuthController.php` |
| Row 3 | Re-read `logout` | POST; `custom.auth`; deletes all tokens (`:239`); 401 envelope only for unknown customer (`:242`). | `SS:AuthController.php:213-244` |
| Row 4 | Re-read send-otp | Social-account refusal (`:259-263`); mail delivery through the store's SMTP settings; further detail withheld from the public repository (D-023). | as cited |
| Row 12 | Re-read the row 12 handler | Row status and mapping confirmed (not mapped; AUTH-GAP-05); detail withheld from the public repository (D-023). | `SS:AuthController.php` |
| Row 23 | Looked for any customer push-token endpoint | None. `store/fcm-token` is inside `Route::prefix('admin')` (group `routes/api.php:133-387`), so it is `POST /api/admin/store/fcm-token`, merchant-owned stores only (`ApiController.php:81-174`). Courier device registration is `POST /api/admin/register-device` (`DeliveryBoyNotificationController.php:17-47`, `auth('deliveryboy')`). | as cited |
| Row 24 | `guest_id` in SS | 0 hits in `app/` and `routes/`; all 12 `*-guest` routes carry `custom.auth` (`routes/api.php:61,64,66,73,77,80,83,85,105,112,118,120`). | grep |
| Row 26 | Locale handling in SS API | No `lang`/`Accept-Language` reader and no `setLocale` on the API path (`SetLocate.php:95`, `ThemeLanguage.php:37` are web middleware; `ViewServiceProvider.php:52` is a view composer; `Utility.php:2357` is the mail-template helper). `customers` has no language column. Merchant language routes `routes/api.php:217-218,283-291`. | as cited |
| Reusable classes are real | Checked each named asset exists | `App\Models\Customer`, `Newsletter`, `OtpIntegration`, `StoreDevice`, `DeliveryBoyDevice`, `App\Mail\SendOTP`, `App\Mail\OTPVerify`, `App\Services\FirebaseNotificationService`, `getStore()` (`helper.php:2406-2409`), web `CustomerLoginController::{sendPasswordOtp:109, verifyPasswordOtp:360, resetPasswordWithOtp:459, normalizePhone:530, login:568, registerData:665, forgotPassword:774}`, `Password::broker('customers')` (`config/auth.php` passwords block). `composer.json:24,35,64` has `google/auth`, `laravel/socialite`, `twilio/sdk`; no Firebase Admin package. | as cited |
| Flutter method/path/body for all 26 | Read `auth_repository.dart` end to end | Every method, path and body in the per-row "FL call" lines matches (`:20-28, 31-39, 42-53, 56-65, 68-78, 81-88, 91-109, 132-145, 190-226, 229-273, 276-291, 294-357, 385-438`). GET for logout, get-guest-id, account-delete; the rest POST; `_method: put` on reset-password, cm-firebase-token, language-change. | `FL:lib/features/auth/domain/repositories/auth_repository.dart` |
| OTP length mismatch (verdict 6) | Checked both ends | UI `PinCodeTextField(length: 6)` (`otp_verification_screen.dart:153`), `updateVerificationCode` requires 6 (`auth_controller.dart:1037-1045`); the server-side API OTP length differs. | as cited |
| `Bearer null`, 401 clears token | Read `DioClient` and `ApiErrorHandler` | `token` is `getString(...)` (nullable), header is `'Bearer $token'` (`dio_client.dart:27,64`); 401 branch calls `clearSharedData()` (`api_error_handler.dart:51,60`). A `null` bearer has no `\|`, so Sanctum `findToken` cannot match it: 401 (INFERRED, vendor absent). | as cited |

### B. Corrections and additions

**S1. Security item carried into AUTH-GAP-05.** Details withheld from the public repository (D-023).

**S2. Security item carried into AUTH-GAP-10.** Details withheld from the public repository (D-023).

**S3. Row 25 client citation is wrong.** The matrix says on 200 the client clears local state and routes to login at `profile_contrroller.dart:44-66`. That method only shows `map['message']` as a snackbar of type `error` (`:54-56`); the clearing and navigation are in the button callback `FL:lib/features/profile/widgets/delete_account_bottom_sheet_widget.dart:92-103` (`clearSharedData()` at `:100`, then `getLoginRoute(pushNamedAndRemoveUntil)` at `:101`), keyed on `statusCode == 200`. Added consequence: because SS returns HTTP 200 for business errors (C5), a failed deletion such as `{status:0, message:"User not found."}` would still wipe the local session and show the login screen as if the account were gone.

**S4. Review note on section 2.** One statement was softened after review; no row status changes. Details withheld from the public repository (D-023).

**S5. Review note on section 2.** The cause of one statement was confirmed by reading; no row status changes. Details withheld from the public repository (D-023).

**S6. Section 8 item 8 (test coverage) is slightly wrong in detail, right in substance.** Not "only in the route manifest": the backend's security test suite (`SS:tests/Feature/Security/`) covers middleware-level behaviour of the API surface, including `custom.auth` via `/api/admin/dashboard` (`CustomAuthMiddlewareTest.php`). None of it exercises a customer handler, so shapes remain contract-unprotected: no test posts to `{slug}/register`, `{slug}/logout`, `{slug}/forgot-password-*` or `{slug}/user-delete` (grep of `tests/` for those request paths: none).

**S7. Citation fix.** A citation into the backend's own audit register was corrected; details withheld from the public repository (D-023).

**S8. Scope-table nit.** Section 1 says "two pairs share a path". Only one pair is an identical constant path (`check-email`: rows 9 and 16). Rows 5 and 17 differ by the `?phone=` suffix, and the golden pins them as two separate lines (`FL:test/goldens/legacy_endpoints.txt:6-7`). The "25 distinct" count is right.

**S9. Additions to rows 24 and 26 (Flutter side).**
- Row 26: for Arabic the client sends `current_language: 'sy'`, not `'ar'` (`FL:lib/localization/controllers/localization_controller.dart:38-39`: `locale.languageCode == 'ar' ? 'sy' : 'en'`; the same mapping is at `:86`), while the `lang` header carries `ar`/`en` (`dio_client.dart:69,86-89`). Any server or adapter needs the `sy` alias. The matrix only lists `{current_language, guest_id, _method}`.
- Row 24: when no guest id is stored the client sends `"1"` (`auth_repository.dart:162-164`: `getString(guestId) ?? "1"`), and fourteen catalogue constants embed `guest_id=1` literally (`app_constants.dart:40,71-88,188,190,224,228,234`). So `guest_id` is not a server-issued value in practice for several calls.

**S10. Reuse inventory: omissions (do not change any status).**
- `Utility::send_twilio_msg($to,$msg,$settings)` (`SS:app/Models/Utility.php:3225-3242`, `twilio/sdk` `composer.json:64`) is the only generic outbound-SMS helper. It is used for merchant stock alerts only; nothing sends customer OTPs through it. A candidate for AUTH-GAP-03 next to the web `OtpIntegration` gateway.
- `Utility::sendFCM` (`SS:Utility.php:3323-3360`) posts to the legacy FCM endpoint `fcm.googleapis.com/fcm/send` with a server key; its only callers are `ProductController.php:1618` and `packages/workdo/AuctionProduct/.../AuctionProductController.php:1474`, both after `User::find(...)->firebase_token`. The `users` table has no `firebase_token` migration (only `customers`: `2023_12_15_112855_create_customers_table.php:32,64`), so those paths look at the wrong table. Row 23's "no customer push sender" stands; list this as an existing but non-reusable (legacy API, wrong table) sender. That the legacy FCM API is retired by Google is outside the repo (external knowledge, INFERRED).
- `GoogleLogin` stores social identity in `customers.social_id/social_type` (`packages/workdo/GoogleLogin/src/database/migrations/2024_05_30_110540_add_social_auth_id_table.php`, `GoogleLoginController.php:103-128`) while the API uses `google_id/apple_id/facebook_id`. Two parallel identity stores; AUTH-GAP-06 should pick one.

**S11. Guest access was removed on purpose (context for AUTH-GAP-02).** `SS:app/Http/Middleware/CustomAuth.php` documents the removal as an intentional access-control change, so server-side anonymous guest browsing existed earlier; restoring it is a design reversal that needs an explicit allowlist, not just a missing feature. `cart_list_cookie` branches (`ApiController.php:1879,3942,4294`) and `$is_guest` (`:7115-7128`) are leftovers of that model.

**S12. Vendor API docs are not a contract.** `SS:packages/workdo/Api/src/documentation/theme.json` lists customer login (`:63`, unrouted), customer logout as `POST /api/:store_slug/logOut` (`:~280`, the route is `{slug}/logout`; Laravel path matching is case-sensitive, INFERRED) and shows HTTP 401 for errors where the code returns 200. The matrix correctly relies on code; add one line saying so in section 2 so nobody codes against the docs.

**S13. Git-history nuance for row 2.** `git log -- routes/api.php` with default history simplification shows a single commit; use `git log --full-history -S"{slug}/login" -- routes/api.php` to see `3c39c160` (present) and `f33e8525` (removed). In `f33e8525` the `{slug}/login` line was replaced in place by `adminlogin` (`git show f33e8525 -- routes/api.php`), which looks like an edit-in-place rather than a planned removal. Still UNKNOWN whether deliberate; do not treat it as a decision.

**S14. Additional UNKNOWNs for section 8.**
- Whether production has `customers.deleted_at`. `SS:database/migrations/2026_10_12_000101_add_soft_deletes_to_customers_table.php` says no earlier migration declared it while `Customer` uses `SoftDeletes`; if it is missing in production, every `Customer` query (register, login, and the `tokenable` load in `custom.auth`) would fail. Status UNKNOWN.
- `unique:customers,email` (`AuthController.php:42`) counts soft-deleted rows. After AUTH-GAP-10 moves to soft deletion, the same email could not re-register unless the email is anonymised or the rule adds `whereNull('deleted_at')`. INFERRED from the rule's semantics.

**S15. Label fix in C11.** An evidence label was corrected; no row status changes. Details withheld from the public repository (D-023).

**S16. Classification consistency (judgment, not a factual error).** Rows 8 and 22 both map to the same social variant of `register` yet carry different statuses (EXISTS_DIFFERENT_SEMANTICS vs PARTIAL). Row 22's legacy call is the second step of a staged flow that needs a `temp_token` from the non-existent social-customer-login; the only capability on the SS side is that variant. I would label row 22 EXISTS_DIFFERENT_SEMANTICS or MISSING, not PARTIAL, and say "not mapped" (the section 0 counts and row 22 are unchanged in this document: the relabel is a recommendation only). Row 1's EXISTS_DIFFERENT_SHAPE is defensible only while customer verification is disabled and referral is unused; consider adding that condition to the status text.

### C. Suggested patches to the original text (for the lead)
1. Section 0, item 3: add S1 and S2 as the two headline security findings (details withheld, D-023).
2. Apply S1 and S2 to the affected rows (details withheld, D-023).
3. Row 25 FL call: change the `profile_contrroller.dart:44-66` cite per S3.
4. Apply S4 and S5 to section 2 (details withheld, D-023).
5. Section 8 item 8: per S6. Add S14 items to section 8.
6. Section 7: AUTH-GAP-05 and AUTH-GAP-10 get the S1/S2 items (details withheld, D-023) and the soft-delete/unique-email note; AUTH-GAP-02 gets S11; AUTH-GAP-03/06/08 get S10; AUTH-GAP-09 gets the `sy` alias.
7. Header: record FL HEAD as `503d8a18` (or state that citations are against the working tree at write time).

### D. What I could not verify
- Any runtime behaviour (no server, no vendor/, no DB): the end-to-end behaviour behind S1, S2 and S4 (details withheld, D-023), `_method` override, 405/429 behaviour, Sanctum token expiry.
- The legacy 6Valley backend contract (not in either repo); every FL "reads" claim is what the Dart code reads, which I verified, not what the server sends.
- `origin/main` drift (needs `git fetch`).

Ledger: 62 discrete claims checked (40 on the SS side, 22 on the FL side): 53 confirmed as written, 6 confirmed with a nuance or label change (S4, S5, S9, S12, S15, S16), 3 corrected (S3, S6, S7), plus 2 security additions carried into the gap register (S1, S2; details withheld, D-023) and the S8, S10, S11, S13, S14 notes.
