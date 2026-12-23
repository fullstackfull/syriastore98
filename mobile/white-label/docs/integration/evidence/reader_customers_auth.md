# Store Syria — Domain reader: `customers_auth`

Repo B `/home/user/syriastore98` @ `1eebc721463c85aaf527ff7f669371e9fa1d050f` (read-only; nothing executed, no `.env` opened).
Scope: customer model, customer guard, customer API auth (register/login/logout/OTP), web customer flows, OTP/SMS providers, social/Apple login, email verification, password reset, account deletion, profile, address book, newsletter, device tokens. Every claim is tagged **CONFIRMED** (read in code at this commit), **INFERRED** (deduced from code semantics, not executed) or **UNKNOWN**.

Secret hygiene: no secret values appear in this report (secrets-handling observations are withheld from the public repository, D-023). Sample tokens in vendor docs are trimmed.

---

## 0. Headline findings (read this first)

1. **There is no customer login endpoint on the API at this commit.** `routes/api.php` registers `{slug}/register` (:46), `{slug}/forgot-password-*` (:50-52), `{slug}/logout` (:54) — but **no `{slug}/login`**. `AuthController::login()` (`app/Http/Controllers/Api/AuthController.php:137-211`) is complete, dead code. CONFIRMED. The route was deleted by commit `f33e8525` (2026-10-11, "Update: Controllers, DataTables and Helper adjustments on server"): its diff removes the `Route::post('{slug}/login', …)` line and the parent revision `f33e8525^:routes/api.php:43` still has it. CONFIRMED via `git show`. The vendor contract (`packages/workdo/Api/src/documentation/theme.json:61-63`) still documents `POST /api/:store_slug/login`, and the generated manifest `tests/Support/ApiContract/manifests/server-api-routes.json` has no login path (only `/api/admin/adminlogin`, `/api/admin/delivery-login`, `/api/adminlogin`). **A mobile customer app can register but cannot sign in again.**
2. **Every `*-guest` route requires a Bearer token** (`custom.auth` on all 12 guest routes, `routes/api.php:61-120`; `CustomAuth.php:56-58` returns 401 on a missing header). There is no guest/anonymous token issuance anywhere. CONFIRMED. Consequence for a customer app: no browsing before login/registration, unless the app ships a pre-provisioned token (none exists) or the backend adds one.
3. **Customer API access-control findings** (S5, S9, S10; area: authorization): details withheld from the public repository (D-023). CONFIRMED.
4. **Customer API data-handling findings** (S1, S2; area: authorization, data integrity): details withheld from the public repository (D-023). CONFIRMED.
5. **Password recovery.** The API has an email-OTP flow of three public steps (send, verify, save; §4.4). A separate **web** OTP flow exists (`CustomerLoginController.php`, see §5.4). CONFIRMED.
6. **Social login on the API** exists only as a social variant of `register` (§4.1): registration only, no sign-in counterpart is routed. The web Socialite addons (GoogleLogin, SignInWithFacebook/Twitter/LinkedIn/Slack/Bitbucket/Outlook/GitHub) are **customer** logins on the storefront, with per-store OAuth settings. CONFIRMED.
7. **There is no Apple Sign-In implementation** — only the `apple_id` column and an API branch. No Socialite apple provider, no config. CONFIRMED (grep over app/, config/, routes/, packages/, themes/).
8. **There is no phone-OTP registration/login, no email verification for customers, no customer device table.** `email_verified_at` is never written for customers; push token is a single `customers.firebase_token` column written only by the (dead) login and by register. CONFIRMED.
9. **`otp_integrations` (the SMS/WhatsApp OTP gateway config the web reset flow depends on) is declared by no migration** (`database/migrations/_gate_f_pending/README.md:47`; `tests/Feature/Security/AnonymousSettingsRoutesTest.php:44`). On a from-source database the web OTP reset 500s. CONFIRMED. Whether production has the table: UNKNOWN.
10. **Logging/privacy** (S7): details withheld from the public repository (D-023).

---

## 1. Data model

### 1.1 `App\Models\Customer` — `app/Models/Customer.php`

CONFIRMED (file read in full, 251 lines).

```php
class Customer extends Authenticatable implements CanResetPasswordContract        // :18
{
    use Cachable, Notifiable, CanResetPassword, HasApiTokens, Billable, SoftDeletes, BelongsToStore;  // :21
    protected $guard = 'customers';                                                 // :23
    protected $fillable = [                                                         // :29-59
        'first_name','last_name','email','password','profile_image','type',
        'email_verified_at','mobile','register_type','regiester_date','last_active',
        'status','date_of_birth','firebase_token','device_type',
        'google_id','apple_id','facebook_id','password_otp','password_otp_datetime',
        'store_id','affiliate_code','used_affiliate_code','commission_amount',
        'remember_token','created_by','social_id','social_type'
    ];
    protected $casts  = ['email_verified_at' => 'datetime', 'password' => 'hashed']; // :76-79
    protected $appends = ["demo_field", "name", "address", "postcode"];             // :82
```

Notes, all CONFIRMED unless marked:
- `SoftDeletes` (:16,:21) — `deleted_at` column added only by `database/migrations/2026_10_12_000101_add_soft_deletes_to_customers_table.php` (hasColumn-guarded). Earlier audits (docs/discovery/04 §533) recorded that before this migration *every* customer query 500'd on a from-source schema.
- `BelongsToStore` (:17,:21) registers `App\Scopes\StoreScope` globally (`app/Models/Concerns/BelongsToStore.php:146-149`). Tenant resolution: see §3.4.
- `HasApiTokens` → Sanctum `personal_access_tokens` (polymorphic `tokenable`), see §1.5.
- `Billable` (Paddle) — the `customers` table is **shared with laravel/cashier-paddle's own `customers` table**; `billable_id/billable_type` were made nullable by `2026_10_12_000106_make_customers_billable_columns_nullable.php` so storefront inserts stop failing (docblock :31-45).
- Appended accessors `address`/`postcode` read `DeliveryAddress` records.
- `getDemoFieldAttribute()` (:84-87) returns the literal `'demo_field'` in every serialized customer (vendor leftover; appears in the documented register response, theme.json:42).
- Latent fatals: `getRelatedSlugs` uses `DB::table` with no `use` import (:149 → `App\Models\DB`); `UserAdditionalDetail::class` (:134) does not exist under `app/Models/`. Both unreached from the auth paths read here.
- `sendPasswordResetNotification($token)` (:183-188) builds `url("/{$this->storeSlug}/reset-password?token=…&email=…")` — `storeSlug` is **not** a column or accessor; it works only because `CustomerLoginController::forgotPassword` sets `$customer->storeSlug = $storeSlug` dynamically (`:796`) before calling the broker. Any other caller gets `//reset-password?…`. CONFIRMED.
- `creatorId()` (:152-162) treats `type` of `'admin'|'super admin'` specially — vendor copy-paste from `User`; `type` for customers is `'customer'` (register sets it, AuthController:82) and the migration default is the typo `'cutsomer'` (`2023_12_15…:21`).

**Schema (`customers`)** — `database/migrations/2023_12_15_112855_create_customers_table.php:15-46`, CONFIRMED:

| column | type | note |
|---|---|---|
| id | bigint | |
| first_name, last_name | string null | |
| email | string **NOT NULL, no unique index** | per-store uniqueness is enforced only in code (web register :667-676, admin AddCustomer DashboardController:7371), **global** uniqueness in API register (:42) |
| profile_image | string null | |
| type | string default `'cutsomer'` (sic) | |
| email_verified_at | timestamp null | never written for customers |
| password | string null | nullable → social customers may have none; API register for social does not set it |
| mobile | string null | not unique, not validated |
| regiester_date (sic), last_active | date null | |
| status | int default 1 | `0 => off, 1 => on` |
| date_of_birth | date null | |
| firebase_token | text null | single push token per customer |
| device_type | string null | |
| register_type | string null | `'email'\|'google'\|'apple'\|'facebook'` from API; null from web/social-addon registration |
| google_id, apple_id, facebook_id | string null | API social ids |
| password_otp | nullable | password-reset code, used by the reset flows (§4.4, §5.4) |
| password_otp_datetime | datetime null | |
| created_by | bigint null | merchant `users.id` |
| store_id | bigint null, indexed | tenant |
| remember_token | | |
| deleted_at | timestamp null | added 2026-10-12 |
| social_id, social_type | string | added by addon migrations: `packages/workdo/GoogleLogin/src/database/migrations/2024_05_30_110540_add_social_auth_id_table.php:15`, SignInWithFacebook `2024_08_30_…:14`, SignInWithBitbucket `2024_05_22_…:14` (each `hasColumn`-guarded) |
| affiliate_code, used_affiliate_code, commission_amount | int default 0 | `packages/workdo/ProductAffiliate/src/database/migrations/2024_09_18_033433_add_affiliate_code_to_customers_table.php:18-20` |
| billable_id, billable_type, trial_ends_at | | from cashier-paddle; nullable since 2026-10-12 |

Addon columns exist only if the addon's migrations ran (`PackageMigrate` per package, `_gate_f_pending/README.md:7`). Whether production has them: UNKNOWN.

### 1.2 `App\Models\DeliveryAddress` — `app/Models/DeliveryAddress.php` (CONFIRMED)

```php
protected $fillable = ['company_name','country_id','state_id','city_id','customer_id','title',
    'address','postcode','default_address','type','full_name','phone','delivery_instructions','store_id']; // :13-16
protected $appends = ["country_name","state_name","city_name"];                                           // :18
```
- `UserData()` relation (:66-69) points at `User` by a non-existent `user_id` — dead.
- Schema `delivery_addresses` (`2023_12_18_062620…:1-23`): `customer_id` bigint default 0 FK→customers cascade, `full_name`, `phone`, `title`, `address` text, `country_id/state_id/city_id` FKs (cascade), **`postcode` INTEGER**, `delivery_instructions`, `default_address` int, `type` int (0 home/1 work/2 other), `store_id`. **No `company_name` column** although it is in `$fillable` and read by `AuthController::login` (:198) and `forgot_password_verify_otp` (:363). INFERRED: those reads are always `''`.
- API responses read `$DeliveryAddress->city` (AuthController:201,366; ApiController:5333) — there is no `city` attribute (it is `city_id` / appended `city_name`) → always `''`. CONFIRMED by schema, INFERRED on runtime value.

### 1.3 `App\Models\Newsletter` — `app/Models/Newsletter.php` (CONFIRMED)
No `$fillable`; schema `newsletters` (`2023_12_18_032417…`): `customer_id` null, `email` (not unique), `store_id` null. API `subscribe` validates `unique:newsletters` on **email globally** (ApiController:6642) — one email can subscribe to one store platform-wide. Web `add_newsletter` writes a non-existent `user_id` column (`AccountProfileController.php:427-431`) — INFERRED: fails on strict SQL.

### 1.4 `App\Models\OtpIntegration` — `app/Models/OtpIntegration.php` (CONFIRMED)
```php
protected $table = 'otp_integrations';
protected $fillable = ['store_id','base_url','api_secret','otp_channel','sms_mode','sms_device',
                       'sms_gateway','sms_sim','sms_priority','whatsapp_account','is_active'];
protected $casts = ['api_secret' => 'encrypted','is_active' => 'boolean','sms_sim' => 'integer','sms_priority' => 'integer'];
```
**No migration anywhere** (GATE F table #8). Per-store SMS/WhatsApp gateway config, set by merchants at `GET/POST /otp-integration` + `POST /otp-integration/test` (`routes/web.php:333-342`, behind `auth,xss,setlocate,verified`; `OtpIntegrationController.php`). Used by the **web** customer password-OTP flow only (§5.3). `save1()` (:71-109) is a dead variant writing non-fillable `sms_enabled/whatsapp_enabled`.

### 1.5 Tokens & reset tables (CONFIRMED)
- `personal_access_tokens` (`2019_12_14_000001…`): morphs `tokenable`, `token` sha256 unique, `abilities`, `last_used_at`, `expires_at`. The effective token lifetime is not determinable offline (`matrix_auth.md` section 8, item 4); `CustomAuth` honours `expires_at` if set (`CustomAuth.php:66`).
- `password_reset_tokens` (`2014_10_12_100000…`): reset-token table used by the password brokers.
- `store_devices` (`2026_08_03_124518…`) is **merchant** push devices (`user_id`,`store_id`,`fcm_token`,`device_id`,`platform`,`is_active`) — not customers.
- No `customer_devices`/`customer_otps`/`sessions-per-device` table. CONFIRMED (migration listing).

---

## 2. Guards, providers, brokers — `config/auth.php` (CONFIRMED)

```php
'defaults' => ['guard' => 'web', 'passwords' => 'users'],                          // :16-19
'guards' => [
    'web'         => ['driver' => 'session', 'provider' => 'users'],              // :39-42
    'customers'   => ['driver' => 'session', 'provider' => 'customers'],          // :43-46
    'deliveryboy' => ['driver' => 'session', 'provider' => 'delivery_boys'],      // :47-50
],
'providers' => [
    'users'         => ['driver' => 'eloquent', 'model' => App\Models\User::class],
    'customers'     => ['driver' => 'eloquent', 'model' => App\Models\Customer::class],   // :75-78
    'delivery_boys' => ['driver' => 'eloquent', 'model' => App\Models\DeliveryBoy::class],
],
'passwords' => [
    'users'         => ['provider'=>'users',    'table'=>'…','expire'=>60,'throttle'=>60],
    'customers'     => ['provider'=>'customers','table'=>'…','expire'=>60,'throttle'=>60], // :116-121
    'delivery_boys' => ['provider'=>'delivery_boys','table'=>'…','expire'=>60],
],
```
- **No `sanctum` guard and no `api` guard.** API auth is entirely the custom middleware (§3.1); the addon route `Route::middleware('auth:api')` in `packages/workdo/GoogleLogin/src/routes/api.php:16` references a guard that does not exist (dead).
- `customers` is a **session** guard; `CustomAuth` establishes the request user on it per request, so controllers use `auth('customers')->user()` on API requests. The `api` group has no `StartSession`, so this only sets the in-memory user and no session cookie is expected. INFERRED, not executed.

---

## 3. API authentication mechanics

### 3.1 `custom.auth` — `app/Http/Middleware/CustomAuth.php` (CONFIRMED)
- Alias `'custom.auth' => CustomAuth::class` (`bootstrap/app.php:23`).
- `handle()` :47-91: `$request->bearerToken()` → 401 if absent (:56-58) → `PersonalAccessToken::findToken($bearer)` (Sanctum's `{id}|{secret}` split + `hash_equals(sha256)`) → 401 if not found (:62) or `expires_at` past (:66) → resolves the `tokenable` and logs it in → writes `last_used_at` (:88).
- 401 envelope: `{"status":0,"message":"Unauthenticated.","data":{"message":"Unauthenticated."}}` HTTP 401 (:98-105).

### 3.2 Envelope — `app/Traits/ApiResponser.php` (CONFIRMED)
```php
success($data=[], $message="successfull", int $code=200, $count_data='', $max_price=0)  // :26
  → {"max_price":0, "status":1, "message":..., "data":...}      // max_price ALWAYS present because isset(0) is true (:39-42)
  → with $count_data: {"count":N, ...}
error($data=[], $message='fail', int $code=200, $status=0, $count_data='')               // :54
  → {"status":0, "message":..., "data":...}  **HTTP 200 by default**
```
Every validation/credential failure in `AuthController` is `error([...], msg)` → **HTTP 200 with `status:0`**; only explicit 401s (`logout` :242 etc.) send a non-200. A client must switch on `status`, not on HTTP code. CONFIRMED.

### 3.3 Rate limiting
- Rate-limit configuration: details withheld from the public repository (D-023). Abuse limits on every public and every new endpoint are a requirement of the new work (GAP-010 in `../BACKEND-GAP-REGISTER.md`; `matrix_auth.md` AUTH-GAP-13).

### 3.4 Tenant scope on customer API requests
Customer identity on `/api/{slug}/...` requests is platform-global (not per store); per-store identity is a requirement of the new work (`matrix_auth.md` AUTH-GAP-12).

---

## 4. Customer API surface (routes/api.php @ 1eebc721) — auth & account routes

All `POST`. The Middleware column lists the access-control middleware as declared; logging and rate-limiting middleware are omitted (withheld, D-023). `✔` = handler exists and is wired; `✖` = not routed.

| # | Path | Middleware | Handler | State |
|---|---|---|---|---|
| 1 | `/api/{slug}/register` | — | `Api\AuthController@register` (:27-135) | ✔ public |
| 2 | `/api/{slug}/login` | — | `AuthController@login` (:137-211) | ✖ **NOT ROUTED** (removed `f33e8525`) |
| 3 | `/api/{slug}/logout` | `custom.auth` | `AuthController@logout` (:213-244) | ✔ |
| 4 | `/api/{slug}/forgot-password-send-otp` | — | `@forgot_password_send_otp` (:246-295) | ✔ public |
| 5 | `/api/{slug}/forgot-password-verify-otp` | — | `@forgot_password_verify_otp` | ✔ public |
| 6 | `/api/{slug}/forgot-password-save` | — | `@forgot_password_save` | ✔ public |
| 7 | `/api/{slug}/` | — | `ApiController@base_url` (:4443) | ✔ public |
| 8 | `/api/{slug}/user-detail` | `custom.auth` | `@user_detail` | ✔ |
| 9 | `/api/{slug}/profile-update` | `custom.auth` | `@profile_update` | ✔ |
| 10 | `/api/{slug}/change-password` | `custom.auth` | `@change_password` | ✔ |
| 11 | `/api/{slug}/update-user-image` | `custom.auth` | `@update_user_image` | ✔ |
| 12 | `/api/{slug}/address-list` | `custom.auth` | `@address_list` | ✔ |
| 13 | `/api/{slug}/add-address` | `custom.auth` | `@add_address` (:3459) | ✔ |
| 14 | `/api/{slug}/update-address` | `custom.auth` | `@update_address` | ✔ |
| 15 | `/api/{slug}/change-address` | `custom.auth` | `@change_address` | ✔ |
| 16 | `/api/{slug}/delete-address` | `custom.auth` | `@delete_address` | ✔ |
| 17 | `/api/{slug}/user-delete` | `custom.auth` | `@user_delete` | ✔ |
| 18 | `/api/{slug}/subscribe` | `custom.auth` | `@subscribe` (:6631) | ✔ newsletter |
| 19 | `/api/admin/store/fcm-token` | `custom.auth` | `ApiController@saveStoreFcmToken` (:81) | merchant devices, not customers |

No route exists for: email verification, resend verification, phone OTP registration/login, social token exchange, device registration/unregistration for customers, session/device listing, account-deletion confirmation, consent/ToS acceptance. CONFIRMED by route table.

### 4.1 `register` — `AuthController.php:27-135` (CONFIRMED)

Request (as implemented):
```
first_name?, last_name?, email (required|email|unique:customers,email  ONLY when register_type=='email'),
password (required|min:6 when email), mobile (required when email), token? (FCM), device_type?,
register_type? ('email' default | 'google' | 'apple' | 'facebook'), google_id?/apple_id?/facebook_id?
```
Behaviour:
- `$store = getStore($slug)` (:29) resolves the store from the path slug (`app/Helper/helper.php`).
- Email uniqueness is **platform-global** (DB-level `unique:` rule, not Eloquent, so it also counts soft-deleted rows). INFERRED on soft-deleted rows.
- Social path (`register_type != 'email'`): if `email` empty, fabricates `first_name . rand(0,1000) . '@example.com'` (:44).
- Sets `created_by = $store->created_by`, `store_id = $store->id` (:87-88), `type='customer'`, `firebase_token = token`, `device_type`.
- No `status`, `regiester_date`, `last_active`, `profile_image` set (web register sets them, :716-720).
- Email path: `password = bcrypt()` (:101) — double hashing avoided only because `$casts['password']='hashed'` skips already-hashed values (Laravel 11 `hashed` cast detects bcrypt). INFERRED.
- Token: `auth('customers')->login($user); $token = $user->createToken('auth_token')->plainTextToken;` (:126-127). **Does not revoke previous tokens** (login did).
- Response: `success($user->toArray() + ['image'=>…])` → the customer model array plus `token`, `token_type` (vendor doc theme.json:21-48 matches).
- Validation failure → HTTP 200 `{"status":0,"message":"<first error>","data":{"message":"<first error>"}}`.

### 4.2 `login` — `AuthController.php:137-211` (CONFIRMED code; **unreachable**)
Would accept `{email?, password?, google_id?, facebook_id?, apple_id?, token?, device_type?}`:
- password branch: `Auth::guard('customers')->attempt(['email','password'])` (:157); then `firebase_token = token` (:162).
- on success: `auth('customers')->login($user); $user->tokens()->delete(); createToken('auth_token')` (:205-207) — **single-session**: logging in on a second device revokes the first.
- Response shape (also documented theme.json:76-96):
```json
{"max_price":0,"status":1,"message":"Login successfully.","data":{
  "id":87,"first_name":"…","last_name":null,"image":"themes/style/uploads/require/user.png","name":"…",
  "email":"…","mobile":"…","company_name":"","country_id":"","state_id":"","city":"","address":"","postcode":"",
  "token":"<id>|<secret>","token_type":"Bearer"}}
```
- Failure: HTTP 200 `{"status":0,"message":"Invalid login details","data":{"message":"Invalid login details"}}`.

### 4.3 `logout` — `:213-244` (CONFIRMED)
Behind `custom.auth`. Deletes **all** of the calling customer's tokens (:239). Response `{"status":1,"message":"User Logout","data":{"message":"User Logout.","logout":<n>}}`.

### 4.4 Forgot-password OTP trio (CONFIRMED)
`send-otp` (:246-295): `Customer::where('email')->first()`; rejects `register_type != 'email'` ("You can't login because you used social login."); issues an OTP and sets `password_otp_datetime`; reconfigures mail from `Setting` rows of the slug's store (`MAIL_*`, :268-282) and sends `App\Mail\SendOTP` (view `email.sendOTP`). Any mail failure → generic SMTP error (still HTTP 200).
`verify-otp`: email-based verification step.
`save`: sets the new password.

### 4.5 Profile (CONFIRMED; request/response shapes: `matrix_customer_account.md`)
- `user_detail`: returns `{id, first_name, last_name, image (Storage::url('uploads/avtar.png') default), name, email, mobile, defaulte_address_id (sic), country_id (=country NAME), state_id (=state NAME), city (''), address, postcode}`.
- `profile_update`: updates `first_name/last_name/email/telephone→mobile` and returns the profile payload.
- `change_password`: new `password` (min 8).
- `update_user_image`: `image` (base64).

### 4.6 Address book (CONFIRMED; request/response shapes: `matrix_customer_account.md`)
- `address_list`: Laravel paginator JSON of `DeliveryAddress` rows in `data` (`{current_page,data:[…],…}`); each row includes appended `country_name,state_name,city_name`.
- `add_address` (:3459-3542): fields `title, address, country (exists:countries,id), state (exists:states,id), city, postcode, default_address`; stores `country_id/state_id/city_id`, `store_id = $store->id`; **does not store `full_name`, `phone`, `delivery_instructions`, `type`, `company_name`**; the default-address reset is incomplete (functional defect). Success `{"status":1,"message":"successfull","data":{"message":"Address added success."}}`.
- `update_address`: all address fields required.
- `change_address`: upserts the address titled `main`; sets `store_id`.
- `delete_address`: removes a delivery address.

### 4.7 Account deletion (CONFIRMED)
The `user_delete` route (table row 17) is not mapped to the app's account-deletion flow; the store-policy "delete my account" requirement (App Store 5.1.1(v) / Play) needs a customer self-deletion endpoint (`matrix_auth.md` AUTH-GAP-10).

### 4.8 Newsletter — `subscribe` (:6631-6664) (CONFIRMED)
`email` required + `unique:newsletters` (global); `customer_id` = the signed-in customer or `'0'`; `store_id` set. Behind `custom.auth` (so a guest cannot subscribe from the app without a token).

### 4.9 Device tokens / push (CONFIRMED)
- Customer push token = `customers.firebase_token` (text), written at register (:84) and in the unrouted login (:162,:179). No unregister, no multi-device, no platform column except `device_type`.
- Consumers: `ProductController.php:1607-1620` and `AuctionProductController.php:1471-1474` send stock-back-in-stock pushes via `Utility::sendFCM($device_id, $fcm_Key, $message)` using the **legacy** `https://fcm.googleapis.com/fcm/send` endpoint with a per-store `fcm_Key` setting (`Utility.php:3323-3345`), but they look the recipient up as `User::find($value->user_id)->firebase_token` — `users` has no `firebase_token` (grep `app/Models/User.php` → none) ⇒ customer stock pushes never fire. INFERRED.
- A legacy iOS push helper exists in `Utility`. Legacy FCM HTTP API was shut down by Google in 2024 — INFERRED dead. No call sites found for this helper in app/ or packages/ (grep) — CONFIRMED unreferenced.
- Modern FCM v1 exists only for **merchant** (`StoreNotificationService` + `FirebaseNotificationService`, `config/services.php:108-112` `FIREBASE_PROJECT_ID/CREDENTIALS`) and **delivery-boy** (`DeliveryFirebaseNotificationService`, `services.delivery_firebase`) apps. No customer v1 sender.

---

## 5. Web storefront customer flows — `routes/customer.php` + `app/Http/Controllers/Customer/Auth/CustomerLoginController.php` (CONFIRMED)

Routes (inside the `ActiveTheme, themelanguage` group, :49-382):
```
GET  {storeSlug?}/login                      showLoginForm        customer.login            :101
POST {storeSlug?}/login/{cart?}              login                customer.login.save       :102-104
GET  {storeSlug?}/register/{ref_id?}         register             customer.register         :105
POST {storeSlug?}/register-data              registerData         customer.registerdata     :106
GET/POST {storeSlug?}/forgot-password        forgotPasswordForm/forgotPassword             :107-108
GET/POST {storeSlug?}/reset-password         resetPasswordForm/resetPassword               :109-110
POST {storeSlug?}/customer-logout            logout               customer.logout           :111
POST {storeSlug?}/forgot-password/otp/send   sendPasswordOtp      customer.password.otp.send      :118-121
GET/POST {storeSlug?}/forgot-password/otp/verify  passwordOtpForm/verifyPasswordOtp        :123-131
GET/POST {storeSlug?}/reset-password/otp     resetPasswordOtpForm/resetPasswordWithOtp     :133-141
auth:customers group: my-account resource                                                  :197-199
EnsureCustomerAuthenticated group: address book, password change, profile update, tickets… :305-333
public: add-newsletter (:299), states-list, city-list, order, address, support-ticket (:298-303)
```
5.1 **Login** (`login()` :573-629): custom validator checks the email exists **in this store** (:65-71); then `Customer::where(email)->where(store_id)` + `status == 1` + `Hash::check` (:585-587); `auth()->guard('customers')->login($customer, remember)`; merges cookie cart; redirect to landing page. Deactivated → "Your Account is de-activate…" (:617). Store-scoped and status-aware.
5.2 **Register** (`registerData()` :655-741): `first_name`, `email` (per-store uniqueness via `DB::table('customers')` closure :669-679), `password min:8 confirmed`; optional `last_name`, `mobile`, `subscribe`, `ref_code`; sets `profile_image='avatar.png'`, `regiester_date`, `last_active`, `store_id`; fires `CreateCustomer` event (listener only in CouponEmail addon); attempts login then **always redirects to the login page** (:736-740). No email verification, no mobile verification.
5.3 **Password reset by email** (`forgotPassword()` :768-816 / `resetPassword()` :830-877): per-store SMTP from `Utility::Setting($store->id)`; `Password::broker('customers')->sendResetLink` with the custom `sendPasswordResetNotification` (URL `/{slug}/reset-password?token=…&email=…`); reset uses `Rules\Password::defaults()` + `PasswordReset` event. Standard and sound, apart from a storage observation (S14, §1.5): details withheld from the public repository (D-023).
5.4 **Password reset by SMS/WhatsApp OTP** (`sendPasswordOtp()` :107-339 → `verifyPasswordOtp()` :361-425 → `resetPasswordWithOtp()` :454-528):
   - lookup by **`mobile` + `store_id`** (:120-122); phone normalised for Syria (`09XXXXXXXX → +963…`, `normalizePhone()` :535-556);
   - loads `OtpIntegration` for the store, `is_active` (:133-135); 6-digit `random_int` (:148); **stores `Hash::make($otp)`** in `password_otp` (:151) + `now()`;
   - sends via `Http::asMultipart()->post($base_url.'/api/send/sms', [secret, mode(devices|credits), phone, message, device?, sim?, priority? | gateway])` or `…/api/send/whatsapp` `[secret, account, recipient, type=text, message, priority=1]` (:172-299); success iff HTTP 2xx and `json.status == 200` (:303-311). INFERRED: this multipart contract (`secret`, `mode=devices|credits`, `device`, `sim`, `gateway`, `account`, `recipient`) is the "Zender"/SMS-Gateway-style self-hosted PHP gateway API; the admin UI labels it "LYNOMIA OTP settings" (`OtpIntegrationController.php:64`). UNKNOWN which product sits at `base_url` in production.
   - session keys `password_otp_customer_id/store_id/store_slug`, then `password_otp_verified*` (:319-323, :416-420); verify enforces `digits:6`, 5-minute expiry (:396-398), `Hash::check` (:409); reset uses `Rules\Password::defaults()`, clears OTP, fires `PasswordReset`, forgets session (:454-528).
   - Blocker: `otp_integrations` table undeclared (§0.9).
5.5 **Logout** (:631-640): `Auth::guard('customers')->logout()`.
5.6 **AccountProfileController** (web): `password_change` (:118-158) checks the old password; `profile_update` (:93); address CRUD (:229-410) now behind `EnsureCustomerAuthenticated` (`routes/customer.php:305-333`, 403-not-401 by design, `app/Http/Middleware/EnsureCustomerAuthenticated.php:17-33`); `add_newsletter` (:411-436) public, writes `user_id` (non-existent column).
5.7 `CustomerForgotPasswordController.php` has namespace `App\Http\Controllers\Student\Auth` and no methods — dead vendor file. CONFIRMED.

---

## 6. OTP / SMS providers inventory

| Provider | Where | Audience | Status | Evidence |
|---|---|---|---|---|
| **Lynomia OTP gateway** (`otp_integrations`, SMS devices/credits + WhatsApp) | `OtpIntegrationController`, `CustomerLoginController::sendPasswordOtp` | **customer** password reset on **web** only | code complete; table undeclared (§0.9); no API route | §1.4, §5.4 |
| **WorkDo `SMS` addon** (`tzsk/sms` ^8 drivers: `sns` AWS, `twilio`, `clockwork`, `melipayamak`, `kavenegar`, `smsgatewayme`) | `packages/workdo/SMS/src/app/Http/Controllers/SMSController.php:117-127`; `Entities/SendMsg.php:24-55`; `Utility::SendMsgs` (`Utility.php:2471`) | transactional templates (`Order Created`, `Stock Status`) to the **billing telephone** from checkout/payment controllers (`ApiController.php:3441,3129,3185`, `PaymentService.php:2941`) | **not an OTP channel**; no verification templates | composer.json `tzsk/sms`, `twilio/sdk`, `mediaburst/clockworksms`, `melipayamak/php`, `smsgatewayme/client` |
| **Email OTP** | `AuthController::forgot_password_send_otp` + `App\Mail\SendOTP` / `OTPVerify` | customer password reset on **API** | wired (§4.4) | |
| **LynomiaChat `MerchantContactVerification`** (WhatsApp UTILITY template from the platform workspace, 60 s resend cooldown) | `packages/workdo/LynomiaChat/src/app/Services/MerchantContactVerification.php:14-59` | **merchants** proving their own phone | not customer-facing; explicitly refuses to use `otp_integrations` | |
| Duo2FA / GoogleAuthentication addons | `packages/workdo/Duo2FA`, `GoogleAuthentication` (`Auth::user()->isAbleTo(...)`) | **merchant** (web guard) 2FA | n/a for customers | `GoogleAuthenticationController.php:28,52,78` |
| `php-open-source-saver/jwt-auth` | `config/jwt.php` only | — | installed, unused (grep app/routes/packages → no `JWTAuth`) | composer.json |
| `google/auth` | used only by Firebase v1 senders | — | could verify Google ID tokens; not used for customer login | `DeliveryFirebaseNotificationService.php:78` |

No `config/sms.php` exists (tzsk default config not published; `SendMsg::active_driver()` sets config at runtime — INFERRED from :85 onward, not fully read).

---

## 7. Social login & Apple

### 7.1 Web Socialite addons = **customer** login (CONFIRMED)
`GoogleLogin`, `SignInWithFacebook`, `SignInWithTwitter`, `SignInWithLinkedIn`, `SignInWithSlack`, `SignInWithBitbucket`, `SignInWithOutlook`, `Signinwithgithub` under `packages/workdo/`. Pattern (GoogleLogin, `src/routes/web.php:23-26` + `GoogleLoginController.php:61-135`):
- merchant settings per store in `settings` (`Google_client_id`, `Google_client_secret_key`, `Google_authorized_url`, `google_login_setting_enabled`), routes `POST google-login-form`, `POST googlelogin-setting` behind `auth, PlanModuleCheck:GoogleLogin`;
- public `GET {slug}/auth/google` → `Socialite::driver('google')->redirect()` with `config(['services.google.*'])` from the store's settings; `GET {slug}/auth/google/call-back` → `Socialite::driver('google')->user()` → a customer lookup by provider identity;
- These are **browser redirect flows** (session guard, `web` middleware). There is no API/JSON variant, no ID-token exchange endpoint, nothing a native app can call except via an embedded web view ending in a cookie session (no Sanctum token issued). CONFIRMED by routes.

### 7.2 API social (§4.1/4.2). No Socialite use in `Api\*`. CONFIRMED.

### 7.3 Apple
Only `customers.apple_id` and the `register_type == 'apple'` / `apple_id` branches. No Apple Socialite provider, no `services.apple`, no addon. CONFIRMED (grep `apple` across app/, config/, routes/, packages/, themes/, resources/views → only `Customer.php`, `Api/AuthController.php`, `theme.json`).

---

## 8. Email verification, status, identity scoping (CONFIRMED)
- `Customer` does **not** implement `MustVerifyEmail`; nothing writes `email_verified_at`; the `verified` alias (`EmailIsVerified`, `bootstrap/app.php:25`) checks the **web** `$request->user()` and a super-admin setting `email_verification` — merchant-only.
- `status` is enforced in the web login (§5.1). SoftDeletes hides deleted rows from `$accessToken->tokenable` → 401 for a soft-deleted customer; INFERRED.
- Identity key: `(email, store_id)` on web; `email` alone on API; `mobile` on web OTP; `social_id` for social-addon customers. Mobile is **not** a login identifier anywhere.

---

## 9. Flow diagrams

### 9.1 Current mobile (API) auth — as wired at 1eebc721
```
 App                                      Store Syria /api/{slug}
 ───                                      ──────────────────────────
 POST {slug}/                ──────────▶  base_url (public)                 ← only "discovery" call possible without a token
 POST {slug}/register        ──────────▶  AuthController@register
   {email,password,mobile,                  getStore(slug)
    first_name,token,device_type}           unique:customers,email (GLOBAL)
                                            save → auth('customers')->login
                                            createToken('auth_token')
                             ◀──────────  200 {status:1,data:{…,token:"id|secret",token_type:"Bearer"}}
 ┌──────────────────────────────────────────────────────────────────────────────┐
 │ POST {slug}/login  ── ✖ 404 (route removed in f33e8525; handler still exists) │
 └──────────────────────────────────────────────────────────────────────────────┘
 Authorization: Bearer id|secret ───────▶  custom.auth: findToken → hash_equals → tokenable
                                            logged in; last_used_at
 POST {slug}/user-detail     ──────────▶  profile payload
 POST {slug}/logout          ──────────▶  tokens()->delete() (all devices)

 Forgot password (public): forgot-password-send-otp / -verify-otp / -save
```

### 9.2 Web storefront (session guard `customers`)
```
 /{slug}/login  ──POST email,password──▶ exists-in-store? status==1? Hash::check ──▶ guard('customers')->login ──▶ landing
 /{slug}/register-data ─▶ per-store unique email, min:8 confirmed ─▶ Customer::create(store_id) ─▶ CreateCustomer event ─▶ redirect login
 /{slug}/forgot-password ─▶ Password::broker('customers') ─▶ mail link /{slug}/reset-password?token&email ─▶ reset (Rules\Password)
 /{slug}/forgot-password/otp/send {mobile} ─▶ Customer(mobile,store) ─▶ OtpIntegration(store) ─▶ HTTP POST base_url/api/send/{sms|whatsapp}
      ─▶ session(customer_id,store_id) ─▶ /otp/verify {otp digits:6} ─▶ Hash::check, ≤5 min ─▶ session(verified) ─▶ /reset-password/otp {password confirmed}
 /{slug}/auth/google → Google OAuth → call-back → customer (by provider identity) or create → guard('customers')->login
```

---

## 10. What a mobile **customer** app needs that is missing or blocked (with classification)

Vocabulary: EXISTING_WORKING | EXISTING_UNVERIFIED | PARTIAL | BROKEN | AWAITING_STORE_SYRIA | SECURITY_SENSITIVE.

| Need | Store Syria state @1eebc721 | Class | Evidence |
|---|---|---|---|
| Email+password **login** returning a Bearer token | Handler exists, **no route** | **BROKEN / AWAITING_STORE_SYRIA** (re-register `POST {slug}/login` or equivalent) | routes/api.php (absent), `f33e8525` diff, AuthController:137 |
| Guest browsing (catalog/search/cart without account) | All `*-guest` routes 401 without token; no guest-token issuer | **AWAITING_STORE_SYRIA** (anonymous allowlist or guest token) | routes/api.php:61-120, CustomAuth:56 |
| **Phone (mobile) + OTP registration/login** (Syria-first UX) | None on API; web has OTP only for password reset, gateway table undeclared | **AWAITING_STORE_SYRIA** | §5.4, §1.4 |
| Registration with mobile as identity (uniqueness, normalisation) | `mobile` free-text, not unique, not normalised on API | AWAITING_STORE_SYRIA | migration :24, AuthController:83 |
| Per-store customer identity (`email`+`store_id`) on API | API uniqueness is platform-global | PARTIAL / AWAITING_STORE_SYRIA | AuthController:42 |
| Password reset by email and by mobile OTP (API) | API: email-OTP trio exists (§4.4); mobile OTP exists on the web only and its gateway table is undeclared | **PARTIAL / AWAITING_STORE_SYRIA** (expose the web OTP flow on the API) | §4.4, §5.4 |
| **Social login via native SDK token exchange** (Google, Facebook) | No token-exchange endpoint; the API has only a social variant of `register`; web addons are redirect-only | **AWAITING_STORE_SYRIA** | GoogleLoginController:61-135 |
| **Sign in with Apple** (required by Apple if any third-party login is offered) | Column only | **AWAITING_STORE_SYRIA** | §7.3 |
| Firebase Auth / phone-auth on the client with backend verification | Nothing server-side verifies Firebase ID tokens; `google/auth` present but unused for this | AWAITING_STORE_SYRIA | composer.json, grep |
| Email verification / resend | Not implemented for customers | AWAITING_STORE_SYRIA | §8 |
| Token lifetime/refresh, multi-device sessions, "log out other devices" | Effective token lifetime not determinable offline; the unrouted login revokes all tokens; register revokes none | PARTIAL | §1.5, AuthController:206 |
| **Device/push token registration** (per device, platform, unregister on logout) | Single `customers.firebase_token`, set only at register/(dead) login; no endpoint to update it | PARTIAL / AWAITING_STORE_SYRIA | §4.9 |
| Customer push sender (FCM v1) | Only merchant & delivery v1 senders; customer path is legacy FCM + wrong table | BROKEN | §4.9 |
| **Profile** read/update for the authenticated customer | Routes exist (§4.5) | EXISTING_UNVERIFIED | §4.5 |
| Change password (current and new password) | Route exists, new password min 8 (§4.5) | EXISTING_UNVERIFIED | §4.5 |
| **Address book** CRUD (incl. phone, recipient name, instructions, type, GPS) | CRUD exists but drops `full_name/phone/delivery_instructions/type`; `postcode` INTEGER; no lat/lng | PARTIAL | §4.6, migration |
| **Account deletion** (store policy requirement) | A customer self-deletion endpoint is required (`matrix_auth.md` AUTH-GAP-10); the existing `user-delete` route is not mapped | **AWAITING_STORE_SYRIA** | §4.7 |
| Newsletter subscribe (guest) | Requires token; email globally unique | PARTIAL | §4.8 |
| Consistent error semantics (HTTP codes) | Failures are HTTP 200 `status:0`; 401 only from `custom.auth`/a few handlers | EXISTING_WORKING (client must branch on `status`) | §3.2 |
| Store-identity endpoint (resolve a store by a stable key; `matrix_auth.md` AUTH-GAP-14) | The store is resolved from the `{slug}` path segment only | AWAITING_STORE_SYRIA | §4.1 |
| Server request-logging policy for the customer API | Requirement: GAP-005 in `../BACKEND-GAP-REGISTER.md`; current state withheld (D-023) | SECURITY_SENSITIVE | §0.10 |
| Abuse limits on authentication and OTP endpoints | Requirement: GAP-010 in `../BACKEND-GAP-REGISTER.md`; current state withheld (D-023) | SECURITY_SENSITIVE | §3.3 |

---

## 11. Security findings ranked (all CONFIRMED in code unless noted)

Ids, coarse area and severity only; the mapping of each id to a handler and all detail are withheld from the public repository (D-023).

| # | Severity | Finding | Where |
|---|---|---|---|
| S1 | CRITICAL | Authentication, authorization; details withheld (D-023) | withheld (D-023) |
| S2 | CRITICAL | Authorization; details withheld (D-023) | withheld (D-023) |
| S3 | CRITICAL | Authentication; details withheld (D-023) | withheld (D-023) |
| S4 | HIGH | Authentication; details withheld (D-023) | withheld (D-023) |
| S5 | HIGH | Authorization; details withheld (D-023) | withheld (D-023) |
| S6 | HIGH | Authentication; details withheld (D-023) | withheld (D-023) |
| S7 | HIGH | Logging/privacy; details withheld (D-023) | withheld (D-023) |
| S8 | MEDIUM | Secrets handling; details withheld (D-023) | withheld (D-023) |
| S9 | MEDIUM | Authorization; details withheld (D-023) | withheld (D-023) |
| S10 | MEDIUM | Authorization; details withheld (D-023); INFERRED effect | withheld (D-023) |
| S11 | MEDIUM | Authentication, input validation; details withheld (D-023) | withheld (D-023) |
| S12 | MEDIUM | Availability, configuration; details withheld (D-023) | withheld (D-023) |
| S13 | LOW | Authorization; details withheld (D-023) | withheld (D-023) |
| S14 | LOW | Storage; details withheld (D-023); INFERRED | withheld (D-023) |
| S15 | LOW | Authentication; details withheld (D-023) | withheld (D-023) |

---

## 12. Open questions (UNKNOWN)

1. Was removing `{slug}/login` in `f33e8525` intentional (replacement planned?) or a server-sync accident? No doc, test or route references the removal; the vendor contract and the sibling audits still assume it exists.
2. Does production have `otp_integrations`? Without a dump the web SMS/WhatsApp reset cannot be assumed to work.
3. Which product answers at `otp_integrations.base_url` (`/api/send/sms|whatsapp`, multipart `secret/mode/device/gateway/account/recipient`)? Branding says "LYNOMIA OTP"; the contract looks like a self-hosted SMS/WhatsApp gateway script. Needed before any mobile OTP design reuses it.
4. Is the Store Syria team willing to expose the web OTP flow as JSON endpoints and to add a login endpoint, or will the mobile app be expected to use a different auth service (Firebase Auth) with a backend token exchange?
5. Does any deployed mobile client already call the forgot-password endpoints (i.e. must their request/response shapes stay stable when the reset flow is extended)?
6. Have the addon migrations (`social_id/social_type`, `affiliate_code…`) run in production? `Customer::$fillable` assumes them.
7. Is any store configured with `google_login_setting_enabled` / Facebook settings in production (i.e. do social-addon customers exist in production)?

---

## 13. Evidence index (files read in full or in the cited ranges)

- `app/Models/Customer.php` (full), `app/Models/DeliveryAddress.php` (full), `app/Models/Newsletter.php` (full), `app/Models/OtpIntegration.php` (full), `app/Models/Concerns/BelongsToStore.php` (full), `app/Models/Utility.php` (selected ranges)
- `config/auth.php` (full), `config/tenancy.php`, `config/services.php` (key names only), `config/verification.php`, `bootstrap/app.php` (full), `app/Providers/RouteServiceProvider.php:27-64`
- `routes/api.php` (full), `routes/customer.php:49-141, 197-333`, `routes/web.php:305-342`
- `app/Http/Controllers/Api/AuthController.php` (full), `app/Http/Controllers/Api/ApiController.php` (selected ranges), `app/Http/Controllers/Api/DashboardController.php` (selected ranges)
- `app/Http/Controllers/Customer/Auth/CustomerLoginController.php` (full), `CustomerForgotPasswordController.php` (full), `app/Http/Controllers/AccountProfileController.php:118-158, 411-436`, `app/Http/Controllers/OtpIntegrationController.php` (full)
- `app/Http/Middleware/CustomAuth.php`, `EnsureCustomerAuthenticated.php`, `EmailIsVerified.php:1-45`; `app/Traits/ApiResponser.php`; `app/Scopes/StoreScope.php`
- `app/Mail/SendOTP.php`, `app/Mail/OTPVerify.php`, `app/Notifications/ResetPasswordNotification.php`
- `database/migrations/2023_12_15_112855_create_customers_table.php`, `2026_10_12_000101_add_soft_deletes_to_customers_table.php`, `2026_10_12_000106_make_customers_billable_columns_nullable.php`, `2023_12_18_062620_create_delivery_addresses_table.php`, `2023_12_18_032417_create_newsletters_table.php`, `2019_12_14_000001_create_personal_access_tokens_table.php`, `2014_10_12_100000_create_password_reset_tokens_table.php`, `2026_08_03_124518_create_store_devices_table.php`, `database/migrations/_gate_f_pending/README.md:1-80`
- `packages/workdo/GoogleLogin/src/routes/{web,api}.php`, `…/GoogleLoginController.php:1-150`; `packages/workdo/SignInWithFacebook/src/routes/web.php`, controller grep; grep over all `SignInWith*`/`Signinwithgithub` controllers; `packages/workdo/SMS/src/routes/web.php`, `module.json`, `composer.json`, `SMSController.php:12-140`, `Entities/SendMsg.php:1-80`; `packages/workdo/Subscribe/src/routes/web.php`; `packages/workdo/Duo2FA`/`GoogleAuthentication` routes; `packages/workdo/LynomiaChat/src/app/Services/MerchantContactVerification.php:1-60`; `packages/workdo/Api/src/documentation/theme.json:1-130, 1128-1140`
- `composer.json` (require lists), `tests/Support/ApiContract/manifests/server-api-routes.json`, docs: `docs/discovery/03-FEATURE-MATRIX.md:349-360`, `docs/development/phase-1/02-P0-SECURITY-REVALIDATION.md:505-512`, `07-OWNER-APPROVAL-GATES.md:488-495`
- git: `git show f33e8525 -- routes/api.php`, `git show f33e8525^:routes/api.php:43` (shallow clone, 176 commits)
