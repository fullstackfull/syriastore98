# Merchant signing and publishing

Status vocabulary (kept apart on purpose): **owner decision approved** · **design documented** · **code implemented** · **tests passed** · **device verification pending** · **Store Syria integration deferred**.

Current status of this page: owner decision approved (D-020, 2026-10-21) · design documented here · code **implemented for the Flutter side** (PUB-1 `lib/core/config/publishing_identity.dart` and `tool/validate_build_config.dart --publishing`; PUB-2 `android/key.properties.example`, `ios/ExportOptions.plist.template`) · unit tests passed (identity model, integration with the build check, templates against the Gradle guard) · native signing verification pending (no real keystore, Xcode or store run) · Store Syria generation pipeline deferred.

## Business model in one paragraph
Store Syria generates the merchant's Flutter configuration, native project settings and build outputs. The merchant owns the application identity and publishes it with **their own** Google Play Console and Apple Developer accounts. Store Syria does not publish under its own accounts and an automatic publishing service is not a mandatory part of the product; optional publishing assistance may be considered separately and is out of scope.

## Three kinds of variables
| Kind | Examples | Where it lives |
|---|---|---|
| **Build-time (category A)** | Android application id, iOS bundle id, Apple Team ID, display name, URL scheme, `FIREBASE_PROJECT_ID`, upload-key *alias*, upload-certificate SHA-256 fingerprint | `--dart-define-from-file` JSON and generated native files; may be committed for an example, never contains a secret |
| **Runtime merchant settings (category B)** | branding, languages, currencies, feature toggles | delivered by Store Syria at runtime (deferred) or the bundled document (`MERCHANT_CONFIG_ASSET`) |
| **Server-only / merchant-held secrets (category C)** | upload keystore and passwords, Apple certificates and provisioning profiles, App Store Connect API key, Firebase Admin and FCM server credentials | secret store of an isolated, temporary build runner; never in GitHub, never in the app package |

## Android
- **Application id** and display identity: merchant-controlled, build-time. Validated (`PlatformConfiguration`): reverse-DNS, at least two segments, not a template placeholder.
- **Google Play App Signing** is assumed. Two different keys exist:
  - the **app signing key** is created and held by Google; Store Syria and the merchant's pipeline never need it and **must not ask for it**;
  - the **upload key** is the merchant's: a keystore + alias + passwords used to sign the bundle that is uploaded to Play. This is what `android/key.properties` carries (`storeFile`, `storePassword`, `keyAlias`, `keyPassword`), already enforced by the Gradle guard (a signing release task fails without a complete key set or `android.injected.signing.*`; `tool/test_release_signing_guard.sh`).
- A merchant can register the **SHA-256 fingerprint of the upload certificate** (public) so a pipeline can check that the keystore it was handed is the one Play expects, without learning anything secret.
- If an upload key is lost the merchant uses Play Console's upload-key reset; Store Syria does not keep a copy of it.
- Status: Gradle guard implemented and its logic tested; alias and SHA-256 fingerprint validation (SHA-1 and all-zero values refused, any common spelling normalised) and the `android/key.properties.example` template (its keys are tested against the guard's list) are implemented; the pipeline is **not**; no real keystore was used or is needed during development; AGP signing integration device/SDK verification pending.

## iOS
- The merchant owns the **Apple Developer account, Team ID, bundle identifier and App Store Connect record**, including the listing and submission.
- Never ask a merchant for an Apple ID password. Supported arrangements to design the future flow around (any one):
  1. the merchant builds the generated project on their own Mac/CI with their own signing (manual or Xcode-managed signing);
  2. the merchant creates an **App Store Connect API key** with limited role and revokes it after use, for cloud signing and upload by an isolated runner (fastlane `match` or Xcode cloud-managed signing);
  3. the merchant provides a distribution certificate (`.p12` with a one-time password) and provisioning profile through a temporary secret store, deleted after the build.
- Non-secret inputs the generator needs: Team ID (10 characters), bundle id, provisioning profile *name*, the production `aps-environment` entitlement choice.
- Status: Team ID, bundle id, profile name and push-environment validation and `ios/ExportOptions.plist.template` (three placeholders, `destination` = export, no upload) are implemented and unit-tested; the project still carries a hard-coded team id and `development` push entitlement (OI-013); everything iOS is **device/macOS verification pending** (the `app-store-connect` export method name is Xcode 15.3+ and unverified here).

## The publishing identity document (PUB-1, implemented)
`dart run tool/validate_build_config.dart --release --strict ... --publishing <file>` (`--strict` requires it together with both `--firebase-*` client files; the full CI form is in BUILD-AND-RELEASE-STRATEGY.md) checks one JSON document per merchant (fictional example: `test/fixtures/publishing/acme.publishing.json`):

| Section | Field | Rule |
|---|---|---|
| `android` | `application_id` | equals `ANDROID_APPLICATION_ID` |
| | `upload_key_alias` | 1-64 of `A-Za-z0-9._-`; required for a release |
| | `upload_certificate_sha256` | SHA-256 only (SHA-1 and all-zero refused); optional (warning) |
| | `upload_keystore_ref` | `secret:<name>`, never a path or a value |
| `ios` | `bundle_id` | equals `IOS_BUNDLE_ID` |
| | `team_id` | ten upper-case letters/digits, not a placeholder; required for a release |
| | `provisioning_profile_name` | a name (safe to write into a plist), not the profile |
| | `push_environment` | `production` for a store build |
| | `signing_ref` | `secret:<name>` |

Refused, and never echoed: passwords and passphrases, private keys, tokens, `.p12`/`.jks`/profile contents, an Apple ID password (own message), and the Google-managed Play app-signing key. Secret-named fields are refused at the top level, in the `android`/`ios` sections and at any depth below an unknown container; secret-looking *values* (armoured keys, JWTs, access tokens, long base64 blobs) are refused at any depth whatever the field is called. Unknown fields are warnings (errors in a release build). Not checked here and not checkable here: that the keystore a runner holds really has the stated fingerprint (needs `keytool`/Android SDK tooling), that the profile belongs to the team (needs Xcode).

## Future Store Syria workflow (deferred)
1. The merchant creates or configures their Store Syria store.
2. The merchant requests a mobile application.
3. The merchant enters the app identity, design, Firebase configuration and the signing information that applies (identifiers in clear, secrets only through the temporary secret path).
4. Store Syria generates the merchant-specific Flutter configuration and native project settings (`BLD-1`, deferred).
5. The build process produces the Android/iOS artifacts on an isolated runner with temporary access to signing material, then discards it.
6. The merchant receives the permitted outputs and instructions.
7. The merchant submits and publishes with their own developer accounts.

## Secrets rules
- No private signing material in GitHub, in artifacts, in logs or inside the application package (`.gitignore` and `./tool/scan_secrets.sh` already cover keystores, certificates and service accounts).
- Build runners are ephemeral and isolated; secrets are mounted for the signing step only and destroyed with the runner.
- Anything Store Syria later stores for a tenant (Firebase Admin/FCM credentials, optionally signing material) needs encryption at rest, tenant-level authorisation, restricted access and an audit log; that storage is **deferred** and no API for it is invented here.

## App Store review risk (Guideline 4.2.6 and duplicate apps)
Apple may reject apps "created from a commercialized template or app generation service" unless the developer submits the app themselves with their own account, and treats near-duplicate apps as spam. Merchant-owned publication matches the first requirement but **does not guarantee approval**. Mitigations the product should make real, none of which this project can promise: meaningful merchant-specific content and catalogue, working merchant-specific features, a distinct design and brand (not only a different name and icon), correct metadata and a working demo/review account. This page does not claim that renaming and re-icon-ing an app is enough.
