# Merchant manifest (schema 1)

Status: **IMPLEMENTED and TESTED** on the Flutter side (`tool/merchant_generator/manifest.dart`, `build_plan.dart`; tests `test/generator/manifest_test.dart`, `build_plan_test.dart`, `manifest_schema_test.dart`). The producer of manifests (the Store Syria platform) is **PROPOSED** only: see `STORE-SYRIA-PLATFORM-INTEGRATION-DESIGN.md`. Owner directive: D-023.

The manifest is the **single source of truth for everything merchant-specific** in a generated source tree. A producer stores one versioned manifest per merchant app; the generator (`SOURCE-GENERATION-AND-EXPORT.md`) applies it to a copy of the master template. Nothing merchant-specific lives anywhere else: not in Dart defaults, not in native files of the template, not in assets of the template.

## Rules every manifest obeys

| Rule | Where it is enforced |
|---|---|
| JSON object, `"schema_version": 1`; unknown keys are errors (a typo must not silently change nothing). | `parseMerchantManifest` |
| **No secrets.** Key names that ask for key material (password, passphrase, private key, client secret, keystore, service account, p12/jks, admin SDK, API secret) and values that look like key material (armoured keys, JWTs, tokens, long base64) are refused wherever they appear, except the `publishing` subtree, which has its own validator and holds **references** (`secret:<name>`), never the secret. | `_scanForbidden`, `looksLikeSecretValue` |
| The manifest holds identifiers and **public client configuration** only: store key, application ids, public client ids, URLs, colours, bundle-relative file names. Signing material, backend API secrets and Firebase Admin credentials are not manifest fields and can never reach a source package. | schema, generator forbidden-file check |
| The template's own placeholder identity (`com.example.whitelabel`, `White Label App`, `whitelabelapp`, `*.template.invalid`) is refused in a manifest (`template_identity_in_release`). | `checkMerchantBuild` |
| The identity of a former merchant is refused in the **output** (hashed denylist, reported by entry id only). | `verifyGeneratedTree` |
| The manifest is validated like a store build: the same release rules `tool/validate_build_config.dart --release --strict` applies (Firebase files consistent with the application ids and each other, publishing identity, version equals pubspec version, API host not local/private). | `planMerchantBuild` → `checkMerchantBuild` |
| Text fields cannot be written into native files unsafely: control characters (other than tab and line feed), lone surrogates and U+FFFE/U+FFFF are refused (`value_invalid_characters`). **The two iOS purpose-string fields are stricter**: `ios.tracking_usage_description` and every `ios.usage_descriptions` sentence refuse a tab and a line feed as well, because a raw line break ends an entry in an Apple `.strings` file, and the strings that reach native files (`app.name`, `app.slogan`, `ios.display_name`, `ios.tracking_usage_description`, `ios.usage_descriptions.*`, Maps keys, the Facebook client token) must not contain `$(` or `${`, which Xcode/Gradle would expand (`value_has_variable_reference`). | `parseMerchantManifest` |
| A manifest nested deeper than 64 levels is refused before anything walks it (`manifest_too_deep`). | `parseMerchantManifest` |
| `ios.push_environment` (the entitlement) must equal `publishing.ios.push_environment` when both are given (`push_environment_mismatch`). | `planMerchantBuild` |

The machine-readable contract for producers (PHP, in Store Syria) is `merchant-manifest.schema.json` (JSON Schema 2020-12). `test/generator/manifest_schema_test.dart` keeps it in step with the Dart parser: both synthetic merchants and a manifest setting every property validate against it, every required key is required by both, unknown keys are refused by both, and value rules agree. **The Dart parser is authoritative**; the schema is a pre-check that rejects early.

## Fields

`R` = required. Lengths are characters after trimming. "Build" = baked into the binary or native project (a change needs a new export and a rebuild); "Runtime" = the app can pick it up without a rebuild (see `BUILD-TIME-VS-RUNTIME.md`).

| Key | R | Rule | Effect |
|---|---|---|---|
| `schema_version` | R | `1` | — |
| `meta.id` | R | `[A-Za-z0-9_.:-]{1,80}` | recorded in `merchant-export.json` |
| `meta.revision` | R | integer ≥ 1 | a new revision is a new export |
| `store.key` | R | opaque, stable: `[A-Za-z0-9][A-Za-z0-9_-]{3,63}` (never a numeric id or slug) | Build (`STORE_KEY`) + runtime document |
| `app.name` | R | 1–30 | Build: launcher name (Android `app_name`, iOS `CFBundleDisplayName`), `APP_NAME` |
| `app.slogan` / `app.description` | | ≤ 80 / ≤ 400 | Build (`APP_SLOGAN`) |
| `app.version` | R | `x.y.z` | Build: pubspec `version:` and `APP_VERSION` |
| `app.build_number` | R | integer 1…2100000000 (Android `versionCode` is 32-bit; Google Play stops there) | Build: pubspec `+n` |
| `app.launch_wordmark` | | ≤ 30 | Build (`LAUNCH_WORDMARK`) |
| `android.application_id` | R | lower-case dot-separated segments starting with a letter (the Gradle block's rule); not the template's | Build: `android/merchant.properties` |
| `android.maps_api_key` | | ≤ 80, client key restricted by package + certificate | Build: manifest placeholder |
| `android.permission_groups` | | subset of `storage`, `location`, `notifications`, `exact_alarms`, `media_audio`, `bluetooth`; omitted = the template default set | Build: manifest permission block |
| `ios.bundle_id` | R | `[A-Za-z0-9.-]+` | Build: `ios/Flutter/Merchant.xcconfig` |
| `ios.push_environment` | | `production` (default) \| `development` | Build: `aps-environment` |
| `ios.maps_api_key`, `ios.display_name` | | ≤ 80 / ≤ 30 | Build |
| `ios.tracking_usage_description` | | ≤ 200, one line (no tab, no line feed); the App Tracking Transparency purpose string | Build: `NSUserTrackingUsageDescription` |
| `ios.usage_descriptions.<slot>` | | one of ten permission slots; value = one sentence or an object of locale → sentence (see below) | Build: `Info.plist` purpose strings and `<locale>.lproj/InfoPlist.strings` |
| `api.base_url` | R | `https://…`, not local/private | Build (`API_BASE_URL`) |
| `links.url_scheme` | R | `[a-z][a-z0-9+.-]*`, and not a system or web scheme (`http`, `https`, `tel`, `mailto`, `intent`, …), not `fb<digits>` and not a Google reversed client id | Build: both platforms |
| `links.deep_link_hosts` | | ≤ 5 lower-case hosts, no empty entry, no duplicate | Build: Android verified filters, iOS associated domains. A host with no `path_prefixes` is claimed **whole**: every verified https link of that host opens the app (list the prefixes to narrow it) |
| `links.path_prefixes` | | ≤ 30, start with `/`, no spaces or `..`; ignored (warning `deep_link_paths_without_host`) when there is no host | Build: Android path filters |
| `firebase.android_client_file` / `ios_client_file` | R | bundle-relative path of the merchant's **own** `google-services.json` / `GoogleService-Info.plist` | Build: the files and the `FIREBASE_*` defines are derived from them, so they cannot disagree |
| `sign_in.google.server_client_id` | | `<digits>-<id>.apps.googleusercontent.com` | Build (`GOOGLE_SERVER_CLIENT_ID`); iOS keys when present |
| `sign_in.facebook.app_id` | R when `facebook` is present | 5–20 digits | Build: Android strings, iOS Info.plist |
| `sign_in.facebook.client_token` | | ≤ 64; semi-public (ships in the app), never logged | Build |
| `sign_in.facebook.auto_init` / `auto_log_app_events` / `advertiser_id_collection` | | booleans; defaults `true` / `false` / `false` (login needs the SDK initialised; tracking is opt-in) | Build: Android meta-data, iOS Info.plist |
| `sign_in.apple.enabled` | | boolean | Build: Sign in with Apple entitlement |
| `notifications.broadcast_topic` | | `[a-zA-Z0-9\-_.~%]{1,200}`; empty = no broadcast topic | Build (`PUSH_TOPIC`) |
| `notifications.default_channel.id` / `.name` | R as a pair | `[A-Za-z][A-Za-z0-9_.-]{0,63}` and not `true`/`false`/`null`/`nan`/`inf`/`infinity` in any case (the id is written as manifest meta-data, where a number-like value would be typed as a number) / 1–40 | Build: FCM default channel |
| `notifications.accent_color` | | `#RRGGBB` | Build: notification accent |
| `branding.launch_background` | | `#RRGGBB` | Build: Android launch colour |
| `branding.assets.*` | R (8 slots) | see below | Build: icons, splash, logos, launch mark |
| `branding.adaptive_icon_background` | | `#RRGGBB`; falls back to `branding.launch_background` | Build: the adaptive icon's background. **It and `branding.assets.adaptive_icon_android` travel together (D-043):** a colour with no foreground is a warning and produces an export with no adaptive icon, a foreground with no colour from either field is an error and produces nothing |
| `integrations.vendor_portal.*` | | `registration_url` ≤ 300, `android_package` ≤ 150 (an Android package name), `app_scheme` ≤ 60 (a custom scheme, not a system one) | Build (`VENDOR_*`); the package and scheme are also declared for `canLaunchUrl` (Android `<queries>`, iOS `LSApplicationQueriesSchemes`) |
| `integrations.health_news_feed_url` | | ≤ 300 | **RETIRED (D-044)** — accepted so older manifests still validate, reaches nothing, reported as `field_retired`. Do not use it in a new manifest |
| `runtime` | | the `MerchantRuntimeConfig` wire document (locales, currencies, contact, social links, feature flags, published branding); omitted = a minimal one derived from the store key, name and API URL | Bundled at `assets/config/merchant.json`; the live values then sync at runtime |
| `publishing` | R | identifiers and secret **references** only (`MERCHANT-SIGNING-AND-PUBLISHING.md`) | `white_label/publishing.json`; iOS team id / profile name; never a secret |

### Asset slots

A slot value is a bundle-relative path. Sizes are exact where the platform fixes them. The generator validates every file (a real PNG with valid chunk checksums, size, alpha rule, ≤ 8 MiB; or, for `launch_mark`, a well-formed inert SVG) and copies the **bytes unchanged**; it never resizes or re-encodes, so the platform that produces the bundle owns image quality.

| Slot | Required | Value | Contents |
|---|---|---|---|
| `app_logo` | yes | file | PNG with transparency, ≥ 500 px long side → `assets/images/logo*.png` |
| `app_logo_white` | yes | file | PNG with transparency, ≥ 500 px → `logo_with_name_white.png` (splash) |
| `launch_mark` | yes | file | a small single-colour SVG (white, to sit on the launch colour): `viewBox`, no scripts, no `<style>`/`<image>`/`<a>`/animation elements, no `on*` attributes, no reference except to a fragment of the same file, ≤ 256 KiB → `assets/launch/butterfly_mono_white.svg` (the in-app launch hand-over and the Home header). The template's decorative sparkle next to it stays |
| `launcher_icon_android` | yes | directory | `mipmap-{mdpi,hdpi,xhdpi,xxhdpi,xxxhdpi}/ic_launcher.png` at 48/72/96/144/192 px |
| `notification_icon_android` | yes | directory | `drawable-*/notification_icon.png` at 24/36/48/72/96 px, with alpha |
| `app_icon_ios` | yes | directory | the 21 `Icon-App-*.png` files of `AppIcon.appiconset`, exact sizes, **no alpha** |
| `splash_android` | yes | directory | `drawable-*/launch_logo.png` and `launch_icon.png`, exact sizes, with alpha |
| `splash_ios` | yes | directory | `LaunchImage.png`, `@2x`, `@3x` (118×158, 236×316, 354×474), with alpha |
| `onboarding_1..3` | no | file | PNG ≥ 512 px; omitted = the template's neutral art |

The eight required slots exist so that an export can never keep the template's neutral art in a place the user sees at first launch. The authoritative table is `tool/merchant_generator/asset_slots.dart`.

### iOS permission purpose strings

A purpose string is the sentence iOS shows in the system permission dialog. It is merchant-visible text in the merchant's own language, so the reusable template may not carry one per merchant (D-023, D-026): the template keeps one neutral English sentence per key it already has, a slot the merchant configures replaces it, and a slot the merchant leaves out keeps it unchanged (an export without the block is byte for byte what it was). The authoritative table is `tool/merchant_generator/ios_usage_descriptions.dart`.

| Slot | `Info.plist` key(s) |
|---|---|
| `camera` | `NSCameraUsageDescription` |
| `photo_library` | `NSPhotoLibraryUsageDescription` |
| `photo_library_add` | `NSPhotoLibraryAddUsageDescription` |
| `location_when_in_use` | `NSLocationWhenInUseUsageDescription` |
| `location_always` | `NSLocationAlwaysAndWhenInUseUsageDescription` **and** `NSLocationAlwaysUsageDescription` (the legacy key iOS 10 and earlier read; both always say the same sentence) |
| `microphone` | `NSMicrophoneUsageDescription` |
| `face_id` | `NSFaceIDUsageDescription` |
| `contacts` | `NSContactsUsageDescription` |
| `calendars` | `NSCalendarsUsageDescription` |
| `bluetooth` | `NSBluetoothAlwaysUsageDescription` |

Rules, each reported as its own coded issue with the field path:

| Rule | Code |
|---|---|
| `ios.usage_descriptions` must name at least one slot (an empty object is an error, as is an empty locale map); leave the block out instead | `ios_usage_descriptions_empty` |
| a key that is not one of the ten slots, case included | `ios_usage_slot_unknown` |
| a value is a string or an object of locale → string, nothing else | `wrong_type` |
| a sentence is non-empty after trimming and at most 200 characters | `value_length` |
| a sentence holds no control character — **including tab and line feed**, which are allowed in other text fields but end an entry in an Apple `.strings` file | `value_invalid_characters` |
| a sentence holds no `$(` or `${` (Xcode would expand it) | `value_has_variable_reference` |
| a locale key matches `[a-z]{2}(-[A-Z]{2})?` (`ar`, `en`, `pt-BR`); it is also a directory name | `ios_usage_locale_invalid` |
| at most 12 locales per slot | `ios_usage_locale_count` |

**Base locale.** `Info.plist` holds exactly one sentence per key, and iOS falls back to it for every language it finds no `<locale>.lproj/InfoPlist.strings` for. The sentence written there is the one of the slot's **base locale**: the merchant's own default language (`runtime.locales.default`, matched case-insensitively) when the slot has a sentence for it, else the **alphabetically first** locale of that slot. The merchant's language is the better fallback than whatever sorts first; the alphabetical rule only has to be a fixed choice, so that two generator runs never disagree. A plain sentence has no base locale: it is the sentence for every language.

**Localization.** Every locale of a localized slot also gets `ios/Runner/<locale>.lproj/InfoPlist.strings` (the base locale included, so the file is complete on its own), the locales are listed in `CFBundleLocalizations`, and the files are registered in `ios/Runner.xcodeproj/project.pbxproj`. See `TEMPLATE-CONTRACT.md`, section 5.

## Issue codes

Every problem is reported as `severity code [field]: message`, all at once, never as an exception. The families:

| Family | Codes (examples) |
|---|---|
| Shape | `manifest_not_object`, `manifest_schema_unsupported`, `missing_required`, `wrong_type`, `unknown_key`, `value_length`, `value_invalid` |
| Secrets | `manifest_secret_field`, `manifest_secret_value` |
| URLs | `url_invalid` (shape: absolute `https://`, DNS host, no user name or password, no `#fragment`, no credential-looking query name), `url_insecure` (an `http://` value anywhere in the embedded `runtime` or `publishing` documents — OI-004: the app forbids cleartext (D-026), so such a host is unreachable from a release build, which shows up as a logo that never loads rather than as an insecure app). The check is generic: it walks both documents and inspects every value that *starts* with a web scheme, so a URL added to the runtime document later is covered without editing the validator, while free text that merely mentions a URL is left alone. It never echoes a value, only the path to it. |
| Identity | `android_application_id_unsupported`, `template_identity_in_release`, `platform_ids_differ` (warning), `deep_link_host_invalid`, `store_key_invalid` |
| Firebase | `firebase_*` (project, app id, key, bucket and client-id consistency between the two files and the defines; server-side credentials in a client file), `firebase_define_required` |
| Publishing | `publishing_*` (see `MERCHANT-SIGNING-AND-PUBLISHING.md`) |
| Assets | `asset_slot_required`, `asset_slot_unknown`, `asset_missing`, `asset_invalid`, `asset_size_mismatch`, `asset_too_small`, `asset_alpha_required`, `asset_alpha_forbidden`, `asset_too_large`, `bundle_path_unsafe`, `bundle_file_missing`, `bundle_file_unused` (warning) |
| iOS purpose strings | `ios_usage_descriptions_empty`, `ios_usage_slot_unknown`, `ios_usage_locale_invalid`, `ios_usage_locale_count` |
| Template defects | `template_file_missing`, `template_anchor_missing`, `template_anchor_ambiguous`, `template_marker_invalid`, `template_variable_unhandled`, `generator_variable_unknown_to_template`, `pbxproj_object_id_exhausted` |
| Output checks | `forbidden_file_in_export`, `legacy_identity_in_output`, `template_identity_in_output` |

## Example

`test/generator/synthetic_merchants.dart` builds two fictional merchants ("Acme Shop", "Bravo Mart") with disjoint identifiers; they are the reference examples and the isolation fixtures. Merchant A configures `ios.usage_descriptions` with one localized slot (its default language is Arabic) and three plain sentences, merchant B configures none, so both paths are exercised end to end. They contain no real merchant data and no secret (API keys are assembled from fragments at run time).

## Versioning

`schema_version` is an integer. A change that adds optional keys keeps `1`; anything that changes the meaning of an existing key or removes one is `2`, with the generator accepting both for a documented period. The manifest `meta.revision` is independent: it counts the merchant's edits.
