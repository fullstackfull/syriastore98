# Build and Release Strategy

> **Two prerequisites for any Android build in a container** (learned from the first real ones): export `LANG=C.UTF-8`, or the root Gradle build refuses the machine because the bundle's non-ASCII asset names cannot be read; and keep Gradle's artifact downloads serial with a short retry (`-Dorg.gradle.parallel=false -Dorg.gradle.internal.repository.max.tentatives=3 -Dorg.gradle.internal.repository.initial.backoff=500`), because Maven Central answers `429 Too Many Requests` under its parallel downloads. Budget about 2 GB of free disk per build and 3.3 GB for the SDK.


Status: **PROPOSED**, with the parts marked IMPLEMENTED present on this branch. Verified facts about the current native projects come from `docs/discovery/05-EXTERNAL-INTEGRATIONS.md` and the discovery reports under `docs/discovery/evidence/architecture/`.

## Goal

One Flutter code base, N merchant apps. Everything that differs per merchant is either a `--dart-define` (category A, see CONFIGURATION-CONTRACT.md), a generated native file, or a runtime value delivered by Store Syria (category B). No per-merchant fork, no per-merchant branch.

## Ownership model (owner decision D-020, approved 2026-10-21)

Store Syria **generates** the merchant's Flutter configuration, native project settings and build outputs; the **merchant owns and publishes** the app with their own Google Play Console and Apple Developer / App Store Connect accounts. Store Syria never publishes under its own developer accounts and an automatic publishing service is not part of the product. Details, secret handling, Play App Signing (upload key vs app-signing key), iOS signing arrangements, the future workflow and Apple Guideline 4.2.6 notes: `MERCHANT-SIGNING-AND-PUBLISHING.md`.

Status: owner decision approved - design documented - publishing-identity model, validation and templates **implemented and unit-tested** (PUB-1, PUB-2: `publishing_identity.dart`, `validate_build_config.dart --publishing`, `android/key.properties.example`, `ios/ExportOptions.plist.template`; never run against a real keystore or Xcode) - native signing verification **pending** (no Android SDK / macOS) - Store Syria generation pipeline **deferred**.

## What a merchant build consists of

| Input | Produced by | Consumed by |
|---|---|---|
| `white_label/<merchant>.json` (defines) | Store Syria App Studio (future) / hand-written now | `flutter build … --dart-define-from-file` |
| `android/app/google-services.json`, `ios/Runner/GoogleService-Info.plist`, `lib/firebase_options.dart` | FlutterFire CLI against the merchant's Firebase project | Firebase SDKs |
| `applicationId`/`namespace`, iOS `PRODUCT_BUNDLE_IDENTIFIER`, display names, `CFBundleURLSchemes`, intent-filter hosts, associated domains, Facebook ids, Maps key | generator step editing the native files (today: `package_rename` config in `pubspec.yaml` + manual edits) | OS, store listings, deep links |
| Icons, splash (`assets/launch/*.svg` → `tool/generate_launch_assets.sh`), launcher icons (`flutter_launcher_icons.yaml`) | asset generator | native launch screens |
| `android/key.properties` + **upload** keystore (Play App Signing), Apple signing identity/provisioning (the merchant's team) | the merchant, through an isolated temporary secret store of the build runner (never the repo, never the app) | Gradle / Xcode signing |
| version name/build number | pipeline (`--build-name`, `--build-number`) and `APP_VERSION` define kept equal | stores, forced-update check |

## Signing policy (IMPLEMENTED in `android/app/build.gradle.kts`; guard logic tested, **and the AGP integration executed on 2026-10-28** (all three cases, project's own AGP 8.11.1, including inside a generated export))

- A complete `android/key.properties` (`storeFile` that exists, `storePassword`, `keyAlias`, `keyPassword`), or the four `android.injected.signing.*` properties that Android Studio/CI pass → release uses that key.
- Otherwise → a task that signs or packages the release variant (`assemble|bundle|package|sign|validateSigning|install…Release…`) fails at task-graph time and names what is missing. Lint, unit tests, compilation and `flutter analyze --android` do not sign and are unaffected.
- `-PallowDebugSignedRelease=true` or `ALLOW_DEBUG_SIGNED_RELEASE=true` → debug-signed release for local tests only, with a warning.
- Debug/profile builds are unaffected.

Verification: the guard block is exercised by `tool/test_release_signing_guard.sh` (33 scenarios on task names, key.properties completeness and injected signing; real Gradle 8.14.3, toy project, no Android SDK; also a CI job; it checks the guard block, not the Android Gradle Plugin's task graph). ~~Blocker: this container has no Android SDK~~ — **the SDK installs here since 2026-10-28** (the former text: `dl.google.com` was blocked by the egress policy), so the Android Gradle Plugin side (`signingConfigs`, `buildTypes`) was reviewed, not run. First actions on a workstation: `flutter build apk --debug` (must pass), `flutter build apk --release` without `key.properties` (must fail with the message), with `-PallowDebugSignedRelease=true` (must warn and pass), with a real `key.properties` (must sign with it).

iOS: the project uses manual signing with a hard-coded team id and `aps-environment=development`; a release pipeline must inject the merchant's team, provisioning profile and the production push entitlement (BLOCKED: no macOS here).

## Environments

`APP_ENV` selects the runtime profile (`lib/core/config/app_environment.dart`):

| Profile | TLS bypass | verbose logging | https required for API_BASE_URL |
|---|---|---|---|
| development (default in debug/profile builds and tests) | on (legacy) | debug builds | warning only |
| staging | on | debug builds | warning only |
| production | **off** | off | **error** |

A **release binary is always the production profile** whatever `APP_ENV` says (D-018): the compiler sets `dart.vm.product`, `AppEnvironment.current` then ignores the define. CI proves it on real AOT output (`tool/test_release_environment.sh`).

Validate the defines before building (BLD-2). Plain `--release` needs no Firebase or signing files. `--strict`, the merchant gate, additionally requires `--firebase-android`, `--firebase-ios` and `--publishing` (identifiers and `secret:<name>` references only, never signing material) and a non-blank `STORE_KEY`; without the three files it exits 1 with `firebase_android_file_missing`, `firebase_ios_file_missing` and `publishing_identity_required`:

```bash
# release rules only: no Firebase or publishing files
dart run tool/validate_build_config.dart --release white_label/<merchant>.json

# merchant gate; this is the form .github/workflows/flutter-ci.yml runs (step "Release configuration rules")
# on white_label/release.example.json with the fictional "acme" fixtures. For a real merchant pass that
# merchant's own client files and publishing document and white_label/<merchant>.json.
dart run tool/validate_build_config.dart --release --strict \
  --firebase-android test/fixtures/firebase/acme.google-services.json \
  --firebase-ios test/fixtures/firebase/acme.GoogleService-Info.plist \
  --publishing test/fixtures/publishing/acme.publishing.json \
  white_label/release.example.json
```

With the Firebase files (required by `--strict`), every `FIREBASE_*` define is compared with them, and a required Firebase define that is left out is `firebase_define_required` (the five identity defines; the optional ones are only compared when given), an error under `--release`/`--strict` (CONFIGURATION-CONTRACT.md). The `APP_VERSION` comparison with `pubspec.yaml` finds the pubspec relative to the tool, not the working directory, accepts a quoted version, and `--release`/`--strict` fail with `pubspec_version_unreadable` when it cannot be read. This checks files and defines only; it is not an Android or iOS build.

Recommended commands:

```bash
# developer: the neutral, inert template (unreachable API host, Firebase unconfigured)
flutter run --dart-define-from-file=white_label/dev.json

# a merchant: generate the source tree first (SOURCE-GENERATION-AND-EXPORT.md), then, inside it
dart run tool/generate_merchant_source.dart --manifest <manifest.json> --bundle <bundle dir> --out <dir> --zip <file.zip>
flutter pub get --enforce-lockfile
dart run tool/validate_build_config.dart --release --strict \
  --firebase-android android/app/google-services.json --firebase-ios ios/Runner/GoogleService-Info.plist \
  --publishing white_label/publishing.json white_label/merchant.defines.json
flutter build appbundle --release --dart-define-from-file=white_label/merchant.defines.json
flutter build ipa --release --dart-define-from-file=white_label/merchant.defines.json
```

The version and build number are stamped into `pubspec.yaml` by the generator (`app.version`, `app.build_number`).

## Pipeline stages

1. **Resolve merchant inputs** (IMPLEMENTED on the Flutter side; the Store Syria side that produces them is PROPOSED, `STORE-SYRIA-PLATFORM-INTEGRATION-DESIGN.md`): a manifest and an asset bundle, validated by the same rules as `tool/validate_build_config.dart`.
2. **Generate the source tree** (IMPLEMENTED, TESTED on Linux): identity, Firebase files, icons, splash, permissions, deep links, version, defines. Deterministic and reproducible; the master template is never modified.
3. **Verify** (IMPLEMENTED): output checks (forbidden files, hashed former-merchant denylist, template placeholder identity), then in the merchant's repository `validate_build_config.dart --release --strict`.
4. **Build** (the merchant's machine or CI; not run here): `flutter build appbundle` / `flutter build ipa` with `--dart-define-from-file`, signing material from the merchant's secret store. An optional future build service that builds without publishing is DEFERRED.
5. **Publish**: the merchant's own store accounts; Store Syria never publishes on a merchant's behalf.

## Reproducibility (IMPLEMENTED)

- `pubspec.lock` is committed; CI uses `flutter pub get --enforce-lockfile` with Flutter 3.47.7.
- `.github/workflows/flutter-ci.yml`: analyze (errors fatal), format of new code, full test suite.

## Known blockers and open decisions

- There is no authoritative Firebase project in the template any more (D-023): each merchant owns one, and the template starts unconfigured. A release without a consistent set of Firebase files and defines fails validation.
- No release keystore or Apple signing material is available to this project; release builds are BLOCKED until the owner provisions them through the CI secret store.
- Android debug build could not be run here (no SDK); iOS not at all (no macOS).
