# Project State

Single page answer to "where are we?". Update at the end of every substantial session. If this file and the repository disagree, the repository wins; fix this file.

> **For readiness, read `ENGINEERING-BASELINE.md` instead.** It is the one
> authoritative statement of what is verified, how, and what is blocked on
> whom. This page is the running history: the per-session "verified numbers"
> sections below are dated snapshots and are not maintained after their
> session. Where they disagree with the baseline document, the baseline
> document is right.

- **Phase 07 Stream B (customer-commerce api/v1 adapters), 2026-12-21 — B01–B11 COMPLETE, B-FINAL in progress on `claude/phase07-customer-commerce` (head `af802cd`).** All approved customer-commerce journeys are implemented as config-selected api/v1 adapters and the full white-label suite is GREEN: **app-unlock `flutter test` 3447 passed (exit 0), `flutter analyze` 0 errors (inherited info/warning baseline only), `dart run tool/scan_legacy_identity.dart` 0 hard findings (merchant-neutral, D-023), format gate green.** Adapters: splash/config+COD discovery, catalogue browse/search/detail(by-slug), wishlist, reviews, cart, coupon, shipping, address read, checkout+COD, orders+cancel, loyalty — all gated on `MerchantRuntimeConfig.useStoreSyriaV1` (manifest `api.backend==store_syria_v1`; backend-selection test pins it; legacy default preserved). syriastore98 (backend) Contract 332 passed; Unit + Feature + known-outcome gate running for B-FINAL. Residual GAPs (owner-gated backend work) and executable follow-ups (geo-selector/address-write, variant add-path) in `BACKEND-GAP-REGISTER.md §14`. Older status line below.
- **Phase 07 Stream B earlier checkpoint (head `8c55919`).** Config-selected Store Syria `api/v1` adapters (`lib/core/store_syria_v1/`), active only when the merchant manifest sets `api.backend == 'store_syria_v1'`; the legacy 6amMart adapters stay registered and are the default. DONE + pushed + MockClient-tested (analyze clean on Flutter 3.47.7): auth, profile (read+update), **catalogue browse**, **search**, **wishlist**, **product reviews**, **cart** (money keystone, mutation-verified), **coupon** (server-authoritative), **shipping**, **address read**, **checkout + COD** — so the **full COD purchase journey (browse→cart→coupon→shipping→address→checkout→order) is connected**. The v1 cart/checkout routes reuse WorkDo's `ApiController` handlers; the adapters map WorkDo's shapes into the app models, send NO amounts (server-authoritative totals), and the B02 identity decision made the cart signed-in-only (no guest cart, mergeGuestCart no-op). Backend gaps recorded in `docs/integration/BACKEND-GAP-REGISTER.md` §14 (GAP-V1-01..09). Owner authorised the financial engineering (2026-12-21); the complete B01–B11 schedule is in `syriastore98 MASTER-PLAN-EXECUTION-TASKS.md` / the task queue. **NEXT = B09 orders+tracking, B10 loyalty+referrals, B08 payment-methods list (COD is the only live path; gateways sandbox/deferred), B11 reconcile + product-detail once B01's backend slug door lands, then B-FINAL (reopen AB-10 full gate).** A backend agent (B01 — slug-detail + geo-lookup doors on `claude/phase07-app-builder`) is running in parallel; its result feeds B11 + B-FINAL. Backend `api/v1` (Stream A) is on `syriastore98 claude/phase07-app-builder`; the full integrated gate (Stream E / AB-10) is GREEN there. Nothing merged to main; commercial activation / source redistribution / live payments stay owner-gated.
- **Last updated:** 2026-10-28 (end of session 13: **the owner retired the Health Tools module (D-044)** and it is removed — 35 Dart files, 9 test files, 61 assets and 13.1 MB, eight direct dependencies, three Android permissions including the Play-restricted `USE_EXACT_ALARM`; `health_tools` and `integrations.health_news_feed_url` are **retired keys** that cannot be enabled but still validate in an older merchant document; private data already on a device is **not** deleted (`HEALTH-DATA-OWNERSHIP.md` §8). **OI-034 is finished** on the Flutter side (restock and comparison lists reset with the session, user B cannot inherit user A's), the sign-out path can no longer build a partial teardown, and **OI-067's remainder, OI-022 and OI-045 are cancelled or closed as superseded**. Verified numbers below. Session 12's entry follows.)
- **Superseded header (session 10):** (end of session 10: the licensing question turned into a **measurement**. `tool/provenance_census.py` classifies every file by git, and `docs/legal/SOURCE-PROVENANCE-MATRIX.md` reports what a merchant actually receives: **79.1% of the files are purchased code unchanged, 12.7% purchased code modified here, 6.8% first-party, 1.4% generated** — in `lib/` Dart lines, 74.9% / 19.0% / 6.1%. The source was purchased legitimately; what the measurement establishes is that its licence is the relevant document for a delivery, and `LICENSOR-CONFIRMATION-REQUEST.md` is the four-question message to send. The dependency half turned sharper: every export ships `pubspec.lock`, so each merchant resolves the nine Syncfusion packages themselves, and no licence key is registered anywhere (OI-065); three Gradle-level chains the pub inventory cannot see are recorded as OI-064. An export now says whether it is a test or a delivery (`--delivery`, D-042). The Flutter ⇄ Store Syria contract is written (`docs/architecture/STORE-SYRIA-FLUTTER-CONTRACT.md`), design only. **Nothing was removed, rewritten or redesigned.** Sessions 8-9 records below.) Awaiting the owner on the licence confirmations, OI-060 (CI), the device pass and iOS.
- **Branch:** `claude/nice-babbage-5zey5s` (baseline `9b4206c`, 130+ commits ahead; see `CHANGELOG.md`). Draft PR: https://github.com/fullstackfull/app-unlock/pull/1 (never merged, `main` untouched).
- **Toolchain:** Flutter 3.47.7 stable / Dart 3.13.5 (`tool/setup_dev_env.sh`, cloud SessionStart hook). Android: **Gradle 8.14.3 / AGP 8.11.1 / KGP 2.2.20 / JDK 21** — the verified baseline. The vendor-supported next step (Gradle 9.3.1 / AGP 9.1.0 / KGP 2.4.0) was attempted on 2026-10-28 and reverted: `flutter_inappwebview_android` 1.1.3, the current stable, calls an AGP API that AGP 9 removed. It is the only one of 53 plugin build files that does, and the fix is upstream in a beta only (OI-061, D-037). **Re-checked on 2026-10-28 in session 8: 1.1.3 is still the latest stable, so the upgrade was not retried and the baseline stands** — re-verified by three further real builds (one template debug, two signed merchant releases).
- **Store Syria snapshot:** `1eebc721` (read-only). **It has drifted:** `origin/main` is `bf383bdb`, **305 commits** later, **85** of them touching the contract-defining paths (`routes/api.php` itself unchanged; `routes/customer.php`, `Customer`, `Store`, `helper.php`, 5 API controllers, 23 middleware and 16 migrations changed — measured 2026-10-28). The snapshot is deliberately not moved: every statement in `docs/integration/` is measured against it. Detail and consequence: `docs/integration/STORE-SYRIA-SNAPSHOT.md`.

## Phase

| Phase | Status |
|---|---|
| 0 Discovery and project memory | **Done** (this session). Docs under `docs/discovery`, `docs/architecture`, `docs/integration`, `docs/project`. |
| 1 White-label foundation | **Done and independently reviewed.** Configuration model, environment gating and capabilities exist as code with tests; CFG-2 (resolved at startup) and CFG-3 (legacy shop configuration mapped onto it) are done. **Superseded:** the runtime document is read across the app since P3-1/P3-2. |
| 2 Fully dynamic white-label core (owner directive D-023, decisions D-024..D-028) | **IMPLEMENTED and TESTED on Linux; not built on Android or iOS.** The core carries no former-merchant identity (hashed denylist, 0 hard findings); Firebase is an explicit unconfigured state in development and a validation failure in a production build; a versioned merchant manifest (schema 1) drives a deterministic generator that applies it to a copy of the template and exports a merchant-specific source tree and ZIP with hashes; two synthetic merchants prove isolation, determinism and non-mutation. Two independent reviews (57 confirmed findings of the second, all addressed or recorded). The Store Syria platform side (dashboard, storage, signed download, API) is **design only** and is not implemented from here. |
| 3 Next Flutter increments (consume the runtime document, per-merchant palette, native build verification) | **P3-1, P3-2, P3-3 done** (Session 4); **P3-4 under way** (Session 5: the Android SDK installs here now and a real `flutter build apk` was run — the result is in this session's numbers table; iOS still needs a macOS runner). P3-5..P3-9 open: `IMPLEMENTATION-BACKLOG.md`. |
| 4 Store Syria adapters | **Deferred**: 0 of 167 distinct Flutter calls are compatible; the backend is a moving target. |
| — Product scope | **The Health Tools vertical is retired (D-044, session 13).** It is not a phase item, a backlog item or a merchant capability any more. |

## Owner decisions approved on 2026-10-21 (D-019, D-020, D-021)

| Decision | Approved | Design documented | Code | Tests | Device verification | Store Syria integration |
|---|---|---|---|---|---|---|
| D-019 independent merchant-owned Firebase project | yes | yes (FIREBASE-AND-OTP-STRATEGY C1, CONFIGURATION-CONTRACT) | **yes, Flutter side** (FB-3..FB-5 `lib/core/firebase/`; FB-6 Xcode reference changed) | 48 tests in `test/core/firebase` plus the CLI gate test passed; FB-6 text-level only (a test resolves the plist through its Xcode group) | pending (no macOS/device) | deferred (dashboard, credential storage, endpoints) |
| D-020 merchant-owned signing and publishing | yes | yes (MERCHANT-SIGNING-AND-PUBLISHING) | **yes, Flutter side** (PUB-1 `publishing_identity.dart` + CLI `--publishing`, PUB-2 templates); Gradle upload-key guard from Phase 0 | 49 tests passed (38 identity model, 5 build-check integration, 6 templates), guard logic 33 scenarios | pending (no Android SDK / macOS; no real keystore or Xcode run) | deferred (generation pipeline) |
| D-021 free, redistributable components | yes | yes (07-DEPENDENCY-AUDIT section 5) | **partly**: date picker replaced and removed (LIC-2); SF Pro Rounded removed (LIC-4); ocean track replaced (LIC-5); licence inventory + in-app notices (LIC-6); **PDF viewer and Syncfusion packages still present** (LIC-3/LIC-7) | LIC-2: 7; guards 8; notices 4; audio helper 4; inventory tool 24 (Python) | pending (picker look; relabelled texts; loop sound; PDF rendering) | n/a |

This table is updated item by item as work lands; a cell says "yes" only when the thing exists in the repository.

## Phase 1 progress (session 2, 2026-10-21)

| Item | Status |
|---|---|
| Repository visibility review (OI-033, D-017) | recommendation recorded; **owner decision pending**; PR #1 text sanitised |
| SEC-6 session teardown | **done**, tested; OI-021 was closed on it for logout buttons, 401 handlers and account deletion (the shop-config cache row is public and survives sign-out on purpose, 145777e). **Not covered:** one push-triggered session end in release builds (OI-048, links SA-012 and OI-021; SEC-8). Residual OI-034 |
| BLD-2 / OI-030 fail-closed release configuration | **done**, tested (D-018); customer-visible TLS consequence OI-035. The strict gate also compares all eight `FIREBASE_*` defines with the Firebase files (b682b43 added the API keys, bucket and client ids; an omitted one of those five is `firebase_define_missing`), refuses a whitespace-only `STORE_KEY` and checks `APP_VERSION` against `pubspec.yaml` (b682b43; CLI test `test/tool_validate_build_config_test.dart`) |
| CFG-2 merchant config at startup | **done**, tested (default behaviour unchanged) |
| CFG-3 `ConfigModel` → `MerchantRuntimeConfig` adapter | **done**, 38 tests at that increment (no application code calls `mergeLegacyShopConfig` yet, only its test does, and no screen reads the config; CFG-4 lists what it cannot map). An absent `guest_checkout` / `decimal_point_settings` counts as no decision in the merge (3c99322) |
| LIC-3 native PDF preview (`PDF_PREVIEW_ENGINE=native`) | **prepared and tested (Dart side)**; not the default; rendering unverified (no device); Syncfusion packages stay until it is. Separate from the engine switch: `flutter_pdfview` 1.4.5 (a non-dev dependency that predates this phase) already links its Android native libraries into every Android build, whatever `PDF_PREVIEW_ENGINE` says; their notices are not in the in-app licence page and the artifacts are not pinned or checksummed (OI-047, an owner licence/supply-chain action, not a device check; the artifacts could not be downloaded here, so their contents are unverified) |
| LIC-4/5/6 fonts, audio, licence inventory and notices (D-022) | **done**, tested; Syncfusion PDF viewer still shipped (13 documented exceptions); device checks pending |
| PUB-1/PUB-2 publishing identity and signing templates (D-020) | **code + tests done** (secret-named fields are refused at any depth below an unknown container, adc82b9); no real signing run (no keystore, no Xcode) |
| FB-3..FB-6 merchant Firebase configuration (D-019) | **code + tests done** (48 tests in `test/core/firebase` plus the CLI gate test; 38 at the first increment); Xcode build and device verification pending; the stray plist was removed with the legacy coupling (P2-2/P2-3); Xcode verification is now possible on a macOS runner (`.github/workflows/ios-verify.yml`, never run) |
| API-1 typed `LegacyEndpoints` catalogue | **done**, 9 tests; paths unchanged (two goldens); `AppConstants` forwards |
| CI-2 supply-chain pins (OI-032) | **done** and tested; Gradle checksum copied from gradle.org (not re-derived). `flutter-ci` runs 48/49 on `0edcc60` (the CI-2 commit) and 54/55 on `0331e51` succeeded (both jobs), so the pinned action SHAs resolve and the installer-checksum scenarios pass in CI. CI does **not** exercise the Flutter archive pin (the runner gets Flutter from `subosito/flutter-action`; the installer scenarios use a local stub archive) or the Gradle wrapper checksum (the guard job uses a toy project and the runner's Gradle) |
| API-2 transport/cache boundaries | **done**, tested with a fake network and a loopback probe; residuals OI-043..OI-046; not verified against a server |

## Phase 2 (session 3, 2026-10-21/22): the fully dynamic white-label core

Owner directive D-023 (final; decisions D-023..D-028 in `DECISIONS.md`). Status words: *implemented* = the code exists; *tested* = tests pass on Linux; *text-verified* = checked as text only because no Android SDK / Xcode exists here.

| Directive item | State | Where |
|---|---|---|
| Both repositories stay public; no secrets or detailed unresolved security evidence in the tree | **done** for the tree: findings are referenced by id, coarse area, severity and status; the unreduced originals went to the owner out of band. Git history is **not** rewritten and still holds the older text (see the sensitivity note) | `REPOSITORY-VISIBILITY.md`, `OPEN-ISSUES.md` |
| No legacy merchant Firebase or identity in the core | **implemented, tested**: synthetic template identity, hashed legacy-identity denylist (`tool/scan_legacy_identity.dart`: 0 hard findings; release gates and every export refuse a hit), define-only `firebase_options.dart`, explicit unconfigured Firebase state, conditional google-services plugin, `firebase.json` and the stray client files removed | `lib/core/config/template_identity.dart`, `lib/core/security/`, `lib/core/firebase/`, D-024 |
| Everything merchant-specific is configurable | **implemented, tested (text-verified natively)**: manifest schema 1 with 8 required asset slots (including the launch mark), Firebase files, sign-in, notifications, links, permissions, publishing identity, version; data-driven Android (`merchant.properties`, marker pairs, generated strings/colours) and iOS (`Merchant.xcconfig`, plist anchors, storyboard colour, ExportOptions) | `MERCHANT-MANIFEST.md`, `TEMPLATE-CONTRACT.md`, `MERCHANT-VARIABLES-INVENTORY.md` |
| One source of truth + generator + versioned export | **implemented, tested**: strict parser, JSON Schema, canonical JSON with a parity corpus, in-memory deterministic generator, allow-list template descriptor, output checks (forbidden material, denylist, template residue), deterministic ZIP, tree hash as export identity, offline `verify_merchant_export` | `SOURCE-GENERATION-AND-EXPORT.md` |
| Build-time versus runtime | **documented**; the runtime document is read by the theme, the launch surfaces, the title, the home header, the "more" entries, the contact sheet, the licence page, the language picker and the logo (P3-1, P3-2, BR-4/BR-9/BR-11) | `BUILD-TIME-VS-RUNTIME.md` |
| Synthetic merchants, isolation, determinism, failure modes | **tested**: A/B disjoint identifiers, repeated generation byte-identical, template tree hash unchanged after success and failure | `test/generator/` |
| Store Syria dashboard / DB / hosting / API / download | **design only**, deliberately not implemented in Store Syria | `STORE-SYRIA-PLATFORM-INTEGRATION-DESIGN.md` |
| No production build can silently use a legacy or template identity | **tested**: `template_identity_in_release`, `legacy_identity_present`, `firebase_define_required`, publishing checks in the release gate and in the generator | `tool/validate_build_config.dart`, `test/core/` |

Review-driven additions of this session (all with tests, the long list is in `CHANGELOG.md`): relative and trailing-slash paths and a lexical output-path guard; the `launch_mark` slot and a launch colour that agrees on Android, iOS and the first Flutter frame; capability defines (`APPLE_SIGN_IN_ENABLED`, `ATT_REQUEST_ENABLED`, `META_TRACKING_ENABLED`, `LAUNCH_BACKGROUND`) that gate the Apple/Google buttons, the tracking prompt and Meta event logging; hardened template reading (tracked links refused, git modes, LF), forbidden-material rules by name and content; manifest rules for control characters, variable references, reserved URL schemes, build numbers, hosts, channel ids and nesting depth; vendor-app visibility declarations; PNG overflow and colour-key alpha; report ordering, name withholding and a bounded bundle reader; Pillow provisioning in CI; the scanner hardening below.

## Verified numbers (Session 13, measured 2026-10-28 on this branch, locally)

**CI still cannot run** (OI-060, re-checked once this session: the three workflow runs at `b955a87` — `flutter-ci` 171, `android-build` 60, `merchant-export-build` 50 — all `failure` **4 seconds** after creation, no steps, no runner. Unchanged, and no code change can fix it). **No macOS and no device.** Nothing about the container changed except that it restarted mid-session and lost `PATH` to the Flutter SDK.

| Check | Result |
|---|---|
| `flutter pub get --enforce-lockfile` | exit 0 |
| `flutter test --no-pub` | **3383 passed, 0 failed** (3 min 38 s). 3494 before: 9 health test files (67 tests) and the parameterised manifest/schema cases for the retired field were deleted deliberately; 10 tests were added |
| `flutter analyze --no-pub` | **0 errors**, **70 warnings**, **145 infos** (78 / 168 before; the module carried 8 and 23). Nothing suppressed |
| CI format gate at its real exit code | **0** |
| Merchant source generation, two merchants | acme **1165** files (85 merchant-specific), bravo **1156** (74 specific, 7 template files removed); both reports `ok: true`; bravo's one warning is the pre-existing `apple_sign_in_recommended` |
| Determinism | acme generated twice is **byte-identical** (SHA-256 over the whole tree: `49758c5f…`) |
| `verify_merchant_export.dart` | 1165 and 1156 files match their own `merchant-export.json` |
| Cross-merchant isolation | neither export contains the other's identity (`com.acme.shop` / `com.bravo.mart`); `scan_legacy_identity.dart` **0 hard findings** inside each |
| Health residue in the exports | **no health code and no active health configuration.** What is there, deliberately: `retiredFeatureKeys` (one line, so an older manifest still validates), the unrelated `appHealthReporting` telemetry key, and the inherited translation catalogues' orphan health strings — inert data, read by nothing (recorded, not removed: the two catalogues' key sets already differ, 2678 vs 2734) |
| Release validation of a real export | `validate_build_config.dart --release --strict` with the export's own Firebase and publishing files: **0 errors**; adding the retired `HEALTH_NEWS_FEED_URL` by hand produces exactly one warning, `define_retired` |
| **Android — a real merchant debug APK at this commit** | **444.9 s, first attempt, exit 0**, 134,907,806 bytes. `aapt2`: `com.acme.shop`, versionCode 14, 2.1.0, minSdk 24 / targetSdk 36 / compileSdk 36. **23** merged permissions: `SCHEDULE_EXACT_ALARM`, `USE_EXACT_ALARM` and `BROADCAST_CLOSE_SYSTEM_DIALOGS` are gone; `RECEIVE_BOOT_COMPLETED` and `FOREGROUND_SERVICE` remain, from `firebase_messaging` and `flutter_local_notifications` |
| `./tool/scan_secrets.sh` | **no leaks** — working tree and 337 commits of history |
| licence · native · asset inventories | 347 packages (13 exceptions) · 8 artifacts · 312 files in 8 groups, all current |
| iOS / Xcode · any device or emulator | **not run.** No macOS, no device |
| Store Syria | **never modified.** Read-only throughout; no command in this session wrote to it |

## Verified numbers (Session 11, measured 2026-10-28 on this branch, locally)

**CI still cannot run** (OI-060, re-measured at `3cae71e`: flutter-ci run 150 and merchant-export-build run 29, all three jobs `failure` **3 seconds** after creation, `runner_id: 0`, `runner_name: ""`, no steps and no annotation — the signature of a job that never got a runner). **No macOS and no device** (not re-checked this session; nothing about the container changed).

| Check | Result |
|---|---|
| `flutter test --no-pub` | **3388 passed, 0 failed, 0 skipped** (5 min 07 s). Session 10 ended at 3279; the 109 new tests are the native dependency audit (13), the handoff contract (19), the error path (31), the PDF failure behaviour (4), the generator integrity (13), the app fixes (15), the Syncfusion status page (3), the CI Java selection (3) and the logging guard (2), plus the build-instructions toolchain (4) and two fixture corrections |
| `flutter analyze --no-pub` | **0 errors**, 254 issues — **78 warnings and 176 infos**, the inherited baseline, unchanged. (Earlier sessions recorded this as "0 warnings, 254 issues"; the 254 was always the total, and 78 of them are warnings. Corrected here rather than left to look like a regression.) Two issues this session's own code introduced were removed rather than tolerated: an unused import and the PDF viewer's now-unused `GlobalKey` |
| CI format gate, real exit code | **0** over the gate's path list, which now includes `test/docs`, `test/data`, `test/features/order_details`, `test/push_notification`, `test/logging_guard_test.dart` and the Syncfusion preview test. `test/ci_supply_chain_test.dart` derives "first-party" from git and still proves its own coverage |
| `dart run tool/scan_legacy_identity.dart` | **0 hard findings**, 321 soft, 1698 files |
| `./tool/scan_secrets.sh` | **no leaks** — working tree (34.50 MB) and the full history (309 commits, 27.43 MB) |
| `python3 tool/licenses/license_inventory.py --check` | ok, **357 packages**, 13 exceptions in force |
| `python3 tool/asset_evidence.py` | ok, **373 files** in 11 groups |
| `python3 tool/native_dependency_inventory.py` | ok, **8 artifacts** — the Gradle half of the dependency surface, each with its SHA-256 (new this session, OI-064) |
| PDF fixture corpus | current, **8 cases**, 312,309 bytes |
| Canonical JSON parity | the three-case corpus matches byte for byte (`test/generator/parity_fixtures_test.dart`, inside the suite above) |
| **Generation, determinism and export verification** | merchant A **1257 files**, tree `859bb6bd…`; merchant B **1248 files**, tree `2d1eb56a…`. Two runs each: identical hashes **and** byte-identical trees. `verify_merchant_export.dart` exit **0** for both. A's report has 0 issues; B's one warning is `apple_sign_in_recommended`, which is the rule working |
| **OI-064 closed** | the Facebook SDK is pinned to **18.3.0** by a `resolutionStrategy` with a `because()` reason that Gradle's own `dependencyInsight` prints as *"Selected by rule"*; Apache Tika's NOTICE is reproduced verbatim; `sqlite3-native-library` 3.52.0 and `androidx.datastore`'s native library are recorded with ABIs, sizes and digests. What is **not** covered is stated in the entry itself: one resolution on one machine, and nothing on the CocoaPods side |
| **Android: a real debug APK of a generated merchant, built at this HEAD** | `flutter build apk --debug` inside merchant A's export: **318 s**, exit 0, `app-debug.apk` **160,443,574 bytes**, sha256 `448a5bc6…`. `aapt2 dump badging` reads `package: name='com.acme.shop' versionCode='14' versionName='2.1.0'`, `application-label:'Acme Shop'`, compileSdk 36 — the merchant's identity, not the template's. Its native libraries are exactly the audited ones, across arm64-v8a, armeabi-v7a and x86_64: `libsqlite3.so`, `libpdfiumandroid.so`, `libflutter.so`, `libdatastore_shared_counter.so`, plus `libdartjni.so`, which the `jni` **pub** package compiles from source here (recorded in the inventory's scope note). This is what makes the Facebook pin a verified change rather than a plausible one: the build resolved its dependencies with the rule in place |
| **Android: a signed release APK too, with a disposable key** | after reclaiming scratch space from earlier sessions: `flutter build apk --release` inside a freshly generated merchant A export, **318.6 s**, exit 0, `app-release.apk` **87,908,700 bytes**, sha256 `175dca4e…`. `aapt2`: `com.acme.shop`, versionCode 14, versionName 2.1.0, label `Acme Shop`. `apksigner verify --verbose` prints **Verifies**, v2 scheme true, signer DN `CN=Session 11 disposable, OU=verification, O=template, L=none, ST=none, C=XX`, certificate SHA-256 `7749afab…`. **Nothing forbidden inside the APK**: zero entries matching `key.properties`, `*.jks`, `*.keystore` or a PEM private-key header. The keystore lived in a `mktemp` directory outside the repository, the generated `android/key.properties` was deleted afterwards, and both are gone — `find / -name disposable.jks` returns nothing. This is the R8/minification path the debug build does not exercise |
| **Device smoke-test package** | **26** observations (was 25): check **11a** is new and covers what Session 11 changed in all three PDF engines — the failure state with its retry in each, the page-level error that must leave the document open, two previews in sequence after the temp-file fix, and the stalled-host case that is **known and not fixed** (OI-066), whose device observation is the evidence the owner needs to decide it. **Execution still BLOCKED, never run in any session** |
| **OI-065 measured, not decided** | `docs/legal/SYNCFUSION-STATUS.md`: **one** file imports Syncfusion, two packages are declared and nine resolve at 32.2.9, three of which register for no mobile platform. A full grep finds **no licence-registration API at all** in those packages. The EULA is still unreadable from this container. **Nothing removed, default unchanged, no clearance claimed** |

## Verified numbers (Session 10, measured 2026-10-28 on this branch, locally)

**CI still cannot run** (OI-060, re-measured at `4e6c39b`: flutter-ci #148 push and #149 pull_request, both `failure` 3-4 seconds after creation). **No device, no macOS** (checked once this session, not repeatedly). Nothing was rebuilt; no toolchain changed.

| Check | Result |
|---|---|
| **What a merchant export is made of** (1264 files, merchant A; B is 1255) | **79.1%** inherited unchanged · **12.7%** inherited and modified here · **6.8%** first-party · **1.4%** generated or the merchant's own. By directory: `lib/` 628 + 78 + 53 · `android/` 6 + 34 + 17 · `ios/` 13 + 32 + 3 · `assets/` 351 + 14 + 8 |
| **The application code** (`lib/`, Dart: 759 files, 141,872 lines) | **74.9%** of lines unchanged purchased code · **19.0%** purchased code edited here (**5.8%** churn inside those files) · **6.1%** written here. No `lib/features/` directory is wholly first-party; five contain first-party files; `lib/core/` is ours except one inherited 125-line file |
| **Deleted since the fork** | 66 files — the legacy iOS icon set (34), the previous owner's Firebase client files, brand art, onboarding images, duplicate pre-feature-first copies, four development artefacts, the template vendor's logo |
| **Copyright headers in shipped code** | exactly **2** in `lib/`, `android/`, `ios/`: a vendored Flutter SDK widget (BSD-3, notice intact) and our own licence-notice registry quoting the font copyrights. The inherited application code carries no per-file author notices |
| **Dependencies** | 357 packages; 315 runtime, **302 permissive**; the 13 non-permissive are exactly the 13 recorded exceptions (9 Syncfusion, 4 MPL-2.0) — no un-excepted violation, no stale exception |
| **Two facts that shape the Syncfusion question** (OI-065) | every export ships `pubspec.yaml` **and** `pubspec.lock`, so each merchant's own `flutter pub get` fetches and compiles the nine packages; and **no licence key is registered anywhere** in the tree, so every build runs unregistered. The shipped licence text states the Community caps verbatim (<$1M/year, <5 developers); the Essential Studio EULA **could not be read here** (`syncfusion.com` does not resolve) and nothing about it is inferred |
| **Gradle-level chains the pub inventory cannot see** (OI-064) | the Facebook SDK declared as an open range `[18.0,19.0)`; `tika-core` 3.2.3's Apache-2.0 NOTICE not reproduced in-app; `sqlite3-native-library` 3.52.0, a second prebuilt native library beside PDFium's |
| **The delivery record** (D-042) | `--delivery internal\|commercial` (default internal), `--authorization <file>` required for commercial; the record's base name, size and SHA-256 are recorded, its contents never enter the export, and both the metadata and the instructions state the generator does not verify it. 5 fail-closed refusal codes. **10 tests**; the 1263 existing generator tests unaffected |
| **PDF, the five named axes** | text selection: Syncfusion only (on by default) · passwords: Syncfusion wired, `flutter_pdfview` **supports it but is not given one here**, `pdfx` cannot on mobile · hyperlinks: Syncfusion only (`enableHyperlinkNavigation`/`canShowHyperlinkDialog` both default true) · Arabic: all three rasterise, none shapes text · platforms: Syncfusion android/ios/web (+desktop packages), `flutter_pdfview` **android/ios only**, `pdfx` android/ios/macos and more. All three stay selectable |
| `flutter test --no-pub` | **3279 passed, 0 failed, 0 skipped** (5 min 08 s) — 17 more than Session 9: 10 for the delivery record, 7 for the provenance census |
| `flutter analyze --no-pub` | **0 errors, 0 warnings**, 254 inherited infos (unchanged) |
| `dart run tool/scan_legacy_identity.dart` | **0 hard findings**, 321 soft, 1677 files |
| `./tool/scan_secrets.sh` | **no leaks found** (tree and history) |
| Store Syria | **never modified.** Read-only; clean tree at the snapshot `1eebc721` |

## Verified numbers (Session 9, measured 2026-10-28 on this branch, locally)

**CI still cannot run** (OI-060, re-measured at `55fbc68`: six runs created for this head — flutter-ci #146/#147, android-build #35/#36, merchant-export-build #25/#26 — every job `completed/failure` **2-4 seconds** after creation, no `steps`, no fetchable log; the repository API reports `"private": true`, `"disabled": false`). **No device, no emulator, no macOS** (re-checked: no `adb`, no `/dev/bus/usb`, no `/dev/kvm`, no `vmx`/`svm`, no `xcodebuild`). Nothing was rebuilt and no toolchain was changed.

| Check | Result |
|---|---|
| **Six defects found and fixed, each with a failing test first** | (1) the `platform` PDF engine counted pages from one **and** the shell added one — `13 / 12` on the last page of a twelve-page document; (2) the shared page indicator was reordered by the bidi algorithm under Arabic — `12 / 4` for page four of twelve, in **all three** engines; (3) the `platform` engine never closed the native document, leaving a `ParcelFileDescriptor` and a `PdfRenderer` open while the shell deleted the file underneath them; (4) `tool/asset_evidence.py` silently dropped every asset path with a space or a non-ASCII name, so the owner-facing inventory said **353 files / 18,604,428 bytes** where the tree holds **373 / 20,107,442**; (5) `ios.bundle_id` was never shape-checked, so `Runner`, `com..shop` or a trailing dot produced a complete export; (6) `CFBundleName` was `$(PRODUCT_NAME)` = `$(TARGET_NAME)`, so every merchant's bundle carried the template's own target name `Runner` |
| **Two-merchant generation, reproducibility** | `--check` run **twice per merchant** at this head: `source_tree_sha256` identical across runs **and identical to Session 8's recorded hashes** (acme `29482d6b…62c6`, bravo `a855503b…cedc`), and the whole report identical once volatile fields are removed. 1248 files generated for acme (74 merchant-specific, 7 removed) |
| **Why no APK was rebuilt** | 14 files changed between the commit the Session 8 artefacts were built from and this head; **0** of them are inside the exported surface (checked path by path against the export tree). The exported tree hash is unchanged, so the signed release evidence in `BUILD-EVIDENCE-S8.md` still describes this template |
| **The A/B release-size difference, explained from the exports** | B's APK was 34,512 bytes larger. Both were built `--target-platform android-arm64` from identical `pubspec.lock`s, so the ABI and the native library set are the same. Uncompressed, B's export is **+28,048 bytes**: three onboarding images from B's own bundle are **+37,949** (A's are ~1.8 KB each, B's 11.9-15.9 KB), offset by **−6,242** for the nine Android launcher files A has and B does not (D-035's removal branch), plus small manifest, pbxproj and define differences. 1232 of 1264 files are byte-identical |
| **The export verifier, on the Session 8 trees** | **refuses both** — `export_tree_hash_mismatch` plus two `forbidden_file_in_export` (`android/local.properties`, `ios/Flutter/ephemeral/…`). Not a generation defect: those files were created by `flutter pub get` and `flutter build` **inside** the export, 5 seconds to 3 minutes after the metadata was written. Verify a pristine export, or keep a copy before building |
| **PDF fixture corpus** (new) | 8 generated documents, 312,309 bytes: standard, 12-page, Arabic/RTL (shaped with raqm and visually checked), 3-page scan, 80-page, mixed page sizes, truncated, and user-password-protected (encryption verified by opening it). Byte-identical across two regenerations; 12 tests read the bytes rather than the manifest; CI re-checks with pypdf |
| **PDF acceptance matrix** (new) | all ten of the owner's requirements against all three engines, traced to each package's source. Two facts that change the decision: today's default ships **text selection, a password dialog and a hyperlink dialog** that neither candidate has, and `flutter_pdfview` **does** support a document password on both platforms — this app simply never passes one |
| **Asset redistribution** (new) | `docs/legal/TEMPLATE-REDISTRIBUTION-QUESTIONS.md`: the primary licence text (Regular, Extended and the licensing FAQ, read 2026-10-28) and the **twelve** documents the owner must supply. The FAQ answers this project's shape directly — an app that generates customised copies for users is **not** covered, and no developer or multi-client licence exists. **No clearance is claimed** |
| **The CI format gate** | now proves its own coverage: "first-party" is derived from git (every `.dart` file this branch added), and **12** such files were outside the gate. Added and formatted; the step run with its real exit code is **0** over 235 files |
| `flutter test --no-pub` | **3262 passed, 0 failed, 0 skipped** (4 min 33 s). Session 8 ended at 3238; the 24 new tests are the PDF corpus (12), the format gate (3), the iOS tree consistency (2), the asset inventory (2), the four PDF behaviour tests and the bundle-id shape. Two import-only changes landed after that run and were verified by re-running the 44 tests they touch |
| `flutter analyze --no-pub` | **0 errors, 0 warnings**, 254 issues — the inherited info baseline, unchanged (two infos this session's code added were removed rather than tolerated: a redundant `dart:ui` import and a `package:crypto` import replaced by the project's own `sha256Hex`) |
| `dart run tool/scan_legacy_identity.dart` | **0 hard findings**, 321 soft, 1675 files |
| `./tool/scan_secrets.sh` | **no leaks found** (working tree and history) |
| `python3 tool/asset_evidence.py` | current: **373 files, 20,107,442 bytes, 11 groups** |
| `python3 tool/generate_pdf_fixtures.py` | current: 8 cases, 312,309 bytes |
| Parity fixtures (P3-7) | "corpus is current (3 cases)"; re-verified **from Python**: every `bytes` equals the file's real UTF-8 size and every SHA-256 matches |
| Toolchain (OI-061) | **unchanged and not retried.** `flutter_inappwebview_android`'s newest stable is still **1.1.3** (2024-10-02); the only releases with the AGP 9 fix are `1.2.0-beta.*`. Newest stable AGP is now 9.4.1, which documents a **Gradle ≥ 9.6.0** minimum, so the recorded target triple is already out of date — another reason to wait rather than chase |
| Store Syria | **never modified.** Read-only: clean tree, HEAD still the snapshot `1eebc721`; `origin/main` has moved 305 commits (69 touching the contract paths with the documented path list) |

## Verified numbers (Session 8, measured 2026-10-28 on this branch, locally)

**CI still cannot run** (OI-060, re-measured at `50dc448`: six runs created, every job failed 2-4 seconds after creation, no runner, no logs). **No device, no emulator, no macOS** (re-checked: no `adb`, no `/dev/bus/usb`, no `/dev/kvm`, no `vmx`/`svm`, no `xcodebuild`). Everything below was measured in this container.

| Check | Result |
|---|---|
| **Merchant A (`acme`), signed release APK** | **58,470,186 bytes**, sha256 `2820266d…046802`. `apksigner verify --print-certs`: **Verifies**, 1 signer, v1 false / **v2 true** / v3 false; certificate SHA-256 `9301efff…2330ee` = the fingerprint `keytool` reported for **this merchant's own alias** (`acme-upload`). `aapt2`: `package com.acme.shop`, `versionCode 14`, `versionName 2.1.0`, `targetSdk 36`, `compileSdk 36`, **20 permissions**, deep-link schemes `acmevendor` + `https`, Firebase `acme-shop-1a2b3` |
| **Merchant B (`bravo`), signed release APK — the first release binary ever built from a second merchant** | **58,504,698 bytes**, sha256 `ecce8c11…f7ff1e`. **Verifies**, 1 signer, v2; certificate SHA-256 `a8aa0b0d…bc794b` = `keytool`'s fingerprint for **B's** alias (`bravo-upload`) and **different from A's**. `package com.bravo.mart`, `versionCode 9`, `versionName 1.4.2`, `targetSdk 36`; a **different permission set** (no external-storage, no exact-alarm pair, adds the four `ACCESS_ADSERVICES_*`); deep-link scheme `https` only; Firebase `bravo-mart-7c8d9` |
| **What building both proves, that one could not** | the two certificates **differ** and each matches its own merchant's declared alias, so per-merchant signing is real rather than configured; and the two permission sets **differ**, so a manifest's permission groups reach the native manifest of a **release** binary. Full field-by-field table: `docs/project/BUILD-EVIDENCE-S8.md` |
| **Cross-merchant isolation over the signed release binaries** | `aapt2 dump strings`: **0 hits** of the other merchant's package id, label or Firebase project in each APK, **both directions** |
| **No signing material inside either APK** | `key.properties`, `*.jks`, `*.keystore`, `storePassword`, `keyPassword`: **0 entries** in both |
| Disposable signing material | one throwaway JKS, two aliases, 2048-bit RSA, two days' validity, created outside every repository, password random and never printed, `key.properties` written `chmod 600` inside each export and deleted with it. **Keystore and password file deleted at the end of the session**; `find` over the tree reports no `key.properties`, `*.jks` or `*.keystore` |
| **Template debug APK with the new PDF engine** | **160,512,107 bytes**, sha256 `24d15b2b…a3e448`, `package com.example.whitelabel` (the neutral template, no merchant). Against the same build before `pdfx` existed: **+178,288 bytes** and an **identical** native-library list — so the platform engine contributes **no native binary** |
| **`pdfx` 2.11.0 as a third selectable engine** (OI-047, LIC-3) | landed, **default unchanged** (`syncfusion`); `PDF_PREVIEW_ENGINE=platform` selects it through the existing abstraction. Resolution adds exactly **two** packages (`pdfx`, `extension`), both **MIT**; `pubspec.lock` matches `pdfium` **0 times**; licence inventory needs **no new exception**. **Correction to Session 7's note:** passwords are not "web only" — the Dart API forwards one everywhere, but the Android and Darwin sides **drop** it, so a protected document fails to open on both. 8 tests. **Nobody has seen either engine render a page** |
| **A defect the parity corpus itself had** (P3-7) | the fixtures recorded `bytes` as Dart **UTF-16 code units**, not UTF-8 bytes — `acme-manifest` 4,577 against the true **4,629**, `bravo-manifest` 3,262 against **3,263**, `edge-shapes` 685 against **702** (re-verified from Python in Session 9; an earlier revision of this line quoted the wrong pair of numbers). A PHP consumer comparing `strlen()` would have failed on every non-ASCII case, and the Dart test agreed with the bug because it compared the same expression. Fixed, regenerated, and now asserted against `utf8.encode(...)` **and** the file's own size on disk; cross-checked from Python. The six-point consumption contract is in `test/fixtures/parity/README.md` |
| **A defect only a release build could show** | a merchant export is built from `git ls-files`, so an **untracked** template file was silently missing from it — merchant A's release build failed with `No such file or directory` on the new engine file. The generator now **refuses** (`template_untracked`, error) instead of warning, and staging the file clears it. 2 tests |
| **Asset provenance inventory** (OI-041) | generated from the tree by `tool/asset_evidence.py`: **353 files, 18,604,428 bytes, 11 groups**; formats from magic bytes, not names; **41** unreferenced by any Dart source, **16** first-party, **83** whose extension disagrees with their real format. CI regenerates and compares it, so it cannot go stale. No asset was replaced: the open question is one redistribution question about the purchased template, not 353 |
| **Device smoke-test package** | **25** observations (was 19) + `tool/device_smoke_test.sh`: check 11 now compares all three PDF engines over multipage and network-fetched documents, and group E adds social-login session cleanup, cold-start notification navigation, medication reminders, blocked-account handling in a **release** build, downloads/navigation, and that a signed release APK installs and runs. **Execution BLOCKED, never run** |
| iOS (OI-062) | **unchanged and still impossible here.** No macOS, no `xcodebuild`. `ios-verify.yml` stays guarded so a push cannot start a billed macOS runner; PR #1 was **not** merged to make it dispatchable |
| `flutter test --no-pub` | **3238 passed, 0 failed, 0 skipped** (4 min 23 s). Run before this session's last change, which was whitespace-only formatting; the three directories holding every reformatted file were re-run after it |
| `flutter analyze --no-pub` | **0 errors, 0 warnings**, 254 issues (the inherited info baseline, unchanged) |
| **CI format step — it was RED, and nobody could have seen it** | run with its **real exit code** this session instead of through a pipe: **7 of 222 files** would have failed `dart format --set-exit-if-changed`. **5 of them were already red at `50dc448`** (Session 7's end commit, verified by formatting that commit's own copies), the other 2 came from this session. Every one is a file this white-label work created — `tool/merchant_generator/`, `test/generator/`, `test/ci_supply_chain_test.dart`, `test/native/` — so formatting them is what the rule prescribes, and no inherited file was touched. All 7 formatted; the step is now **222 files, 0 changed, exit 0**. It went unnoticed because CI has not run since 2026-10-22 (OI-060) **and** because a pipe masked the exit code in earlier sessions. Session 7's "215 files, 0 changed" line was therefore wrong, and is corrected here |
| `dart run tool/scan_legacy_identity.dart` (tree) | **0 hard findings**, 321 soft, 1665 files |
| `./tool/scan_secrets.sh` | **no leaks found** (working tree and history), exit 0 |
| `python3 tool/licenses/license_inventory.py --check` | ok, **357 packages**, 13 exceptions (the two new ones are MIT and need none) |
| `python3 tool/asset_evidence.py` (the CI check) | current, exit 0 |
| Store Syria | **never touched.** Read-only inspection only; `git status` there is clean and its HEAD is unchanged |

## Verified numbers (Session 7, measured 2026-10-28 on this branch, locally)

**CI still cannot run** (OI-060; re-measured at `8dc2cb9`: the repository reads `"private": true`, the three runs created at 08:19:56Z report every job failed two seconds after creation, and the job-log endpoint returns HTTP 404 — there is no log because nothing ran). Everything below was measured in this container.

| Check | Result |
|---|---|
| **Android toolchain upgrade** (OI-061, D-037) | **attempted and reverted.** Gradle 9.3.1 verified (checksum cross-checked two ways), every plugin marker resolved, Flutter's Gradle plugin compiled under KGP 2.4.0, 40+ plugin projects configured under AGP 9.1.0 — then **one** dependency stopped it: `flutter_inappwebview_android-1.1.3/android/build.gradle:44` calls `getDefaultProguardFile('proguard-android.txt')`, removed by AGP 9. **1 of 53** plugin build files; none reaches into `com.android.build.gradle.*`; the fix is upstream only in `1.2.0-beta.3`. Baseline restored: Gradle 8.14.3 / AGP 8.11.1 / KGP 2.2.20, and **re-verified twice**: merchant B's export built, and the template itself built after disk was freed — `app-debug.apk`, **160,333,819 bytes**, sha256 `a20030e1333e81161d96c2469833d7343d971a62f18c9be252d7ca039721f141`, `package com.example.whitelabel`, label `White Label App`, `versionCode 1`, `targetSdk 36`, ABIs arm64-v8a/armeabi-v7a/x86_64 — i.e. the neutral template identity, no merchant's. (A first attempt at this build **was** stopped by a full disk and reported as skipped; freeing `~/.gradle/caches/9.3.1` and the unused 9.3.1 wrapper distribution made the retry possible.) |
| **A defect only a second merchant could show** | merchant B's export **did not build**: `aapt2: error: resource mipmap/ic_launcher_round not found`. The template declares `android:roundIcon="@mipmap/ic_launcher_round"` and that name existed **only** as the adaptive XML, which P3-6 removes for a merchant with no adaptive layers — so every such merchant had an unbuildable export. Fixed by also dropping the attribute, with a test that walks every `@mipmap`/`@drawable` the exported manifest names and fails if the export does not provide it |
| **Merchant B's debug APK — the first ever built from a second merchant** | **129,765,712 bytes**, sha256 `16e5c6109c3117ad4e6bafd3e18c3ac70961a323a45ad5a25e9328f6be075ae1`. `aapt2 dump badging`: `package com.bravo.mart`, `versionCode 9`, `versionName 1.4.2`, `targetSdk 36`, label `Bravo Mart`. Its compiled strings carry only its own Firebase project (`bravo-mart-7c8d9`, bucket `bravo-mart-7c8d9.firebasestorage.app`, app id `1:590173824461:android:…`) |
| **Cross-merchant isolation, over the two real binaries** | `aapt2 dump strings` finds **no** identifier of merchant A in B's APK and none of B's in A's (0 hits each way, searching the other's package id and label). A: `com.acme.shop` / `Acme Shop` / `acme-shop-1a2b3`; B: `com.bravo.mart` / `Bravo Mart` / `bravo-mart-7c8d9`. Legacy-identity scan over **B's extracted APK**: **0 hard findings**, 1 soft, 2052 files |
| Merchant B export, regenerated after the fix | 1247 files, 74 merchant-specific, 7 removed; `verify_merchant_export.dart` **exit 0**; legacy-identity scan **0 hard**, 1 soft, 1249 files |
| Export verification, both directions | **accepts** the untouched export; **rejects** a tampered one (one line appended to `lib/main.dart` → `1 problem(s)`, exit 1; restored → exit 0), and rejected a stray `.dart_tool/` the same way |
| Merchant A's debug APK (Session 6 artefact, re-inspected) | `com.acme.shop`, label `Acme Shop`, `versionCode 14`, `targetSdk 36`, native code `arm64-v8a`/`armeabi-v7a`/`x86_64`, 129,708,503 bytes |
| **In-app notices for the native PDF stack** (OI-047) | registered: both JitPack artifacts named with measured sizes and SHA-256, the identified components' licence texts added to the bundle (4 files, 38,454 bytes total), the FreeType clause-2 disclaimer **stated**, and the entry says the objects are stripped and the set may be incomplete. 5 tests |
| **The platform-renderer alternative, measured** | `pdfx` 2.11.0: **no binary of any kind** in the package; Android `android.graphics.pdf.PdfRenderer`; Darwin `CGPDFDocument`/`CGPDFPage`; Gradle deps only `kotlin-stdlib` + `kotlinx-coroutines-core`, **no JitPack**; password support on web only. `pdfrx` 2.10.1 brings PDFium back through its own packages |
| **Every merchant-configured URL** (OI-004) | the embedded `runtime` and `publishing` documents are walked; `http://` in any letter case is refused (`url_insecure`, path named, value never echoed); `https://` values get the shape check. 9 tests |
| iOS verification route (OI-062) | `ios-verify.yml` now also triggers on a push to this branch, scoped by path, with a job-level guard (`workflow_dispatch || github.event.repository.private == false`) so a push cannot start a **billed** macOS runner while the repository is private. 4 tests. **It still cannot run** while OI-060 lasts |
| Canonical-JSON parity corpus (P3-7) | `test/fixtures/parity/` with 3 indexed cases; `tool/generate_parity_fixtures.dart` reports "current"; 6 tests |
| Device smoke-test package | `docs/project/DEVICE-SMOKE-TEST.md` (19 observations) + `tool/device_smoke_test.sh`; 6 tests. **Never executed**: no device, and no emulator is possible here |
| `dart run tool/scan_legacy_identity.dart` (tree) | **0 hard findings**, 321 soft, 1646 files |
| `flutter test --no-pub` | **3229 passed, 0 failed, 0 skipped** (4 min 27 s) |
| `./tool/scan_secrets.sh` | **no leaks found** (working tree and history), exit 0 |
| `flutter analyze --no-pub` | **0 errors**, 254 issues (the inherited baseline, unchanged) |
| Emulator / device / Xcode | **still impossible here**, and nothing in this session claims otherwise |

## Verified numbers (Session 6, measured 2026-10-28 on this branch, locally)

**CI still has not run since 2026-10-22** (OI-060, now diagnosed to the limit the token allows: zero billable runner milliseconds, `runner_id: 0`, no `steps`). Every number below was measured in this container.

| Check | Result |
|---|---|
| `flutter test --no-pub` | **3190 passed, 0 failed, 0 skipped** (4 min 35 s) |
| `flutter analyze --no-pub` | **0 errors**, 254 issues (the inherited baseline, unchanged) |
| CI format step (the exact file list) | 215 files, 0 changed |
| **Signed release APK of a generated merchant** | **built and verified.** 47,286,019 bytes, sha256 `1abccd0bf0f5dc90be75fc23ad08aa27f61bbe4038601eff3fa63b35422d2233`. `apksigner verify --print-certs`: **Verifies**, 1 signer, certificate SHA-256 `9160972557a2b8a8cc8bd4700cb94bdbfd01d90cdf89b44db19236b8d6b4912e` = the fingerprint `keytool` reported for the throwaway key, v2 scheme. `aapt2`: `package: name='com.acme.shop' versionCode='14' versionName='2.1.0'`, `application-label:'Acme Shop'`, `minSdkVersion:'24'`, `compileSdkVersion='36'` |
| The APK's own contents | the merchant's Firebase in the compiled resources (`project_id = acme-shop-1a2b3`); legacy-identity scan over the APK bytes **0 hard / 0 soft**; **no** keystore, `key.properties` or private key inside |
| Signing guard, under the project's own AGP | all three cases: refused without `key.properties` (6-13 s, documented message, also inside a generated export), configures with `-PallowDebugSignedRelease=true`, configures with a complete `key.properties`. The throwaway key was generated outside every repository, valid two days, deleted |
| **Release shrinking, measured** (OI-029) | shrunk APK **47,290,139 bytes — 4,120 bytes LARGER** than unshrunk; dex 9,247,024 against 9,242,440. R8 really ran (642,118 renamed members, 31,307 removed entries) and emitted **no warnings**. Conclusion: shrinking buys nothing on this app; the switch stays off |
| Two-merchant generation, through the committed tools | A **1251** files / 85 merchant-specific / 0 removed; B **1242** / 74 / **7 removed** (the adaptive icon B did not buy). Both verified against their own `merchant-export.json`; both byte-identical across two runs; master template tree hash unchanged; **0 hard** identity findings each |
| Two-merchant isolation | **neither merchant's identifiers appear anywhere in the other's export**; every field of the two runtime documents differs (name, colours, font family, theme mode, API host, languages, currency, contacts, features, Firebase project, launcher art, splash art, logo) |
| Export hygiene | `BUILD-INSTRUCTIONS.md` present and personalised; no keystore or `key.properties`; the only credential-shaped matches are field names in the signing code, the empty `key.properties.example`, and the Firebase parser's **refusal** regex |
| `./tool/scan_secrets.sh` | no leaks (tree + history) |
| `dart run tool/scan_legacy_identity.dart` | **0 hard findings**, 326 soft, 1644 files |
| `python3 tool/licenses/license_inventory.py --check` | ok, 355 packages, 13 exceptions (needs `flutter` on `PATH`) |
| Emulator / device | **impossible here, conclusively**: `/dev/kvm` does not exist, the CPU exposes no `vmx`/`svm`, and no emulator package is installed. No device test has been run in any session |
| iOS / Xcode | **not run.** No macOS. And `ios-verify.yml` is **not registered as a workflow**, because `workflow_dispatch` is offered only for files on the default branch |
| GitHub Actions | **not running.** Last green: flutter-ci #106/#107 (2026-10-22, 5-6 minutes). Every run since fails in 1-5 s with no runner |

## Verified numbers (Session 5, measured 2026-10-28 on this branch, locally)

**The repository's own CI gate still has not run since 2026-10-22** (OI-060; the repository reports **private**, re-checked through the API on 2026-10-28). Every number below was measured in this container.

| Check | Result (2026-10-28, HEAD of `claude/nice-babbage-5zey5s`) |
|---|---|
| `flutter test --no-pub` | **3175 passed, 0 failed, 0 skipped** (4 min 19 s, `--concurrency=2`) |
| `flutter analyze --no-pub` | **0 errors**, 254 issues (the inherited warning/info baseline, unchanged from Session 4) |
| CI format step (the exact file list of `.github/workflows/flutter-ci.yml`) | 216 files, 0 changed (74 path entries, de-duplicated) |
| `dart run tool/scan_legacy_identity.dart` | **0 hard findings**, 326 soft, 1632 files |
| `./tool/scan_secrets.sh` (gitleaks, tree + history) | no leaks; tree 33.8 MB, history 252 commits |
| `python3 tool/licenses/license_inventory.py --check` | ok, 355 packages, 13 exceptions. **Needs `flutter` on `PATH`** (or `--flutter-root`): without it the SDK packages read as `MISSING`, which is a tooling precondition, not a licence problem |
| **`flutter build apk --debug` of the template — the first real Android build of this project** | **succeeded.** `build/app/outputs/flutter-apk/app-debug.apk`, **160,287,901 bytes**, sha256 `7cbf3853d1bedff0f49b9621b700645a687909e78716d663b5ac08c2cb7051d9`. `aapt2 dump badging`: `package: name='com.example.whitelabel' versionCode='1' versionName='1.0.0' compileSdkVersion='36'`, `application-label:'White Label App'`, `minSdkVersion:'24'`, `targetSdkVersion:'36'`, `native-code: 'arm64-v8a' 'armeabi-v7a' 'x86_64'` — the **template** identity (D-023), no merchant's. Needed two attempts: the first died on `429 Too Many Requests` from `repo.maven.apache.org` |
| Android toolchain here | SDK installed at `/home/user/android-sdk` (cmdline-tools, platforms 31/34/35/36, build-tools 35/36, NDK r28c ≈ 3.3 GB) + ≈ 2.4 GB of Gradle module cache. `dl.google.com` answers now; it was refused on 2026-10-27 |
| Release-signing guard under **real AGP** (OI-031, half closed) | VERIFIED, all three documented cases: no `key.properties` → the release build is refused with the documented sentence; `-PallowDebugSignedRelease=true` → configuration succeeds; a complete `key.properties` → configuration succeeds. The keystore was generated here, one day valid, outside the repository, deleted afterwards. **No signed release APK**, so `apksigner --print-certs` still has nothing to check |
| Locale guard (new) | VERIFIED with real Gradle both ways: with no locale the build stops in 13 s naming the unreadable asset and `sun.jnu.encoding=ANSI_X3.4-1968`; with `LANG=C.UTF-8` it proceeds |
| Generator CLIs under the plain Dart VM (new) | all four compile and run (`test/generator/cli_runs_on_dart_vm_test.dart`). This caught a regression the whole Flutter test suite could not see |
| Real generation of a merchant source package | **1243 files** (80 merchant-specific), `verify_merchant_export` verified all 1243 against `merchant-export.json`, identity scan **0 hard** / 1 soft, `applicationId=com.acme.shop` |
| **`flutter build apk --debug` of the generated merchant export** | **succeeded** on the first attempt. 129,708,503 bytes, sha256 `5b0430f5a9ca5aa662ed7301a216eb557e6a2eaab5aeddd8e08d8a58cd0f4d06`. `aapt2 dump badging`: `package: name='com.acme.shop' versionCode='14' versionName='2.1.0' compileSdkVersion='36'`, `application-label:'Acme Shop'`, `minSdkVersion:'24'` — **the merchant's own identity, and no trace of `com.example.whitelabel`**, which is the assertion `merchant-export-build.yml` makes. Invoked with `--target-platform android-arm64` to fit this container's disk, so the Flutter engine inside is arm64 only (`lib/arm64-v8a/libflutter.so`); the plugins' own libraries are there for all three ABIs. A CI run builds all of them |
| GitHub Actions | **not running** since `c12ff0f` (OI-060); last green: flutter-ci #106/#107, 2026-10-22. `android-build.yml`, `merchant-export-build.yml` and `ios-verify.yml` have **never executed** |
| iOS build | **impossible here** (Linux, no Xcode). ENV-2. `ios-verify.yml` is ready and has never run |
| Anything on a device | **not run.** No emulator, no phone: no reminder fired, no notification tapped, no release binary installed |

## Verified numbers (Session 4, measured 2026-10-27 on this branch, locally)

**The repository's own CI gate has not run since 2026-10-22** (OI-060: the repository is now private and every run since fails before starting). Every number below was measured in this container.

| Check | Result (2026-10-27, HEAD of `claude/nice-babbage-5zey5s`) |
|---|---|
| `flutter test --no-pub` | **3116 passed, 0 failed, 0 skipped** |
| `flutter analyze --no-pub` | **0 errors**, 254 issues (the inherited warning/info baseline plus one info in new test code) |
| CI format step (the exact file list of `.github/workflows/flutter-ci.yml`) | 201 files, 0 changed |
| `dart run tool/scan_legacy_identity.dart` | **0 hard findings**, 326 soft, 1619 files |
| `dart run tool/scan_legacy_identity.dart --root <generated export>` | **0 hard findings**, 1 soft, 1239 files |
| `./tool/scan_secrets.sh` (gitleaks, tree + history) | no leaks, both passes |
| `python3 tool/licenses/license_inventory.py --check` | ok, 355 packages, 13 exceptions |
| Real generator run (fictional merchant) | 1239 files, verified against `merchant-export.json`, two runs byte-identical |
| GitHub Actions | **not running** since `c12ff0f` (OI-060); last green: flutter-ci #106/#107, 2026-10-22 |
| Android build | **not run here** (no SDK: `dl.google.com` and `maven.google.com` refused, re-probed 2026-10-27). A CI job exists (`.github/workflows/android-build.yml`) and has **never executed** because of OI-060 |
| iOS build | **impossible here** (Linux, no Xcode). ENV-2 |

## Phase 3 (Session 4): the merchant's configuration reaches the app

| Item | State |
|---|---|
| P3-1 merchant identity, languages, currency, contacts, social links, capabilities | IMPLEMENTED + TESTED (`MerchantPresentation`, `MerchantScope`; 22 tests) |
| P3-2 per-merchant theme | IMPLEMENTED + TESTED (`MerchantPalette`, `FunctionalColors`; 19 unit + 4 widget tests, A/B isolation, contrast solved per role) |
| P3-3 iOS purpose strings | IMPLEMENTED + TESTED (10 slots → 11 plist keys, localized `InfoPlist.strings` with the pbxproj registration, `CFBundleLocalizations`; 107 tests, 24 of 24 mutants killed). **Xcode has never opened the result** (no macOS) |
| P3-4 native build verification | **Android: unblocked in this container** (Session 5 — `dl.google.com` answers now, the SDK is installed, a real `flutter build apk --debug` was executed; see this session's numbers). Two CI jobs exist (`android-build.yml` for the template, `merchant-export-build.yml` for a generated merchant) and **neither has ever run** (OI-060). iOS: impossible here (ENV-2); `ios-verify.yml` is a manual macOS job, never run |
| BR-4 / BR-12 theme mode, BR-9 merchant logo, BR-11 typography | IMPLEMENTED + TESTED (Session 5; 19 + 24 + 8 tests). `docs/architecture/THEME-ENGINE.md` §7 |
| OI-058 merchant asset bundle + a CI job that builds a generated export | **closed** (Session 5): `tool/generate_sample_bundle.dart` (52 inert files), `.github/workflows/merchant-export-build.yml` (generate → verify → identity scan → APK → assert the merchant's application id). Run by hand here; never run in CI (OI-060) |
| SEC-8, SEC-9, NTF-1, HLT-1 | IMPLEMENTED + TESTED; the device checks of OI-022/OI-023 and the release-build check of SEC-8 remain |
| OI-054, OI-055, OI-056, OI-057, OI-048 | closed with tests |

## Verified numbers (Session 3, measured 2026-10-22)

| Check | Result (2026-10-22, HEAD of `claude/nice-babbage-5zey5s`) |
|---|---|
| `flutter analyze --no-pub` | **0 errors**, 253 issues (warnings and infos, inherited plus two new infos in test code) |
| `flutter test --no-pub` | **2848 passed, 0 failed, 0 skipped** (default order) |
| CI format step (the exact file list of `.github/workflows/flutter-ci.yml`) | 174 files, 0 changed |
| `dart run tool/scan_legacy_identity.dart` | **0 hard findings**, 326 soft, 1595 files |
| `dart run tool/scan_legacy_identity.dart --root <generated export>` | **0 hard findings**, 1 soft, 1230 files |
| `./tool/scan_secrets.sh` (gitleaks, tree + 214 commits of history) | 0 findings |
| `python3 tool/licenses/license_inventory.py --check` | ok, 355 packages, 13 exceptions in force |
| Real generator run (`tool/generate_merchant_source.dart`, fictional merchant) | 1230 files, 77 merchant-specific, report `ok: true`; `verify_merchant_export.dart` verified all 1230; two runs byte-identical |
| Android / iOS build | **not run** (no Android SDK, no macOS) — ENV-1, ENV-2 |

## Verified numbers (measured 2026-10-21 on this branch)

| Check | Result | Notes |
|---|---|---|
| `flutter pub get --enforce-lockfile` | passes | lockfile committed |
| `flutter analyze --no-pub` | **0 errors**, 78 warnings, 173 infos (251) | baseline 2 errors · 78 · 187 (267); inherited, tracked in `docs/discovery/08-TEST-BASELINE.md` |
| `flutter test --no-pub` | **629 passed, 0 failed, 0 skipped** at `4bd3b48` (default order). The total grows with every increment: re-measure instead of comparing against this number | baseline at `9b4206c`: 6 of 9 files could not compile; per-point history in `docs/discovery/08-TEST-BASELINE.md` |
| `flutter test --no-pub --test-randomize-ordering-seed=random` | **green in shuffled order** at `4bd3b48` | `asset_licenses_test` used to time out in about half of the random orders (shared `rootBundle` future); fixed in 2ac987e |
| `./tool/scan_secrets.sh` (gitleaks 8.30.1, tree + history) | 0 findings | allow-list for Firebase client keys documented in `.gitleaks.toml` |
| Setup hook on existing SDK and on a fresh download | exit 0, Flutter 3.47.7 | re-validated after the review fixes with a stub release archive (6 scenarios: fresh install, failing `pub get`, non-SDK directory, wrong-version SDK, non-Linux, staging cleanup) |
| `./tool/test_release_signing_guard.sh` | 33/33 scenarios pass (13 fail against the first version of the guard; 7 mutants of the guard block are each caught by at least one scenario) | real Gradle 8.14.3, toy project, no Android SDK; proves the guard block only |
| GitHub Actions `flutter-ci` on this branch | Runs 1-21 (by `a2ac0ba`): **13 success, 8 cancelled** (superseded by a later push through the workflow's `concurrency` rule), **0 failed**; runs 1-55 (by `0331e51`): 43 success, 12 cancelled, 0 failed. runs 56/57 on `4bd3b48` (which carries the latest code commits) succeeded in both jobs, so runs 1-57 are 45 success, 12 cancelled, 0 failed. Run 21 on `a2ac0ba`: `analyze-and-test` and `release-signing-guard` both succeeded; the guard job ran 3 min 7 s on the runner (Gradle is present there, so it was not skipped) | VERIFIED via the GitHub API on 2026-10-21; success of `analyze-and-test` means analyze (errors fatal), the format check of new code and `flutter test` passed on a GitHub runner |
| Dart MCP launcher | `initialize` handshake returns | |

## Not executed (BLOCKED by environment, not "passed")

- ~~Android debug/release build and the Android Gradle Plugin side of the release signing~~ — **done since 2026-10-28**: real debug APKs (template and generated merchant), a **signed release APK** verified with `apksigner`, and all three signing-guard cases under the project's own AGP. What remains is a keystore the owner supplies (REL-1) and anything that needs a device.
- Any iOS build, pods, signing, or the INFERRED startup abort of OI-001 (no macOS). ENV-2.
- Anything that talks to the legacy backend or to Store Syria (policy). ENV-3.
- Device/emulator behaviour of the pharmacy reminders and notification taps.

## What exists

- **Code:** `lib/core/config/` (build defines, environment, platform configuration, capabilities, merchant runtime config + resolver); `AppConstants` identity from defines; `APP_ENV`-gated TLS bypass; credential-safe cache headers and remember-me; log clean-ups; compile and overflow fixes. Detail: `docs/architecture/WHITE-LABEL-ARCHITECTURE.md`, `docs/architecture/CONFIGURATION-CONTRACT.md`.
- **Behaviour changes visible to users** (everything else keeps legacy behaviour; evidence in `CHANGELOG.md`):
  - "remember me" no longer pre-fills the password (DECISIONS D-015).
  - A **release binary is always the production profile**, whatever `APP_ENV` says: the legacy TLS bypass is off, so a host with an invalid certificate chain now fails (D-018, OI-035). Only debug and profile builds honour the define (unset ⇒ development ⇒ legacy TLS behaviour; an unknown value means production).
  - The wallet and loyalty date filter opens the SDK range picker (a full-screen Material dialog) instead of the inline Syncfusion calendar (LIC-2).
  - Two labels moved from SF Pro Rounded to IBM Plex Sans Arabic (LIC-4, D-022).
  - The breathing-exercise loop is a new synthesised track (LIC-5, D-022).
  - Logout buttons, 401 handlers and account deletion now end the session completely: token, API caches, non-public database rows and controller state are cleared (SEC-6). One push-triggered session end is not covered in release builds (OI-048).
- **Docs:** see the table in `CLAUDE.md`. 232-row Feature Preservation Register; 85-gap backend gap register; 189-row API contract matrix.
- **Tooling:** project skills (`frontend-design`, `ui-ux-pro-max`, `test-driven-development`, `systematic-debugging`, `verification-before-completion`), Dart MCP (`.mcp.json`), CI workflow, secret scan.

## Top blockers (full list: `OPEN-ISSUES.md`)

1. **OI-001 (P0)** iOS Firebase: the template tracks no Firebase client file and a build phase copies the merchant's own (FB-4, FB-6, P2-3; text-level tests only). **FB-1 is withdrawn** — D-023 settled it: there is no shared or legacy Firebase project to choose, each merchant brings its own. Still open: an Xcode build and a device start. The Xcode half now has a path that needs no signing material: the manual macOS job `.github/workflows/ios-verify.yml` (never run, OI-060).
2. **OI-002 (P0)** No release keystore; the guard logic is tested but the AGP integration is unexecuted. Needs REL-1 secrets and a machine with the Android SDK.
3. **OI-005/006/026 (P1)** template placeholders, five coexisting brand names, app links that cannot work for any merchant.
4. ~~OI-021~~ closed in Phase 1 (SEC-6); its residuals are closed too: SEC-9 reset the remaining controllers and **OI-048** is closed (SEC-8: the block push ends the session in every build; a release-build device check remains). Earlier text, kept for the trail: residuals OI-034 (a few controllers have no session reset yet) and OI-048 (one push-triggered session end is not covered in release builds; links SA-012 and OI-021; SEC-8).
5. **OI-022/023 (P1)** both causes are fixed in code (HLT-1: the reminder channels are registered and the permission requested before scheduling; NTF-1: a cold-start tap is routed once the configuration has loaded). What remains for each is the device check, which needs a build on a phone.
6. **Store Syria** has no customer login route, no guest access, errors as HTTP 200, body `customer_id` identity; see `BACKEND-GAP-REGISTER.md`.

## Owner decisions pending

Real merchant signing material (REL-1; the model is decided, D-020) · cleartext hosts (OI-004) · which backend gaps to build first · whether the `OBSOLETE_WITH_EVIDENCE` candidates may be retired · repository visibility and the Actions quota that follows from it (OI-060, which also superseded OI-033) · licence and supply-chain action for the native libraries `flutter_pdfview` links into every Android build (OI-047) and the assets without provenance (OI-041). LIC-1 is decided in principle (D-021); LIC-3/LIC-7 wait for a device comparison, not for an owner decision. Details in `docs/discovery/00-EXECUTIVE-SUMMARY.md` §5.

## Next recommended work

1. **OI-060 (owner):** restore the repository's CI. Nothing in the tree can; every gate since 2026-10-22 failed before starting (the repository reports **private** again on 2026-10-28). The four ordered owner actions are in `OPEN-ISSUES.md` under OI-060. Until then, every number here is local-only and three workflows (`android-build.yml`, `merchant-export-build.yml`, `ios-verify.yml`) have never executed.
2. **iOS (ENV-2):** `ios-verify.yml` **cannot be dispatched from this branch** — GitHub offers `workflow_dispatch` only for workflows on the default branch, and the API confirms the file is not even registered as a workflow (OI-060). It needs the PR merged, or a one-off run the owner arranges. Nothing about P3-3 has been seen by Xcode. It needs no certificate, profile or secret; it is the first time Xcode would see the generated `Info.plist`, the `InfoPlist.strings` variant group and the Firebase copy phase.
3. **P3-5 / P3-6** (Swift Package Manager, adaptive icons and R8) — now measurable against a real Android build.
4. The device checks that no container can do: OI-001 (iOS Firebase start), OI-022/OI-023 (a reminder that fires, a notification tap on a cold start), SEC-8 on a release build, OI-031 (signing matrix with `apksigner`), OI-029 (a device run of a **shrunk** release build; the build itself and its warnings are measurable here, and were measured).
5. **Store Syria integration stays out of scope** until its own development plan is finished (owner directive); the compatibility matrix in `docs/integration/` describes an **earlier** backend snapshot and must not be read as today's contract.

## Sensitivity note

**The repositories' visibility changed outside this project**: `app-unlock` reports **private** on 2026-10-27 and still on 2026-10-28 (re-checked through the API), `syriastore98` is still public (OI-060; D-023 recorded both as public on 2026-10-21). The id-only convention and the reduction of weakness mechanics hold in either state. Recommendation and interim controls: `docs/project/REPOSITORY-VISIBILITY.md` (OI-033, D-017, owner decision pending). Secret values are masked everywhere and the secret scan is clean, so no credential is exposed; the exposure is a roadmap to defects.
