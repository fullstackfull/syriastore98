# Store Syria — Domain reader: `platform_theme_settings`

Repo B: `/home/user/syriastore98` @ `1eebc721463c85aaf527ff7f669371e9fa1d050f` (merge of PR #8, 2026-10-19). Read-only pass; no file in the repo was modified. All paths below are relative to that repo unless prefixed.

Legend — **CONFIRMED** = read in code at this commit (path:line cited). **INFERRED** = deduced from code, not executed. **UNKNOWN** = not determinable from the repo. Secret *values* were never opened (`.env` untouched); only key *names* appear.

Scope note: this dossier inventories what the backend does and what a new adapter or `MerchantRuntimeConfig` endpoint must provide. Analysis of unresolved security weaknesses of the backend is withheld from the public repository (D-023); where a placeholder is kept it carries only the dossier's finding id and a coarse area.

Note on naming: the prior audits under `docs/discovery/*.md` call *this* Laravel repo "repo-A" and the merchant Flutter app "repo-B". In this brief (CONTEXT.md) Repo A = the customer Flutter app `/home/user/app-unlock`, Repo B = this backend. Quotes from `docs/discovery` keep their original wording.

---

## 0. Headline findings (read this first)

1. **The "bootstrap" API is three URL strings, nothing else.** `POST /api/{slug}/` → `ApiController::base_url` returns `{ base_url: url('/api/'.$slug), image_url: <storage root>, payment_url: url('/') }` and is the only customer endpoint besides `register`/`forgot-password-*` that is reachable **without a Bearer token** (`routes/api.php:53`, `app/Http/Controllers/Api/ApiController.php:4443-4449`). It carries no theme, colour, currency, language, store name, logo or feature flag. CONFIRMED. A `MerchantRuntimeConfig` endpoint does **not** exist and would have to be built.
2. **Every other config-shaped customer endpoint needs a customer token** (`landingpage`, `navigation`, `extra-url`, `currency`, `home-category` all carry `custom.auth`; `app/Http/Middleware/CustomAuth.php:56-58` returns 401 when the header is absent). And **there is no `{slug}/login` route at this commit** (`grep -n login routes/api.php` → only `adminlogin`/`delivery-login`; `AuthController::login` at `app/Http/Controllers/Api/AuthController.php:137-211` is unrouted). CONFIRMED; sibling audits `api_surface_auth.md:16` and `customers_auth.md:12` trace the deletion to commit `f33e8525`. Net effect for a white-label app: after `base_url`, nothing about the store can be fetched until the user has *registered*.
3. **Per-store theming lives in four different stores with three different JSON dialects**, none of which is exposed to the mobile API except the oldest one:
   - `theme_customizes` (key→value, keyed `{section.key}_{setting.key}`, e.g. `header_logo`, `announce_bar_email`, `footer_repeater`) — web storefront pages, written by `ThemeCustomizeController::themeCustomizeUpdate` (`app/Http/Controllers/ThemeCustomizeController.php:131-133`), read through `getThemeSetting()` which merges `themes/{theme}/default_data/settings.php` (`app/Helper/helper.php:2368-2403`). **Not exposed to the customer API.** Only `getStoreInfo` (admin API) mines `footer_repeater` for social links (`Api/DashboardController.php:5888-5924`).
   - `theme_customize_orders` (`page_slug`, `orders` longText) — section order per page (`:176-180`). No storefront or API consumer found (grep over `themes/`, `resources/views`, `app/Http/Controllers/FrontEnd*` → 0). CONFIRMED-absent, INFERRED dead.
   - `store_theme_customize.class_json` — a flat map of CSS custom properties (`--primary-color`, `--accent-color`, …) injected as `:root{}` into the web layout (`packages/workdo/ThemeCustomizer/src/.../ThemeCustomizerController.php:86`, `.../views/pages/style.blade.php:1-16`). **This is the only per-store colour palette in the system** and it is **not exposed to any API**.
   - `app_settings` (`page_name`,`store_id`,`theme_json`,`theme_json_api`) — the **mobile home layout**. `landingpage` returns `theme_json_api` for `page_name='main'` or, when empty, flattens the *legacy* `themes/{theme_id}/theme_json/homepage.json` (`ApiController.php:4891-4921`). Shape quoted in §3.4.
4. **Theme JSON has two generations in the same folders.** New dialect (`{title,slug,sections[{title,slug,key,settings[{label,key,type,value,fields?}]}]}`) in `themes/*/theme_json/home.json|header.json|footer.json|…` drives the web storefront; legacy dialect (`[{section_name,section_slug,inner-list[{field_slug,field_default_text,field_type}]}]`) in `themes/*/theme_json/homepage.json` + repo-root `theme_json/*.json` drives the *mobile* `landingpage`/`product_banner`/`loyality-program-json` responses. The three shipped themes (`greentic`, `stylique`, `techzonix`) each carry both.
5. **Brand/locale/currency "app settings" are flat rows in `settings` (`name`,`value`,`store_id`,`created_by`)** with defaults in `Utility::Setting()` (`app/Models/Utility.php:35-134`) and a per-store seed in `defaultSetting()` (`app/Helper/helper.php:974-1132`). ~120 known keys (inventory in §4.3). Only **two** reach the customer API: `CURRENCY`, `CURRENCY_NAME` via `POST {slug}/currency` (`ApiController.php:4451-4463`) and `loyality_program_enabled` inside `landingpage`.
6. **Confirmed defects that will bite a runtime-config consumer** (details §12): finding D3 (configuration; details withheld from the public repository (D-023)); the `defult_language` setting is not a reliable language source for `getCurrentLanguageAndCurrency` (D4: read the `stores.default_language` column); the seeded symbol key is `CURRENCYCURRENCY` while readers use `CURRENCY` (`helper.php:1014,1093` vs `Utility.php:39`); `currency_rates` has **no migration** (only `database/migrations/_gate_f_pending/0006_draft_create_currency_rates_table.php.draft`); `extra_url` returns **vendor-hardcoded** Instagram/YouTube/Twitter links (`ApiController.php:6392-6395`); the storefront `@if(isset($pixelScript))` block has **no producer** in core, so `pixel_fields`/`google_analytic`/`fbpixel_code` are stored but never injected into the three themes (grep evidence §4.5).
7. **Feature availability per store = `plans.modules` (CSV) ∩ enabled packages, resolved through the store owner** (`module_is_active`, `app/Helper/helper.php:1277-1357`; for a `{slug}` route it walks `store.created_by → users.plan_id → plans.modules`). `LandingPage` is always on (`:1313-1315`, `app/Models/User.php:329-331`). Theme availability = `plans.themes` CSV with fallback `['stylique','greentic','techzonix']` (`ThemeCustomizeController.php:24-28`). **None of this is exposed to the customer API**; the admin API exposes plan limits via `GET /api/admin/indexAllPlan` (`DashboardController.php:6248-`).
8. `packages/workdo/Api/src/json/api_setting.json` is **not app configuration** — it is the copy deck for the merchant-facing "API docs" page (title/description/endpoint blurbs, `:1-102`). The useful artefact in that module is `src/documentation/theme.json`, the vendor contract of the 82 customer endpoints (including the now-missing `/login` at `:61-63`).
9. Fonts are **not configurable**: all three themes hard-link Google Fonts (`themes/greentic/views/front_end/layouts/app.blade.php:13-15` loads Poppins). RTL is a *per-store setting* `SITE_RTL` flipped automatically when the admin picks `ar`/`he` (`app/Http/Controllers/LanguageController.php:38-61`), but the storefront decides RTL from the cookie/`store.default_language` directly (`app.blade.php:2`).
10. Housekeeping: a 52 KB `less` help dump is **committed at the repo root** under the file name `_active', 1)` (`ls -la`, `git ls-files` → tracked). Harmless but worth a cleanup ticket.

---

## 1. The `base_url` bootstrap endpoint

**Route and handler** — CONFIRMED `POST {slug}/` → `ApiController::base_url` (`routes/api.php:53`, `app/Http/Controllers/Api/ApiController.php:4443-4449`), no `custom.auth` (Laravel trims the trailing slash so `POST /api/{slug}` matches — INFERRED). The response is `{ base_url, image_url, payment_url }` as in §0 item 1.
- `image_url` is whatever `get_file('themes')` resolves to with `themes` stripped: local → `url('themes')` → `https://host/`; S3/Wasabi → bucket URL prefix (`app/Helper/helper.php:141-208`; storage settings are read from the **super admin's** store, not the tenant's, `:162-164`).
- Envelope (`app/Traits/ApiResponser.php:26-44`): `{"max_price":0,"status":1,"message":"...","data":{...}}` — note `max_price` is always merged in because `isset($max_price)` is true for the default `0` (`:39-42`). Vendor doc of the response: `packages/workdo/Api/src/documentation/theme.json:111-135`.

Admin twin: `Route::any('base_url', [DashboardController::class,'base_url'])` under `/api/admin` (`routes/api.php:178`) returns only `image_url` + `payment_url` (`DashboardController.php:613-619`).

**Verdict:** this is a URL-resolver, not a runtime config. Nothing brand-, theme- or feature-related is served pre-auth.

---

## 2. Themes — directory structure and JSON dialects

### 2.1 Layout (CONFIRMED by `find`)
```
themes/
  greentic|stylique|techzonix/
    assets/{css,images,js,webfonts}      # main-style.css holds the CSS custom properties the customizer extracts
    default_data/settings.php            # flat PHP array of web-theme defaults (greentic: 536 keys)
    theme_img/                           # theme preview images
    theme_json/                          # 32–34 page JSON files, NEW dialect (+ legacy homepage.json)
    views/front_end/{layouts,partison,common}, views/components
    verification.php                     # ['system'=>'EcommerceGo SaaS','system_version'=>'1.0']
  techzonix/ also has sass/ and vite.config.js
theme_json/                              # repo root, 37 files, LEGACY dialect (mobile + loyalty + product banner)
```
Per-theme page list = `themes/{theme}/theme_json/pages.json` (greentic: 28 pages — header, footer, home, abouts-us, contact-us, blog, article, cart, checkout, category-collection, error, faqs, login, register, forgot-password, reset-password, my-account, address, support-ticket, privacy-policy, product-list, product, track-order, wishlist, order-complete, order-detail, custom-page, newsletter). Theme-specific extras: stylique `shipping-return.json`, techzonix `service.json`, greentic `order.json`.

Active theme resolution: `config/theme.php` (`active`/`parent` = `stylique`), per store `stores.theme_id` (`database/migrations/2023_12_14_090259_create_stores_table.php:17`), switched by `ThemeCustomizeController::makeActiveTheme` (`:182-189`). Storefront sets `Theme::set($store->theme_id)` and swaps `view.paths` to `themes/{theme_id}/views` (`app/Providers/ViewServiceProvider.php:47-48`, `:100-191`).

### 2.2 NEW dialect (web storefront) — `themes/greentic/theme_json/home.json:1-40` (trimmed)
```json
{ "title": "Home Banner", "slug": "home", "detail": "...", "icon": "fas fa-house",
  "sections": [
    { "title": "Slider", "slug": "slider", "key": "slider",
      "settings": [
        { "label": "On/Off", "key": "status", "type": "switch", "value": 1 },
        { "label": "Slider", "key": "repeater", "type": "slider",
          "fields": ["image","small_text","big_text","content","button_text","button_link"],
          "value": "[{\"image\":\"themes/greentic/assets/images/home-banner-01.png\",\"small_text\":\"FRESH & ORGANIC\",\"big_text\":\"Nature Grownne We Care <span class=\\\"text-primary\\\">Always</span>\",\"content\":\"...\",\"button_text\":\"Shop Now\",\"button_link\":\"#\"}, ...]" }
      ] },
    { "title": "Category", "slug": "category", "key": "category", "settings": [ {status}, {"key":"title","type":"text","value":"Product Categories"}, {"key":"button_text",...} ] },
    ... "logos", "bestseller-product"(key bestseller_product), "top_category", "featured-product", "more_offer" (image,title,sub_title,button_text,button_link), "article", "testimonial"
  ] }
```
Setting `type` values seen: `switch`, `text`, `textarea`(+`rows`), `image`, `slider` (repeater with `fields[]` and a JSON-string `value`), `menu` (`header.json:21-25`, value = menu id). Header sections (`header.json`): `menu_bar`(menu), `announce_bar`(email, contact_no), `header`(logo, favicon), `header_search`(title), `header_cart`, `header_wishlist`, `header_login`. Footer (`footer.json`): `footer`(description, logo, social `repeater` fields `["icon","link"]`), `footer_menu`(repeater `["title","menu"]`), `footer_contact`(title, phone, email, address), `footer_copy_right`(description).

**Storage key convention (CONFIRMED by three independent sources):** `{section.key}_{setting.key}` → `header_logo`, `header_favicon`, `announce_bar_email`, `announce_bar_contact_no`, `footer_repeater`, `footer_contact_phone`, `slider_repeater`, `logos_title`… (defaults `themes/greentic/default_data/settings.php:90-91,100,127,143-144`; consumers `themes/greentic/views/front_end/partison/header.blade.php`/`footer.blade.php` use exactly `$themeSettings['header_logo']`, `['announce_bar_email']`, `['footer_repeater']`, `['footer_contact_email']`…).

### 2.3 LEGACY dialect (mobile) — `themes/greentic/theme_json/homepage.json:1-45` (trimmed)
```json
[ { "section_name": "Home - Banner", "section_slug": "homepage-banner", "unique_section_slug": "homepage-banner",
    "section_enable": "on", "array_type": "inner-list", "loop_number": "1",
    "inner-list": [
      { "field_name": "Background Image", "field_slug": "homepage-banner-bg-img", "field_help_text": "...", "field_default_text": "themes/greentic/assets/images/common-banner.png", "field_type": "photo upload" },
      { "field_name": "Label",       "field_slug": "homepage-banner",            "field_default_text": "Delivery Services",     "field_type": "text" },
      { "field_name": "Title Text",  "field_slug": "homepage-banner-title-text", "field_default_text": "Delivery in 24 hours",  "field_type": "text" },
      { "field_name": "Sub Text",    "field_slug": "homepage-banner-sub-text",   "field_default_text": "Lorem...",              "field_type": "text area" },
      { "field_name": "Button Text", "field_slug": "homepage-banner-btn-text",   "field_default_text": "Go to Delivery",        "field_type": "text" } ] },
  { "section_slug": "homepage-products",    "inner-list": [ {"field_slug":"homepage-products-title-text","field_default_text":"Today Discounts"} ] },
  { "section_slug": "homepage-discount",    "inner-list": [ label, title-text, sub-text, btn-text(field_type "button") ] },
  { "section_slug": "homepage-testimonial", "inner-list": [ title-text, sub-text, btn-text ] },
  { "section_slug": "homepage-category",    "inner-list": [ label, title-text, sub-text ] },
  { "section_slug": "homepage-newsletter",  "inner-list": [ title-text, sub-text, description ] } ]
```
`field_type` values: `text`, `text area`, `button`, `photo upload`, `multi file upload` (handled in `AppSettingController::store:160-200`), `array_type` `inner-list` | `multi-inner-list`. Repo-root `theme_json/header.json` uses yet a third micro-dialect (`section:{title:{lable,slug,text,type}}`, `:1-37`) — used by nothing in `app/` that I could find (UNKNOWN consumer).

### 2.4 Per-theme default settings — `themes/greentic/default_data/settings.php` (CONFIRMED, 536 keys)
Flat `key => string`. Key families by prefix count: account(50) order(31) register(30) cart(24) login(21) contact(21) abouts(21) footer(20) track(18) wishlist(17) reset(17) product(15) forgot(15) article(15) error(12) blog(12) terms(11) more(11) address(11) checkout(10) category(10) faq(9) collection(9) policy(8) header(8) announce(8) … Branding-relevant: `header_logo`, `header_favicon` (`:90-91`), `footer_logo` (`:100`), `logo_repeater` (partner logos `:314-335`), `slider_repeater` (`:127`), `footer_repeater`. No colour or font key exists in this file (grep `color|font` → 0). CONFIRMED.

---

## 3. Per-store theme settings — where each piece is stored

### 3.1 `theme_customizes` — web page copy, images, toggles, repeaters
- Model `app/Models/ThemeCustomize.php:12-17` fillable `name,value,theme_id,store_id`; table `database/migrations/2025_05_22_034433_create_theme_customizes_table.php` (`name`,`value` longText,`store_id` FK cascade,`theme_id`).
- Writer: `ThemeCustomizeController::themeCustomizeUpdate` (`:72-140`): form fields are persisted as a row `updateOrCreate(['theme_id','name','store_id'],['value'])` (`:132`); `*_repeater` arrays are JSON-encoded (`:111`); `*_image|*_logo|*_favicon` uploads go to `uploads/{theme}` (`:114-128`). Route `routes/web.php:1149` `POST theme-customize/{theme}/update`.
- Reader: `getThemeSetting($storeId,$theme)` = `include default_data/settings.php` overlaid with DB rows (`app/Helper/helper.php:2368-2403`), injected into every storefront view as `$themeSettings` (`app/Providers/ViewServiceProvider.php:35,58`).
- Repeater value shape (social links): `footer_repeater` = `[{"icon":"fab fa-facebook-f","link":"https://www.facebook.com/"},…]` (`themes/greentic/theme_json/footer.json:33-36`); `DashboardController::extractSocialMediaLinks` parses it and buckets by platform (facebook, twitter, instagram, linkedin, youtube, tiktok, whatsapp, telegram, snapchat) (`:5888-5979`).

### 3.2 `theme_customize_orders` — section ordering
`app/Models/ThemeCustomizeOrder.php:13-18` (`page_slug`,`orders`,`store_id`), migration `2025_05_23_043026`, tenant-scoped (`BelongsToStore` carrier). Written by `updateOrder` (`ThemeCustomizeController.php:176-180`). `orders` is whatever the form posts (longText; shape UNKNOWN — the blade `theme_customize.order` was not read). No consumer outside the controller. INFERRED dead / cosmetic.

### 3.3 `store_theme_customize.class_json` — colour palette (ThemeCustomizer module)
- Migration `packages/workdo/ThemeCustomizer/src/database/migrations/2024_09_02_054805_create_store_theme_customize_table.php:14-21`: `class_json` longText, `is_publish`, `store_id`, `theme_id`. Model `src/app/Models/StoreThemeCustomizer.php:13-22`.
- Shape: a map of CSS variables. Defaults are scraped from `themes/{theme}/assets/css/main-style.css` for exactly these ten names (`ThemeCustomizerController.php:86`):
  `--primary-color, --primary-dark, --primary-light, --accent-color, --accent-dark, --accent-light, --bg-light, --border-color, --black, --white`.
  Saved verbatim as `json_encode($request->class_json)` (`:38`), e.g. `{"--primary-color":"#1b7f3a","--accent-color":"#f5a623",…}` (INFERRED from the extractor; a saved row was not available).
- Applied on web only: `ViewComposer.php:28-51` pushes `style.blade.php`, which prints `:root{ {{$key}}: {{$value}}; }` when `is_publish=='on'` (`style.blade.php:1-16`). Routes gated `PlanModuleCheck:ThemeCustomizer` (`src/routes/web.php:18-24`); the module's `routes/api.php:16-18` is the Laravel stub (`auth:api` → `$request->user()`), i.e. **no API**. Module meta `module.json`: version 1.5, price 0, `package_name theme-customizer`.

### 3.4 `app_settings` — mobile home layout (what `landingpage` returns)
- Table `database/migrations/2022_06_29_092348_create_app_settings_table.php:16-23`: `page_name`, `theme_json` (admin form state), `theme_json_api` (flattened for the app), `store_id`. Model `app/Models/AppSetting.php:13-19`.
- Writer `AppSettingController::store` (`:148-251`): iterates `$request->array` (legacy dialect), uploads `photo upload`/`multi file upload`, builds `$new_array[section_slug][field_slug] = field_default_text` (`:156-159`) and `updateOrInsert` for `page_name='main'` (`:247-250`). Other pages written the same way at `:483` (`product_banner`, `order_complete`, `home_page_web`, `loyality_program` — listed in `MobileScreenContent:1092-1175`). Routes `routes/web.php:911-919`.
- Reader `ApiController::landingpage` (`:4881-4923`): CONFIRMED response
```json
{ "count": <cart count>, "max_price": 0, "status": 1, "message": "Homepage details get successfully.",
  "data": {
    "them_json": {                                  // sic — key is misspelled "them_json"
      "homepage-banner":   { "homepage-banner-bg-img": "...png", "homepage-banner": "Delivery Services", "homepage-banner-title-text": "...", "homepage-banner-sub-text": "...", "homepage-banner-btn-text": "..." },
      "homepage-products": { "homepage-products-title-text": "Today Discounts" },
      "homepage-discount": { "...-label": "", "...-title-text": "", "...-sub-text": "", "...-btn-text": "" },
      "homepage-testimonial": { ... }, "homepage-category": { ... }, "homepage-newsletter": { ... }
    },
    "loyality_section": "on" | "off",               // settings.loyality_program_enabled, default on (:4897-4898)
    "reviews": [ Testimonial{ id, product_id, rating_no, title, description, user_data{id,profile_image,name}, product_data{id,name,cover_image_path} } ]  // limit = request.limit ?? 10
  } }
```
  Fallback path reads `themes/{store.theme_id}/theme_json/homepage.json`; if the theme folder lacks it → `{"status":0,"message":"Theme not found."}` (`:4919-4921`). Vendor doc of this payload: `packages/workdo/Api/src/documentation/theme.json:879-975`.
- `product_banner` (`:4925-4961`) same pattern with `page_name='product_banner'` and a second fallback to repo-root `theme_json/product-banner.json` (`products-header-banner` → `title-text`, background image).
- `loyality-program-json` (`:6400-6445`) flattens `Utility::loyality_program_json()` (`Utility.php:3303-3321`: root `theme_json/loyality_program.json` overridden by `app_settings.page_name='loyality_program'`.`theme_json`) and appends `point` + paginated `reward_history`.

### 3.5 PWA manifest (web, per store)
`StoreController::pwaSetting` (`:515-686`) validates `pwa_app_title`, `pwa_app_name`, `pwa_app_background_color`, `pwa_app_theme_color` (`:543-546`), builds `start_url` from domain/subdomain/`route('landing_page',slug)` (`:558-566`), uses `getThemeSetting(...)['header_favicon']` for all eight icon sizes (`:533-534`), and writes `storage/uploads/customer_app/store_{id}/manifest.json` (`:639-642`). Flag `stores.enable_pwa_store`. Read back by `Store::pwa_store()` (`app/Models/Store.php:34-46`) for `<meta name="theme-color">` (`app.blade.php:32-38`). **This manifest is the closest thing to an app-brand record (name, short_name, theme_color, background_color, icons) that already exists per store** — but it is a file, not an API. CONFIRMED.

---

## 4. App settings (`settings` table)

### 4.1 Schema and access
- `database/migrations/2023_12_11_100148_create_settings_table.php:14-21`: `name`, `value` longText, `created_by`, `store_id` (nullable, indexed). Model `app/Models/Setting.php:15-17`.
- Readers:
  - `Utility::Setting($store_id=null)` (`Utility.php:32-180`) — defaults array then DB overlay.
  - `Utility::GetValueByName($name,$store_id)` (`:181-211`) — plucks *all* rows for the store, falls back to `Setting($store_id)`; forces `'off'` for retired payment gateways (`:210`).
  - `Utility::GetValByName($name,$store_id)` (`:213-247`) — single-setting read for a store.
  - `getAdminAllSetting($user_id,$store_id)` (`helper.php:352-384`), `getSuperAdminAllSetting()` (`:334-349`, super admin's `current_store`), storefront `$adminSetting` (`ViewServiceProvider.php:36,64`).

### 4.2 Defaults — `Utility::Setting()` (`app/Models/Utility.php:35-134`, CONFIRMED, trimmed)
```php
'date_format'=>'Y-m-d', 'is_cod_enabled'=>'on', 'is_bank_transfer_enabled'=>'on',
'CURRENCY_NAME'=>'USD', 'CURRENCY'=>'$',
'title_text'=>env('APP_NAME'), 'footer_text'=>env('APP_NAME'),
'SITE_RTL'=>'off', 'cust_theme_bg'=>'on', 'cust_darklayout'=>'off', 'color'=>'theme-3',     // admin-panel skin, not storefront
'site_date_format'=>'M j, Y', 'site_time_format'=>'g:i A',
'logo_light'=>'storage/uploads/logo/logo-light.png', 'logo_dark'=>'storage/uploads/logo/logo-dark.png', 'favicon'=>'storage/uploads/logo/favicon.png',
'theme_logo'=>'storage/uploads/logo/logo.png', 'invoice_logo'=>'storage/uploads/logo/logo.png', 'theme_favicon'=>'storage/uploads/logo/Favicon.png',
'metakeyword'=>'', 'metadesc'=>'', 'google_analytic'=>'', 'fbpixel_code'=>'', 'storejs'=>'', 'storecss'=>'',
'storage_setting'=>'local', 'local_storage_validation'=>'jpg,jpeg,png,csv,svg,pdf', 'local_storage_max_upload_size'=>'2048000',
's3_*' (7 keys), 'wasabi_*' (8 keys), 'MAIL_*' (8 keys),
'enable_storelink'=>'on', 'enable_domain'=>'off', 'domains'=>'', 'enable_subdomain'=>'off', 'subdomain'=>'',
'metaimage'=>'themes/stylique/theme_img/img_1.png',
'enable_cookie','necessary_cookies','cookie_logging'=>'on','cookie_title','cookie_description','strictly_cookie_*','more_information_*','contactus_url'=>'#',
'chatgpt_key'=>'', 'disable_lang'=>'', 'display_landing'=>'on', 'SIGNUP'=>'on', 'additional_notes'=>'off', 'is_checkout_login_required'=>'off',
'notification'=>'[]', 'stock_management'=>'off', 'low_stock_threshold'=>'2', 'out_of_stock_threshold'=>'0', 'email_verification'=>'off',
'store_address','store_city','store_state','store_zipcode','store_country' => '',
'whatsapp_phone_number_id','whatsapp_access_token','twilio_*' (5), 'sms_setting_enabled', 'theme_image'=>''
```
Per-store seed at store creation — `defaultSetting($storeId,'admin',$user)` (`helper.php:1077-1118`, called from `StoreController.php:148,305`, `Auth/RegisteredUserController.php:152,287`, `Api/DashboardController.php:6227`) adds: `currency_format=>'1'`, `defult_currancy=>'USD'`, `defult_language=>'en'`, **`defult_timezone=>'Asia/Kolkata'`** (`:1018,:1096`), and **`CURRENCYCURRENCY=>'$'`** (`:1014,:1093`) instead of `CURRENCY`. Only `packages/workdo/PartialPayments/.../PartialPaymentsController.php:602-676` reads `CURRENCYCURRENCY`. CONFIRMED.

### 4.3 Setting-key inventory by writer (CONFIRMED by reading the controllers)
| Area | Keys | Writer | Notes |
|---|---|---|---|
| Store identity | `stores.name`, `stores.email`, `stores.slug`, `stores.default_language`, `stores.theme_id`, `stores.enable_pwa_store` | `AppSettingController::ThemeSettings:505-547`, `makeActiveTheme`, `pwaSetting` | columns, not `settings` rows |
| Store brand images | `theme_logo`, `invoice_logo`, `theme_favicon`, `theme_image` | `ThemeSettings` (relative `:572-676`) | **these are the admin "Store Settings" logo set; the storefront uses `theme_customizes.header_logo/header_favicon` instead** (`app.blade.php:26-27`) — two logo systems |
| Admin panel brand (super admin) | `logo_dark`, `logo_light`, `favicon`, `title_text`, `footer_text`, `color`, `cust_theme_bg`, `cust_darklayout` | `SettingController::BusinessSettings:276-` | admin UI skin; `GetLogo()` (`Utility.php:2588-2607`) |
| Locale | `SITE_RTL`, `defult_language`, `default_language`, `disable_lang` (super admin) | `BusinessSettings:287,456-457`; `LanguageController:38-75` | see §5 |
| Date/time | `date_format` (`SiteSetting:1191`), `site_date_format`, `site_time_format`, `defult_timezone` | `SystemSettings:975-1030`, form `name="defult_timezone"` | `config/app.php:68` app timezone = `env('APP_TIMEZONE','UTC')` |
| Currency | `CURRENCY`, `CURRENCY_NAME`, `defult_currancy`, `defult_currancy_symbol`, `currency_format`, `site_currency_symbol_position` (pre/post), `site_currency_symbol_name` (symbol/name), `decimal_separator`, `thousand_separator`, `currency_space` | `SettingController::currencySettings:1350-1456`; `DashboardController::updateCurrencyApi:6900-6906` | see §6 |
| SEO / analytics | `metakeyword`, `metadesc`, `metaimage`, `google_analytic`, `fbpixel_code` | `AppSettingController::seoSettings:253-310` (all `required`) | only `meta*` is consumed (`metaKeywordSetting`, `helper.php:805-831`); GA/FB keys have no storefront consumer (§4.5) |
| Pixels | table `pixel_fields` (`platform`,`pixel_id`,`store_id`) | `2023_12_18_101848_create_pixel_fields_table.php`; platforms list `Utility::pixel_plateforms():760-775` | model `PixelField` is empty; listed in settings UI via `PixelFields` (`SettingController.php:1627`); no storefront injector in core |
| Custom code | `storecss`, `storejs` | `ThemeSettings` | injected into all three theme layouts (`greentic app.blade.php:62-68,127`) — web only |
| Domains | `enable_storelink`, `enable_domain`, `domains`, `enable_subdomain`, `subdomain`, `custom_store_url` | `ThemeSettings:` (`enable_domain`, `domains`), admin API `buildStoreUrlLikeWeb:5984-6014` | `getFrontThemeUrl()` `helper.php:2647-2666` |
| Store address / contact | `store_address`, `store_city`, `store_state`, `store_zipcode`, `store_country`, `mobile` | settings forms (`name="mobile"` ×6) | surfaced by admin `getStoreInfo` (`:5848-5862`) |
| Commerce toggles | `is_cod_enabled`, `cod_info`, `cod_image`, `is_bank_transfer_enabled`, `bank_transfer`, `is_checkout_login_required`, `additional_notes`, `SIGNUP`, `email_verification`, `taxes`, `display_landing`, `stock_management`, `low_stock_threshold`, `out_of_stock_threshold`, `loyality_program_enabled` | `BusinessSettings:456-480`, `StockSettings:1075`, `LoyalityProgramSettings:845`, `Setting::paymentList` (`Setting.php:19-`) | `payment-list` API already exposes COD/bank (sibling `commerce.md`) |
| Push | `firebase_enabled`, `fcm_Key` | `FirebaseSettings:1067-1090` | **server secret** (`Utility::sendFCM:3323-3333`); must never be in a client config |
| Messaging | `whatsapp_*`, `twilio_*`, `sms_setting_enabled`, `MAIL_*`, `chatgpt_key`, storage `s3_*`/`wasabi_*` | various | secrets, server-only |

### 4.4 Storefront runtime assembly (web) — the de-facto "merchant runtime config" today
`app/Providers/ViewServiceProvider.php:23-67` composes for every storefront view:
`languages` (`Utility::languages()`), `currentTheme` (= `store.theme_id`), `currantLang` (= cookie `LANGUAGE` ?? `store.default_language`, `:50`), `store`, `themeSettings` (`getThemeSetting`), `slug`, `search_products`, `MainCategoryList`, `customer*`, `adminSetting` (the store's `settings` rows). Layout then adds: `dir=rtl` iff lang ∈ {ar,he} (`app.blade.php:2`), hard-coded Poppins (`:13-15`), favicon = `themeSettings.header_favicon` (`:26-27,39-46`), PWA manifest + theme-color (`:28-38`), `storecss` (`:62-68`), ThemeCustomizer `:root{}` vars (`@stack('page-style')` `:49` ← `ViewComposer.php:49`), `storejs` (`:127`). **A `MerchantRuntimeConfig` for the app should mirror this set, restricted to non-secret values (see the server-only rows in §13).** CONFIRMED.

### 4.5 Analytics/pixel dead ends (CONFIRMED by grep)
- `grep -rn "pixelScript" app/` → 0 producers; only `packages/workdo/LandingPage/src/Entities/Pixel.php:28-42` (SaaS landing, table `landingpage_pixels`) and `packages/workdo/Marketing/.../StoreController.php:209-213` (vCard product) build it. The storefront block at `themes/greentic/views/front_end/layouts/app.blade.php:76-80` is therefore never fed.
- `grep -rn "google_analytic" themes/ resources/views/front_end` → 0. Only the Marketing module injects GA (`packages/workdo/Marketing/src/resources/views/layouts/theme_script.blade.php:509-517`).
- `fbpixel_code` has no consumer outside defaults/forms.

---

## 5. Languages and RTL

- Catalogue: `resources/lang/language.json` (CONFIRMED) = `{ar: Arabic, da, de, en, es, fr, it, ja, nl, pl, pt, ru, tr, zh, he: Hebrew, pt-br}` — 16 codes. Folders present: `ar da de en es fr he it ja nl pl pt pt-br ru th zh`; flat files `*.json` for all of those except `th` (folder only) and `tr` (file only, no folder). Minor inconsistency, CONFIRMED by `ls`.
- `Utility::languages()` (`Utility.php:437-483`): ignores the folder scan it performs (`:439-453`) and returns `language.json` minus the super admin's `disable_lang` CSV (`:468-480`; read with `created_by=1`). Super admin sees all.
- Per-store language: `stores.default_language` (migration `:18`) **and** `settings.defult_language` — both written by `LanguageController::changeLanquage` (`:64-75`) and `SettingController:440-449`. Storefront uses the column (`ViewServiceProvider.php:50`); `getStoreInfo` in the admin API prefers the setting (`DashboardController.php:5833`), while for `getCurrentLanguageAndCurrency` the column is the authoritative value (D4).
- RTL: `SITE_RTL` set `on` automatically for `ar`/`he` (`LanguageController.php:38-61`); storefront ignores the setting and tests the language code (`app.blade.php:2,54-58`). Admin API exposes `site_rtl`/`rtl` (`:5866`, `:7133`).
- Flags: `Utility::flagOfCountry()` (`:1082-1101`) lacks `he` and `zh`, maps `en` → 🇮🇳 (vendor artefact).
- Admin API: `GET /api/admin/getAvailableLanguages?store_id=` → `{languages:[{code,name,flag}], current_language}` (`:6783-6855`); `POST updateStoreLanguage` writes **only** `stores.default_language` (`:6747-6749`), not the `defult_language` setting nor `SITE_RTL`. CONFIRMED.
- Customer API: **no language endpoint**; every response is `__()`-translated in the server's locale, which for API requests is `config('app.locale')` (`APP_LOCALE`, `config/app.php:81`) unless middleware sets it (none found on the `{slug}` routes — INFERRED).

---

## 6. Currencies

- Global catalogue table `currency` (`app/Models/Currency.php:12-16`: `name,code,symbol`; migration `2024_01_04_052630` had no `id`, fixed by `2024_05_16_054044`). CRUD `app/Http/Controllers/CurrencyController.php:15-126` (web, super admin).
- Per-store FX table `currency_rates` — model `app/Models/CurrencyRate.php:9-24` (`store_id, currency_code, currency_name, symbol, rate_per_usd decimal:8, is_active bool, created_by`). **No `Schema::create` anywhere** — only `database/migrations/_gate_f_pending/0006_draft_create_currency_rates_table.php.draft` (CONFIRMED; already flagged in `docs/discovery/00-EXECUTIVE-SUMMARY.md:38`). Seeded lazily by `getCurrencyRatesApi` with 13 Levant/GCC currencies all at `rate_per_usd = 1` (`DashboardController.php:6449-6471`): USD, EUR, SYP (ل.س), LBP, IQD, EGP, JOD, SAR, AED, KWD, QAR, BHD, OMR.
- Store currency = `settings` keys (§4.3). Formatting helper `currency_format_with_sym()` (`helper.php:1135-1191`) reads `decimal_separator`, `thousand_separator`, `site_currency_symbol_position`, `defult_currancy_symbol`, `currency_format` (decimals), `currency_space`, `site_currency_symbol_name`.
- APIs:
  - Customer `POST {slug}/currency` → `{currency: CURRENCY ?? '$', currency_name: CURRENCY_NAME ?? 'USD'}` (`ApiController.php:4451-4463`, token required).
  - Admin `POST /api/admin/currency` (`:621-650`), `GET getCurrenciesApi` → `{current_currency{code,name,symbol}, currencies[{code,name,symbol,rate_per_usd,is_active}]}` filtered to an `$allowedCurrencies` list that includes `BYR` (`:6983-6986`), `GET get-currency-rates`, `PUT update-currency-rate`, `PUT toggle-currency-status`, `POST updateCurrencyApi` (writes `defult_currancy`, `CURRENCY_NAME`, `defult_currancy_symbol`, `CURRENCY`, `site_currency_symbol_position` `:6900-6906`), `GET getCurrentLanguageAndCurrency` → `{current_language{code,name,flag}, current_currency{code,symbol,name,rate_per_usd,is_active}, store_settings{timezone,date_format,currency_format,rtl}}` (`:7114-7136`).

---

## 7. Navigation menus

- Tables: `menus(name,store_id)`, `menu_items(menu_id, menu_itemable morph, parent_id, target, order, icon_type, icon)`, `custom_links(menu_id,title,url)` (`database/migrations/2023_12_26_094357|102906|094427`). Models `app/Models/Menu.php:13-30`, `MenuItem.php:12-29`. Menu is tenant-scoped (`BelongsToStore` carrier).
- Web tree builder `getNavMenu($menuId)` → `buildMenuTree()` (`helper.php:2420-2535`): items are polymorphic over `Category`, `Product`, `Page`, `ProductBrand`, `Blog`, `CustomLink`, each resolved to `{id,title,url,parent,target,children[]}` with **absolute web URLs** (`url($store->slug.'/product/'.$slug)` etc.). Header menu id comes from `theme_customizes.menu_bar_menu` (`header.json` setting `type:"menu"`), footer menus from `footer_menu_repeater[{title,menu}]`.
- **Customer API `POST {slug}/navigation`** (`ApiController.php:6323-6347`) does *not* use menus at all: it returns **all categories** of the store as `[{image, icon_img_path, name, id, sub_category: []}]` (sub_category always empty, no parent filter). CONFIRMED. The real menu tree is **not exposed to the API**. Predefined link slugs for menu building: `/product-list`, `/collections`, `/about`, `/contact-us`, `/blog` (`getPredefinedLinks:2605-2626`).

---

## 8. Landing page module (`packages/workdo/LandingPage`)

- `module.json`: name `LandingPage`, **alias `CMS`**, version 3.3, `display:false`, always active (`User::$superadmin_activated_module = ['LandingPage']` `app/Models/User.php:329-331`; `module_is_active` short-circuit `helper.php:1313-1315`).
- It is the **SaaS marketing site of the platform (super admin)**, not a per-store feature: `landing_page_settings(name unique, value)` has **no `store_id`** (`src/database/migrations/2023_06_05_043450…:17-22`); defaults in `Entities/LandingPageSetting::settings()` (`:29-121`: topbar, menubar, home hero, features, discover, screenshots, plan, faq, testimonials, footer, joinus, product_campaign). Routes `src/Routes/web.php:33-` (`auth`-only, super-admin CMS), `src/Routes/api.php` empty stub. Pixels for that site live in `landingpage_pixels` (`Entities/Pixel.php:19`).
- Unrelated to the customer `POST {slug}/landingpage` endpoint, which is the *mobile home* (§3.4). Naming collision only.

---

## 9. `extra-url` API

`ApiController::extra_url` (`:6381-6398`, token required) — CONFIRMED verbatim:
```php
$url['terms'] = url('terms'); $url['contact_us'] = url('contact-us'); $url['return_policy'] = url('return-policy');
$url['insta'] = 'https://www.instagram.com/rajodiyainfo/?hl=en'; $url['youtube'] = 'https://www.youtube.com/';
$url['messanger'] = 'https://workdo.io/'; $url['twitter'] = 'https://twitter.com/rajodiya1';
```
- Social links are **vendor (Rajodiya/WorkDo) constants**, not per store.
- `url('terms')` etc. are **platform-root** URLs without the store slug; the storefront's real pages are `/{slug}/terms-condition`, `/{slug}/contact-us`, `/{slug}/privacy-policy`, `/{slug}/faq` etc. (page slugs from `pageDefaultData()` `helper.php:942-972`, theme `pages.json`). Whether `/terms` resolves at all is UNKNOWN (routes/web.php not fully read). Classification for the app: **BROKEN / vendor leftover** — the per-store truth is `theme_customizes.footer_repeater` (§3.1).

---

## 10. Plans, modules, add-ons — feature availability per store

- `plans` columns (`database/migrations/2023_12_08_123752_create_plans_table.php:14-32` + `2024_04_10_031608` `modules` + `2024_03_13_062916` `is_disable`; model `app/Models/Plan.php:12-41`): `name, price, duration (Unlimited|Month|Year), description, themes (CSV), modules (CSV), max_stores, max_products, max_users, storage_limit, enable_domain, enable_subdomain, enable_chatgpt, pwa_store, shipping_method, enable_tax, trial, trial_days, lynomia_agent_seats, lynomia_campaign_sends`. `Plan::getThemes()` splits the CSV (`:67-73`). Plan is attached to the **owner user** (`users.plan_id`, `plan_expire_date`), not to the store.
- Add-on catalogue `add_on_managers` (`module, name, monthly_price, yearly_price, image, is_enable, package_name, is_display`; migration `2024_03_21_103650`, model `app/Models/AddOnManager.php:13-15`); purchased/activated modules per owner `user_active_modules(user_id, module)` (`2024_03_19_054231`); theme add-ons `addons(theme_id,status)` (`2024_01_23_051158`, `app/Models/Addon.php:13-16`).
- Resolution (`module_is_active($moduleName)`, `helper.php:1277-1357`, CONFIRMED):
  1. package must exist and be enabled (`Module::has/isEnabled`);
  2. **on a `{storeSlug}`/`{slug}` route** → `store.created_by` → `users.plan_id` → `plans.modules` CSV must contain the module (`:1296-1312`); `LandingPage` always true; no plan → false;
  3. otherwise (admin context) → super admin always true; else `ActivatedModule($user)` = `user_active_modules` of the owner ∩ enabled packages ∪ `['LandingPage']` (`:1388-1468`).
  `PlanModuleCheck:{A-B}` middleware wraps module routes (`app/Http/Middleware/PlanModuleCheck.php:19-56`).
- Theme entitlement: `plans.themes` CSV; empty → `['stylique','greentic','techzonix']` (`ThemeCustomizeController.php:24-28`); the current `APP_THEME()` is always prepended.
- Exposure: customer API **none**. Admin API `GET /api/admin/indexAllPlan?store_id=` returns plan limits/usage/expiry (`DashboardController.php:6248-`); `getStoreInfo` does not include modules. The per-store feature set a white-label app needs (reviews on? loyalty on? wishlist? compare? wholesale? auction? digital products? …) is derivable server-side from `plans.modules` but is **not served**. For the mobile home, `landingpage.loyality_section` is the single feature flag that *is* served.

---

## 11. `packages/workdo/Api` module

- `src/json/api_setting.json:1-102` — legacy-dialect section `api_setting` with fields `api_setting_title`, `api_setting_description`, `api_setting_subtitle`, `api_setting_subdescription`, `api_setting_endpoint` (GET/POST/PUT/DELETE blurbs), request-parameter and response-format copy. It is the **editable text of the merchant "API Docs" page** (`ApiController::ApiSetting`/`API_page_setting`, `src/app/Http/Controllers/ApiController.php:61,84`; routes `src/routes/web.php:17-20`, `PlanModuleCheck:Api`). **Not runtime config.** CONFIRMED.
- `src/documentation/theme.json` — vendor contract of the customer API: 82 `endpoints` entries (`grep -n '"endpoints"'`), all `/api/:store_slug/...`, including `/login` (`:63`) and `/logOut` (`:280`) which do not exist as routed today (`routes/api.php` has `{slug}/logout` lower-case at `:54`). Useful as the baseline the Flutter template was generated against.
- `src/routes/api.php:16-18` — stub only (`auth:sanctum` → `$request->user()`).

---

## 12. Confirmed defects / inconsistencies relevant to a runtime config

| # | Finding | Evidence | Status |
|---|---|---|---|
| D1 | No customer `login` route; `AuthController::login` unrouted | `routes/api.php` grep; `AuthController.php:137`; siblings `api_surface_auth.md:16`, `customers_auth.md:12` (removed in `f33e8525`) | CONFIRMED |
| D2 | All config endpoints except `base_url` require a Bearer token (`custom.auth` 401 on missing header) | `routes/api.php:56,111,113,408`; `CustomAuth.php:56-58` | CONFIRMED |
| D3 | configuration: withheld (D-023) | withheld (D-023) | CONFIRMED (code), effect INFERRED |
| D4 | `getCurrentLanguageAndCurrency`: the `defult_language` setting is not a reliable language source; treat `stores.default_language` as authoritative | `DashboardController.php` (`getCurrentLanguageAndCurrency`) | CONFIRMED |
| D5 | Seed writes `CURRENCYCURRENCY`, readers use `CURRENCY` | `helper.php:1014,1093`; `Utility.php:39`; `ApiController.php:4460` | CONFIRMED |
| D6 | `currency_rates` has no migration | `database/migrations/_gate_f_pending/…draft`; `docs/discovery/00-EXECUTIVE-SUMMARY.md:38` | CONFIRMED |
| D7 | `extra_url` returns vendor-hardcoded social links and slug-less legal URLs | `ApiController.php:6390-6396` | CONFIRMED |
| D8 | `navigation` ignores `menus`; returns all categories with empty `sub_category` | `ApiController.php:6331-6341` | CONFIRMED |
| D9 | `landingpage` response key misspelled `them_json`; `max_price:0` always present | `ApiController.php:4909,4918`; `ApiResponser.php:39-42` | CONFIRMED |
| D10 | Storefront pixel/GA injection has no producer; SEO settings `required` in form but dead | §4.5 greps; `AppSettingController.php:259-262` | CONFIRMED (absence) |
| D11 | Two logo systems: `settings.theme_logo/theme_favicon` (admin "Store Settings") vs `theme_customizes.header_logo/header_favicon` (storefront, PWA icons) | `app.blade.php:26-27`; `StoreController.php:533-534`; `Utility.php:52-54` | CONFIRMED |
| D12 | `defult_timezone` default `Asia/Kolkata` for every new store; app timezone `UTC` | `helper.php:1018,1096`; `config/app.php:68` | CONFIRMED |
| D13 | `image_url` derives from the **super admin's** storage settings, not the tenant's | `helper.php:143-164` | CONFIRMED |
| D14 | authorization: withheld (D-023) | withheld (D-023) | CONFIRMED |
| D15 | `language.json`/folders mismatch (`th` folder w/o entry, `tr` entry w/o folder); `flagOfCountry` lacks `he`,`zh` | `ls resources/lang`; `Utility.php:1082-1101` | CONFIRMED |
| D16 | Tracked junk file `_active', 1)` (52,832 B, `less` help text) at repo root | `ls -la`, `git ls-files` | CONFIRMED |

---

## 13. Table — config field → where stored → exposed via API? → candidate for `MerchantRuntimeConfig`

Legend for "Exposed": **C** = customer `{slug}` API, **A** = admin `/api/admin` API, **–** = not exposed. "Candidate": **YES** (ship in v1 of the config), **LATER** (needs backend change or is web-only today), **NO** (secret / platform-internal).

| Config field | Where stored (source of truth) | Exposed via API? | Candidate for MerchantRuntimeConfig |
|---|---|---|---|
| **Identity** | | | |
| Store id / slug / name / email | `stores.id,slug,name,email` (`Store.php:19-32`) | A: `getStoreInfo.store{id,name,slug,email}` (`:5826-5833`); C: – (every C response is slug-scoped but never echoes the store) | **YES** — `store{id,slug,name,email}` |
| Store web URL (domain/subdomain/custom) | `settings.enable_domain,domains,enable_subdomain,subdomain,custom_store_url,enable_storelink` | A: `getStoreInfo.store.store_url` (`buildStoreUrlLikeWeb:5984-6014`) | **YES** — `urls.storefront` (needed for share/deep links) |
| API base / image root / payment root | computed (`url()`, `get_file()`) | C: `base_url` (`:4443-4449`) | **YES** — keep as `urls.api,urls.assets,urls.payment` |
| Active theme id | `stores.theme_id` | – (A `getStoreInfo` omits it) | **YES** — `theme.id` (selects which layout family the app renders) |
| Allowed themes | `plans.themes` CSV ∪ `addons` | – | NO (merchant-side concern) |
| **Branding** | | | |
| Header logo | `theme_customizes.header_logo` (fallback `default_data/settings.php:90`) | – | **YES** — `brand.logo` |
| Favicon / app icon | `theme_customizes.header_favicon` (`:91`); PWA icons derive from it (`StoreController.php:533-534`) | – | **YES** — `brand.icon` |
| Footer logo | `theme_customizes.footer_logo` | – | LATER |
| Admin "store" logo set | `settings.theme_logo,theme_favicon,invoice_logo,theme_image` | A: `getStoreInfo.media{invoice_logo,store_image}` (`:5864-5867`) | LATER — decide which logo system wins (D11) |
| PWA name / short_name / theme_color / background_color | file `storage/uploads/customer_app/store_{id}/manifest.json` (`StoreController.php:572-642`); flag `stores.enable_pwa_store` | – (file is public under `/storage/...` if `enable_pwa_store=on`, `app.blade.php:28-31`) | **YES** — `brand.app_name,brand.short_name,brand.theme_color,brand.background_color` (already merchant-authored colours) |
| Colour palette (10 CSS vars) | `store_theme_customize.class_json` + `is_publish` (ThemeCustomizer module) | – | **YES** — `theme.colors{primary,primary_dark,primary_light,accent,accent_dark,accent_light,bg_light,border,black,white}` (strip the `--` prefix); fall back to theme CSS defaults |
| Fonts | hard-coded per theme (`app.blade.php:13-15` Poppins) | – | LATER — no storage exists; propose `theme.font_family` with server default |
| Admin-panel skin (`color`, `cust_darklayout`, `cust_theme_bg`) | `settings` | – | NO (merchant dashboard only) |
| Custom CSS / JS | `settings.storecss,storejs` | – | NO (web only) |
| **Locale** | | | |
| Default language | `stores.default_language` (storefront truth) + `settings.defult_language` (admin) | A: `getStoreInfo.store.default_language` (`:5834`), `getAvailableLanguages.current_language`, `getCurrentLanguageAndCurrency.current_language` | **YES** — `locale.default_language` (read the column) |
| Supported languages | `resources/lang/language.json` minus super-admin `settings.disable_lang` (`Utility::languages`) | A: `getAvailableLanguages.languages[{code,name,flag}]` | **YES** — `locale.languages[]` (16 max; add `rtl` bool per code = `in ['ar','he']`) |
| RTL | derived from language (`app.blade.php:2`); `settings.SITE_RTL` mirrors it | A: `site_rtl` / `rtl` | **YES** — `locale.rtl` (derive, do not trust `SITE_RTL`) |
| Timezone | `settings.defult_timezone` (default `Asia/Kolkata`, D12) | A: `getStoreInfo.settings.timezone`, `getCurrentLanguageAndCurrency.store_settings.timezone` | **YES** — `locale.timezone` (fix default first) |
| Date / time format | `settings.site_date_format,site_time_format,date_format` | A: `date_format` | LATER |
| **Currency** | | | |
| Currency code / name / symbol | `settings.defult_currancy, CURRENCY_NAME, defult_currancy_symbol, CURRENCY` (+ stray `CURRENCYCURRENCY`) | C: `currency{currency,currency_name}` (`:4451-4463`); A: several | **YES** — `currency{code,name,symbol}` (read `defult_currancy*`, not `CURRENCY*`; see D5) |
| Symbol position / decimals / separators / spacing | `settings.site_currency_symbol_position, currency_format, decimal_separator, thousand_separator, currency_space, site_currency_symbol_name` | A: partial (`currency_format`, `symbol_position`) | **YES** — `currency.format{position,decimals,decimal_sep,thousand_sep,space}` |
| Active currencies & rates | `currency_rates` (no migration, D6) | A: `getCurrenciesApi`, `get-currency-rates` | LATER — only once the table is migrated and the storefront uses it |
| **Contact & social** | | | |
| Contact email / phone (header bar) | `theme_customizes.announce_bar_email, announce_bar_contact_no` | – | **YES** — `contact.email,contact.phone` |
| Footer contact block | `theme_customizes.footer_contact_title/phone/email/address` | – | **YES** — merge into `contact` |
| Store postal address | `settings.store_address/city/state/zipcode/country`, `mobile` | A: `getStoreInfo.address`, `owner.mobile` | **YES** — `contact.address{...}` |
| Social links | `theme_customizes.footer_repeater` `[{icon,link}]` | A: `getStoreInfo.social_media{platform:{link,icon}}` (`:5888-5924`); C: `extra-url` (vendor constants, D7) | **YES** — `social{facebook,instagram,…}` (reuse `extractSocialMediaLinks`; retire `extra-url`) |
| Legal / info pages | `pages` table (`page_slug`: terms-condition, privacy-policy, faq, about, contact-us, track-order, blog, collections, product-list; `pageDefaultData:942-972`) | C: – (`extra-url` gives slug-less `url('terms')`) | **YES** — `pages[{slug,title,url}]` built with the store slug |
| **Home layout & navigation** | | | |
| Mobile home sections (legacy dialect) | `app_settings(page_name='main').theme_json_api` → fallback `themes/{theme}/theme_json/homepage.json` | C: `landingpage.them_json` | **YES (as-is)** — keep, but version it; rename key to `home_json` behind a compat alias |
| Web home sections (new dialect, status toggles, titles, repeaters) | `theme_customizes.{slider_*,category_*,logos_*,bestseller_product_*,top_category_*,featured_product_*,more_offer_*,article_*,testimonial_*}` | – | LATER — richer than the mobile JSON (on/off per section, button texts); candidate to replace legacy `homepage.json` |
| Section order | `theme_customize_orders.orders` | – | LATER (shape UNKNOWN, no consumer) |
| Product banner / order-complete / loyalty copy | `app_settings` pages `product_banner`, `order_complete`, `loyality_program` | C: `product_banner`, `loyality-program-json` | LATER — fold into config `screens{}` |
| Navigation menu tree | `menus/menu_items/custom_links`; header menu id in `theme_customizes.menu_bar_menu`, footer menus in `footer_menu_repeater` | C: `navigation` = categories only (D8) | **YES** — `navigation.header[]`, `navigation.footer[]` via `getNavMenu()` with app-relative targets `{type,id,slug,url}` |
| **Feature flags** | | | |
| Loyalty program | `settings.loyality_program_enabled` | C: `landingpage.loyality_section` | **YES** — `features.loyalty` |
| COD / bank transfer | `settings.is_cod_enabled,is_bank_transfer_enabled,+info/images` | C: `payment-list` | **YES** — `features.payments[]` (or keep `payment-list`) |
| Sign-up allowed / email verification / checkout login required / order notes | `settings.SIGNUP,email_verification,is_checkout_login_required,additional_notes` | – | **YES** — `features.signup, features.email_verification, features.guest_checkout, features.order_notes` |
| Stock management thresholds | `settings.stock_management,low_stock_threshold,out_of_stock_threshold` | – | LATER |
| PWA enabled | `stores.enable_pwa_store` | – | NO |
| Module entitlements (reviews, wishlist, compare, wholesale, auction, digital, bundles, coupons list, quick checkout, product badges, etc.) | `plans.modules` CSV of the owner (`module_is_active`) | – (A: `indexAllPlan` gives limits only) | **YES** — `features.modules[]` = `explode(',', $plan->modules)` ∩ enabled packages, computed server-side for `{slug}` (same walk as `helper.php:1296-1312`) |
| Plan limits / expiry | `plans.max_*`, `users.plan_expire_date` | A: `indexAllPlan` | NO (merchant concern) |
| **Analytics / SEO** | | | |
| Google Analytics id | `settings.google_analytic` | – (dead on web, D10) | LATER — `analytics.ga_id` once merchants actually use it |
| Facebook pixel id | `settings.fbpixel_code`; per-platform `pixel_fields` | – | LATER — `analytics.pixels[{platform,id}]` |
| Meta title/description/image | `settings.metakeyword,metadesc,metaimage` | – | LATER — `seo{}` for share cards |
| **Server-only (never expose)** | | | |
| FCM server key / enabled | `settings.fcm_Key,firebase_enabled` | – | **NO** — secret |
| Mail, Twilio, WhatsApp, ChatGPT, S3/Wasabi creds | `settings.MAIL_*,twilio_*,whatsapp_*,chatgpt_key,s3_*,wasabi_*` | – | **NO** — secret |
| Duo 2FA keys | `stores.duo_*` | – | **NO** |

### 13.1 Proposed shape (INFERRED proposal, not in the repo)
```json
{ "version": 1, "store": {"id":2,"slug":"demo","name":"…","email":"…"},
  "urls": {"api":"https://host/api/demo","assets":"https://host/","payment":"https://host","storefront":"https://host/demo/home"},
  "theme": {"id":"greentic","colors":{"primary":"#…","primary_dark":"#…","primary_light":"#…","accent":"#…","accent_dark":"#…","accent_light":"#…","bg_light":"#…","border":"#…","black":"#…","white":"#…"},"font_family":"Poppins"},
  "brand": {"logo":"…png","icon":"…png","app_name":"…","short_name":"…","theme_color":"#…","background_color":"#…"},
  "locale": {"default_language":"ar","rtl":true,"languages":[{"code":"ar","name":"Arabic","rtl":true},…],"timezone":"Asia/Damascus"},
  "currency": {"code":"SYP","name":"Syrian Pound","symbol":"ل.س","format":{"position":"post","decimals":0,"decimal_sep":".","thousand_sep":",","space":true}},
  "contact": {"email":"…","phone":"…","address":{"line":"…","city":"…","state":"…","zip":"…","country":"…"}},
  "social": {"facebook":"https://…","instagram":"https://…","whatsapp":"https://wa.me/…"},
  "pages": [{"slug":"terms-condition","title":"Terms","url":"https://host/demo/terms-condition"},…],
  "navigation": {"header":[{"id":1,"title":"…","type":"category","target_id":16,"url":"…","children":[]}],"footer":[…]},
  "features": {"loyalty":true,"signup":true,"email_verification":false,"guest_checkout":true,"order_notes":false,"payments":["cod","bank_transfer"],"modules":["ProductReview","RecentlyViewedProducts",…]},
  "home": { "<legacy them_json or new sections>" } }
```
Source functions already available to assemble it server-side: `getStore`, `getThemeSetting`, `StoreThemeCustomizer`, `Store::pwa_store`, `Utility::languages`, `getAdminAllSetting`, `getNavMenu`, `extractSocialMediaLinks` (private — would need lifting), `buildStoreUrlLikeWeb` (private), `module_is_active`'s plan walk, `Setting::paymentList`.

---

## 14. Open questions

1. **Pre-auth bootstrap policy.** Should a `MerchantRuntimeConfig` be public (like `base_url`) or token-gated (like everything else)? Given D1 (no login route) a token-gated config is unreachable for a returning user. The prior audit already recommended leaving `base_url` public and "strip[ping] it to the two URL strings" (`docs/discovery/02-SYSTEM-ARCHITECTURE.md:1604-1609`).
2. **Which logo wins** — `theme_customizes.header_logo/header_favicon` (storefront + PWA) or `settings.theme_logo/theme_favicon` (admin Store Settings)? Both are merchant-editable today (D11).
3. **Which home dialect** should the app consume long-term: the legacy `app_settings.theme_json_api` (what `landingpage` serves, edited in "Mobile Screen Content") or the new per-page `theme_customizes` sections (what the web shows)? They are edited in different admin screens and can diverge.
4. **Colour palette ownership.** `store_theme_customize.class_json` is only populated when the merchant uses the ThemeCustomizer module (plan-gated `PlanModuleCheck:ThemeCustomizer`). For stores without it, should the config return the theme CSS defaults (extractable by `getThemeColors`) or nothing?
5. **Was `{slug}/login` removal in `f33e8525` intentional?** (Sibling audits raise the same question; no doc/test references it.)
6. **`theme_customize_orders.orders` shape** — blade `theme_customize.order` not read; is it a JSON array of section keys? UNKNOWN.
7. **Timezone/locale for API responses** — no locale-setting middleware was found on `{slug}` routes; are messages meant to follow `store.default_language`? UNKNOWN.
8. **`currency_rates` schema** — the draft migration infers types from `$fillable`; the real DDL must come from the production dump (`_gate_f_pending` note). Until then any `currency.rates` field in the config is speculative.
9. **Vendor doc vs. reality** — `theme.json` documents `/logOut` and `/login`; routes have `logout` and no login. Is the Api module's doc page used by merchants, i.e. does it need correcting?

---

## Appendix A — Files read (index)
`routes/api.php` (:46-135, :178-291, :325, :408), `bootstrap/app.php:9-12`, `app/Providers/RouteServiceProvider.php:61-63`, `app/Http/Middleware/CustomAuth.php`, `app/Http/Middleware/PlanModuleCheck.php`, `app/Traits/ApiResponser.php`, `app/Http/Controllers/Api/ApiController.php` (:1-80, 4443-4463, 4881-4961, 5582-5610, 6323-6347, 6381-6445), `app/Http/Controllers/Api/DashboardController.php` (:613-650, 5788-6030, 6248-6300, 6415-6475, 6695-6960, 7054-7170), `app/Http/Controllers/Api/AuthController.php:137-211`, `app/Http/Controllers/ThemeCustomizeController.php`, `app/Http/Controllers/AppSettingController.php` (:1-60, 148-311, 489-720, 1067-1247), `app/Http/Controllers/SettingController.php` (:270-300, 440-480, 975-1030, 1350-1456), `app/Http/Controllers/LanguageController.php:1-130`, `app/Http/Controllers/StoreController.php` (pwaSetting), `app/Http/Controllers/CurrencyController.php`, `app/Http/Controllers/CurrencyRateController.php`, `app/Models/{Setting,AppSetting,Utility(32-248,437-484,760-780,1030-1040,1082-1102,2588-2608,3303-3322),Plan,Store,Currency,CurrencyRate,AddOnManager,Addon,ThemeCustomize,ThemeCustomizeOrder,Menu,MenuItem,PixelField,User(329-331)}.php`, `app/Helper/helper.php` (:141-209, 334-463, 477-561, 597-625, 805-833, 927-1193, 1277-1470, 1838-1885, 2361-2537, 2605-2627, 2647-2667), `app/Providers/ViewServiceProvider.php`, `config/app.php`, `config/theme.php`, `config/tenancy.php`, `database/migrations/*` (settings, app_settings, plans ×3, stores, currency ×2, add_on_managers, user_active_modules, addons, theme_customizes, theme_customize_orders, menus, menu_items, custom_links, pixel_fields, `_gate_f_pending/0006_draft…`), `themes/*` (tree, `greentic/theme_json/{pages,home,header,footer,homepage}.json`, `greentic/default_data/settings.php`, `greentic/views/front_end/layouts/app.blade.php`, partison header/footer key usage), `theme_json/{homepage,header,product-banner,loyality_program}.json`, `packages/workdo/ThemeCustomizer/**`, `packages/workdo/LandingPage/{module.json,src/Entities/{Pixel,LandingPageSetting}.php,src/Routes/*,src/database/migrations/2023_06_05…}`, `packages/workdo/Api/**` (`json/api_setting.json`, `documentation/theme.json` index + :111-135, :879-975, routes), `resources/lang/` listing + `language.json`, `docs/discovery/{00,02,03}*.md` (grep), sibling outputs `api_surface_auth.md:16`, `customers_auth.md:12`.
