# Build-time versus runtime configuration

Status: **IMPLEMENTED** for the build-time side (manifest → generator) and for the runtime document the app bundles; the live runtime sync of most items depends on Store Syria endpoints that do not exist yet (`docs/integration/API-CONTRACT-MATRIX.md`, `BACKEND-GAP-REGISTER.md`) and is **AWAITING_STORE_SYRIA**. Owner directive: D-023.

## The rule

* **Build-time** values are baked into the binary or the native project: they change only by generating a **new source export from the updated merchant settings and rebuilding**. The generator applies them; nobody edits generated files.
* **Runtime** values are data the installed app reads from its store backend (or from the bundled runtime document until the backend answers). They change without a rebuild.
* Where a value has both a baked default and a live source ("Both"), the baked default is what the app shows on first launch, offline, or when the backend is unreachable; the live value wins once received.

## Classification

| Merchant-specific item | Class | Source of truth | How it reaches the app |
|---|---|---|---|
| Android application id, iOS bundle id | Build | `android.application_id`, `ios.bundle_id` | `android/merchant.properties`, `Merchant.xcconfig`, defines |
| Launcher name (home-screen label) | Build | `app.name`, `ios.display_name` | strings.xml, `CFBundleDisplayName` |
| App name inside the app, description, slogan | Both | `app.*` + `runtime.store.display_name(s)` | define at build, live from published branding |
| Store identity (`STORE_KEY`) | Build | `store.key` | define + runtime document; opaque and stable (never slug or numeric id) |
| API base URL | Build | `api.base_url` | define; changing it is a new export |
| Public client configuration (Google server client id, Facebook app id/token, Maps keys) | Build | `sign_in.*`, `*.maps_api_key` | defines, Android strings/placeholders, iOS plist |
| Firebase Android/iOS files and client ids | Build | `firebase.*` (merchant's own files) | copied, and the `FIREBASE_*` defines derived from them |
| Push topic, notification channel, accent colour | Build | `notifications.*` | defines, `merchant.properties`, strings/colours |
| Sign in with Apple, Facebook SDK switches, tracking prompt | Build | `sign_in.apple`, `sign_in.facebook.*`, `ios.tracking_usage_description` | entitlement, Info.plist, Android meta-data, and the defines `APPLE_SIGN_IN_ENABLED`, `META_TRACKING_ENABLED`, `ATT_REQUEST_ENABLED` that gate the buttons, the Meta SDK and the ATT prompt in the app |
| Deep links, universal/app links, URL scheme, verified hosts | Build | `links.*` | manifest filters, associated domains, plist |
| Permissions and entitlements | Build | `android.permission_groups`, `ios.push_environment`, capability flags | manifest block, entitlements |
| Logos, launcher icons, notification icon, splash, app-icon set | Build | `branding.assets.*` | files copied over the neutral art |
| Launch colour | Build | `branding.launch_background` | Android `colors.xml`, iOS `LaunchScreen.storyboard`, define `LAUNCH_BACKGROUND` (first Flutter frame) |
| Version name and build number | Build | `app.version`, `app.build_number` | pubspec `version:` |
| Publishing identity (upload key alias/fingerprint, Apple team, profile name) and the **references** to signing secrets | Build, **never a secret** | `publishing` | validated, `white_label/publishing.json`, team id into `Merchant.xcconfig`; the secrets themselves stay in the merchant's CI/secret store |
| Vendor portal link, health news feed | Build | `integrations.*` | defines |
| Languages and currencies | Both | `runtime.locales`, `runtime.currencies` | bundled baseline; live update |
| Contact data and social links | Both | `runtime.contact`, `runtime.social_links` | bundled baseline; live update |
| Feature switches (wallet, loyalty, chat, health tools, …) | Both | `runtime.features` | bundled defaults (`FeatureCapabilities`); live override |
| Theme colours, typography, theme mode | Both | `runtime.branding` + the dynamic theme engine | bundled default; server-driven theme revisions |
| Home page sections, navigation, banners | Runtime | store backend (dynamic theme / section schema) | `features/dynamic_theme` sync |
| Catalogue, prices, stock, orders, wallet, loyalty, support | Runtime | store backend | API |
| OTP provider configuration, authentication policies (OTP required, social allowed, password rules) | Runtime (backend-owned) | store backend configuration | API; the app only needs the Firebase project at build time if Firebase phone auth is used |
| Payment gateway keys, SMS keys, Firebase Admin credentials, backend API secrets | **Never in the app or in an export** | the backend / the merchant's secret store | server-side only |

## What this means for the producer

* The dashboard must tell the merchant, per field, whether a change needs a **new export and a new app release** (Build) or **applies to installed apps** (Runtime), and for "Both" fields that the live value takes over after the first sync.
* A Build change creates a new manifest revision and a new export; the previous export stays downloadable and reproducible by its hashes.
* A Runtime-only change never creates an export.

## Honest status of the runtime side

* **Build-time side: IMPLEMENTED and TESTED on Linux** (manifest → generator → files and defines). Not built on Android or iOS here.
* **The bundled runtime document is read by the app since Session 4 (P3-1, P3-2).** `di.init()` resolves it, installs the merchant's chrome palette (`BrandColors.apply`) and its presentation (`MerchantScope.install`), and narrows the language catalogue to the merchant's own languages. What consumes it today: the task-switcher title, the home header, the coupon card, the about page (name, contact rows, social accounts), the licence notices, the referral share text, the social sign-in headline, the language picker, the price formatter's fallback, the light and dark themes, the launch surfaces, the health reminder channel, and the wallet/loyalty/referral entries (which need the shop flag **and** the capability, D-032). Wherever the document is silent the build-time template values stay, so a development build behaves as before. What still does not read it: logo URLs, fonts, `MaterialApp.darkTheme`/`themeMode`, and the legacy-merge path (`mergeLegacyShopConfig`, CFG-3) which remains uncalled (OI-049).
* Earlier status, kept for the trail: **No screen, theme, menu or formatter reads it yet.** Today the app still reads the legacy backend configuration (`ConfigModel`, mapped by `LegacyConfigAdapter`), and the in-app theme chrome is the template's default palette (`BrandColors`, `lib/theme/`), not a per-merchant seed. Wiring the runtime document into theme tokens, locales, currencies, contact data and feature gating is the next increment (backlog Phase 3); until then the "Both" and "Runtime" rows above describe the **target** contract, and the manifest already carries and validates the values.
* Server-driven home sections and the dynamic theme (`lib/features/dynamic_theme`) are the existing runtime mechanism for layout and published styling; they depend on the backend serving the schema (`AWAITING_STORE_SYRIA` for Store Syria).
* No live sync endpoint of Store Syria is assumed or called anywhere (`docs/integration/API-CONTRACT-MATRIX.md`).

## Field by field, as the code does it today (Session 9, VERIFIED from the sources named)

The table above is the *contract*. This section is the **current implementation**, written for the Store Syria App Studio: for every manifest field, which artefact it lands in and therefore what a change costs. Four classes are used:

| Class | Meaning | Cost of a change |
|---|---|---|
| `DEFINE` | a key of `white_label/merchant.defines.json`, compiled into the binary | regenerate + rebuild |
| `NATIVE` | an Android/iOS project file (manifest, plist, Gradle properties, xcconfig, entitlement, resource) | regenerate + rebuild |
| `DOC` | the bundled runtime document `assets/config/merchant.json` | regenerate + rebuild (no code change) |
| `SERVER` | the installed app can pick it up with no new build | none |

**The honest headline: no manifest field is `SERVER` today.** `resolveMerchantConfig` builds the resolver with exactly one source — the bundled asset named by `MERCHANT_CONFIG_ASSET` — and there is no remote source and no cache (`lib/core/config/merchant_config_bootstrap.dart`, `merchant_config_source.dart`: "A Store Syria remote source will be a third implementation … intentionally absent now"). So the whole `runtime.*` subtree is `DOC`: a locale, a currency, a contact row, a feature flag or a brand colour needs a new export and a new release. The only genuinely server-driven data in the app are the legacy shop configuration (`GET /api/v1/config`) and the dynamic-theme engine (`/api/v1/theme/*`) — neither is fed by the manifest, and the bridge between them (`mergeLegacyShopConfig`, CFG-3) is still called by nothing but its tests (OI-049).

| Manifest field | Class | Where it lands |
|---|---|---|
| `meta.id`, `meta.revision` | export metadata | `merchant.manifest.json`, `merchant-export.json`, `BUILD-INSTRUCTIONS.md`. The binary never sees them |
| `store.key` | `DEFINE` + `DOC` | `STORE_KEY`; `runtime.store.key` (the generator refuses a document whose key differs; the app refuses a document for another store at start-up) |
| `app.name` | `DEFINE` + `NATIVE` | `APP_NAME`; Android `strings.xml app_name`; iOS `APP_DISPLAY_NAME` → `CFBundleDisplayName` **and `CFBundleName`** (Session 9); `FacebookDisplayName` |
| `app.slogan` | `DEFINE` | `APP_SLOGAN` → `AppConstants.slogan`. **Nothing in `lib/` draws it today** |
| `app.description` | — | **reaches nothing**: no define, no native file, not in the runtime document. A validated field with no effect |
| `app.version`, `app.build_number` | `DEFINE` (version) + project | `APP_VERSION`; both stamp `pubspec.yaml` `version: x.y.z+n`. The release gate requires define == pubspec |
| `app.launch_wordmark` | `DEFINE` | `LAUNCH_WORDMARK` (empty ⇒ `APP_NAME`) |
| `android.application_id` | `DEFINE` + `NATIVE` | `ANDROID_APPLICATION_ID`; `android/merchant.properties applicationId` → Gradle `applicationId` (re-validated there) |
| `android.maps_api_key` | `NATIVE` | `merchant.properties mapsApiKey` → manifest placeholder |
| `android.permission_groups` | `NATIVE` | the `permissions` marker block in `AndroidManifest.xml` |
| `ios.bundle_id` | `DEFINE` + `NATIVE` | `IOS_BUNDLE_ID`; `Merchant.xcconfig` → `PRODUCT_BUNDLE_IDENTIFIER` → `CFBundleIdentifier`; `ExportOptions.plist`. Shape-checked since Session 9 |
| `ios.push_environment` | `NATIVE` | `APS_ENVIRONMENT` → `Runner.entitlements`; must equal `publishing.ios.push_environment`, and an export must be `production` |
| `ios.maps_api_key` | `NATIVE` | `GMS_API_KEY` → `Info.plist GMSApiKey` |
| `ios.display_name` | `NATIVE` | `APP_DISPLAY_NAME` (falls back to `app.name`) |
| `ios.tracking_usage_description` | `NATIVE` + `DEFINE` (derived) | `NSUserTrackingUsageDescription`; `ATT_REQUEST_ENABLED` is "the string is non-empty" — there is no separate boolean |
| `ios.usage_descriptions.<slot>` | `NATIVE` | `Info.plist` purpose strings, per-locale `InfoPlist.strings`, `CFBundleLocalizations`, and the pbxproj file references |
| `api.base_url` | `DEFINE` + `DOC` | `API_BASE_URL`; `runtime.api.base_url` (the two must agree). **No runtime path can repoint the API host** |
| `links.url_scheme` | `DEFINE` + `NATIVE` | `URL_SCHEME`; Android intent-filter; iOS `CFBundleURLSchemes` + `LSApplicationQueriesSchemes` |
| `links.deep_link_hosts` | `NATIVE` (all) + `DEFINE` (**first only**) | one `autoVerify` intent-filter per host; one `applinks:<host>` per host; `DEEP_LINK_HOST` carries `hosts.first` |
| `links.path_prefixes` | `NATIVE` | `<data android:pathPrefix>` inside every host's filter; ignored without a host |
| `firebase.android_client_file`, `firebase.ios_client_file` | `NATIVE` + 9 derived `DEFINE`s | copied verbatim; `FIREBASE_*` parsed out of them by matching the registration whose id equals the application id / bundle id. `FIREBASE_ANDROID_CLIENT_ID` is always written empty — an asymmetry with the iOS one |
| `sign_in.google.server_client_id` | `DEFINE` + `NATIVE` (iOS) | `GOOGLE_SERVER_CLIENT_ID`; `GIDServerClientID` when non-empty |
| `sign_in.facebook.app_id`, `.client_token` | `NATIVE` | Android `strings.xml`; iOS `FacebookAppID` / `FacebookClientToken` + the `fb<id>` scheme and query schemes |
| `sign_in.facebook.auto_init`, `.auto_log_app_events`, `.advertiser_id_collection` | `NATIVE` (+ two `DEFINE`s) | Android meta-data via `merchant.properties`; iOS `Facebook*Enabled`; `META_TRACKING_ENABLED`, `META_ADVERTISER_ID_ENABLED` |
| `sign_in.apple.enabled` | `DEFINE` + `NATIVE` | `APPLE_SIGN_IN_ENABLED`; the `com.apple.developer.applesignin` entitlement |
| `notifications.broadcast_topic` | `DEFINE` | `PUSH_TOPIC` |
| `notifications.default_channel.id` | `DEFINE` + `NATIVE` | `NOTIFICATION_CHANNEL_ID`; `merchant.properties fcmChannelId` → manifest placeholder |
| `notifications.default_channel.name` | `DEFINE` | `NOTIFICATION_CHANNEL_NAME` (there is no channel-name string resource) |
| `notifications.accent_color` | `NATIVE` | `colors.xml notification_color` |
| `branding.launch_background` | `DEFINE` + `NATIVE` (both platforms) | `LAUNCH_BACKGROUND`; Android `colors.xml`; the iOS `LaunchScreen.storyboard` element itself (a storyboard cannot read a build variable) |
| `branding.adaptive_icon_background` | `NATIVE` | `colors.xml ic_launcher_background`; **empty takes the removal branch** (the adaptive XMLs, the five foregrounds and `android:roundIcon` leave the export, D-035) |
| `branding.assets.*` (12 slots) | `NATIVE` / bundled asset | copied unchanged after structure, size and alpha checks; none is a define and none is in the runtime document |
| `publishing.*` | validated + `NATIVE` (team id) | `white_label/publishing.json`; the Apple team id into `Merchant.xcconfig`. **References** to signing secrets only — never a secret |
| `runtime.*` (locales, currencies, contact, social links, features, branding, typography, theme mode) | `DOC` | `assets/config/merchant.json`, read at start-up. **Not `SERVER` today** |

### What this means for the App Studio

1. **Every field above costs an export and a store release.** A dashboard that promises "change your colours live" would be promising something this app cannot do yet; the honest wording is "changes apply to your next app update".
2. **Two fields are inert.** `app.description` reaches nothing at all, and `app.slogan` ships in the binary but no screen draws it. Keep accepting them (removing a manifest field is a schema break), but do not advertise them as visible, and do not let a merchant pay for a release that only changes those two (OI-063).
3. **One field is a trap worth surfacing in the UI:** only the **first** deep-link host reaches `DEEP_LINK_HOST`; the others are native-only. Anything the Dart code does with "the" deep-link host sees the first one.
4. **The runtime document is the seam to extend.** When Store Syria is ready to serve configuration, the third source goes next to the bundled one (`MerchantConfigSource`), and the `DOC` rows above become `SERVER` without touching any of the `DEFINE`/`NATIVE` rows. That is the one architectural promise this table makes.
