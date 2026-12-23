# Merchant variables inventory

Status: written 2026-10-21 for the final owner directive (D-023), item 3 ("everything merchant-specific is configurable"). It lists every merchant-specific thing the directive names plus the ones found in the source analysis, where it is configured now, and what is still not. Public-safe: it names mechanisms and keys, never a former merchant's values (those appear only as `[legacy:<id>]` aliases elsewhere).

Legend: **CONFIGURED** = manifest key → generator → file/define, tested on Linux (not built on Android/iOS); **CARRIED** = the manifest holds and validates it, nothing in the app consumes it yet; **TEMPLATE DEFAULT** = neutral, project-owned default that every merchant gets until the consumer is wired; **GAP** = still not merchant-configurable; **SERVER** = lives in the store backend, not in the app.

| # | Item | Status | Where / how | Evidence |
|---|---|---|---|---|
| 1 | App name, slogan | CONFIGURED | `app.name`, `app.slogan` → `APP_NAME`, Android `app_name`, iOS display name | `android_transform_test`, `ios_transform_test` |
| 2 | App description | CARRIED | `app.description` is recorded and validated; no native file or screen shows it (the store listing text is the merchant's) | `manifest_test` |
| 3 | Android application id | CONFIGURED | `android.application_id` → `android/merchant.properties` → Gradle | `android_transform_test`, `tool/test_merchant_properties_block.sh` |
| 4 | iOS bundle id | CONFIGURED | `ios.bundle_id` → `Merchant.xcconfig` | `ios_transform_test` |
| 5 | Store identity | CONFIGURED | `store.key` → `STORE_KEY` + runtime document (opaque, stable) | `build_plan_test` |
| 6 | Logos, launch mark, launcher icons, notification icon, app-icon set | CONFIGURED | `branding.assets.*` (8 required slots) → exact-size PNG copies; `launch_mark` is a validated SVG | `assets_transform_test`, `png_info_test`, `svg_info_test` |
| 7 | Splash (native) and launch colour | CONFIGURED | `splash_android`, `splash_ios`, `branding.launch_background` → Android `colors.xml`, iOS `LaunchScreen.storyboard` colour, and the `LAUNCH_BACKGROUND` define for the first Flutter frame (all three must agree; the template default is `#1A237E`) | `assets_transform_test`, `android_transform_test`, `ios_transform_test`, `launch_colors_test` |
| 8 | Splash (Dart wordmark) | CONFIGURED | `app.launch_wordmark` → `LAUNCH_WORDMARK` | `launch_wordmark_test` |
| 9 | Theme colours and typography (in-app chrome) | **GAP** / TEMPLATE DEFAULT | the chrome uses the template palette (`lib/theme/custom_theme_colors.dart`, a fixed design direction, not a merchant's identity) and the bundled OFL font; `runtime.branding` is CARRIED, not applied to `ThemeData`. Server-published theme tokens win inside server-driven sections | OI (theme tokens), backlog Phase 3 |
| 10 | Dynamic theme configuration | SERVER | `lib/features/dynamic_theme` (schema → revision sync → section renderers); preserved untouched | existing dynamic-theme tests (`grep -rl dynamic_theme test`) |
| 11 | Navigation, home sections, banners | SERVER | server-driven home | as above |
| 12 | Enabled features | CARRIED | `runtime.features` validated; `FeatureCapabilities` register exists (default all on); UI gating not wired | `feature_capabilities_test` |
| 13 | Firebase Android/iOS files and client ids | CONFIGURED | `firebase.*` (the merchant's own files) → copied; `FIREBASE_*` defines derived from them; the pair is cross-checked | `build_plan_test`, `merchant_build_check_test` |
| 14 | Google sign-in | CONFIGURED | `sign_in.google.server_client_id`; iOS client id and reversed scheme derived from the iOS Firebase file | `ios_transform_test` |
| 15 | Facebook sign-in and Meta SDK privacy switches | CONFIGURED | `sign_in.facebook.*` → Android strings/meta-data, iOS Info.plist | `android_transform_test`, `ios_transform_test` |
| 16 | Sign in with Apple | CONFIGURED | `sign_in.apple.enabled` → entitlement and the `APPLE_SIGN_IN_ENABLED` define (the button is shown only with the define, the backend flag and iOS); Google/Facebook sign-in without it draws the warning `apple_sign_in_recommended` | `ios_transform_test`, `build_plan_test`, `social_login_gates_test` |
| 17 | Push topic, channel id/name, accent colour | CONFIGURED | `notifications.*` | `app_build_config_test`, `android_transform_test` |
| 18 | OTP provider and authentication policies | SERVER | the backend decides providers and rules; the app needs a Firebase project only for Firebase phone auth (explicit unconfigured state otherwise) | `docs/architecture/FIREBASE-AND-OTP-STRATEGY.md` |
| 19 | API base URL | CONFIGURED | `api.base_url` → `API_BASE_URL`; endpoint paths stay the pinned legacy catalogue until an adapter is verified | `legacy_endpoint_catalogue_test` |
| 20 | Maps API keys | CONFIGURED | `android.maps_api_key`, `ios.maps_api_key` (client keys restricted by package and certificate) | `android_transform_test`, `ios_transform_test` |
| 21 | Deep links, universal/app links, URL scheme | CONFIGURED | `links.*` → verified HTTPS intent filters, associated domains, URL types | `android_transform_test`, `ios_transform_test` |
| 22 | Store domain and verified hosts | CONFIGURED in the app | `links.deep_link_hosts`; the store's web host must serve the matching `assetlinks.json` / `apple-app-site-association` (outside this repository) | — |
| 23 | Languages and currencies | CARRIED | `runtime.locales`, `runtime.currencies` validated; the shipped catalogues are neutral (ar, en, bn, es, hi) | `template_language_test` |
| 24 | Contact data and social links | CARRIED | `runtime.contact`, `runtime.social_links` validated; no value is shipped in the template | `merchant_runtime_config_test` |
| 25 | Android permissions | CONFIGURED | `android.permission_groups` → manifest block | `android_transform_test` |
| 26 | iOS entitlements and push environment | CONFIGURED | `ios.push_environment`, capabilities above | `ios_transform_test` |
| 27 | iOS permission purpose strings (camera, photos, location) | **GAP** | generic English text in the template `Info.plist`; not merchant-configurable or localised; `ios.tracking_usage_description` is configurable | backlog |
| 28 | Version and build number | CONFIGURED | `app.version`, `app.build_number` → pubspec | `generator_test` |
| 29 | Publishing identity (upload-key alias/fingerprint, Apple team, profile name) | CONFIGURED | `publishing` → `white_label/publishing.json`, `Merchant.xcconfig`, `ios/ExportOptions.plist`; secrets are references only | `publishing_identity_test`, `ios_transform_test` |
| 30 | Signing keys, certificates, profiles, passwords | never in an export | the merchant's secret store / CI | `forbidden_file_in_export` check |
| 31 | Vendor portal link, health news feed | CONFIGURED | `integrations.*`; empty = feature hidden / off. The vendor app's package and scheme are also declared for `canLaunchUrl` (Android `<queries>`, iOS `LSApplicationQueriesSchemes`) | `vendor_portal_test`, `news_provider_test`, `android_transform_test`, `ios_transform_test` |
| 31a | App Tracking Transparency prompt, Meta event logging | CONFIGURED | `ios.tracking_usage_description` (non-empty → `ATT_REQUEST_ENABLED`) and `sign_in.facebook.auto_log_app_events` (→ `META_TRACKING_ENABLED`); both default off, the app asks / logs only when the define is `true` | `build_plan_test`, `tracking_startup_test`, `meta_tracking_gate_test` |
| 31b | Launch mark (in-app launch animation, Home header) | CONFIGURED | `branding.assets.launch_mark` (inert SVG) → `assets/launch/butterfly_mono_white.svg` | `svg_info_test`, `assets_transform_test` |
| 32 | Onboarding images | CONFIGURED (optional) | `onboarding_1..3`; omitted = neutral art | `assets_transform_test` |
| 33 | Onboarding and screen wording | TEMPLATE DEFAULT | neutral generic strings in the language catalogues; per-merchant wording is not configurable | `template_language_test` |
| 34 | Legal documents (privacy, terms, about) | SERVER | the former texts were removed from the catalogues; the app reads them from the backend configuration | — |
| 35 | Other in-app images, payment/social marks | TEMPLATE DEFAULT | shared project-owned or third-party marks with recorded provenance | `docs/legal/ASSET-PROVENANCE.md` |
| 36 | Fonts | TEMPLATE DEFAULT | bundled OFL families; per-merchant typography is part of item 9 | `licensing_guard_test` |
| 37 | Payment gateway keys, SMS/OTP keys, Firebase Admin credentials, backend API secrets | SERVER, never in the app or an export | — | manifest secret scan |

## What this means

All build-time identity is configurable from the manifest and proven isolated between two merchants. Three families remain: **(9) in-app theme tokens and typography**, **(27) iOS purpose strings** and the **consumption of the runtime document (items 2, 12, 23, 24)**. They are recorded as open items and backlog Phase 3; none of them carries a former merchant's identity, so none can leak one.
