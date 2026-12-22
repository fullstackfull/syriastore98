# Store Syria (syriastore98) — Multi-tenancy & store identity

Domain reader: `tenancy_store_identity`. Repo B `/home/user/syriastore98` at commit `1eebc721463c85aaf527ff7f669371e9fa1d050f` (merge of PR #8, 2026-10-19). Read-only; nothing executed (no `vendor/`, no DB). Every claim is tagged:

- **CONFIRMED** = read in code at this commit (path:line cited).
- **INFERRED** = deduced from code paths without execution.
- **UNKNOWN** = could not be determined statically.

Line numbers refer to the files at this commit. The customer-facing Flutter app (Repo A) is referred to as "the mobile app".

Scope note: this dossier describes how the backend identifies a store and what a mobile adapter needs from it. Analysis of unresolved security weaknesses of the backend is withheld from the public repository (D-023).

---

## 0. Headline findings (TL;DR)

1. **One shared DB, one `store_id` discriminator, two tenant resolvers.** Admin/merchant side resolves the tenant from `users.current_store` via `getCurrentStore()` (`app/Helper/helper.php:386-413`); storefront + customer API resolve it from the URL slug via `getStore()` (`app/Helper/helper.php:2406-2409`, `Store::where('slug', $storeSlug ?? request()->route('storeSlug'))->first()`). CONFIRMED.
2. **The mobile customer API addresses the store by slug in the path**: 81 `Route::post('{slug}/...')` declarations in `routes/api.php` (e.g. `:46-89`, `:408`); every handler starts with `$store = getStore($slug)` and 404-style-errors with `Store not found.` when the slug is unknown (`app/Http/Controllers/Api/ApiController.php:4451-4456`, `:4881-4887`). CONFIRMED. No API route takes a numeric `store_id` to address the store for customers (`grep -c store_id routes/api.php` = 0). CONFIRMED.
3. **`stores.slug` is renameable through at least four code paths** (column defined at `database/migrations/2023_12_14_090259_create_stores_table.php:19`). Rename paths: super-admin `StoreController::update` *regenerates* the slug from the store name, merchant `AppSettingController`, the Marketing/vCard module's `StoreController`, and admin API `updateStoreOwnerInfo`. CONFIRMED.
4. **`stores.id` is the only immutable identifier**: auto-increment PK (`...create_stores_table.php:15`), never reassigned anywhere in `app/` or `packages/` (no `->id =` write found), foreign-keyed from `theme_customizes.store_id` (cascade) and used as the per-store cache/memo key everywhere. There is **no UUID/ULID/public key** on `stores` (grep for `uuid|ulid` in `Store.php` and the migration = 0 hits). CONFIRMED.
5. **Custom domain / subdomain is a per-store `settings` row, not a `stores` column**: keys `enable_domain`, `domains`, `enable_subdomain`, `subdomain`, `enable_storelink` (`app/Models/Utility.php:88-92`; `app/Helper/helper.php:2647-2663`). Domain → store resolution only *redirects* the browser to `https://{domain}/{slug}/home` (`app/Providers/StoreRedirectServiceProvider.php:22-130`, provider **not registered** in `bootstrap/providers.php:3-11`; a near-copy lives in `app/Providers/ViewServiceProvider.php:80-150` to pick the theme view path). The API does **no** host-based store resolution. CONFIRMED.
6. **Plan features are per *owner user*, not per store**: `users.plan_id` → `plans` row with `max_stores/max_products/max_users/storage_limit/enable_domain/enable_subdomain/enable_chatgpt/pwa_store/shipping_method/enable_tax/themes(CSV)/modules(CSV)/trial/trial_days/is_disable` (`database/migrations/2023_12_08_123752_create_plans_table.php:14-32`, `2024_04_10_031608_add_modules_column_in_plans_table.php:15`, `2024_03_13_062916_add_is_disable_to_plans_table.php:15-17`). Module enablement for a storefront/API request is decided by *the store owner's plan `modules` CSV* (`app/Helper/helper.php:1286-1312`), for admin requests by `user_active_modules` rows (`helper.php:1360-1383`, `:1388-1468`). CONFIRMED.
7. **Tenant isolation**: `App\Scopes\StoreScope` (via `App\Models\Concerns\BelongsToStore`) is the backend's tenant-scoping mechanism (§3). Assessment (authorization): details withheld from the public repository (D-023). CONFIRMED.
8. **Recommended stable identifier for the mobile app**: persist the pair `{store_id:int, store_slug:string}`; use `store_slug` *only* to build the URL prefix; treat `store_id` as the identity key for caches/analytics/push; and request a backend "store identity" endpoint (`POST /api/{slug}/` currently returns only `base_url/image_url/payment_url`, `ApiController.php:4443-4449`) that returns `id, slug, name, logo, currency, language, theme_id, is_active` so a renamed slug can be detected and re-resolved. See §9.

---

## 1. The `stores` table and `App\Models\Store`

### 1.1 Base schema — CONFIRMED (`database/migrations/2023_12_14_090259_create_stores_table.php:14-26`)

Columns: `id` (`:15`, BIGINT auto-increment PK), `name` (`:16`), `email` (`:17`), `theme_id` (`:18`, theme FOLDER name: `stylique` | `greentic` | `techzonix`), `slug` (`:19`), `default_language` (`:20`, nullable), `created_by` (`:21`, owner user id; foreign key to `users`, cascade on delete, `:25`), `is_active` (`:22`, integer default 1: 1 = live, 0 = locked), `enable_pwa_store` (`:23`, default `off`), timestamps (`:24`).

Columns added by addon migrations (both guarded by package install; whether they ran on the production DB is UNKNOWN):

- Duo2FA — `duo_setting_enabled` and the other `duo_*` configuration columns (`packages/workdo/Duo2FA/src/database/migrations/2024_06_25_093610_add_duo_keys_in_stores_table.php:15-18`). CONFIRMED.
- Marketing (vCard) — `Company`, `industry`, `description`, `banner`, `logo`, `card_theme`, `theme_color`, `password`, `enable_password`, `workspace`, `current_business`, `vcard_type_id` (`packages/workdo/Marketing/src/database/migrations/2024_07_25_105502_update_stores_table.php:15-26`). CONFIRMED. Note: `stores.logo` / `stores.theme_color` here belong to the vCard module; the storefront/mobile logo is NOT read from these columns (see §5).

### 1.2 Model — CONFIRMED (`app/Models/Store.php:10-52`)

```php
class Store extends Model {
    use HasFactory, Cachable;                 // :12  genealabs model caching
    protected $fillable = ['name','email','theme_id','slug','default_language','created_by',
        'is_active','enable_pwa_store', /* + the Duo2FA add-on columns, §1.1 */];   // :19-32
    public static function pwa_store($slug) { $store = getStore($slug);
        $pwa_data = File::get(storage_path('uploads/customer_app/store_'.$store->id.'/manifest.json')); ... } // :34-46
    public function user() { return $this->belongsTo(User::class, 'created_by'); }  // :48-51
}
```

Observations:
- `Store` does **not** use `BelongsToStore` (it is the tenant root; `app/Scopes/StoreScope.php:1104-1106` says it is asserted platform-global by `TenantModelClassificationTest`). CONFIRMED.
- PWA manifest storage is keyed by `store_{id}` (`Store.php:39`) while the manifest's `start_url` is built from the **slug** (`app/Http/Controllers/StoreController.php:564-567`, `route('landing_page', $store->slug)`). A slug rename silently breaks installed PWAs. CONFIRMED (static).

### 1.3 Owner relations — CONFIRMED

- `users` has no `store_id`; membership is `users.created_by` (employer) + `users.current_store` (`database/migrations/2014_10_12_000000_create_users_table.php:24-25`: `is_assign_store` and `current_store` are nullable unsigned BIGINT with an index and no FK to `stores`).
- `User::creatorId()` returns `$this->id` for `type in ('admin','super admin')`, else `$this->created_by` (`app/Models/User.php:100-110`). Staff therefore resolve to their employer.
- `User::stores()` = `hasMany(Store::class,'created_by','id')` (`User.php:163-166`); `countStore()` counts by `creatorId()` (`:168-171`).
- `users.type` is a string column (`create_users_table.php:19`); `'super admin'` is the platform operator literal compared throughout (e.g. `StoreScope.php:1229-1232`, `DashboardController.php:3787`).
- Deleting a store owner cascades to their stores (`create_stores_table.php:25`); `StoreController::destroy` deletes the *user* (`StoreController.php:501-512`) rather than the store row. Admin API `DeleteStore` deletes child rows table-by-table then (presumably) the store (`DashboardController.php:4109-4170`, continues past the read window). CONFIRMED for the part read.

---

## 2. Tenant resolution helpers (`app/Helper/helper.php`)

| Helper | Lines | Behaviour (CONFIRMED) |
|---|---|---|
| `getCurrentStore($user_id = null)` | 386-413 | `auth()->user()` (web guard) or `User::find($user_id)`; returns `current_store` if set; else `1` for super admin; else first store `where('created_by', $user->id)`. |
| `getStore($storeSlug = null)` | 2406-2409 | `Store::where('slug', $storeSlug ?? request()->route('storeSlug'))->first()`. |
| `getStoreById($id)` | 2413-2416 | `Store::where('id',$id)->first()`. |
| `getStoreIdFromUser($userId)` | 241-247 | `$user->current_store`. |
| `getStoreIdFromSlugOrUser($slug,$userId)` | 250-270 | slug → `Store::where('slug')->value('id')`; else owner's `current_store` or first owned store. |
| `getCurrenctStoreId($storeSlug)` | 545-558 | slug path → `getStore()`; null slug → `getCurrentStore()`. |
| `GetCurrenctTheme($storeSlug)` | 476-543 | null slug → host-based lookup of `settings.subdomain/domains` → owner's `current_store`; slug → `getStore($slug)->theme_id`. |
| `getEnableSetting($remote)` / `isEnabled()` | 209-239 | host → settings row (`subdomain` or `domains`), enabled only if the owner's `current_store == setting.store_id`. |
| `getFrontThemeUrl($store)` | 2647-2663 | `https://{domains}` if `enable_domain=='on'`, `https://{subdomain}` if `enable_subdomain=='on'`, else `env('APP_URL')`. |

Key consequences:
- Store `1` is the implicit "platform default" tenant; storage settings are read from it (`app/Models/Utility.php:289` and `:896`). CONFIRMED.

---

## 3. `StoreScope` / `BelongsToStore` — what is enforced, where

### 3.1 Mechanics — CONFIRMED
- Trait `App\Models\Concerns\BelongsToStore` registers `new StoreScope()` as a global scope in `bootBelongsToStore()` (`app/Models/Concerns/BelongsToStore.php:146-149`), adds `scopeForStore($storeId)` (fails closed with `whereRaw('1 = 0')` on null/non-numeric, `:172-179`), `scopeForCurrentStore()` (`:188-191`), `scopeWithoutStoreScope()` (`:200-203`), `isOwnedByStore()` / `isOwnedByCurrentStore()` (`:212-241`).
- `StoreScope::apply()` (`app/Scopes/StoreScope.php:280-320`): no predicate unless the model is active (`isActiveFor`, `:345-360`); super admin → no predicate; otherwise `where(qualified store_id, id)` or `whereIn(...)`.
- `resolveTenant()` (`:503-695`) is the single decision point with contexts `explicit` (job/test stack via `forStoreContext()`, `:932-956`), `super-admin`, `storefront-public`, `storefront-web`, `merchant-admin` (`admissibleStoreIds()` = `{current_store} ∪ {stores.created_by = creatorId()}`, `:1044-1067`).

### 3.2 Configuration — CONFIRMED (`config/tenancy.php`)
`config/tenancy.php` in the backend repository configures the mechanism of §3.1 (enforcement switch, tenant-resolution modes); its values are not reproduced here. `.env.example` carries no `TENANCY_*` keys. CONFIRMED for `.env.example`; UNKNOWN for the live `.env`.

### 3.3 Which models carry the trait — CONFIRMED (grep `BelongsToStore` in `app/`, `packages/`)
Trait carriers (17): `Cart, Category, Customer, DeliveryBoy, FlashSaleCondition, Menu, NotifyUser, OrderNote, OrderRefund, Product, Shipping, StoreWallet, StoreWalletTransaction, StoreWithdrawal, SupportConversion, SupportTicket, ThemeCustomizeOrder` (all under `app/Models/`).
Platform-global by documented decision (`BelongsToStore.php:112-137`): `User`, `ZidStore`/`ZidEvent` (their `store_id` is an external Zid string), and the reference/catalogue models `Country/State/City/Currency/Plan/Permission/EmailTemplate/Template/Addon`.
Lynomia package models deliberately avoid the trait and scope explicitly (`packages/workdo/LynomiaChat/src/app/Models/LynomiaStoreLink.php:11-18`). CONFIRMED.

### 3.4 What this means for the mobile app — INFERRED from the above
Implications for customer API requests: details withheld from the public repository (D-023).

---

## 4. How a request names its store

### 4.1 Web storefront (`routes/customer.php`) — CONFIRMED
- One group `Route::middleware([ActiveTheme::class, 'themelanguage'])` (`routes/customer.php:49`); 106 occurrences of `{storeSlug?}` (grep count). The parameter is **optional**.
- `ActiveTheme` looks the store up by the first URL segment (`request()->segment(1)`) to pick the theme and records a visit (`app/Http/Middleware/ActiveTheme.php:21-34`).
- `ThemeLanguage` sets locale from cookie `LANGUAGE`, else the web-guard user's `language`, else the first `type='admin'` user's language (`app/Http/Middleware/ThemeLanguage.php:23-37`) — i.e. storefront locale is **not** derived from `stores.default_language`. CONFIRMED.
- `routes/customer.php` is `require`d from `routes/web.php:1313` (inside the `web` middleware group).
- `Route::bind('storeSlug', ...)` is only defined in `StoreRedirectServiceProvider` (`app/Providers/StoreRedirectServiceProvider.php:22`), which is **not** in `bootstrap/providers.php:3-11`; no other `Route::bind`/`Route::pattern` exists (grep). So `storeSlug` is a plain string. CONFIRMED.

### 4.2 Customer API (`routes/api.php`) — CONFIRMED
- Shape: `Route::post('{slug}/<action>', [ApiController::class, '<method>'])->middleware(['custom.auth','APILog'])` (`routes/api.php:46-89`, `:408`; 81 `'{slug}/` declarations). Handlers are `function x(Request $request, $slug = '')` and begin `$store = getStore($slug); if (empty($store)) return $this->error(['message'=>__('Store not found.')], __("Store not found."));` (`ApiController.php:4451-4456`, `:4881-4887`, `:4897`, `:4962`, `:4979`).
- Routes that need no token: `{slug}/register` (`:46`), `{slug}/forgot-password-*` (`:50-52`), `{slug}/` → `base_url` (`:53`). Everything else needs a Sanctum bearer token (`custom.auth` middleware, `Authorization: Bearer {id}|{secret}`); the "guest" variants (`-guest` routes) also carry `custom.auth`, so a *token* is still required.
- `POST {slug}/` response (`ApiController.php:4443-4449`): `['base_url' => url('/api/'.$slug), 'image_url' => <storage root>, 'payment_url' => url('/')]` — the slug is baked into `base_url`.
- `POST {slug}/currency` (`:4451-4463`): returns `{currency, currency_name}` for the store.
- `POST {slug}/landingpage` (`:4881-4927`): returns `them_json` from `app_settings.theme_json_api` (`page_name='main'`, `store_id`) or the theme's `themes/{theme_id}/theme_json/homepage.json` defaults, plus `loyality_section`, `reviews` (Testimonials for the store), and cart count in the envelope.
- Customer registration binds the customer to the slug's store (`app/Http/Controllers/Api/AuthController.php:28-29`, `:91-92`: `created_by = $store->created_by; store_id = $store->id`) but email uniqueness is **global** (`:42` `unique:customers,email`; also `CustomerController.php:25`). CONFIRMED.

### 4.3 Admin/merchant API (`/api/admin/*`, `Api\DashboardController`) — CONFIRMED
- Tenant comes from the **request** (`store_id` param) and is authorised by ownership through `resolveOwnedStore($storeId)` = `Store::where('id',$id)` plus `where('created_by', $user->creatorId())` unless super admin (`DashboardController.php:3772-3792`; 102 call sites per `:3784-3786`).
- `adminlogin` returns `current_store` and a Sanctum token (`:651-690`); `dashboard` returns the owner's store list as `[{id,name}]` and `statics.url = route('landing_page', $store->slug)` (`:775-781`, `:793-797`).
- `changestore` sets `users.current_store` to an owned store (`:4022-4060`); `createStoreApi` creates a store (slug via `User::slugs($request->storename)`) and returns `{store_id, store_name, slug, theme_id}` (`:6193-6240`); `getStoreInfo` returns `store{id,name,slug,email,default_language,store_url,created_at}`, `owner{...}`, `address{...}`, `media{invoice_logo,store_image}`, `social_media`, `settings{currency_name,currency_format,site_rtl,date_format,timezone}` (`:5788-5870`); `updateStoreOwnerInfo` can rename the slug and write `custom_store_url` (`:7600-7601`); `store/fcm-token` registers a push device per `(user_id, store_id)` with `Store::where('id',$store_id)->where('created_by',$user->id)` (`routes/api.php:165-168`; `ApiController.php` `saveStoreFcmToken`, `store_devices` table `database/migrations/2026_08_03_124518_create_store_devices_table.php:14-30`).
- `store_url` is computed by `buildStoreUrlLikeWeb()` (`:5985-6017`): `custom_store_url` setting wins; then `https://{domains}/home` if `enable_domain=='on'`; then `https://{subdomain}/home`; else `{APP_URL}/{slug}/home`.

---

## 5. Per-store settings (what a "store profile" consists of)

### 5.1 `settings` table — CONFIRMED (`database/migrations/2023_12_11_100148_create_settings_table.php:14-21`)
`id, name, value(longText), created_by(string), store_id(nullable, indexed), timestamps`. Model `App\Models\Setting` (`app/Models/Setting.php:11-17`) — `Cachable`. Read helpers: `Utility::Setting($store_id)` (`app/Models/Utility.php:32-178`), `Utility::GetValueByName($name,$store_id)` (`:181-211`), `Utility::GetValByName($name,$store_id)` (`:213-247`), `getAdminAllSetting($user_id,$store_id)` (`helper.php:351-384`).

### 5.2 Store-level keys seeded on store creation — CONFIRMED (`helper.php:973-1132`, `defaultSetting($storeId,'admin',$user)` called from `StoreController.php:148`, `:305`, `RegisteredUserController.php:152`, `:287`, `DashboardController.php:6227`)
```php
"logo_dark","logo_light","favicon","title_text","footer_text","site_date_format","site_time_format",
"SITE_RTL","display_landing","SIGNUP","email_verification","color","cust_theme_bg","cust_darklayout",
"CURRENCY_NAME","CURRENCYCURRENCY","currency_format","defult_currancy","defult_language","defult_timezone",
'enable_cookie','cookie_logging','necessary_cookies','cookie_title','cookie_description',
'strictly_cookie_title','strictly_cookie_description','more_information_description','more_information_title','contactus_url'
```
Store creation then forces `defult_currancy=USD, defult_currancy_symbol=$, CURRENCY_NAME=USD, CURRENCY=$` (`StoreController.php:153-160`, `:310`). Keys are created only if absent (`helper.php:1115-1124`). Note the misspelled keys `defult_currancy`, `defult_language`, `defult_timezone` and the key `CURRENCYCURRENCY` (vs `CURRENCY` read by the API) are the real names.

### 5.3 Other store-level keys read by code (defaults in `Utility::Setting()`, `Utility.php:34-137`) — CONFIRMED
Branding/SEO: `theme_logo, invoice_logo, theme_favicon, metakeyword, metadesc, metaimage, google_analytic, fbpixel_code, storejs, storecss, theme_image`. Domain: `enable_storelink('on'), enable_domain('off'), domains(''), enable_subdomain('off'), subdomain('')` (`:88-92`), plus `custom_store_url` written only by the admin API (`DashboardController.php:7600`). Contact/address: `store_address, store_city, store_state, store_zipcode, store_country` (`:118-123`), `mobile` (read at `DashboardController.php:5839`). Commerce: `is_cod_enabled, is_bank_transfer_enabled, stock_management, low_stock_threshold, out_of_stock_threshold, is_checkout_login_required, additional_notes, notification`. Messaging/SMS keys: `whatsapp_*`, `twilio_*`, `sms_setting_enabled`. Payment gateway keys per store are enumerated in `Setting::paymentList($slug)` (`Setting.php:19-390+`: `is_stripe_enabled, publishable_key, stripe_secret, is_paystack_enabled, …`). Storage (`storage_setting`, `s3_*`, `wasabi_*`) is read from **store 1** (`Utility.php:289`, `:896`) — platform-global in practice.

### 5.4 Theme customisation — CONFIRMED
`theme_customizes(name,value,store_id FK→stores cascade, theme_id)` (`database/migrations/2025_05_22_034433_create_theme_customizes_table.php:14-22`; model `app/Models/ThemeCustomize.php`). Merged over `themes/{theme}/default_data/settings.php` by `getThemeSetting($storeId,$theme)` (`helper.php:2368-2403`). Branding keys in the default files include `header_logo`, `header_favicon`, `footer_logo`, `footer_repeater` (social links JSON `[{"icon":"fab fa-facebook-f","link":"https://..."}]`), `footer_contact_phone/email/address`, `contact_us_email`, `contact_social_list_repeater`, `announce_bar_email` (`themes/stylique/default_data/settings.php:85-91`, `:311-317`, `:429`). The admin API writes social links into `theme_customizes.footer_repeater` as `[{link,icon,platform}]` (`DashboardController.php:7640-7662`). Theme choice is `stores.theme_id` ∈ `User::$defalut_theme = ['stylique','greentic','techzonix']` (`User.php:68-70`; folders `themes/`), constrained by `plans.themes` CSV (`Plan::getThemes()`, `app/Models/Plan.php:67-73`).

### 5.5 Mobile home layout — CONFIRMED
`app_settings(page_name, theme_json, theme_json_api, store_id)` (`database/migrations/2022_06_29_092348_create_app_settings_table.php:16-23`) → `theme_json_api` for `page_name in ('main','product_banner',…)` is what `{slug}/landingpage` and `{slug}/product_banner` return (`ApiController.php:4891`, `:4938`).

### 5.6 Language & currency per store — CONFIRMED
- `stores.default_language` is set at creation from the owner (`StoreController.php:141`, `:290`) and editable via `updateStoreLanguage` (`DashboardController.php:6695-6758`) and `AppSettingController.php:544-547`. For the admin endpoint `getCurrentLanguageAndCurrency` treat the `stores.default_language` column as the authoritative value; the `defult_language` setting is not a reliable source there (finding D4 in `reader_platform_theme_settings.md` §12).
- Currency: `settings.CURRENCY` / `CURRENCY_NAME` (customer API `{slug}/currency`), `settings.defult_currancy` + `currency_rates(store_id, currency_code, symbol, currency_name, rate_per_usd, is_active)` on the admin side (`DashboardController.php:7095-7110`).

---

## 6. Custom domain / subdomain handling — CONFIRMED unless noted

- Model: per-store `settings` rows `domains` (bare host, `www.` stripped on lookup), `subdomain`, and flags `enable_domain` / `enable_subdomain` / `enable_storelink` (`Utility.php:88-92`). Plan gating: `plans.enable_domain` / `enable_subdomain` (`create_plans_table.php:25-26`; `PlanController.php:168-173`; reported to the admin app as `features.custom_domain / sub_domain`, `DashboardController.php:6351-6352`).
- Resolution by host: `StoreRedirectServiceProvider::boot()` binds `storeSlug` and, when `request()->getHost()` matches a `subdomain`/`domains` setting whose `enable_*` is `'on'` **and** `setting.store_id == owner.current_store`, redirects to `{host}/{slug}/home` (`StoreRedirectServiceProvider.php:22-130`). This provider is **not registered** (`bootstrap/providers.php`), so this path is dead at this commit. The *live* host logic is `ViewServiceProvider::registerViewFinder()` (`app/Providers/ViewServiceProvider.php:78-150`), which only swaps `view.paths` to the matched store's theme; `GetCurrenctTheme(null)` (`helper.php:476-543`) does the same for theme id; `AppSettingController` writes the settings (`AppSettingController.php:549-560+`). Super-admin review pages: `StoreController::customDomain()/subDomain()` join `settings` on `stores` (`StoreController.php:980-1033`).
- Domain → store is therefore: `settings.value == host` → `settings.store_id`, further conditioned on the **owner's `current_store`** (a mutable pointer, R4-03). A merchant with two stores whose `current_store` points at the other store makes their domain mapping stop matching. INFERRED from `isEnabled()` (`helper.php:221-239`) and the provider conditions.
- `app/Services/WebuzoDomainService.php` (`addDomain/addSubdomain`, `:41-190`, `:401-414`) provisions domains at the hosting panel. Whether it is wired into any controller at this commit: UNKNOWN (not traced).
- **The API never resolves a store from the Host header**; `routes/api.php` paths are slug-prefixed regardless of domain. A mobile app pointed at a custom domain would still call `https://{domain}/api/{slug}/...` (INFERRED from route shape; no `domain()` route groups found).

---

## 7. Plans, modules, add-ons and limits

- `plans` columns: §0 item 6 (`create_plans_table.php:14-32`, `+modules`, `+trial/trial_days/is_disable`, `+lynomia_agent_seats/lynomia_campaign_sends` per `Plan.php:12-41`). `max_*` are strings; `-1` means unlimited (`StoreController.php:132`, `DashboardController.php:6213`, `:6296-6300`).
- Plan ↔ user: `users.plan_id, plan_expire_date, plan_is_active, requested_plan, storage_limit, trial_plan, trial_expire_date, active_module(text)` (`create_users_table.php:27-38`, `2024_03_13_065856_add_trial_plan_to_users_table.php`, `2024_04_10_041733_add_active_module_column_in_users_table.php:15`). `User::assignPlan()` (`User.php:172-210`).
- Store-count limit enforced at creation: `if ($total_store < $plan->max_stores || $plan->max_stores == -1)` (`StoreController.php:132`, `DashboardController.php:6213`). Product/user limits are reported by `indexAllPlan` (`DashboardController.php:6250-6360`) as `limits.{products,stores,users}.{max,used,remaining,percentage}`; `used` counts are by `created_by = user.id`, **not per store**.
- Modules: `plans.modules` CSV; on plan save the super admin's chosen modules are fanned out into `user_active_modules(user_id, module)` for every user on that plan (`PlanController.php:200-212`; table `2024_03_19_054231_create_user_active_modules_table.php:14-21`; model `app/Models/userActiveModule.php`). `add_on_managers(module,name,monthly_price,yearly_price,image,is_enable,package_name,is_display)` is the platform catalogue of purchasable addons (`2024_03_21_103650_create_add_on_managers_table.php:14-25`; `app/Models/AddOnManager.php`).
- `module_is_active($moduleName, $user_id=null)` (`helper.php:1277-1346`): if the route has `storeSlug` or `slug` → store → owner → `Plan::find(owner.plan_id)->modules` CSV (`LandingPage` special-cased true when no store); otherwise web-guard user → super admin always true, else `ActivatedModule($user->id)` ∩ `Module::getByStatus(1)` (`:1388-1468`, memo keyed by owner in the container, `:1348-1385`). Route gating middleware `PlanModuleCheck:{Module-Module}` (`app/Http/Middleware/PlanModuleCheck.php:19-84`). So **module availability on the customer API is decided by the store owner's plan**, not by anything on the `stores` row. CONFIRMED.

---

## 8. Identity fields at a glance

| Field | Where | Mutable? | Used as key by |
|---|---|---|---|
| `stores.id` | PK (`create_stores_table.php:15`) | No (never written; auto-increment) | all `store_id` columns, `settings`, `theme_customizes` (FK), `app_settings`, `store_devices`, per-store caches, PWA dir `store_{id}`, admin API everywhere, Lynomia `installation_ref:{id}` |
| `stores.slug` | `:19` | **Yes** — 4 rename paths (§0.3); super-admin edit regenerates from name | URL prefix of storefront + customer API, `base_url`, PWA `start_url`, email `order_url` (`Utility.php:2260`), `route('landing_page',$slug)` everywhere |
| `settings.domains` / `subdomain` | per store | Yes (merchant/super admin) | host → theme view path / redirect only |
| `stores.name` | `:16` | Yes | display only |
| `stores.is_active` | `:22` | Yes (`changeStatus`, `StoreController.php:1035-1072`) | store lifecycle flag (1 live / 0 locked); not a lookup key |
| `stores.theme_id` | `:18` | Yes | view path, `theme_json` defaults |
| `users.current_store` | `create_users_table.php:25` | Yes (owner-restricted since R4-03) | `getCurrentStore()`, domain enablement condition |

Slug generation: `User::slugs($name)` lowercases, strips non `[a-z0-9-]`, falls back to `store-{uniqid}` when empty. Arabic names: the first regex keeps `\p{L}` but the second (`:128`) strips everything non-ASCII, so an Arabic-only store name becomes `store-<uniqid>`. CONFIRMED (static).

---

## 9. Recommended "stable store identifier" for the mobile app

**Conclusion (INFERRED from the CONFIRMED facts above):**

1. **Identity key = `stores.id`.** It is the only immutable handle; every backend table, cache and the Lynomia integration (`packages/workdo/LynomiaChat/src/app/Support/StoreIdentity.php:7-35`, `installation_ref:store_id`) already treat it as such. Store it in the app's persisted config and use it for analytics, local caches (Hive/drift keys), push-topic naming and any future `store_id` parameters.
2. **Routing key = `stores.slug`, but treat it as a *resolvable alias*, not identity.** The customer API requires it in the path; there is no id-addressed alternative. Because it can be renamed, the app must be able to re-resolve it. Today the backend offers **no public endpoint** mapping id→slug or slug→id for customers (`routes/api.php` has none; `POST {slug}/` returns only URLs). Recommend requesting one (see 4).
3. **Do not key anything on domain/subdomain.** It is a settings row whose activation depends on the owner's `current_store`, and the API ignores it.
4. **Backend ask (small, additive):** extend `POST /api/{slug}/` (`ApiController::base_url`, `:4443-4449`) or add `GET /api/{slug}/store` returning `{id, slug, name, theme_id, default_language, currency:{code,symbol}, logo_light, logo_dark, favicon, is_active, store_url, previous_slugs:[…]}`, plus an `X-Store-Id` response header on all `{slug}/` routes so the app can detect that a slug now points at a *different* store (a slug freed by a rename can later belong to another store). A `stores.public_id` UUID or a `store_slug_history` table would make renames safe; neither exists today.
5. **App-side pattern:** `StoreRef { int id; String slug; }` persisted in `SharedPreferences`/Hive; base URL built as `${AppConstants.baseUrl}/api/${storeRef.slug}`; on any `Store not found.` error envelope (the exact string at `ApiController.php:4455`) trigger a re-resolution flow (remote config / the new endpoint) rather than wiping local state. Classification for Repo A's hardcoded backend values: `baseUrl` → PARAMETERIZE; add `storeSlug` + `storeId` as PARAMETERIZE (remote-config-able), never hardcode a slug in Dart constants only.
6. For the **merchant/admin** app surface (not Repo A, but relevant if the customer app ever exposes multi-store): use `store_id` with `resolveOwnedStore()` semantics; `adminlogin` returns `current_store`, `dashboard` returns `[{id,name}]`, and `store/fcm-token` is keyed by `store_id` (§4.3).

---

## 10. Gaps / things the mobile team should know (all CONFIRMED unless marked)

- `Customer.email` is globally unique (`AuthController.php:42`) while `customers.store_id` is per store (`create_customers_table.php:43`): a shopper cannot register the same email in two stores on the platform.
- Slug rename side-effects: PWA `start_url`, `base_url` cached by clients, e-mail `order_url` — all slug-derived.
- Model caching: `Store` is `Cachable` (`Store.php:12`); slug lookups are cached by query and flushed on model save by the package (per `StoreScope.php:45-59` reading of vendor). UNKNOWN whether `DB::table()` writes elsewhere bypass that flush.
- Open findings on authentication, authorization and configuration are not described in this dossier; details withheld from the public repository (D-023).

---

## 11. Evidence index (files read)

`app/Models/Store.php`, `app/Models/User.php:1-210`, `app/Models/Setting.php:1-390`, `app/Models/Utility.php:28-250, 280-300, 885-905, 2235-2265, 2588-2610`, `app/Models/Plan.php`, `app/Models/AddOnManager.php`, `app/Models/userActiveModule.php`, `app/Models/ThemeCustomize.php`, `app/Models/AppSetting.php`, `app/Models/StoreDevice.php`, `app/Models/ZidStore.php`, `app/Models/ApikeySetiings.php`, `app/Models/Concerns/BelongsToStore.php`, `app/Scopes/StoreScope.php`, `config/tenancy.php`, `app/Helper/helper.php:200-300, 330-415, 476-560, 973-1132, 1276-1470, 2360-2460, 2640-2680`, `app/Http/Middleware/{ActiveTheme,ThemeLanguage,SetLocate,CustomAuth,EnsureCustomerAuthenticated,PlanModuleCheck}.php`, `app/Providers/{StoreRedirectServiceProvider,ViewServiceProvider}.php`, `bootstrap/providers.php`, `routes/customer.php:1-120`, `routes/api.php:1-90, 160-260, 408`, `routes/web.php` (grep), `app/Http/Controllers/StoreController.php:92-160, 270-310, 436-580, 688-720, 889-925, 980-1075`, `app/Http/Controllers/Api/ApiController.php:95-135, 4443-4480, 4881-4990, saveStoreFcmToken`, `app/Http/Controllers/Api/DashboardController.php:613-690, 775-800, 3772-3800, 4022-4170, 5788-5880, 5985-6017, 6193-6380, 6695-6760, 7054-7130, 7490-7700`, `app/Http/Controllers/Api/AuthController.php:1-110`, `app/Http/Controllers/AppSettingController.php:500-560`, `app/Http/Controllers/Auth/RegisteredUserController.php:120-165, 262-300`, `app/Http/Controllers/PlanController.php:140-215`, `packages/workdo/Marketing/src/app/Http/Controllers/StoreController.php:570-625`, `packages/workdo/LynomiaChat/src/app/Support/StoreIdentity.php`, `packages/workdo/LynomiaChat/src/app/Models/LynomiaStoreLink.php:1-80`, migrations: `2014_10_12_000000_create_users_table.php`, `2022_06_29_092348_create_app_settings_table.php`, `2023_12_08_123752_create_plans_table.php`, `2023_12_11_100148_create_settings_table.php`, `2023_12_14_090259_create_stores_table.php`, `2023_12_15_112855_create_customers_table.php`, `2024_03_13_062916_add_is_disable_to_plans_table.php`, `2024_03_19_054231_create_user_active_modules_table.php`, `2024_03_21_103650_create_add_on_managers_table.php`, `2024_04_10_031608_add_modules_column_in_plans_table.php`, `2024_04_10_041733_add_active_module_column_in_users_table.php`, `2025_05_22_034433_create_theme_customizes_table.php`, `2026_08_03_12*_create_store_{devices,notifications}_table.php`, `packages/workdo/Duo2FA/.../2024_06_25_093610_add_duo_keys_in_stores_table.php`, `packages/workdo/Marketing/.../2024_07_25_105502_update_stores_table.php`, `themes/*/default_data/settings.php` (grep), `tests/Feature/Tenancy/TenantModelClassificationTest.php`, `docs/discovery/04-DATABASE-AND-MULTITENANCY.md` (prior audit, cited as prior work only), `docs/STABILIZATION-REGISTER.md` (grep).
