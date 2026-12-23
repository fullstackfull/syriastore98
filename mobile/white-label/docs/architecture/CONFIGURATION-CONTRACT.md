# Configuration Contract

Status: **IMPLEMENTED (foundation) / PROPOSED (wire format)** — code in `lib/core/config/`, tests in `test/core/config/`.
Applies to app-unlock from commit `2b8bc09` ("feat(config): white-label configuration foundation").

The app distinguishes three configuration categories. Mixing them is the root of most white-label bugs (a bundle id that "changes at runtime", a payment secret that "ships in the APK"), so the boundary is enforced by where a value is allowed to live.

| Category | Set when | Carried by | Examples | Can Store Syria change it later? |
|---|---|---|---|---|
| **A. Build-time** | source generation / `flutter build` | `--dart-define` (+ native files written by the pipeline) → `BuildDefines`, `AppBuildConfig`, `PlatformConfiguration` | Android `applicationId`, iOS bundle id, display name, icons/splash, Firebase native files, entitlements, URL schemes, deep-link hosts, version/build number, signing | Only by producing a new build |
| **B. Runtime merchant config** | published by the backend, cached on device | `MerchantRuntimeConfig` via `MerchantConfigSource` → `MerchantConfigResolver` | store key, API base URL, brand tokens, languages/currencies, contact/social links, enabled features, compatibility metadata | Yes, with validation, caching, versioning and fallback |
| **C. Server-only secrets** | never | nothing in the app | payment provider secrets, SMS/OTP credentials, Firebase Admin, OAuth client secrets, signing keys, Store Syria service credentials | Never leaves the server |

Client-safe identifiers (Firebase `apiKey`/`appId`, Google OAuth *client ids*, Facebook *app id*, restricted Maps keys) are category A: they are merchant-specific inputs to the build, not secrets.

## A. Build-time defines (`lib/core/config/app_build_config.dart`, `lib/core/firebase/firebase_build_defines.dart`)

Since D-023 **no define defaults to a merchant's value**. A default is either the synthetic template identity (`lib/core/config/template_identity.dart`: `White Label App`, `com.example.whitelabel`, `whitelabelapp`, `https://api.template.invalid`) or empty. A plain `flutter run --dart-define-from-file=white_label/dev.json` therefore starts an inert, unconfigured app (unreachable API host, Firebase unconfigured, no store); every release gate refuses the template identity (`template_identity_in_release`). A merchant build gets all values from `white_label/merchant.defines.json`, which the generator writes from the manifest (`MERCHANT-MANIFEST.md`, `SOURCE-GENERATION-AND-EXPORT.md`).

| Define | Default | Consumer | Validation (`AppBuildConfig.validate`; the `FIREBASE_*` rows are enforced by the release gate `tool/validate_build_config.dart`) |
|---|---|---|---|
| `MERCHANT_CONFIG_ASSET` | empty | `resolveMerchantConfig` (startup) | empty ⇒ nothing is read; must be a bundled `assets/….json` path (`assets/config/merchant.json` in an export); an unreadable, invalid or other-store document is ignored and reported (`rejected`) |
| `APP_ENV` | `development` | `AppEnvironment.current` → TLS bypass, verbose logging, https enforcement | unknown value ⇒ `production` (fail closed); **a release binary is always `production` whatever the define says** (D-018) |
| `APP_NAME` | template name | `AppConstants.appName` | non-empty; the template name is refused in release |
| `APP_SLOGAN` | empty | `AppConstants.slogan` | — |
| `APP_VERSION` | `1.0.0` | `X-App-Version` header, forced-update compare | `MAJOR.MINOR.PATCH`; must equal the `pubspec.yaml` version (found relative to the tool; `--release`/`--strict` fail with `pubspec_version_unreadable` when unreadable). The build number is **not** a define: it is the `+n` of the pubspec version |
| `API_BASE_URL` | `https://api.template.invalid` | `DioClient` | absolute URL; `https` in production; no path; `.invalid`/local/private hosts refused in release |
| `GOOGLE_SERVER_CLIENT_ID` | empty | Google Sign-In | `*.apps.googleusercontent.com` when set |
| `PUSH_TOPIC` | empty (no broadcast topic) | FCM topic subscription | FCM topic grammar when set |
| `STORE_KEY` | empty | `AppBuildConfig.storeKey`, fallback for `MerchantRuntimeConfig` | warning `store_key_missing` in production; error `store_key_required` under `--strict` |
| `ANDROID_APPLICATION_ID`, `IOS_BUNDLE_ID` | `com.example.whitelabel` | `PlatformConfiguration` | grammar checks; template and `com.example` placeholders refused in release |
| `FIREBASE_PROJECT_ID` | empty = **Firebase unconfigured** | `PlatformConfiguration` | Firebase project-id grammar; equal to the project in both client files |
| `FIREBASE_MESSAGING_SENDER_ID`, `FIREBASE_ANDROID_APP_ID`, `FIREBASE_ANDROID_API_KEY`, `FIREBASE_IOS_APP_ID`, `FIREBASE_IOS_API_KEY` | empty | `lib/firebase_options.dart` (define-only; no options when incomplete) | **required in a release** (`firebase_define_required`); each equal to the value in the platform's client file |
| `FIREBASE_STORAGE_BUCKET`, `FIREBASE_ANDROID_CLIENT_ID`, `FIREBASE_IOS_CLIENT_ID` | empty | `lib/firebase_options.dart` | optional; compared with the files when given; empty means "none" |
| `DEEP_LINK_HOST` | empty | `PlatformConfiguration` | host name when set |
| `URL_SCHEME` | `whitelabelapp` | `PlatformConfiguration` | scheme grammar; the template scheme is refused in release |
| `NOTIFICATION_CHANNEL_ID`, `NOTIFICATION_CHANNEL_NAME` | `default_channel`, `Notifications` | local-notification channel | — |
| `LAUNCH_WORDMARK` | empty = `APP_NAME` | launch transition | — |
| `LAUNCH_BACKGROUND` | `#1A237E` (the template's own colour) | the first Flutter frame and the launch overlay (`LaunchColors`); equals Android `colors.xml` `launch_background` and the iOS storyboard colour | exactly `#RRGGBB` (`#` optional); anything else falls back to the default and is `launch_background_invalid` (an error in a release) |
| `APPLE_SIGN_IN_ENABLED`, `ATT_REQUEST_ENABLED`, `META_TRACKING_ENABLED` | `false` | `CapabilityGates`: the Apple button (also needs the backend flag and iOS), the App Tracking Transparency prompt, Meta event logging | `true`/`false` (also `1/0`, `yes/no`, `on/off`, any case); anything else is read as `false` and is `bool_define_invalid` (an error in a release). The Google button needs a non-empty `GOOGLE_SERVER_CLIENT_ID` and the backend flag |
| `VENDOR_PORTAL_URL`, `VENDOR_APP_ANDROID_PACKAGE`, `VENDOR_APP_SCHEME` | empty (feature hidden) | "become a merchant" entry | — |
| `PDF_PREVIEW_ENGINE` | `syncfusion` | `PdfPreview` | `syncfusion` or `native`; `pdf_preview_engine_invalid` otherwise |

The release gate (`--firebase-android` / `--firebase-ios`, both required by `--strict`) compares every `FIREBASE_*` define with the files (`firebase_defines_differ_from_files`), and with `--denylist` (default: the template's hashed list) refuses any define, Firebase file or publishing identity that carries an identifier of a former merchant (`legacy_identity_present`, by entry id only).

**Contract with the native layer (`TEMPLATE-CONTRACT.md`):** the generator writes `applicationId`, `PRODUCT_BUNDLE_IDENTIFIER`, `google-services.json`, `GoogleService-Info.plist`, intent-filter hosts and `CFBundleURLSchemes` from the same manifest that produces these defines, so they cannot disagree; `PlatformConfiguration.validate()` still catches malformed values and leftover template placeholders (`YOUR_DOMAIN_HERE`, `YOUR_MAP_KEY_HERE`, `1234567890`, `com.example`).

## B. Runtime merchant configuration (`lib/core/config/merchant_runtime_config.dart`)

**Consumers (P3-1/P3-2, and the logo in BR-9):** the document is read through two objects installed once in `di.init()`, plus one widget that draws what the first of them resolves; all of them fall back to the template when the document is silent:

| Object | File | What it serves |
|---|---|---|
| `MerchantPresentation` (via `MerchantScope.current`) | `lib/core/config/merchant_presentation.dart`, `merchant_scope.dart` | the merchant's name per language, the languages it sells in (narrowed to the catalogues the app ships), its default currency and price formatting, its contact channels (with the URI each one opens), its social links (absolute https only, stable order), `logoFor(Brightness)` (`branding.dark_logo_url` on a dark surface when published, else `logo_url`, through the same `publishedUrl` rule as the social links), and `isEnabled(AppFeature)` |
| `MerchantPalette` (via `BrandColors` / `BrandGradients`) | `lib/core/config/merchant_palette.dart`, `lib/theme/` | the whole chrome palette derived from `branding`, with the contrast each role needs solved against its surface (D-031); state colours stay in `lib/theme/functional_colors.dart` |
| `MerchantLogo` (a drawer over `MerchantPresentation.logoFor`) | `lib/common/basewidget/merchant_logo.dart` | the merchant's logo at the six call sites that drew the bundled lockup; the bundled asset is the loading placeholder and the fallback for no URL, an unusable URL and a failed fetch, at the caller's own size, so the logo never leaves a hole or a broken-image box (BR-9, `docs/architecture/THEME-ENGINE.md` section 7) |

A test proves the isolation end to end: the two synthetic merchants share no identity colour and no identity value (`test/generator/merchant_runtime_consumption_test.dart`).


### Wire format, schema 1 (PROPOSED — see `white_label/example.merchant.json`)

```json
{
  "schema_version": 1,
  "store":      { "key": "st_…", "slug": "…", "display_name": "…", "display_names": { "ar": "…", "en": "…" } },
  "api":        { "base_url": "https://…", "min_app_version": "2.1.0" },
  "branding":   { "primary_color": "#RRGGBB", "secondary_color": "#RRGGBB", "logo_url": "…", "dark_logo_url": null, "theme_mode": "system|light|dark" },
  "locales":    { "default": "ar", "supported": [ { "code": "ar", "name": "…", "country": "SY", "rtl": true } ] },
  "currencies": { "default": "SYP", "supported": [ { "code": "SYP", "symbol": "ل.س", "decimals": 0, "position": "after" } ] },
  "contact":    { "email": "…", "phone": "…", "whatsapp": "…", "address": "…" },
  "social_links": { "facebook": "…" },
  "features":   { "health_tools": false },
  "revision":   "2026-10-20T00:00:00Z"
}
```

Design decisions (recorded in `docs/project/DECISIONS.md`):
- **Lenient parsing, strict validation.** `fromJson` never throws; wrong types become defaults and `validate()` reports them. A merchant publishing a bad value must not crash every shopper's app.
- **Explicit `schema_version`.** Newer than `supportedSchemaVersion` ⇒ rejected (`schema_version_unsupported`) and the resolver falls back. Additive fields are allowed within a schema version.
- **`features` only disables.** Unknown keys are reported (`feature_unknown`) and ignored; features not mentioned stay enabled (`FeatureCapabilities.all()` is the default).
- **`min_app_version`** is advisory to the resolver (`isCompatibleWith`) and feeds the existing forced-update screen later; it never silently disables the app.
- **Identity.** `store.key` is the stable identifier the app binds to. Numeric ids and slugs are mutable in Store Syria (see `docs/integration/STORE-SYRIA-SNAPSHOT.md`) and are carried only for display/deep links.

### Validation rules (`MerchantRuntimeConfig.validate`)

| Code | Severity | Rule |
|---|---|---|
| `schema_version_missing` / `schema_version_unsupported` | error | positive integer ≤ 1 |
| `store_key_missing`, `display_name_missing` | error | non-empty |
| `api_base_url_invalid` / `api_base_url_not_https` | error | absolute URL; https when `requireHttps` (production) |
| `api_base_url_trailing_slash` | error | must not end with `/` (callers append `/path`; a trailing slash yields `//`) |
| `languages_missing`, `default_language_unsupported` | error | at least one language; default is in the list (codes are compared lower-case) |
| `default_currency_unsupported` | error | default is in the list when a list exists (codes are compared upper-case) |
| `currencies_missing` | warning | app keeps shop-config currency |
| `min_app_version_invalid` | warning | `api.min_app_version` could not be read as MAJOR[.MINOR[.PATCH]]; no minimum is enforced (fails open: a typo never locks shoppers out) |
| `branding_color_invalid` | warning | colour ignored |
| `feature_unknown` | warning | key ignored |

### Resolution and fallback (`merchant_config_source.dart`)

`MerchantConfigResolver(build, sources).resolve()` tries sources in order — intended order **remote → cached → bundled** — and accepts the first candidate whose validation has no errors; otherwise it returns `MerchantRuntimeConfig.fallback(build)`, which reproduces today's single-shop behaviour from the build defines. Rejected candidates and their issues are returned for startup diagnostics. Two rules are applied by the resolver itself, not by `validate()`: a build bound to a `STORE_KEY` rejects a candidate for another store (`store_key_mismatch`, D-016; the keys are compared trimmed, a blank `STORE_KEY` means unbound), and a source that is unreadable or throws is recorded as `source_unreadable` (only the error type is reported; document text never reaches logs). Implemented sources: `JsonMerchantConfigSource` (bundled asset or any string loader) and `StaticMerchantConfigSource`. **No remote source exists** because Store Syria publishes no per-store app configuration endpoint yet (`docs/integration/BACKEND-GAP-REGISTER.md`, GAP for "app config"). Caching (ETag/revision), signature verification and refresh cadence are DEFERRED to that work.

### What still comes from the legacy shop config

`mergeLegacyShopConfig` (`lib/features/splash/domain/services/legacy_config_adapter.dart`, CFG-3, done and tested) reads that model as a `MerchantRuntimeConfig` (precedence: published merchant configuration > legacy shop configuration > build fallback; the legacy shop only fills gaps over a published one and never touches its capabilities); no application code calls it yet (only its tests), so no screen consumes the result. A key the shop did not send is no decision: `ConfigModel.fromJson` records `guestCheckOutDefaulted` / `decimalPointSettingsDefaulted` when it fills in `guest_checkout` (0) / `decimal_point_settings` (1), and the adapter ignores those fill-ins while the legacy screens still see the same values. `lib/features/splash/domain/models/config_model.dart` (`GET /api/v1/config`) remains the live source for currency, languages, payment methods, social-login toggles, maintenance/update flags, Meta tracking ids and more. `docs/discovery/evidence/architecture/config_bootstrap_contract.md` (discovery output) maps each field to A/B/C; CFG-3 mapped what `MerchantRuntimeConfig` can hold today, and extending it with the groups it cannot hold (then wiring consumers) is backlog item CFG-4.

## Firebase and signing items by category (owner decisions D-019, D-020)

| Item | Category | Notes |
|---|---|---|
| `FIREBASE_PROJECT_ID`, Android/iOS package and bundle ids | A build-time | validated against the Firebase client files |
| `google-services.json`, `GoogleService-Info.plist`, Firebase app ids / sender id / restricted API keys | A build-time, **client-public** | merchant-specific files, never shared across merchants; consistency validated (FB-3) |
| Google OAuth client ids (Sign-In) | A build-time, client-public | |
| Apple Team ID, Play upload-certificate SHA-256 fingerprint, upload key *alias* | A build-time, non-secret identifiers | publishing identity (PUB-1) |
| Upload keystore file and passwords, Apple certificates / provisioning profiles / App Store Connect API key | **C server-only / merchant-held** | never committed, never in the app; temporary isolated access during a build |
| Firebase Admin service account, FCM HTTP v1 authentication, OAuth client secrets | **C server-only** | never in a distributed app; future Store Syria storage needs encryption, tenant authorisation, restricted access, auditing |
| Display name, icon, design, content | B runtime merchant settings (and build assets) | |

Status: owner decisions approved; classification documented; **Firebase client-file validation (FB-3..FB-5) and publishing-identity validation (PUB-1) implemented and tested**; Store Syria endpoints deferred. Plain `dart run tool/validate_build_config.dart --release <defines.json>` needs none of the files; the strict merchant gate needs all three: `dart run tool/validate_build_config.dart --release --strict --firebase-android <google-services.json> --firebase-ios <GoogleService-Info.plist> --publishing <publishing.json> <defines.json>` (the CI form with the `test/fixtures/` files is in BUILD-AND-RELEASE-STRATEGY.md).

## C. Server-only

The app never holds: Paymera/Stripe/other payment secrets, SMS/OTP provider credentials, Firebase Admin SDK keys, OAuth client secrets, Apple/Google signing keys, Store Syria service tokens. If a future feature "needs" one, the answer is a backend endpoint that performs the action.

## Missing-configuration behaviour (summary)

| Situation | Behaviour |
|---|---|
| No defines at all | the inert template: neutral identity, unreachable API host, Firebase **unconfigured** (guarded flows, no crash), everything enabled; development profile (TLS bypass on) in debug/profile builds and tests, **production profile in a release binary** (D-018). A release gate refuses it. |
| `APP_ENV=production`, no `STORE_KEY` | strict TLS; warning `store_key_missing` in `validate()`; error `store_key_required` under `--strict` (a merchant build) |
| Production build with Firebase defines missing or inconsistent with the files | validation failure (`firebase_define_required`, `firebase_*`); **never a fallback to another project** |
| Merchant config missing / unreadable | resolver falls back to build defaults; `usedFallback == true` |
| Merchant config fails validation | rejected with issues; next source / fallback |
| Merchant config newer schema | rejected; fallback |
| Placeholder in platform identity | `validate()` error; CI for the build pipeline should fail on it |
