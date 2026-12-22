# Store Syria platform integration design

How Store Syria could let a merchant describe an application, generate its Flutter source with the white-label generator, and hand the source over for the merchant to build and publish. Dashboard, data model, generation worker, hosting, API.

**Status: DESIGN ONLY.** Everything on the Store Syria side is `PROPOSED`. Nothing was added to or changed in Store Syria (read-only for this project), and the Flutter app assumes no Store Syria endpoint (D-008, D-023). Written 2026-10-21 for owner decision D-023.

| Label | Meaning in this document |
|---|---|
| `PROPOSED` | a design statement; nothing of it exists in Store Syria |
| `IMPLEMENTED` / `TESTED` | exists in this repository (`app-unlock`) at the cited path; `TESTED` when a test in `test/generator/` or `test/core/` covers it |
| `VERIFIED` | read in the Store Syria snapshot at the cited path (or by the cited command) |
| `INFERRED` | deduced from code that was read; the runtime (Laravel `vendor/` is not installed here) was not executed |
| `UNKNOWN` | not verified; a production fact or an unread area. Nothing is assumed |
| `DEFERRED` / `BLOCKED` | postponed on purpose / cannot be done in this environment |

| Reference | Value |
|---|---|
| Flutter side | branch `wp-platform-doc`, cut from the lead's tip `6834972` (`feat(generator): command-line tool tool/generate_merchant_source.dart`). `generatorVersion` `1.0.0` (`tool/merchant_generator/generator.dart:15`), manifest `schema_version` 1, export descriptor `schema` 1, template `store-syria-customer-app` `0.1.0` (`tool/merchant_generator/template.json`) |
| Store Syria snapshot | `fullstackfull/syriastore98` at `1eebc721463c85aaf527ff7f669371e9fa1d050f`. The local checkout's HEAD equals that commit (`git rev-parse HEAD`, VERIFIED). Drift on `origin` is `UNKNOWN`: no fetch was made because the checkout is read-only. Procedure: [STORE-SYRIA-SNAPSHOT.md](../integration/STORE-SYRIA-SNAPSHOT.md) |
| Companion documents | D-023 names `MERCHANT-MANIFEST.md` and `SOURCE-GENERATION-AND-EXPORT.md`. They are **not present in this branch**, so the field-level truth used here is the code in `tool/merchant_generator/manifest.dart` and `build_plan.dart` |
| Related | [D-019..D-023](../project/DECISIONS.md) · [TEMPLATE-CONTRACT](TEMPLATE-CONTRACT.md) · [CONFIGURATION-CONTRACT](CONFIGURATION-CONTRACT.md) · [MERCHANT-SIGNING-AND-PUBLISHING](MERCHANT-SIGNING-AND-PUBLISHING.md) · [FIREBASE-AND-OTP-STRATEGY](FIREBASE-AND-OTP-STRATEGY.md) · [API-CONTRACT-MATRIX](../integration/API-CONTRACT-MATRIX.md) · [BACKEND-GAP-REGISTER](../integration/BACKEND-GAP-REGISTER.md) |

Both repositories are public. This document refers to existing weaknesses by register ID and class only (D-023, `.claude/rules/security.md`); it describes none of them.

**Contents** 1 Purpose and scope · 2 Actors and flows · 3 Merchant fields and manifest keys · 4 Data model · 5 Generation service · 6 Source hosting and download · 7 API surface · 8 Runtime sync boundary · 9 Security and privacy · 10 Versioning and upgrades · 11 Optional future: builds · 12 Phased rollout · 13 Open questions · 14 Backend gaps · Appendix A evidence index

---

## 1. Purpose and scope

**Purpose.** `PROPOSED` A Store Syria feature, working name **App Studio**, in which a merchant maintains the configuration of their own mobile application, checks it, freezes it as a numbered revision, and asks the platform for a generated source package. The package is produced by the generator that already exists in this repository; the platform adds the dashboard, persistence, a worker that runs the generator, private hosting and a download path.

### 1.1 What is Flutter-side and implemented

| Capability | Where | Label |
|---|---|---|
| Manifest schema 1: typed parse that never throws, returns every issue at once; an unknown key is an error; secret-looking key names and values are refused | `tool/merchant_generator/manifest.dart` (`parseMerchantManifest`) | IMPLEMENTED, TESTED (`test/generator/manifest_test.dart`) |
| Build plan: derives the build defines from the manifest and the merchant's two Firebase client files and runs the same release rules as `tool/validate_build_config.dart --release --strict` (defines, Firebase files, publishing identity, store key, pubspec version); validates an embedded runtime document | `build_plan.dart` | IMPLEMENTED, TESTED (`build_plan_test.dart`) |
| Generator: applies the manifest to an in-memory copy of the template (`FileTree`), never touches the template on disk, writes the generic files (`white_label/merchant.defines.json`, `assets/config/merchant.json`, `white_label/publishing.json`, the `pubspec.yaml` version line), `merchant.manifest.json`, `BUILD-INSTRUCTIONS.md` and `merchant-export.json`, then verifies the tree (forbidden files, hashed former-merchant denylist, template placeholder residue) | `generator.dart`, `file_tree.dart` | IMPLEMENTED, TESTED (`generator_test.dart`, `file_tree_test.dart`) |
| Template descriptor: allow-list `include`, `exclude`, an independent `never_export` barrier, `generator_owned`, marker pairs, residue scan, pinned toolchain (Flutter 3.47.7, Dart 3.13.5) | `template.json`, `template_descriptor.dart` | IMPLEMENTED, TESTED (`template_descriptor_test.dart`) |
| Deterministic ZIP (sorted entries, fixed 1980 timestamp, fixed modes) and the export identity: `merchant-export.json` carries `template.tree_sha256`, `manifest.sha256`, `source_tree_sha256` | `zip_writer.dart`, `generator.dart` | IMPLEMENTED, TESTED (`zip_writer_test.dart`, `generator_test.dart`) |
| CLI `dart run tool/generate_merchant_source.dart --manifest --bundle --out [--zip] [--check] [--template-root] [--denylist]`; exit `0` generated, `1` inputs or template failed validation (issues printed as `severity: code [field]: message`), `2` usage or I/O error; nothing is written on failure; outputs inside the template are refused; symbolic links in the bundle are refused | `cli.dart` | IMPLEMENTED, TESTED (`cli_test.dart`) |

What the tests establish (names in `test/generator/`): two runs give byte-identical trees and archives, the manifest key order does not change the output, no machine path or timestamp reaches the output, the template is not modified (also when generation fails), two synthetic merchants share no identifier, a failed run leaves nothing behind.

**Limits at the lead's tip (`6834972`), stated so nothing is over-read.** `allTransforms` in `tool/merchant_generator/transforms.dart` contains only the four generic transforms (build defines, runtime document, publishing identity, pubspec version); the Android, iOS, asset-slot and Firebase-file writers that [TEMPLATE-CONTRACT](TEMPLATE-CONTRACT.md) sections 4 to 7 specify are not wired there, so an export does not yet carry merchant icons, the native values or the copied Firebase client files. How icon sets (directories) are laid out inside the asset bundle is therefore `UNKNOWN` (`asset_slots.dart`, referenced in a comment in `manifest.dart`, is absent). No Android or iOS build of any generated tree has been made (`BLOCKED`: no Android SDK, no macOS). Re-check these two statements against the branch you build on.

### 1.2 What is Store Syria-side and only designed

| Area | Section |
|---|---|
| Dashboard forms, validation preview, revisions, exports | 2, 3 |
| Tables for projects, drafts, revisions, assets, exports, template versions, audit | 4 |
| Job lifecycle, worker, sandbox, limits, determinism | 5 |
| Private storage, retention, signed download, rate limits | 6 |
| Dashboard, automation and worker APIs | 7 |
| Runtime configuration publishing | 8 (blocked by the register gaps it lists) |

### 1.3 Ownership boundary (D-020, D-023)

- `PROPOSED` Store Syria **generates** source. The merchant **owns and publishes** the application with their own Google Play and Apple Developer accounts. The platform never builds for store submission in this design, never submits, never holds an upload key, a keystore, a certificate, an App Store Connect key or an Apple ID password (section 9).
- `PROPOSED` The merchant never edits Flutter source. Everything merchant-specific is a manifest value or a bundled asset; a different need is a template change made in this repository and released as a new template version (section 10).
- `PROPOSED` Out of scope here: any change to Store Syria, any app-side adapter for Store Syria endpoints (D-008: none until the matrix says `EXISTS_COMPATIBLE` and a contract test exists), automatic publishing, push delivery and Firebase Admin credential custody (D-019 keeps those out; deferred in [BACKLOG](../project/IMPLEMENTATION-BACKLOG.md) `STORESYRIA-D`).

---

## 2. Actors and flows

### 2.1 Actors

| Actor | In Store Syria terms | Label |
|---|---|---|
| Merchant owner | `users.type = 'admin'`; `User::creatorId()` returns its own id (`app/Models/User.php:100`). One store is `stores.created_by` = owner | VERIFIED |
| Merchant staff | other `users` rows whose `created_by` is the owner; rights come from Laratrust roles and permissions (`composer.json`: `santigarcor/laratrust`; `permissions.module`, migration `2024_03_21_121945_add_module_coumns_in_roles_table.php`) | VERIFIED |
| Store Syria operator | `users.type = 'super admin'` (`PlatformOperatorOnly::PLATFORM_ADMIN`, `app/Http/Middleware/PlatformOperatorOnly.php:49`); platform gates exist, e.g. `manage-platform-addons` (`app/Providers/AuthServiceProvider.php:39`) | VERIFIED |
| Generation worker | a new, non-interactive principal; it holds no user session | PROPOSED |
| Automation client | a script or CI job of the merchant using a personal access token (Laravel Sanctum is installed, `composer.json`) | PROPOSED |
| The merchant's own build machine | outside Store Syria; where signing material lives and where the build and the store submission happen | PROPOSED boundary (D-020) |

### 2.2 Main flow: from "merchant edits settings" to "merchant downloads source"

1. `PROPOSED` The merchant opens App Studio (route group with `auth`, `xss`, `setlocate`, `verified`, the plan module check and a permission; the stack of `routes/web.php:400` and the LynomiaChat routes, VERIFIED pattern). The first visit creates the project (one per store) and allocates its immutable `store_key`.
2. `PROPOSED` The dashboard pre-fills a **draft** from existing store settings where a source exists (section 3), the merchant edits it. Saves go to the single mutable draft, guarded by an optimistic `row_version`.
3. `PROPOSED` The merchant uploads logo, icons, splash and onboarding images and the two Firebase client files. The platform validates type, size and structure, stores them content-addressed and refuses Admin credentials (sections 4.4, 9).
4. `PROPOSED` "Check": the platform builds a candidate manifest from the draft (with the next revision number) and records a check for its content hash, the worker runs the generator in `--check` mode, and the issues come back mapped to dashboard fields in merchant language (section 3.3).
5. `PROPOSED` When the latest check for the current draft content passed, "Freeze" creates an **immutable revision N** (canonical manifest, hashes, asset bindings).
6. `PROPOSED` "Generate source": the platform inserts an export row `queued` for (revision N, template version T, generator version G) in the same transaction as its audit event.
7. `PROPOSED` The worker claims the row under a lease, materialises the asset bundle and the manifest into a fresh sandbox directory and runs the generator with `--zip`.
8. `PROPOSED` The worker (or the platform on receipt) verifies the result: exit code, `merchant-export.json` equals what was requested (template tree hash, manifest hash equal to the revision's hash), an independent recomputation of the source tree hash, a second forbidden-path and secret scan, size limits. Only then is the archive written to private storage and the export marked `succeeded`.
9. `PROPOSED` The merchant is notified in the dashboard (optionally by e-mail), sees the hashes, the toolchain pins and the build instructions, and requests a short-lived download link.
10. `PROPOSED` The merchant downloads the ZIP, compares the SHA-256, and from here works on their own machine: `BUILD-INSTRUCTIONS.md` (generated, IMPLEMENTED in `generator.dart`) tells them to create their own signing material, run `tool/validate_build_config.dart --release --strict ...`, build, and publish under their own accounts.

```mermaid
sequenceDiagram
    participant M as Merchant (browser)
    participant S as Store Syria web
    participant D as Database + private disk
    participant W as Generation worker (sandbox)
    M->>S: save draft, upload assets and Firebase client files
    S->>D: draft row, content-addressed blobs
    M->>S: Check
    S->>D: check row (draft hash)
    W->>D: claim check
    W->>W: generator --check (nothing written)
    W->>D: issues (codes + fields only)
    M->>S: Freeze revision
    S->>D: append revision N (immutable)
    M->>S: Generate source (revision N, template T)
    S->>D: export row queued + audit event (one transaction)
    W->>D: claim export (lease)
    W->>W: generator --out --zip in sandbox, no network
    W->>D: verify hashes, store archive, state succeeded
    M->>S: Download
    S->>M: short-lived signed link, ZIP, SHA-256
    M->>M: build and publish with own accounts
```

```mermaid
stateDiagram-v2
    [*] --> queued
    queued --> claimed: worker lease
    claimed --> running
    running --> succeeded: verified
    running --> failed: input_invalid, template_defect, integrity_mismatch, or platform_error with attempts used up
    running --> queued: platform_error, attempts left
    claimed --> queued: lease expired, attempts left
    succeeded --> expired: retention
    succeeded --> deleted: merchant or purge
    expired --> deleted
```

### 2.3 Re-export when settings change

- `PROPOSED` **Detection.** The dashboard keeps a baseline: the revision of the last export the merchant downloaded (optionally the one they mark "submitted to the stores"; the platform cannot see store submissions, so the marker is a merchant statement and is labelled as such). It diffs the baseline revision against the current draft per manifest key.
- `PROPOSED` **Classification** (section 3). A change to a BUILD field shows "Needs a new source package and a new store release" with the list of fields. A change to a RUNTIME field shows "Updates for shoppers without a new release" **only once runtime publishing exists** (section 8, GAP-140); until then it is listed under "needs a new package" as well, because the only runtime source is the document bundled in the app.
- `PROPOSED` **Freeze and export** the same way (steps 4 to 9), creating revision N+1 and a new export. Old revisions and exports stay as they were.
- `PROPOSED` **Guard rails.** `app.build_number` is suggested as the previous value plus one; the platform warns (does not block) when the new value is not greater than the highest value it has exported for that application id. A change of `android.application_id`, `ios.bundle_id` or `links.url_scheme` after an export shows "this creates a different application in the stores".
- `PROPOSED` **Same revision, newer template.** The merchant may request the same revision against a newer supported template version (section 10); the result is a new export row, not an edit of the old one.

---

## 3. What the merchant edits, mapped to the manifest

Manifest keys are those of `parseMerchantManifest` (schema 1). "Kind": **BUILD** = baked into the source and needs a new export and a store release; **RUNTIME** = belongs to the `runtime` object (the `MerchantRuntimeConfig` wire format, schema 1) which the app can sync live once a Store Syria source exists, and which is also bundled as the fallback `assets/config/merchant.json`; **PLATFORM** = set by the platform, not edited. Everything in the table is `PROPOSED` as a dashboard design; the manifest keys and codes are `IMPLEMENTED`.

### 3.1 Field map

| Dashboard field | Manifest key | Kind | Pre-filled from (Store Syria, VERIFIED unless noted) | Main generator codes |
|---|---|---|---|---|
| App name (1-30) | `app.name` | BUILD | `stores.name` | `missing_required`, `value_length`, `template_identity_in_release` |
| Slogan (max 80), description (max 400) | `app.slogan`, `app.description` | BUILD | none | `value_length` |
| Version `MAJOR.MINOR.PATCH` | `app.version` | BUILD | none | `app_version_invalid`, `app_version_pubspec_mismatch` |
| Build number (>= 1) | `app.build_number` | BUILD | previous export + 1 | `value_range` |
| Launch wordmark (max 30) | `app.launch_wordmark` | BUILD | none | `value_length` |
| Android application id | `android.application_id` | BUILD | none (merchant-owned, D-020) | `android_application_id_invalid`, `android_application_id_placeholder`, `template_identity_in_release`, `publishing_android_application_id_mismatch`; warning `platform_ids_differ` |
| iOS bundle id, display name | `ios.bundle_id`, `ios.display_name` | BUILD | none | `ios_bundle_id_invalid`, `ios_bundle_id_placeholder`, `publishing_ios_bundle_id_mismatch` |
| iOS push environment | `ios.push_environment` | BUILD | default `production` | `push_environment_invalid`, `publishing_ios_push_not_production` |
| Android permission groups | `android.permission_groups` | BUILD | fixed list: notifications, exact_alarms, location, storage, media_audio, bluetooth | `permission_group_unknown` |
| Maps keys (Android, iOS) | `android.maps_api_key`, `ios.maps_api_key` | BUILD, client-shipped | none | `value_length`, `manifest_secret_value` |
| API host | `api.base_url` | PLATFORM | origin of `APP_URL` (no path; the API root is `/api/{slug}/...`, `ApiController::base_url`, so the slug is not baked into the host) | `api_base_url_invalid`, `api_base_url_local_host` |
| Store key | `store.key` | PLATFORM | allocated once, immutable (`^[A-Za-z0-9][A-Za-z0-9_-]{3,63}$`) | `store_key_invalid`, `store_key_required` |
| Manifest id, revision | `meta.id`, `meta.revision` | PLATFORM | revision number | `missing_required` |
| URL scheme | `links.url_scheme` | BUILD | none | `url_scheme_invalid`, `url_scheme_placeholder`, `template_identity_in_release` |
| Deep-link hosts (max 5), path prefixes (max 30) | `links.deep_link_hosts`, `links.path_prefixes` | BUILD | store domain or sub-domain settings (`domains`, `subdomain`, `enable_domain`, `enable_subdomain`; helper `getFrontThemeUrl`, `app/Helper/helper.php`) | `deep_link_host_invalid`, `deep_link_host_placeholder` (reported per entry as `links.deep_link_hosts[i]`), `deep_link_path_invalid` |
| Android and iOS Firebase client files | `firebase.android_client_file`, `firebase.ios_client_file` (bundle paths) | BUILD | uploads | `firebase_android_package_mismatch`, `firebase_ios_bundle_mismatch`, `firebase_project_id_mismatch`, `firebase_file_incomplete`, `firebase_file_unreadable`, `firebase_admin_credentials_present`, `firebase_platform_projects_differ`, `firebase_placeholder`, `firebase_project_forbidden` |
| Google sign-in server client id | `sign_in.google.server_client_id` | BUILD | none | `google_server_client_id_invalid`, `google_server_client_id_project_mismatch` |
| Facebook app id, client token | `sign_in.facebook.app_id`, `.client_token` | BUILD, client-shipped | none | `facebook_app_id_invalid` |
| Sign in with Apple | `sign_in.apple.enabled` | BUILD | none | `wrong_type` |
| Broadcast topic | `notifications.broadcast_topic` | BUILD | derived from the store key (per-store topics) | `push_topic_invalid` |
| Notification channel id, name; accent colour | `notifications.default_channel.id`, `.name`, `notifications.accent_color` | BUILD | defaults | `notification_channel_id_invalid`, `color_invalid` |
| Launch background; images (logo, Android and iOS icons, notification icon, splashes, three onboarding images) | `branding.launch_background`, `branding.assets.<slot>` (11 slots, 8 required: `app_logo`, `app_logo_white`, `launch_mark` (SVG), `launcher_icon_android`, `notification_icon_android`, `app_icon_ios`, `splash_android`, `splash_ios`; optional `onboarding_1..3`) | BUILD | `logo_dark`, `logo_light`, `favicon` settings as a starting suggestion only | `color_invalid`, `asset_slot_unknown`, `bundle_path_unsafe`, `bundle_file_missing`, `bundle_file_unreadable` |
| Vendor portal link, health news feed | `integrations.vendor_portal.*`, `integrations.health_news_feed_url` | BUILD | none | `value_length` |
| Brand colours, logo URL, theme mode | `runtime.branding.*` | RUNTIME | theme customizer colours (plan-gated, GAP-143) | `runtime_color_invalid` |
| Languages and default | `runtime.locales` | RUNTIME | `default_language`, `SITE_RTL` | `runtime_locales_default_unsupported` |
| Currencies and default | `runtime.currencies` | RUNTIME | `defult_currancy`, `defult_currancy_symbol`, `site_currency_symbol_position` | `runtime_currencies_default_unsupported` |
| Contact, social links | `runtime.contact`, `runtime.social_links` | RUNTIME | `store_address`, `whatsapp_contact_number`; never the owner's personal profile without an explicit confirmation (GAP-140 privacy note) | `runtime_unknown_key` |
| Enabled features | `runtime.features` (only switches off; unlisted stays on, D-007) | RUNTIME | plan modules | `runtime_feature_not_boolean` |
| Minimum app version, store display name | `runtime.api.min_app_version`, `runtime.store.display_name` | RUNTIME | none | `runtime_min_app_version_invalid`, `runtime_display_name_missing`, `runtime_store_key_mismatch`, `runtime_api_base_url_mismatch` |
| Publishing identity (Android alias, upload-certificate SHA-256, keystore **reference name**; iOS Team ID, profile name, signing **reference name**) | `publishing.*` (`publishing_identity.dart`, schema 1) | BUILD, non-secret | none | `publishing_android_alias_missing`, `publishing_android_fingerprint_invalid`, `publishing_android_fingerprint_sha1`, `publishing_ios_team_id_missing`, `publishing_ios_team_id_invalid`, `publishing_placeholder`, `publishing_secret_field`, `publishing_secret_value` |

- `PROPOSED` Pre-filling copies a value once; the revision stores its own copy, so a later change to a store setting never alters a past revision. Setting names above are the keys the existing store-settings screens write (`app/Http/Controllers/SettingController.php`, `StoreController.php`, `AppSettingController.php`, VERIFIED); that the production `settings` rows hold them is `UNKNOWN`.
- `PROPOSED` The legacy "Mobile App Settings" screen (`resources/views/AppSetting/mobile_content.blade.php`, tabs shown only when `env('IS_MOBILE') == 'yes'`, writing `app_settings.theme_json*` and a `fcm_Key` setting through `AppSettingController::FirebaseSettings`) is left alone. App Studio does not read, write, export or display `fcm_Key`; who may hold push credentials is the open custody decision of GAP-008.
- `PROPOSED` `api.base_url` is the **platform origin**, not the merchant's storefront domain, because that is where `/api/{slug}/...` is served (`routes/api.php`). Whether the API answers on custom domains is `UNKNOWN`. The slug is renameable (GAP-007), which is one reason the app binds to `store.key`.

### 3.2 Validation tiers

| Tier | Where | What | Label |
|---|---|---|---|
| T0 | browser and PHP form request | required, length, pattern, list membership copied from `manifest.dart` (instant, advisory) | PROPOSED |
| T1 | PHP | cross-field and platform rules: bundle id and application id shape, asset type and size, Firebase file parse (same rules as `firebase_client_config.dart`), duplicate Firebase app across stores (D-019), draft is secret-free | PROPOSED |
| T2 | generator `--check` in the worker | the authoritative result; the same code that will generate | PROPOSED use of IMPLEMENTED `--check` |
| Parity | CI of Store Syria | a shared fixture set (valid and invalid manifests with the expected codes) taken from `test/generator/` is replayed against the PHP layers so T0/T1 cannot drift from T2 | PROPOSED |

T2 wins on any disagreement. A revision can be frozen only from a draft whose latest T2 check passed.

### 3.3 Generator issues in merchant language

`ConfigIssue` carries `severity`, a stable machine `code`, a `field` path and an English `message` that never contains a secret value (`lib/core/config/config_issue.dart`, IMPLEMENTED). `PROPOSED` The platform keeps a message catalogue keyed by `code` (Arabic and English), shows it next to the field named by `field`, and never shows the generator's own text. Examples:

| Code | Message to the merchant (English) | Anchor |
|---|---|---|
| `missing_required` | "Please fill in this field." | the field |
| `value_length` | "This is too long (or too short). Keep it within the limit shown." | the field |
| `firebase_android_package_mismatch` | "The Android Firebase file was created for a different Android app id. Download the file again from your Firebase project for the app id you entered above." | Firebase, Android |
| `firebase_ios_bundle_mismatch` | "The iOS Firebase file belongs to a different bundle id. Download it again for the bundle id you entered." | Firebase, iOS |
| `firebase_admin_credentials_present` | "This file contains private server credentials. Do not upload it. Upload only the app configuration file from Project settings, Your apps." | Firebase |
| `firebase_platform_projects_differ` | "The Android and iOS files come from different Firebase projects. Use one project for both." | Firebase |
| `google_server_client_id_project_mismatch` | "This Google client id belongs to another Firebase project. Use the client id of the project in your Firebase files." | Sign-in |
| `template_identity_in_release` | "This still looks like a sample value. Enter your own application id, name or link scheme." | the field |
| `publishing_android_fingerprint_sha1` | "Enter the SHA-256 fingerprint of your upload certificate, not SHA-1." | Publishing |
| `publishing_secret_field` / `publishing_secret_value` / `manifest_secret_field` / `manifest_secret_value` | "Do not enter passwords, keys or key files here. Only names and public identifiers belong in these settings." | the field |
| `bundle_file_missing` | "A required image or file is missing. Upload it again." | the slot |
| `api_base_url_local_host` | shown only to operators (platform-derived value) | none |

`PROPOSED` Codes that signal a platform or template defect are **not** shown with detail: `unknown_key`, `define_unknown_to_template`, `template_file_missing`, `template_anchor_missing`, `template_anchor_ambiguous`, `forbidden_file_in_export`, `legacy_identity_in_output`, `template_identity_in_output`. The merchant sees "We could not prepare your package. Our team has been notified. Reference: <request id>"; the operator sees the code and field. `legacy_identity_in_output` stays generic on purpose so the denylist cannot be probed.

---

## 4. Data model

All of this is `PROPOSED`. Naming follows the snapshot: models are singular PascalCase, tables are snake_case plural, a `store_id` unsigned big integer, `created_by`, `timestamps()`; first-party module tables carry a module prefix (`lynomia_store_links`, VERIFIED in `packages/workdo/LynomiaChat/src/database/migrations/`). Prefix `app_studio_` is used; the legacy `app_settings` table (VERIFIED, `2022_06_29_092348_create_app_settings_table.php`) belongs to the older mobile screen editor and is untouched. Migrations are idempotent with `Schema::hasTable` guards, like the module's. None of the six GATE F table names is used (`.github/scripts/guard-gate-f-containment.sh`), and no table here holds money.

### 4.1 Tables

| Table / model | Purpose | Columns (beyond `id`, timestamps) | Constraints | Mutable |
|---|---|---|---|---|
| `app_studio_projects` / `AppStudioProject` | one app per store | `store_id`, `owner_user_id`, `store_key` (`st_` + ULID, 29 chars), `state` (`active`, `suspended`, `archived`), `template_pin` nullable, `archived_at` | unique `store_id`; unique `store_key`; `store_key` never updated | `state`, `template_pin` only, audited |
| `app_studio_drafts` / `AppStudioDraft` | the one working copy | `project_id`, `form_json` (secret-free dashboard model), `form_schema_version`, `row_version`, `base_revision_id`, `updated_by` | unique `project_id` | yes (the only mutable configuration) |
| `app_studio_checks` / `AppStudioCheck` | result of a `--check` for a draft | `project_id`, `draft_sha256`, `template_version`, `generator_version`, `state`, `issues_json` (code, field, severity only), `requested_by`, `finished_at` | index `(project_id, draft_sha256)` | state until finished; pruned after 7 days |
| `app_studio_revisions` / `AppStudioRevision` | frozen configuration | `project_id`, `revision_no`, `parent_revision_id`, `manifest_schema_version`, `manifest_json` (canonical text), `manifest_sha256`, `asset_set_sha256`, `created_by`, `created_at`, `note` (191) | unique `(project_id, revision_no)`; **no `updated_at`** | never |
| `app_studio_assets` / `AppStudioAsset` | content-addressed blobs | `project_id`, `sha256`, `kind` (`image`, `firebase_android`, `firebase_ios`), `media_type`, `size_bytes`, `width`, `height`, `original_name` (display only), `storage_path`, `client_app_id` (Firebase files), `meta` json (parsed non-secret summary), `created_by`, `created_at` | unique `(project_id, sha256, kind)`; index `client_app_id` | never; deleted only by retention |
| `app_studio_revision_assets` | which asset fills which slot in a revision | `revision_id`, `slot` (a manifest slot, `firebase_android`, `firebase_ios`), `asset_id`, `bundle_path` | unique `(revision_id, slot)` | never |
| `app_studio_template_versions` / `AppStudioTemplateVersion` | registry of generator inputs | `template_id`, `version`, `status` (`draft`, `supported`, `deprecated`, `withdrawn`), `tree_sha256`, `generator_version`, `manifest_schemas` json, `toolchain` json, `image_ref` (worker image digest), `released_at`, `notes` | unique `(template_id, version)` | `status` forward only |
| `app_studio_exports` / `AppStudioExport` | one generation request and its result | `project_id`, `revision_id`, `template_version`, `generator_version`, `state`, `dedupe_key` nullable unique, `attempts`, `deliver_after`, `claimed_by`, `lease_expires_at`, `started_at`, `finished_at`, `failure_class`, `issues_json`, `manifest_sha256`, `template_tree_sha256`, `source_tree_sha256`, `archive_sha256`, `archive_size`, `archive_path`, `file_count`, `last_error` (191), `requested_by`, `expires_at`, `download_count` | FKs among the new tables only (restrict); index `(state, deliver_after, id)`; index `(project_id, id)` | state and result fields once; identity fields never |
| `app_studio_export_events` | append-only transitions | `export_id`, `from_state`, `to_state`, `actor_type`, `actor_id`, `detail` (191), `created_at` | index `(export_id, id)` | never |

Example, in the style of the module's outbox migration (`2026_10_19_000100_create_lynomia_commerce_events_table.php`, VERIFIED shape: `uuid` unique, `attempts`, `deliver_after`, `last_error` 191, a pending-rows index):

```php
Schema::create('app_studio_exports', function (Blueprint $table) {
    $table->id();
    $table->unsignedBigInteger('project_id');
    $table->unsignedBigInteger('revision_id');
    $table->string('template_version', 16);
    $table->string('generator_version', 16);
    $table->string('state', 16)->index();
    $table->char('dedupe_key', 64)->nullable()->unique(); // NULL once failed/expired/deleted
    $table->unsignedSmallInteger('attempts')->default(0);
    $table->timestamp('deliver_after')->nullable();
    $table->string('last_error', 191)->nullable();
    $table->timestamps();
    $table->index(['state', 'deliver_after', 'id'], 'app_studio_exports_pending');
});
```

### 4.2 Immutability rules

- `PROPOSED` **I-1 Revisions are append-only.** The model refuses `update`, `delete` and mass updates (a `booted` guard throws), the table has no `updated_at`, and a correction is a new revision whose `parent_revision_id` points at the old one.
- `PROPOSED` **I-2 A revision is self-contained.** `manifest_json` carries every value; assets are bound by hash through `app_studio_revision_assets`; nothing is read from live store settings when an export runs.
- `PROPOSED` **I-3 An export references exactly one revision and one template version.** Both are `NOT NULL`, written at insert, never updated; `generator_version` too. Idempotency: `dedupe_key = sha256(revision_id | template_version | generator_version)` while the export is `queued`, `claimed`, `running` or `succeeded`, and `NULL` otherwise, so a second request returns the existing export and failed or expired ones do not block a retry (a portable stand-in for a partial unique index).
- `PROPOSED` **I-4 Result fields are written once.** `source_tree_sha256`, `template_tree_sha256`, `manifest_sha256` and `archive_sha256` are set at success. Regeneration after expiry creates a new row that must reproduce the same `source_tree_sha256` (section 5.4).
- `PROPOSED` **I-5 Assets are content-addressed per project** (section 4.3) and never overwritten.
- `PROPOSED` **I-6 Template versions are frozen once `supported`:** `tree_sha256` and `image_ref` do not change; a mistake is a new version.
- `PROPOSED` **I-7 Hash alignment.** `manifest_sha256` is computed by the platform over the canonical text defined by the generator's `canonicalJson` (keys sorted at every level, two-space indent, LF, one trailing newline, lists in order, non-ASCII kept readable; `generator.dart`, IMPLEMENTED). At export completion it must equal `merchant-export.json` `manifest.sha256`; a mismatch fails the export as `integrity_mismatch`. That PHP can reproduce Dart's canonical text byte for byte is `UNKNOWN` until a shared fixture test proves it (GAP-160).
- `PROPOSED` **I-8 Tamper check.** A scheduled command `app-studio:verify` recomputes `manifest_sha256` of every revision and `asset_set_sha256`, and the SHA-256 of a sample of stored blobs, and reports differences. Database-level protection (a separate role without UPDATE or DELETE on these tables) is `UNKNOWN` for the production host.

### 4.3 Assets are content-addressed

- `PROPOSED` Blob path `app-studio/{project_id}/assets/{sha256[0:2]}/{sha256}` on the private disk of section 6; the original file name is display text only, sanitised, and never part of a path.
- `PROPOSED` Addressing is **per project, not global**. Cross-tenant deduplication would let one merchant learn that another holds an identical file, and gives no saving worth that.
- `PROPOSED` Uploads are accepted only as PNG (and WebP for onboarding images where the template contract allows it); the type is read from the bytes, not the extension; dimensions follow the slot rules in [TEMPLATE-CONTRACT](TEMPLATE-CONTRACT.md) section 6; no SVG, no animated formats. The bundle handed to the generator contains only files the revision references, under the safe relative paths `manifest.dart` accepts (`^[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*$`).

### 4.4 Firebase client files (D-019, D-023)

- `PROPOSED` Only the two public mobile-client files are accepted (`google-services.json`, `GoogleService-Info.plist`), parsed with the rules of `lib/core/firebase/firebase_client_config.dart` (IMPLEMENTED, used by `build_plan.dart`). A file that carries service-account or private-key material is refused at upload (`firebase_admin_credentials_present`) and its bytes are discarded, not stored.
- `PROPOSED` `meta` keeps only the parsed non-secret summary (project id, project number, application id, package or bundle id, bucket); the API key inside the file is not copied to `meta`, logs, audit rows or API responses, and the UI shows it masked.
- `PROPOSED` `client_app_id` is indexed so the platform can refuse the same Firebase app registered by two stores (D-019: no project is reused across merchants) with a generic message that does not name the other store.
- `PROPOSED` The platform never stores, requests or forwards Firebase Admin or FCM server credentials in this design.

### 4.5 Audit

- `PROPOSED` User-visible actions are recorded with the existing helper `AuditLog::record($action, $subject, $old, $new)` (`app/Models/AuditLog.php`; table `audit_logs`: indexed `user_id`, `store_id`, `action`, nullable morph subject, JSON old/new values, `ip_address`, `user_agent`; no foreign keys by design, migration `2026_10_12_000105_create_audit_logs_table.php`, VERIFIED). Actions use the `app_studio.` prefix: `project.created`, `asset.uploaded`, `asset.removed`, `firebase.uploaded`, `check.requested`, `revision.created`, `export.requested`, `export.downloaded`, `export.deleted`, `token.created`, `token.revoked`, `template.published`, `template.withdrawn`, `operator.viewed`.
- `PROPOSED` `old_values` and `new_values` carry ids, hashes, versions and field **names** only, never manifest content, never a Maps key or token, never file bytes. `audit_logs` is an ordinary table with no append-only enforcement (VERIFIED), so state transitions of exports are also written to `app_studio_export_events` and I-8 applies.
- `PROPOSED` `ip_address` and `user_agent` are personal data; their retention follows section 6.

### 4.6 Tenancy

- `PROPOSED` Tenant-owned models use `App\Models\Concerns\BelongsToStore` and are added to the `scoped_models` allow-list in `config/tenancy.php` (VERIFIED mechanism: the scope only applies to listed models). Every controller additionally checks ownership with a 403 on mismatch, because the scope applies per allow-listed model and per resolved store (see GAP-004, GAP-006).

---

## 5. Generation service

### 5.1 Job lifecycle

- `PROPOSED` **Outbox first.** Requesting an export inserts the row in the same transaction as its audit event, exactly the shape of the existing commerce outbox (VERIFIED: transactional outbox with `delivery_id`, `attempts`, `deliver_after`, pruning command in `packages/workdo/LynomiaChat/src/app/Console/Commands/DeliverLynomiaCommerceEvents.php`).
- `PROPOSED` **Drain.** A scheduled command `app-studio:run-exports` (every minute, `withoutOverlapping()`) claims rows with an atomic `UPDATE ... WHERE state = 'queued' AND deliver_after <= now()` that sets `claimed_by` and `lease_expires_at`. This follows the existing schedule precedents (`routes/console.php:9`, `zid:process-events`; the module provider's `schedule->command(...)->everyMinute()->withoutOverlapping()`). A `ShouldQueue` job may call the same claim routine once a queue worker exists; both paths are safe together.
- `UNKNOWN` Whether production runs a queue worker or `schedule:run` at all. VERIFIED facts: `config/queue.php:16` defaults to `database`; the `jobs`, `job_batches`, `failed_jobs` tables exist (`0001_01_01_000002_create_jobs_table.php`); the host app has no `app/Jobs` directory and the only job classes live in the `LotteryPrizes` module; `deployment/deploy.sh:241` only **warns** when no `schedule:run` cron entry exists; tests run with `QUEUE_CONNECTION=sync` (`phpunit.xml:39`). The design therefore depends on a scheduler, not on a queue worker, and says so to the operator at deploy time.
- `PROPOSED` **Leases and retries.** A lease expires after the job's wall-clock limit plus a margin; an expired lease returns the row to `queued` while `attempts < 3`, with `deliver_after` backoff. Only `platform_error` is retried; `input_invalid` is not.
- `PROPOSED` **Fairness.** One running export per project, a global concurrency cap, oldest-first.

### 5.2 Where the generator runs (PROPOSED options)

| Option | Description | Assessment |
|---|---|---|
| A. Same host as the web application | the scheduled command starts a sandboxed container or process | Needs the Dart/Flutter toolchain and a sandbox on the web host; whether the host allows that is `UNKNOWN` (the code base carries a control-panel domain service, `app/Services/WebuzoDomainService.php`, which suggests a managed host; INFERRED). Acceptable for Phase 1 only |
| B. Separate worker (recommended) | a worker host pulls claimed jobs through the worker API of section 7.3, runs the generator, uploads the result | Keeps the toolchain, untrusted inputs and CPU off the web host; needs a small authenticated API (HMAC-signed, the pattern of `GuardEventIngress`/`EventSignature`, VERIFIED in the LynomiaChat module) |

Decision is open (OQ-2). Both modes use the same claim routine and the same sandbox contract.

### 5.3 Invocation contract

`PROPOSED` The worker materialises, in a fresh empty directory per job: `in/merchant.manifest.json` (the revision's canonical text), `in/bundle/` (only referenced files at their bundle paths, including `firebase/google-services.json` and `firebase/GoogleService-Info.plist`), and an empty `out/`. It then runs, using the flags that exist today:

```
dart run tool/generate_merchant_source.dart \
  --manifest in/merchant.manifest.json --bundle in/bundle \
  --out out/tree --zip out/source.zip \
  --template-root /opt/app-studio/templates/store-syria-customer-app/<version>
```

The working directory is the read-only template checkout (trusted code); the untrusted inputs are passed only as path arguments. `PROPOSED` Compile the generator once per template version into a self-contained executable (the repository already uses `dart compile exe` for its release-environment probe, `tool/test_release_environment.sh`), so a job does no package resolution and writes no cache next to the template; whether this generator compiles and behaves identically that way is `UNKNOWN` and is part of Phase 0.

| Outcome (IMPLEMENTED in `cli.dart`) | Export result (PROPOSED) |
|---|---|
| exit `0` | verify (5.5), then `succeeded` |
| exit `1`, issues about merchant inputs | `failed`, `failure_class = input_invalid`, issues stored (code, field, severity) |
| exit `1`, a template or output-verification code from the list in 3.3 | `failed`, `template_defect`, operator alert, not retried |
| exit `2`, timeout, kill by limit, missing output | `failed`, `platform_error`, retried up to 3 times |
| any verification mismatch (5.5) | `failed`, `integrity_mismatch`, operator alert |

The CLI prints issues as text lines (`severity: code [field]: message`). `PROPOSED` The worker parses codes and fields only and discards the message text. A machine-readable `--report-json <file>` option would be sturdier; it does not exist and is recorded as a requested Flutter-side follow-up (section 10.4).

### 5.4 Determinism and idempotency

- `IMPLEMENTED, TESTED` Output is a pure function of (template tree, canonical manifest, bundle bytes, generator version): sorted iteration, canonical JSON, LF endings, no timestamps or host data. The identity of an export is `source_tree_sha256`; archive bytes depend on the zlib version (documented in `zip_writer.dart`).
- `PROPOSED` The worker image is pinned by digest per template version (`image_ref`), so archive bytes are stable in practice too. `archive_sha256` is recorded but the tree hash is the contract.
- `PROPOSED` **Same revision plus same template plus same generator gives the same tree hash.** A second request returns the existing export (I-3). After expiry the platform regenerates and compares the new tree hash with the recorded one; a difference is an `integrity_mismatch` incident, never silently accepted.
- `PROPOSED` **Canary.** Publishing a template version (section 10) runs one synthetic merchant through the worker image and compares the result with the golden tree hash taken in this repository's CI.
- `PROPOSED` **Cache.** The cache key is the `dedupe_key`; there is no second cache.

### 5.5 Verification before an export is accepted

`PROPOSED` Every step must pass before the archive is stored and the export is marked `succeeded`:

1. Exit code `0` and the archive exists within size and entry-count limits.
2. `merchant-export.json` parses; `template.id`, `template.version` and `template.tree_sha256` equal the registry row; `manifest.sha256` equals the revision's `manifest_sha256` (I-7); `generator.version` equals the requested one.
3. The source tree hash is recomputed independently (PHP) from the archive entries with the generator's published rule (SHA-256 over sorted lines `path NUL x-or-dash NUL content-hash LF`, excluding `merchant-export.json`; `FileTree.contentHash`, IMPLEMENTED) and compared with `source_tree_sha256`. The executable bit comes from the archive's external attributes.
4. No entry matches the template's `never_export` patterns (copied into the registry row) and no entry matches the platform's secret patterns (private key blocks, service-account fields, keystore magic bytes, `key.properties`).
5. `BUILD-INSTRUCTIONS.md`, `merchant.manifest.json` and `merchant-export.json` exist.

### 5.6 Isolation and limits

`PROPOSED` defaults, to be tuned once the generator's runtime and the template's size are measured (**not measured here: UNKNOWN**).

| Control | Default |
|---|---|
| Process | one container or namespace per job, unprivileged user, no capabilities, read-only template mount, writable tmpfs only for `in/` and `out/` |
| Network | none (the generator needs none); no DNS; no `pub get` at job time. The worker image already holds the resolved package set for its template version (`pubspec.lock` enforced) |
| Secrets | none mounted; no environment inheritance except an allow-list |
| Time and memory | wall clock 180 s, memory 1 GiB, one CPU, bounded process count |
| Output | at most 300 MiB and 20,000 entries; larger is `platform_error` |
| Inputs | manifest at most 256 KiB; bundle at most 25 MiB; no symbolic links (the CLI already refuses them) |
| Per store | one running export; 10 exports per day; 3 queued |
| Global | N concurrent jobs; queue depth alarm |

### 5.7 What is logged and what must never be

| Logged (PROPOSED) | Never logged, stored in a log, or placed in an audit or error row |
|---|---|
| ids (project, revision, export), template and generator versions, state transitions, durations, exit code, sizes and entry counts, hashes, issue **codes and field paths**, request id | manifest content or any manifest value; Firebase file bytes or the keys in them; Maps keys; the Facebook client token; asset bytes; original file names; generator message text; worker stdout or stderr beyond a truncated, code-only digest; user passwords or tokens; any `Authorization` header |

- `PROPOSED` None of the feature's routes passes through the request/response logging middleware of the existing API (`APILog`, `AdminApiLog`; class of problem: GAP-005). A route-inspection test asserts it.
- `PROPOSED` Exceptions are reported by class and request id; stack traces are not stored in `last_error` (191 characters, like the outbox).

---

## 6. Source hosting and download

### 6.1 Storage

| Decision | Value | Evidence |
|---|---|---|
| Disk | a new private disk `app_studio` in `config/filesystems.php`, driver `local`, root `storage_path('app/app-studio')`, no URL, visibility private | disks today: `local`, `public`, `theme`, `s3`, `wasabi` (`config/filesystems.php`, VERIFIED) |
| Not these disks | not `theme` (its root is the application base path) and not the helpers `upload_theme_image` / `Utility::upload_file`: they write through that disk and hand back `url(...)` addresses, i.e. files meant to be served by URL (`app/Helper/helper.php:297`, `app/Models/Utility.php:309`). Not the `public` disk either | VERIFIED (code); serving is INFERRED |
| Remote storage | optional later; the platform's S3/Wasabi settings are chosen per installation in `settings` (`Utility::upload_file`), whether any is configured is `UNKNOWN`. A bucket for this feature must be private with server-side encryption | PROPOSED |
| Layout | `app-studio/{project_id}/assets/{sha[0:2]}/{sha}` and `app-studio/{project_id}/exports/{export_id}/source.zip` plus a copy of `merchant-export.json` | PROPOSED |
| Back-up | the backup step of the deploy script is a database dump (`deployment/deploy.sh`, "4. Database backup"); no file back-up step was found in it. Archives are reproducible from revisions; **assets are not**, so assets need file back-up coverage; whether any exists is `UNKNOWN` | VERIFIED / UNKNOWN |

### 6.2 Retention (PROPOSED defaults, configurable in a module config file as `lynomia.php` does)

| Data | Default | Reason |
|---|---|---|
| Export archive | 30 days after success, and always the latest 2 successful per project | reproducible, large |
| Export metadata and events | kept while the project exists | audit, hashes |
| Revisions and their assets | kept while the project exists | the merchant's history |
| Draft | kept while the project exists | working copy |
| Check results | 7 days | transient |
| Orphan blobs (no retained revision) | 14 days | clean-up |
| `audit_logs` rows of the feature | 24 months | ip and user agent are personal data |
| Signed links | 5 minutes | section 6.3 |
| Worker scratch directories | removed at job end | untrusted inputs |

### 6.3 Download

- `PROPOSED` `POST .../exports/{id}/download-links` re-checks plan module, permission, store ownership and that the export is `succeeded` and not expired, then returns a Laravel temporary signed route valid 5 minutes bound to the user. The download route itself requires `signed` **and** the session (`auth`) and re-checks the permission. The `signed` middleware is used once today, for e-mail verification (`routes/auth.php:45`); no signed download exists (VERIFIED), so this is new.
- `PROPOSED` For the automation API the ZIP is streamed to the bearer-token holder who has the `app-studio:download` ability; no public URL exists.
- `PROPOSED` Response headers: `Content-Type: application/zip`, `Content-Disposition: attachment; filename="<project-slug>-<revision>-<template>.zip"` (file name built from validated characters, never from merchant text), `Cache-Control: private, no-store`, `X-Content-Type-Options: nosniff`, `ETag` and `X-App-Studio-Source-Tree-SHA256`. The export resource also returns `archive.sha256` and `source_tree_sha256`, and `merchant-export.json` inside the archive repeats the tree hash.
- `PROPOSED` **Integrity for the merchant.** `sha256sum` of the ZIP against `archive.sha256`. A tool to recompute the *tree* hash from an extracted directory, so a merchant can verify `merchant-export.json` offline, does not exist yet (requested follow-up, 10.4).
- `PROPOSED` **Access control.** Owner and staff with `Download App Studio Source` (permission names follow the existing "Manage X" style; permission rows exist only if created by `Utility::addNewData()` or a module seeder, `app/Models/Utility.php:2639` and the comment in `AuthServiceProvider`). Operators do not download a merchant's package by default; a support download requires a reason, is audited as `operator.viewed`, and is subject to OQ-6. An impersonated session (the `lab404/laravel-impersonate` package is installed) is recorded as such.
- `PROPOSED` **Rate limits** as named limiters in `RouteServiceProvider::boot` style (VERIFIED example: `auth`, `app/Providers/RouteServiceProvider.php:52`), keyed by store and user, not by IP alone: `app-studio-write` 60/min, `app-studio-export` 6/hour, `app-studio-download` 20/hour, `app-studio-token` 10/min. The class of problem with the group-wide limiter is GAP-010.
- `PROPOSED` **Malware and size.** Upload limits: image at most 2 MiB, Firebase file at most 256 KiB, bundle at most 25 MiB; type from bytes, decode check, pixel cap, optional re-encode that strips metadata when an image extension is available (`UNKNOWN`: GD or Imagick on the host); an antivirus hook only if one exists on the host (`UNKNOWN`). The ZIP itself is produced by the platform's own generator, not uploaded, and passes 5.5.
- `PROPOSED` **Deletion.** Merchant deletes an export (blob removed, row kept as `deleted`); project archive or store deletion queues a purge of blobs, exports, revisions, drafts and assets (stores can be deleted through the web and the admin API, VERIFIED `Route::delete('deletestore', ...)` in `routes/api.php`); each purge is audited; quotas for stored assets count toward the plan's storage limit through `Utility::updateStorageLimit` (`Utility.php:781`) or are exempt (OQ-4).

---

## 7. API surface (proposal, not a finalized Store Syria API)

> `PROPOSED`. Names, paths and shapes below carry **no compatibility promise** and are **not** part of any Store Syria contract. The installed mobile app never calls them, and the Flutter app must not hard-code them (D-008). Existing Store Syria error envelopes (`{status, message, data}` with HTTP 200, GAP-002) are not reused here; the cross-repository rule 403 for authorisation and 401 for credential problems only applies (BelongsToStore documentation, `app/Models/Concerns/BelongsToStore.php`).

### 7.1 Surfaces and authentication

| Surface | Prefix | Auth | Notes |
|---|---|---|---|
| Dashboard (Blade plus XHR) | `/app-studio/...` registered in the module's routes with `web`, `auth`, `xss`, `setlocate`, `verified`, `PlanModuleCheck:AppStudio`, Laratrust `permission:` | session + CSRF | literal first segment. Registered in `routes/web.php` it must precede the `require` of `routes/customer.php` (`routes/web.php:1313`). For a module provider the order against the storefront slug routes is `UNKNOWN`, so a route-inspection test (A6) asserts that `GET /app-studio` resolves to the dashboard (LynomiaChat uses the same literal-first-segment style, VERIFIED) |
| Automation API | `/api/admin/app-studio/v1/...` | Sanctum personal access token with abilities and a mandatory expiry | the `admin` path prefix cannot be taken by a store slug at the first segment. The CI auth-coverage and contract ratchets parse **only** `routes/api.php` (`tests/Support/ApiContract/RouteFileParser.php`, VERIFIED), so routes registered by a module provider are invisible to them; a module ships its own route-inspection test that every route carries the auth and ability middleware (A6 in section 12) |
| Worker API (remote worker only) | `/api/internal/app-studio/worker/v1/...` | HMAC-signed request with a per-worker secret, size cap and its own limiter, no session, no `web` group | pattern of `GuardEventIngress` (VERIFIED) |

- `PROPOSED` Tokens: created in the dashboard for the signed-in user, abilities `app-studio:read`, `:write`, `:export`, `:download`, expiry at most 90 days, revocable, last-used shown. VERIFIED context: existing tokens are issued without an abilities argument (`createToken('auth_token')`, five call sites) and no Sanctum ability alias is registered in the alias list of `bootstrap/app.php:16`. So `PROPOSED`: register the ability aliases, and add a dedicated middleware that accepts only a `User` principal of the owning store carrying the ability; the principal-class problem of the existing middleware is GAP-004, and this design does not depend on that middleware.
- `PROPOSED` Responses never include secrets. Ids are opaque ULIDs with a type prefix (`prj_`, `rev_`, `exp_`, `ast_`).

### 7.2 Dashboard and automation resources (PROPOSED)

| Method and path (relative) | Purpose | Ability | Success |
|---|---|---|---|
| `GET /project` | the store's project, key, pins | read | 200 |
| `GET /draft`, `PUT /draft` | read and save the draft (`If-Match: row_version`) | read / write | 200, 409 `draft_conflict` |
| `POST /assets` (multipart: `slot` or `kind`, file) | upload; returns the asset (hash, size, dimensions, `meta`) | write | 201, 413, 415, 422 |
| `DELETE /assets/{id}` | unbind from the draft (blob kept while a revision references it) | write | 204 |
| `POST /checks` | run `--check` for the current draft | write | 202 + `GET /checks/{id}` |
| `POST /revisions` | freeze (needs a passed check for the draft hash) | export | 201, 409 `check_required` |
| `GET /revisions`, `GET /revisions/{no}`, `GET /revisions/{a}/diff/{b}` | history and field diff with the BUILD / RUNTIME classification | read | 200 |
| `POST /exports` `{revision_no, template_version?, idempotency_key?}` | request generation | export | 202, 200 when an equal export exists, 409 `export_in_progress`, 429 |
| `GET /exports`, `GET /exports/{id}` | list, state, hashes, issues | read | 200 |
| `POST /exports/{id}/download-links` | short-lived signed link (dashboard) | download | 200 |
| `GET /exports/{id}/download` | stream (token holders) | download | 200, 410 `expired` |
| `DELETE /exports/{id}` | remove the blob | export | 204 |
| `GET /templates` | supported template versions and their notes | read | 200 |
| `POST /tokens`, `DELETE /tokens/{id}` | automation tokens (dashboard only) | session | 201, 204 |

Operator-only (dashboard, gate in the style of `manage-platform-addons`): list all projects and exports, publish and withdraw template versions, set a kill switch, suspend a project.

### 7.3 Worker API, remote worker mode (PROPOSED)

| Path | Purpose |
|---|---|
| `POST /jobs/claim` | atomically claim the next job; returns job id, lease, template version and image ref, signed one-time URLs for the manifest and each bundle file |
| `POST /jobs/{id}/heartbeat` | extend the lease |
| `POST /jobs/{id}/complete` | upload result (archive stream, `merchant-export.json`, issues by code and field) |
| `POST /jobs/{id}/fail` | report `platform_error` with an error class only |

### 7.4 Shapes (PROPOSED)

```jsonc
// POST /exports   ->  202
{ "data": { "id": "exp_01J...", "state": "queued", "revision_no": 4,
            "template_version": "0.1.0", "generator_version": "1.0.0",
            "links": { "self": "/api/admin/app-studio/v1/exports/exp_01J..." } } }
```

```jsonc
// GET /exports/{id}  ->  200 (succeeded)
{ "data": { "id": "exp_01J...", "state": "succeeded", "revision_no": 4,
            "template": { "id": "store-syria-customer-app", "version": "0.1.0", "tree_sha256": "<64 hex>" },
            "manifest": { "sha256": "<64 hex>" },
            "source_tree_sha256": "<64 hex>",
            "archive": { "sha256": "<64 hex>", "size_bytes": 0, "expires_at": "2026-11-20T00:00:00Z" },
            "issues": [] } }
```

```jsonc
// POST /checks (finished) or any validation failure  ->  422
{ "error": { "code": "validation_failed", "request_id": "req_...",
             "message": "Some settings need attention.",
             "issues": [ { "code": "firebase_android_package_mismatch",
                           "field": "firebase.android_client_file", "severity": "error",
                           "message": "<merchant-language text from the catalogue>" } ] } }
```

### 7.5 Errors (PROPOSED)

| HTTP | `error.code` | When |
|---|---|---|
| 401 | `unauthenticated` | missing, malformed or expired credential (nothing else) |
| 403 | `forbidden`, `plan_module_missing`, `ability_missing`, `not_store_owner` | authorisation and tenancy denials |
| 404 | `not_found` | unknown id or route |
| 409 | `draft_conflict`, `check_required`, `export_in_progress`, `revision_conflict` | state conflicts |
| 410 | `expired` | archive past retention |
| 413 / 415 | `asset_too_large`, `asset_type_unsupported` | upload limits |
| 422 | `validation_failed` | `issues[]` carries generator codes verbatim (`code`, `field`, `severity`) |
| 429 | `rate_limited` | with `Retry-After` |
| 500 | `internal_error` | request id only; generator and template defects are never detailed |
| 503 | `generation_unavailable` | kill switch on, or no worker lease available |

Generator exit and issue codes map to exports as in 5.3; the HTTP layer carries the same `code` strings so a script can branch on them.

---

## 8. Runtime sync boundary

**Rule (D-007, D-008).** `PROPOSED` The installed app reads at run time only what existing, compatible Store Syria endpoints give it; it never assumes an unfinished endpoint exists. Today the matrix has **0** `EXISTS_COMPATIBLE` rows ([API-CONTRACT-MATRIX](../integration/API-CONTRACT-MATRIX.md)), and `MerchantConfigResolver` has no remote source (CONFIGURATION-CONTRACT, "Resolution and fallback"), so **every runtime-class value is, in practice, the bundled document until the gaps below close.**

| Concern | Baked into the export (build time) | Read at run time | Matrix row / gap | Status today |
|---|---|---|---|---|
| Application identity, ids, scheme, hosts, icons, splash, Firebase files, defines, version | yes (manifest BUILD keys) | no | n/a | export |
| `store.key`, `api.base_url`, bundled fallback `assets/config/merchant.json` | yes | no | n/a | export |
| Merchant runtime document (brand colours, locales, currencies, contact, features, minimum app version) | fallback copy only | a public per-store config document | `configUri` (config r1, `PARTIAL`), GAP-140, GAP-141, GAP-142, GAP-007 | `MISSING` as a whole; no remote source in the app |
| Dynamic home and header sections | no | version and home payloads | `themeVersionUri` (config r4), `themeHomeUri` (config r5), GAP-143, GAP-144 | `MISSING` |
| Push token registration and topics | topic name | token registration | `tokenUri` (auth r23), GAP-008 | `MISSING` |
| Language preference | default locale | API locale negotiation | `setCurrentLanguage` (auth r26), GAP-009 | `MISSING` |
| Deep-link resolution, association files | hosts and prefixes | resolver | `deepLinkResolveUri` (config r8), GAP-146 | `MISSING` |
| Catalogue, cart, orders, customer account | no | every shopper call | all other domains; GAP-001, GAP-002, GAP-004 first | `MISSING` / `EXISTS_DIFFERENT_*`; no adapter in the app |
| Telemetry | no | intake | config r7, r9, r10, GAP-145 | `MISSING` |

- `PROPOSED` **When runtime publishing exists** (GAP-169, extending GAP-140): the same revision data produces the public `runtime` document, served with a revision number and ETag, never newer in schema than the oldest app version the platform has seen in use (`X-App-Version` request header, IMPLEMENTED on the app side); the app already rejects a newer schema and falls back (D-007). A merchant's "publish content update" then creates no export.
- `PROPOSED` The runtime document published for a store is the validated `runtime` section of a **frozen revision**, not a live read of settings, so an unreviewed edit cannot reach shoppers.
- `PROPOSED` Until then the dashboard says plainly that content changes need a new package; it does not present a live-update button.

---

## 9. Security and privacy

### 9.1 What is never in an archive

| Class | Enforcement | Label |
|---|---|---|
| Signing keys and certificates: `*.jks`, `*.keystore`, `*.p12`, `*.pfx`, `*.p8`, `*.pem`, `*.cer`, `*.mobileprovision`, `key.properties`, `local.properties` | `never_export` in `template.json`, checked again by `verifyGeneratedTree` (`forbidden_file_in_export`); platform re-scan (5.5) | IMPLEMENTED + PROPOSED |
| Environment files, `service-account*.json`, `*-adminsdk-*.json` | same | IMPLEMENTED + PROPOSED |
| Firebase Admin and FCM server credentials, OAuth client secrets | not manifest fields; secret-looking key names (`password`, `private_key`, `client_secret`, `keystore`, `service_account`, `p12`, `jks`, `admin_sdk`, `api_secret`) and secret-looking values are errors (`manifest_secret_field`, `manifest_secret_value`); Admin material inside a Firebase file is refused | IMPLEMENTED (`manifest.dart`, `firebase_client_config.dart`) |
| Backend API secrets, payment and SMS keys | have no place in the manifest, the template or the worker image; the generated app talks to a public API only | PROPOSED |
| Signing references | only `secret:<name>` strings in `publishing.*` (names, never values), as `publishing_identity.dart` requires | IMPLEMENTED |
| The template's own repository material: `docs/`, `test/`, `.claude/`, `.github/`, `CLAUDE.md`, the hashed denylist, `white_label/` of the template | allow-list `include` plus `never_export` | IMPLEMENTED |
| Another merchant's data | the worker receives one project's inputs only; the synthetic-merchant isolation tests prove no identifier crosses | IMPLEMENTED (tests) + PROPOSED (one project per job) |

### 9.2 Client-shipped values the platform does handle

These ship inside every installed app, so they are not secrets, but they are tenant-confidential data and are never logged.

| Value | Handling (PROPOSED) |
|---|---|
| Firebase client files | stored as private assets; parsed summary in `meta`; API key never copied out; masked in the UI; never shared across stores; the merchant restricts the key by package or bundle id in their own console |
| Maps keys (Android, iOS) | stored in the revision JSON, which is access-controlled; masked after entry (first 4 characters then an ellipsis); never in logs, audit rows or error text; the dashboard tells the merchant to restrict the key by application and certificate |
| Facebook client token | semi-public; same rules as Maps keys; kept out of logs (`.claude/rules/security.md`) |
| Google server client id, Facebook app id | public identifiers; stored plainly |
| Team ID, upload alias, certificate SHA-256 | public identifiers; stored plainly |

Encrypting these columns would protect little, because key custody on the installation is outside this feature's control (gap register, global constraint 6); encryption at rest is therefore not offered as an access control.

### 9.3 Supply chain

- `PROPOSED` Template versions are built from a tagged commit of this repository; the worker image is built from the tag with `flutter pub get --enforce-lockfile`, tested in CI, pinned by digest, and rebuilt only by a deliberate release.
- `PROPOSED` The export includes `docs/legal/THIRD-PARTY-LICENSES.md` and `ASSET-PROVENANCE.md` (already in `template.json` `include`). Licence status of some bundled packages is unresolved (D-022: 13 documented exceptions, 9 of them pending LIC-3 and LIC-7); this blocks external merchants (OQ-8).
- `PROPOSED` The worker holds no credentials and no network. Template and manifest hashes are verified at job start; the canary export (5.4) runs on every worker image change.
- `PROPOSED` The Store Syria CI rules apply to the eventual change: no edits under `packages/workdo/` except exact-name first-party modules (`.github/scripts/guard-no-workdo-changes.sh`), a `SECURITY-DIFF-REVIEW: completed` marker for routes, middleware, config and migrations, real isolated tests (SQLite in memory), and the known-test-outcomes record (`.github/known-test-outcomes.json`).

### 9.4 Privacy

- `PROPOSED` Personal data in the feature: user ids, `ip_address` and `user_agent` in audit rows, merchant contact details inside the runtime section. Contact fields are explicit merchant inputs, never auto-copied from the owner's profile (privacy class: GAP-140).
- `PROPOSED` Retention and erasure follow 6.2 and the deletion rules of 6.3.
- `PROPOSED` No analytics or third-party calls from the feature.

### 9.5 Public repositories

`PROPOSED` Neither this document nor the feature's code, commits, PR text or CI output describes an unresolved weakness. Sensitive reports go outside the repositories (P2-9). Register IDs are used where a dependency on an existing weakness matters (GAP-002, GAP-004, GAP-005, GAP-006, GAP-010, GAP-141).

---

## 10. Template and generator versioning, upgrades, compatibility

### 10.1 Version numbers in play

| Number | Where | Today | Policy (PROPOSED) |
|---|---|---|---|
| Manifest `schema_version` | `manifest.dart` | `1`; any other value stops with `manifest_schema_unsupported` | bump only for a breaking change; a migrator is required |
| Runtime document `schema_version` | `MerchantRuntimeConfig` | `1`; a newer one is rejected by the app (D-007) | additive fields inside a version; bump rarely |
| Export descriptor `schema` | `merchant-export.json` | `1` | additive |
| Template version | `template.json` | `0.1.0` | semantic versioning (10.2) |
| Generator version | `generatorVersion` | `1.0.0` | recorded in every export |
| Toolchain pin | `template.json` `toolchain` | Flutter 3.47.7, Dart 3.13.5 | changes only with a template release |

### 10.2 Compatibility rules

- `PROPOSED` **PATCH** template: no manifest change; the output differs only in template files. **MINOR**: new optional manifest keys, new capabilities; existing manifests keep working and produce a different tree because template files changed. **MAJOR**: a manifest schema bump or a removed key.
- `PROPOSED` The generator is strict: an unknown key is an error. The platform therefore **selects the (template, generator) pair from `manifest_schemas`** in the registry and never sends a newer-schema manifest to an older generator.
- `PROPOSED` A merchant is told which supported versions exist and what changed; nothing upgrades silently. An export always records the versions used.

### 10.3 Upgrading without losing settings

1. Settings live in revisions, independent of templates. Choosing a newer template re-exports the same revision when its schema is supported (a new export row, section 2.3).
2. When the new template needs a newer manifest schema, a registered **migrator** (pure, deterministic, covered by fixtures) turns revision N into a **new** revision N+1 with `parent_revision_id` and the note "migrated from schema 1". The merchant reviews the diff and fills any new required field; defaults are never invented for identity or signing fields.
3. A removed key is shown in the diff as "no longer used"; its value stays in the old revision.
4. An already published app keeps running on its old template. The runtime document it understands is limited by its supported runtime schema; the platform never publishes a newer schema than the oldest app version in use (section 8).
5. Deprecated templates stay downloadable-for-regeneration for a stated period; `withdrawn` templates are never selected for new exports.

### 10.4 Flutter-side follow-ups this design asks for (PROPOSED requests, none implemented)

| Request | Why |
|---|---|
| `--report-json <file>` for the CLI: issues as `{severity, code, field}` plus hashes in `--check` mode | no text parsing; the platform can store the manifest hash at check time |
| `tool/verify_merchant_export.dart` (recompute the source tree hash from a ZIP or directory and compare with `merchant-export.json`) | merchant-side integrity check |
| Wire the Android, iOS and asset-slot writers into `allTransforms` and document the bundle layout for icon sets | exports are incomplete without them (section 1.1) |
| Publish a golden synthetic-merchant tree hash per template version | the worker canary |
| Export the manifest and issue-code fixtures as a stable test corpus | PHP parity tests (3.2) |

---

## 11. Optional future: build generation without store publishing

`DEFERRED`. Not part of any phase above. Building needs the Android SDK, JDK 21 (the Java release `android/` compiles against) and, for iOS, macOS with Xcode; neither can run in the development container (`BLOCKED`). If the owner later wants Store Syria to produce binaries (D-020 allows optional assistance, never publishing):

- `DEFERRED` **Option 1, merchant CI.** The platform hands over a build workflow template for the merchant's own CI. All secrets (upload keystore, passwords, Apple certificates or App Store Connect key) live only in the merchant's CI secret store; Store Syria never sees them.
- `DEFERRED` **Option 2, platform runners with temporary access.** macOS and Android runners that receive signing material only through an isolated, short-lived secret path, build, return the artifact, and are destroyed (the model of MERCHANT-SIGNING-AND-PUBLISHING, "Future Store Syria workflow"). Requirements before it can start: encrypted tenant-scoped secret handling with auditing (undefined today), log redaction proven by test, no outbound network except package mirrors, artifacts never reused across tenants, a documented position on the App Store review risk of generated apps (Guideline 4.2.6, D-020).
- `DEFERRED` In both options the build step never submits to a store.

---

## 12. Phased rollout and acceptance criteria (all PROPOSED)

| Phase | Scope | Acceptance criteria (all must hold; none is claimed today) |
|---|---|---|
| 0. Prerequisites | Flutter side: wire platform writers, `--report-json`, verify tool, golden tree hashes (10.4). Owner decisions OQ-1, OQ-2, OQ-8. Store Syria drift check re-run | generated tree passes `validate_build_config --release --strict`; two runs identical; a device build of an exported tree on Android and iOS (`BLOCKED` until a workstation with SDKs); licence position recorded |
| 1. Internal alpha | tables, drafts, revisions, exports, worker (mode A or B), private disk, operator-only artisan trigger; no merchant UI | A1: same (revision, template, generator) twice yields the same `source_tree_sha256` (test using the two synthetic merchants as fixtures). A2: a revision cannot be updated or deleted through the model, and `app-studio:verify` detects a modified row (tests). A3: seeded fake secrets in assets and Firebase files are refused and never reach an archive or a log (tests). A4: two stores' users cannot read each other's project, asset or export (403, test with two merchants). A5: concurrent claims never run an export twice. A6: route-inspection tests: no route of the feature passes through the request/response logging middleware, every API route carries the authentication and ability middleware, and `GET /app-studio` resolves to the dashboard and not to a storefront route. A7: hash alignment fixture proves PHP and Dart canonical text agree |
| 2. Merchant dashboard | forms, uploads, check preview, freeze, export, download, notifications, rate limits, Arabic and English strings | B1: PHP T0/T1 parity with the shared fixtures. B2: every code in 3.3 has a catalogue entry in both languages. B3: signed link expires at 5 minutes and is useless without the session. B4: limiter tests per store and per user. B5: RTL layout reviewed on a real browser (manual, recorded). B6: `SECURITY-DIFF-REVIEW` completed; CI guards green |
| 3. Automation and operations | token API, retention jobs, quotas, operator console, template registry and canary, kill switch | C1: the auth-coverage ratchet stays green with the new routes. C2: ability and expiry tests. C3: retention and purge tests. C4: a deliberately broken template version is caught by the canary |
| 4. Runtime publishing | public runtime document from frozen revisions, ETag and schema floor | D1: GAP-140 and GAP-141 closed in Store Syria. D2: recorded-fixture contract test in the app before any adapter (backend rule). D3: an installed older app ignores a newer schema safely (existing resolver tests) |
| 5. Optional builds | section 11 | `DEFERRED` |

Each phase ends with a drift check against the snapshot and updates to the project documents. External merchants are admitted only after Phase 2 and the licence decision (OQ-8).

---

## 13. Open questions for the owner

| # | Question | Options | Recommendation (PROPOSED) | Blocks |
|---|---|---|---|---|
| OQ-1 | Where does the code live in Store Syria? | (a) host app (`app/`, `routes/`, shared files such as `Utility.php`, `CompanyMenuListener.php`); (b) a first-party module like LynomiaChat, which needs the module name added to the allow-list in `guard-no-workdo-changes.sh` and to `$staticAddons` in `PackageServiceProvider` | (b): self-contained, testable, kill switch; the precedent exists | Phase 1 |
| OQ-2 | Where does the generator run? | web host, or a separate worker host (7.3) | separate worker; confirm whether the web host can run the toolchain at all | Phase 1 |
| OQ-3 | One app per store, or several (pilot, staging)? | one (`unique store_id`) or many projects per store | one for now; the schema can relax it | Phase 1 |
| OQ-4 | Commercial model and quotas: included in plans or an add-on; exports per day; do uploaded assets count toward the plan storage limit? | plan flag, plan module (`PlanModuleCheck`), paid add-on | plan module, assets counted, exports not | Phase 2 |
| OQ-5 | Retention and storage backend: defaults of 6.2; local disk or a private bucket | as listed | defaults above; private bucket when one exists | Phase 2 |
| OQ-6 | May operators download a merchant's package for support? | never; with a recorded reason and merchant notice; free | recorded reason plus notice | Phase 2 |
| OQ-7 | Error contract for the new API: real HTTP statuses, or the existing 200 envelope | follow GAP-002's eventual decision, or decide separately for this surface | real statuses for this surface, independent of GAP-002 | Phase 1 |
| OQ-8 | Terms under which exported source may be handed to a merchant: the template's own licence is undecided (D-022), and 9 packages carry documented licence exceptions pending LIC-3 and LIC-7 | resolve the exceptions first; or restrict to the owner's own merchants | do not open to external merchants until resolved | Phase 2 |
| OQ-9 | Disclosure and consent text shown to merchants before their first export: store-review risk (D-020), that they alone publish, third-party licences | owner and counsel wording | required; recorded acknowledgement (GAP-172) | Phase 2 |
| OQ-10 | After a first export, what should a change of store slug, custom domain or application id do? | warn; require confirmation; block | warn plus confirmation, never block | Phase 2 |
| OQ-11 | Support scope when a generated app fails a store review or a build | none; best effort; paid | owner decision, documented in the dashboard | Phase 2 |

---

## 14. Backend gaps this creates

Numbering: the register's families start at 001, 020, 040, 060, 080, 100, 120 and 140 and the 140 block is full, so this family starts at **GAP-160**. GAP-150 to GAP-159 are left unused. The full rows (closest asset, evidence, dependency, confidence) are appended to [BACKEND-GAP-REGISTER.md](../integration/BACKEND-GAP-REGISTER.md) as section 13. They have no Flutter API row, like GAP-148, and are not part of the register's counts. All are `PROPOSED` work; nothing is started.

| Gap id | Summary | Priority | Size | Depends on |
|---|---|---|---|---|
| GAP-160 | Data model and lifecycle: the `app_studio_*` tables, immutability rules, hash alignment | P1 | L | MIGRATION; DECISION (OQ-1, OQ-3) |
| GAP-161 | Module or host structure, permissions, plan gating, menu, tenancy allow-list, CI allow-list, kill switch | P1 | M | DECISION (OQ-1); NO-WORKDO (first-party exemption) |
| GAP-162 | Merchant dashboard: forms, uploads, check preview, revisions, exports, download, Arabic and English | P1 | L | GAP-160, GAP-161, GAP-163 |
| GAP-163 | Generation runtime: export outbox, scheduled drain, claim and lease, worker, sandbox, limits, verification | P1 | L | EXT (compute); DECISION (OQ-2); production scheduler and worker are UNKNOWN |
| GAP-164 | Private export and asset storage, retention and purge jobs, back-up coverage for assets | P1 | M | GAP-160 |
| GAP-165 | Signed short-lived download, integrity headers, named limiters, audit | P1 | M | GAP-010, GAP-004 |
| GAP-166 | API surface: prefix not shadowed by store slugs, token abilities and expiry, error contract, logging exclusion, worker HMAC API, regenerate the CI manifests | P1 | M | GAP-002, GAP-003, GAP-005 |
| GAP-167 | Asset and Firebase intake validation: type and decode checks, Admin-credential refusal, cross-store Firebase uniqueness | P1 | M | EXT (image library UNKNOWN) |
| GAP-168 | Stable store key issuance and exposure (extends GAP-007) | P1 | S | GAP-007 |
| GAP-169 | Runtime configuration publishing from frozen revisions, ETag, schema floor (extends GAP-140 and GAP-142) | P2 | L | GAP-140, GAP-141, GAP-142; DECISION |
| GAP-170 | Template and generator registry, canary, migrators, upgrade notices, operator console | P2 | M | GAP-160, GAP-163 |
| GAP-171 | Audit events, redaction, retention, tamper check, notifications | P2 | M | GAP-005; mail transport UNKNOWN |
| GAP-172 | Disclosure and licence gates in the dashboard, recorded acknowledgement | P2 | S | DECISION (OQ-8, OQ-9) |

---

## Appendix A. Evidence index

**VERIFIED in the Store Syria snapshot (`1eebc721`)** (paths relative to its root):

| Fact | Path |
|---|---|
| Laravel 11, PHP ^8.2, Sanctum, Laratrust, model caching, impersonation packages | `composer.json` |
| Default queue connection `database`; job tables exist; no host `app/Jobs`; module-only job classes | `config/queue.php:16`, `database/migrations/0001_01_01_000002_create_jobs_table.php`, `packages/workdo/LotteryPrizes/src/app/Jobs/` |
| Schedule precedents and the deploy-time warning | `routes/console.php:9`, `packages/workdo/LynomiaChat/src/app/Providers/LynomiaChatServiceProvider.php` (`registerCommands`), `deployment/deploy.sh:241` |
| Transactional outbox, scheduled drain, pruning | `packages/workdo/LynomiaChat/src/database/migrations/2026_10_19_000100_create_lynomia_commerce_events_table.php`, `.../Console/Commands/DeliverLynomiaCommerceEvents.php` |
| First-party module loader and CI exemption by exact name | `app/Providers/PackageServiceProvider.php:31`, `.github/scripts/guard-no-workdo-changes.sh:52` |
| Module shape: `module.json`, `composer.json`, provider, routes with explicit middleware, permission seeder, menu listeners | `packages/workdo/LynomiaChat/` |
| Roles and permissions: Laratrust models with `module` column; operator type and gate | `app/Models/Permission.php`, `app/Models/Role.php`, `app/Http/Middleware/PlatformOperatorOnly.php:49`, `app/Providers/AuthServiceProvider.php:39` |
| Plan module gating and plan fields | `app/Http/Middleware/PlanModuleCheck.php`, `app/Models/Plan.php` |
| Menu entries "Store Setting" and "Mobile App Settings" | `app/Listeners/CompanyMenuListener.php:79,92` |
| Legacy mobile settings screen, `app_settings`, `fcm_Key` write path | `resources/views/AppSetting/mobile_content.blade.php`, `app/Http/Controllers/AppSettingController.php` (`FirebaseSettings`, `MobileScreenContent`), `routes/web.php:911-912,1118` |
| Disks and web-addressable upload helpers | `config/filesystems.php`, `app/Helper/helper.php:297`, `app/Models/Utility.php:309` |
| Storage limit accounting | `app/Models/Utility.php:781` |
| `settings` table and models with `Cachable` | `database/migrations/2023_12_11_100148_create_settings_table.php`, `app/Models/Setting.php` |
| `stores` table (slug without unique index) | `database/migrations/2023_12_14_090259_create_stores_table.php` |
| Audit helper and table | `app/Models/AuditLog.php`, `database/migrations/2026_10_12_000105_create_audit_logs_table.php` |
| Tenancy trait and allow-list | `app/Models/Concerns/BelongsToStore.php`, `config/tenancy.php:141` |
| Named limiter example; group-wide throttle | `app/Providers/RouteServiceProvider.php:52`, `bootstrap/app.php` (`throttleApi('120,1')`) |
| API layout: `{slug}` customer routes, `admin` group, token minting, `CustomAuth` | `routes/api.php:133`, `app/Http/Controllers/Api/*`, `app/Http/Middleware/CustomAuth.php` |
| Request/response logging middleware exist | `app/Http/Middleware/APILog.php`, `AdminApiLog.php` |
| `signed` middleware used once (e-mail verification) | `routes/auth.php:45` |
| CI guards: workdo, GATE F, API contract and auth-coverage ratchets, security-diff review | `.github/workflows/ci.yml`, `.github/scripts/` |
| Blade dashboards (`@extends('layouts.app')`), Arabic strings, web route order | `resources/views/layouts/app.blade.php`, `resources/views/AppSetting/mobile_content.blade.php`, `resources/lang/ar.json`, `routes/web.php:400,1313` |
| Test environment (SQLite memory, sync queue) | `phpunit.xml`, `tests/bootstrap.php` |

**UNKNOWN (not verified, nothing assumed):** whether production runs `queue:work` or `schedule:run`; whether the web host can run the Dart/Flutter toolchain or a sandbox; PHP image extensions (GD or Imagick) and any antivirus; mail transport (`.env.example` defaults to `log`); production database engine, privileges and live schema (undeclared tables exist, per the register); production values of the tenancy switches; whether S3 or Wasabi is configured; file back-up coverage; whether the API answers on custom domains; origin drift since `1eebc721`; the generator's runtime and the template tree's size; whether PHP reproduces the generator's canonical JSON byte for byte; the asset-bundle layout for icon sets.

Final reminder: Store Syria generates the merchant application; each merchant owns and publishes their own application. We do not publish merchant applications on their behalf.

## Canonical-JSON parity for the PHP side (P3-7, 2026-10-28)

The platform stores a manifest and the generator derives its canonical bytes; the manifest digest recorded in `merchant-export.json` is the SHA-256 of **those bytes**, and the export tree hash is computed over the generated tree. Two implementations of the same canonical form is the one place where this design can fail silently: a different indent or an escaped slash produces a different digest, and the merchant sees a download that will not verify.

The rules are not left as prose to be re-read. `test/fixtures/parity/` is a corpus a PHP test can assert against: per case an input, the expected canonical bytes and their digest, listed in `index.json` with the rule summary. The two merchant manifests point at the canonical files `test/fixtures/manifests/` already owns; `canonical/edge-shapes.json` adds one value per rule — key order (including a non-ASCII key and `Aa` before `aa`), empty object and array, raw non-ASCII and `/` and DEL and U+2028, the five named control escapes plus lower-case `\u00xx`, quotes and backslashes, and ±2^53 integers.

`dart run tool/generate_parity_fixtures.dart` checks the corpus and changes nothing; `--write` refreshes it. `test/generator/parity_fixtures_test.dart` fails if `canonicalJson` ever stops producing the committed bytes, so the Dart side cannot drift away from what the PHP side was told. The export tree hash is deliberately **not** fixtured: it is per template version, it travels in each export's own metadata, and `tool/verify_merchant_export.dart --expected-tree-sha256` is how a release pins it.
