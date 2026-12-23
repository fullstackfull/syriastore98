# Decisions Log

Architecture and project decisions, newest last. Each entry: context → decision → consequences. Status: ACCEPTED unless noted. Supersede by adding a new entry, never by editing history.

## D-001 — Keep the Dart package name `syriapharmacy` (2026-10-20)
Context: the customer-facing identity has changed three times ([legacy:brand_name_07] → [legacy:brand_name_08] → [legacy:brand_name_04]) and 580+ files import `package:syriapharmacy/...`.
Decision: the Dart package name is an internal identifier and stays. Customer-facing identity comes from build-time defines.
Consequences: no mass import rewrite; docs always distinguish "package name" from "app identity".

## D-002 — Commit `pubspec.lock`; pin Flutter 3.47.7 (2026-10-20)
Context: the `.gitignore` was copied from the Flutter SDK repository and ignored `*.lock`; a fresh resolution broke compilation (dio 5.11, awesome_notifications 0.12).
Decision: commit the lock (`f5c14de`), resolve with Flutter 3.47.7 stable, CI uses `--enforce-lockfile`.
Consequences: developers need Flutter ≥ 3.47.0 (README said 3.41.9); dependency upgrades become explicit commits.

## D-003 — Work on the session's designated branch (2026-10-20)
Context: the brief suggests `chore/flutter-white-label-foundation`; the execution environment mandates `claude/nice-babbage-5zey5s` and forbids pushing elsewhere.
Decision: all work is on `claude/nice-babbage-5zey5s`, pushed to origin, with a draft PR. The owner may rename the branch on merge.
Consequences: `main` untouched; Store Syria untouched.

## D-004 — App identity through `--dart-define` with legacy defaults (2026-10-20)
Context: identity, base URL, OAuth client id and FCM topic were literals in `AppConstants`.
Decision: `BuildDefines` (`lib/core/config/app_build_config.dart`) exposes them as `String.fromEnvironment` constants whose defaults equal the old literals; `AppConstants` forwards to them. Merchant builds pass `--dart-define-from-file=white_label/<merchant>.json`.
Consequences: zero behaviour change for plain builds; one knob per merchant value; the Dart constants remain `const`.

## D-005 — `APP_ENV` fails closed; TLS bypass only outside production (2026-10-20)
Context: `main.dart` trusted any TLS certificate and downloads ignored SSL, unconditionally.
Decision: `AppEnvironment` (`development|staging|production`, unknown ⇒ production). The bypass and `ignoreSsl` apply only when `allowInsecureTls` (non-production). Default (no define) keeps legacy behaviour so developers' workflows are unchanged; production builds are strict.
Consequences: a production build against a server with a broken certificate chain will fail to connect — that is the correct outcome; certificates must be fixed server-side.

## D-006 — Release builds fail rather than fall back to debug signing (2026-10-20)
Context: the release build type used the debug keystore.
Decision: with a complete `key.properties` (four keys, existing keystore) or the `android.injected.signing.*` properties → release keystore; without → tasks that sign or package the release variant fail at task-graph time; `-PallowDebugSignedRelease=true` allows a local throw-away build with a warning. (First version matched every task containing `Release` and checked two keys; tightened after review in `688e395`.)
Consequences: cannot be executed in this container (no Android SDK) — verification matrix in BUILD-AND-RELEASE-STRATEGY.md; must be run on a workstation before relying on it.

## D-007 — Runtime merchant config: lenient parse, strict validate, explicit schema version, features only disable, stable store key (2026-10-20)
Context: Store Syria will publish per-store configuration later; its data must not be able to brick installed apps.
Decision: `MerchantRuntimeConfig.fromJson` never throws; `validate()` returns issues; `schema_version` gates compatibility; `features` can only switch capabilities off (default all on); the app binds to an opaque `store.key`, not a numeric id or slug.
Consequences: resolver falls back to build defaults on any error; unknown keys are logged not fatal.

## D-008 — No Store Syria endpoints in the app until the contract matrix says `EXISTS_COMPATIBLE` (2026-10-20)
Context: Store Syria's API is under stabilization and differs in shape (POST `{slug}/action`, `custom.auth`) from the 6Valley API the app speaks.
Decision: integration work is specification only (`docs/integration/*`); adapters will sit behind existing repository interfaces and be selected by configuration.
Consequences: the legacy backend remains the backend of record; the endpoint golden test guards accidental changes.

## D-009 — Preserve the pharmacy "health" module behind a future capability flag (2026-10-20)
Context: `lib/features/health` is vertical-specific (reminders, pregnancy tracker, calculators) and has no backend.
Decision: keep it; `AppFeature.healthTools` names it; gating happens only when `FeatureCapabilities` is wired to the UI (later).
Consequences: nothing removed; merchants outside pharmacy will disable it through configuration.

## D-010 — Remove dev artefacts with evidence; never application modules (2026-10-20)
Context: root-level `backup_chat.ps1`, `test_carousel.dart`, `update_lang.dart`, and stale `localization/`, `push_notification/` copies.
Decision: removed in `d706530` after grep-verified zero references. Application code, assets and dependencies are only removed with a documented zero-usage audit.

## D-011 — Skills: project-scoped, pinned, evaluated first (2026-10-20)
Context: 13 candidate tools were requested for evaluation.
Decision: install `frontend-design` (project copy) and `ui-ux-pro-max` (pinned 2.15.0, web-only sub-skills pruned); the rest per `docs/project/TOOLING-REGISTRY.md`. No tool is installed without a registry entry.

## D-012 — No global formatting of inherited code (2026-10-20)
Decision: `dart format` applies only to files created on this branch; CI checks those paths only. Reformatting a legacy file happens in its own commit when that file is otherwise changed.

## D-013 — Remove credential/PII logging even when `kDebugMode`-guarded (2026-10-20)
Decision: tokens, device tokens, e-mails, phone numbers, client tokens and raw responses are never logged (`0c7e570`). `kDebugMode` is not an exemption.

## D-014 — Fix inherited test failures when the fix is local and test-backed (2026-10-20)
Context: two render-matrix tests failed on real layout overflows.
Decision: fixed with minimal layout changes (`2ac8759`) because the test suite is the regression harness for the theme engine; broader UI redesign is out of scope.

## D-015 — "Remember me" stores the identifier, never the password (2026-10-21)
Context: with remember-me on, `UserLogData` (identifier plus plaintext password) was written to SharedPreferences under `user_log_data`, survived logout/401, and pre-filled the login form. A device backup or `run-as` on a debug build exposed it.
Decision: persist the sign-in identifier only (`UserLogData.toJson` omits the password; `fromJson` ignores one left by an older build); `AuthRepository.getUserEmail()` rewrites a legacy record without its password the first time it reads it (`7e9c58a`, 5 tests written first).
Consequence: **visible behaviour change** — the e-mail/phone is still pre-filled, the password field is not. If the product owner wants a password-less convenience, the answer is platform secure storage or biometrics, not preference storage. Residual (closed): the scrub first ran only when the login screen read the record, so a user who stayed signed in kept the old password; `AuthRepository.scrubLegacyLoginRecord` now also runs once at startup (`75276e4`) and never throws, whatever the preference holds.

## D-016 — A build bound to a STORE_KEY accepts only a configuration for that store (2026-10-21)
Context: `MerchantConfigResolver` validated a candidate's structure but never compared its store with the build, so a stale cache or a wrong bundled asset for another store would be applied (found by the independent review, reproduced).
Decision: when `STORE_KEY` is set, a candidate whose `store.key` differs is rejected with `store_key_mismatch` and the next source (finally the build fallback) is used. A build without `STORE_KEY` (today's legacy build) accepts any valid store, as before. A corrupt or throwing source is recorded in `rejected` as `source_unreadable` (error type only; document text is never logged). An unparseable `min_app_version` still fails open (never locks shoppers out) but is reported as a `min_app_version_invalid` warning.
Consequence: when this was written nothing consumed the resolver (CFG-2 has since wired it into `di.init()`; still nothing reads the result); the rules are covered by 14 new tests and apply from the day it is wired in.

## D-017 — Repository visibility: recommend private; no change without the owner (2026-10-21) — SUPERSEDED by D-023 (the owner decided both repositories stay public)
Context: both repositories are public and the branch carries audit documentation about unresolved weaknesses.
Decision (PROPOSED, owner decision pending): make `app-unlock` private; decide `syriastore98` separately; keep security evidence out of public repositories. Until then findings are referenced by ID only in PRs, comments, commit messages and CI output, and PR #1's description was sanitised. Visibility is never changed by the agent. Details: `docs/project/REPOSITORY-VISIBILITY.md`.

## D-018 — A release binary is always the production profile (2026-10-21; refines D-005)
Context: D-005 kept the legacy TLS bypass whenever no `APP_ENV` was passed, so a store build whose pipeline forgot `--dart-define=APP_ENV=production` shipped it silently (OI-030).
Decision: `AppEnvironment.current` resolves to `production` when `dart.vm.product` is true (a release/AOT product build), whatever `APP_ENV` says or omits. Debug and profile builds and tests keep honouring the define, so developer workflows and `flutter run` are unchanged. In addition `tool/validate_build_config.dart --release` makes a pipeline fail early (APP_ENV must be stated and be `production`, no unknown keys, no local host, store key with `--strict`, version equals pubspec), and CI proves both on the real compiler output (`tool/test_release_environment.sh` compiles a probe with `dart compile exe`).
Consequences: **customer-visible for the legacy app** - a release build now enforces TLS for every host the app talks to (API, image and asset hosts, downloads). A host with an invalid certificate, which the old unconditional bypass hid, will fail in a release build; certificates must be fixed server-side (security rule: no new bypasses). This could not be checked from here (no live calls by policy): verify the hosts from a workstation before shipping the first release built from this branch (SEC-4). Profile builds (`--profile`) are not release binaries and keep the define-driven behaviour. Rollback is a revert of the `resolve`/`current` change in `app_environment.dart`.

## D-019 — One independent, merchant-owned Firebase project per merchant (APPROVED by the owner, 2026-10-21)
**Status matrix** - Owner decision: **approved**. Design: documented (FIREBASE-AND-OTP-STRATEGY C1 now records Option M as adopted; CONFIGURATION-CONTRACT classifies each item). Code: **implemented** on the Flutter side (FB-3..FB-6: client-file parsers, merchant build check, defines, defensive initialisation, Xcode plist reference; see the backlog and CHANGELOG). Tests: **passed** (48 tests in `test/core/firebase` plus the CLI gate test; the independent review's gate gaps were closed in b682b43). Device verification: pending (no Android SDK / macOS here). Store Syria integration (App Studio screen, remote credential storage, configuration endpoints): **deferred**.
Decision: each merchant creates and provides their own Firebase project; Android and iOS apps of one merchant may share it through separate platform app registrations; no legacy or unrelated Firebase project is ever reused for another merchant and credentials are never mixed. Public mobile-client configuration (`google-services.json`, `GoogleService-Info.plist`, project id, app ids, FCM sender id) is separated from private server-side credentials (Admin service accounts, FCM HTTP v1 authentication), which never enter a distributed app and, once Store Syria stores them, need encryption, tenant-level authorisation, restricted access and auditing. A merchant build is refused when the Firebase files are inconsistent with each other or with the merchant's native identifiers.
Supersedes: OD-2 (custody model) is resolved as Option M. OD-1 (which Firebase project belongs to the *current* single legacy shop) remains for the owner.

## D-020 — Merchant-owned signing and publishing; Store Syria generates, the merchant publishes (APPROVED by the owner, 2026-10-21)
**Status matrix** - Owner decision: **approved**. Design: documented in `docs/architecture/MERCHANT-SIGNING-AND-PUBLISHING.md` and BUILD-AND-RELEASE-STRATEGY. Code (Session 2, after this record): `lib/core/config/publishing_identity.dart` + `tool/validate_build_config.dart --publishing`, and the templates `android/key.properties.example` and `ios/ExportOptions.plist.template` (PUB-1, PUB-2) - tested; not exercised by a real signing run. Native signing verification: **pending** (no Android SDK / macOS). Real merchant signing material: **not used and not needed** in development. Automatic publishing: **out of scope** (optional assistance may be considered separately).
Decision: Store Syria is an application *generation* platform and publishes nothing under its own developer accounts. Each merchant owns the Android application id and Google Play Console account, and the Apple Developer account, Team ID, bundle identifier and App Store Connect listing, and submits their own app. Android follows Play App Signing: the merchant supplies an **upload key** (keystore, alias) and the Google-managed app-signing key is never requested. iOS uses supported signing arrangements and never an Apple ID password. Build-time variables, runtime merchant settings and server-only secrets stay separate; private signing material is never committed or embedded, and an automated build may only see it through isolated, temporary access. Apple Guideline 4.2.6 / duplicate-app policy is a risk to document and to mitigate with real merchant-specific branding, content and functionality; approval is **not** guaranteed and the project does not claim that a new name and icon suffice.

## D-021 — Prefer free, commercially redistributable components; no Syncfusion obligation for merchants (APPROVED by the owner, 2026-10-21)
**Status matrix** - Owner decision: **approved**. Design: documented in `docs/discovery/07-DEPENDENCY-AUDIT.md` (section 5 and the new licence record) and `docs/legal/`. Code: replacements are made one at a time only when functional equivalence is established **and verified** (LIC-2..LIC-7); each replacement states its own status. Unresolved licensing evidence stays marked unresolved until a licence text or provenance proof is in the repository. No paid library is introduced and no licence is claimed or bought.
Decision: avoid recurring or per-merchant licence cost where equivalent functionality can be delivered with MIT/BSD/Apache-2.0 (or similarly permissive) components whose terms permit this distribution model. Syncfusion (`pdfviewer`, `datepicker`, `core`) is replaced only after every usage is inspected, a suitable maintained alternative is compared and the replacement passes tests; a dependency is removed only after proving no active feature needs it; no feature is removed to drop a dependency. Fonts and audio whose redistribution rights cannot be shown are replaced by legally redistributable equivalents or kept only with confirmed terms and attribution. A third-party notices screen based on Flutter's licence registry is required.

## D-022 — Implementation of D-021 for fonts, audio and notices (made by the engineering session under D-021; owner may overrule)
**Status matrix** - Owner decision: D-021 approved the principle; this entry records the concrete choices made under it. Design: `docs/legal/ASSET-PROVENANCE.md`. Code: implemented (LIC-4, LIC-5, LIC-6). Tests: passed (guards, notices, audio helper, inventory tool). Device verification: **pending** (look of the two relabelled texts; audible quality of the new loop).
- **Fonts.** Apple's SF Pro Rounded is not licensed for embedding. It was used at two sites only and has no Arabic glyphs. It is replaced by the already bundled, OFL-licensed `IBM_Plex_Sans_Arabic` (x-height and cap-height within about 1-3% of SF; real 500/600/700 faces; `height: 1.2` keeps the old line height), removed from `pubspec.yaml` and deleted from the tree. IBM Plex and Tajawal stay; their OFL texts and copyright lines are shown in the in-app licence page. Rejected: adding a new font (no need), Tajawal for the labels (11% smaller x-height, no 600 weight).
- **Audio.** The bundled ocean track's provenance could not be proven and "free download site" is not a licence (D-021). It is replaced by a first-party loop synthesised from noise by a committed deterministic script (`tool/generate_ocean_loop.py`, CC0 1.0), PCM WAV so the loop has no encoder gap, loudness matched to the old track. The old file stays in git history (public repository); scrubbing history is destructive and is left to the owner. The Mental Health screen no longer fails to open the breathing exercise if sound cannot play. Not auditioned by a person.
- **Notices.** The in-app page (More > Open-source licenses) is Flutter's `showLicensePage`, which already carries every pub package's LICENSE, plus entries for what Flutter cannot see (font OFL texts, the audio statement). Nothing is claimed for assets whose licence is unproven; they are listed as UNKNOWN in the register.
- **Policy as code.** `tool/licenses/license_inventory.py --check` (CI) fails if a package that ships is not permissive and has no documented, still-valid exception, or if `docs/legal/THIRD-PARTY-LICENSES.md` is stale. The 13 exceptions in force (9 Syncfusion packages pending LIC-3/LIC-7; 4 MPL-2.0 desktop-plugin packages) are listed with reasons.
- **Not decided here (owner):** the PDF viewer swap (needs a device), notification sound, unknown-provenance images and animations, the template's own licence, history scrubbing.

## D-023 — Fully dynamic white-label core; no legacy merchant identity; repositories stay public (FINAL owner directive, 2026-10-21)
**Status matrix** - Owner decision: **final** (supersedes the "make the repository private" recommendation of D-017 and the Firebase-custody questions FB-1/OD-1 of D-019). Design: `docs/architecture/MERCHANT-MANIFEST.md`, `SOURCE-GENERATION-AND-EXPORT.md`, `STORE-SYRIA-PLATFORM-INTEGRATION-DESIGN.md` (written in Phase 2 of this work). Code: in progress, tracked as P2-* in `IMPLEMENTATION-BACKLOG.md`. Tests: with each increment. Device verification (Android SDK, Xcode, real devices): **pending**. Store Syria: **not modified and no API assumed**; the dashboard, database, source hosting, backend API and download endpoints are designed and documented only.
Decision:
- **Visibility.** `app-unlock` and `syriastore98` stay public. Visibility is never changed by the agent. Secrets, signing material, private merchant data and *detailed unresolved security evidence* do not go into public source, PR text, CI output or documentation; sensitive reports are handled outside the repository (P2-9). Git history is not rewritten without explicit authorisation.
- **No legacy merchant identity.** The reusable core carries no Firebase project, API key, OAuth client, bucket, topic, package name, bundle id, host or brand of any former merchant. Where Firebase is unconfigured the app starts in an explicit unconfigured state and Firebase-dependent flows are guarded; a production merchant build with missing or inconsistent Firebase configuration fails validation and never falls back to another project. No Firebase package or feature (messaging, auth, OTP, notifications) is removed.
- **Everything merchant-specific is configuration.** One versioned merchant manifest is the single source of truth. A deterministic generator in this repository applies it to a copy of the master template (Flutter, Android and iOS files, assets, native Firebase files, build defines), validates consistency and produces a versioned export. The merchant never edits Flutter source. Build-time values (ids, icons, native Firebase files, signing configuration) need regeneration or a rebuild; runtime values (content, features, published branding, home sections) can be synchronised through APIs when they exist. Private material (signing secrets, backend secrets, Firebase Admin credentials) is never part of a downloadable export.
- **Publishing.** Each merchant owns and publishes their application; Store Syria generates, and may optionally build, but does not publish on their behalf (D-020 unchanged).
Consequences: old Firebase files and the legacy defaults in `lib/firebase_options.dart`, `FirebaseBuildDefines`, `firebase.json`, the native Firebase files and the Gradle/Xcode references are removed after every reference and affected feature is mapped (evidence preserved in the documents as masked values and hashes, never as live identifiers); the legacy identity remains in git history (public, OI-042). Open: the exact Store Syria data model and endpoints are a later contract; the generator consumes a manifest document whatever produces it.


## D-024 — The template has a synthetic identity; a hashed denylist guards against a former merchant (engineering decision under D-023; owner may overrule)
**Status matrix** - Owner decision: D-023 required "no legacy merchant identity"; this records how. Code: implemented (`lib/core/config/template_identity.dart`, `lib/core/security/legacy_identity_scan.dart`, `tool/scan_legacy_identity.dart`, `tool/merchant_generator/legacy_identity_denylist.json`). Tests: passed (`test/core/security`, `test/generator`, CI step "Legacy identity scan").
- The reusable core's defaults are synthetic and inert: `White Label App`, `com.example.whitelabel`, `whitelabelapp`, `https://api.template.invalid` (the `.invalid` TLD never resolves). Every release gate refuses them (`template_identity_in_release`), so a store build can never go out as the template.
- Former-merchant identifiers are kept only as **SHA-256 hashes with a four-character mask** (normalised: trimmed, lower-cased, single spaces). A tokenising scanner (words, path and URL parts, dotted-label runs, the numeric/hex parts of dashed ids, two- to four-word shingles) finds them in text, file names and binaries. Findings print the entry id, file and line, never the value. The list is **never exported**.
- Documents refer to such values as `[legacy:<entry id>]`; the plain values exist only in git history (public, not rewritten) and in the owner's private archive.
- The six secret-scan findings already present in the public history (the former project's client keys, one fake key in a test) are recorded redacted in `.gitleaks-baseline.json` so `tool/scan_secrets.sh` stays usable while anything new still fails. The baseline's fingerprints contain commit SHAs: after an *authorised* history rewrite (rebase, rebase-merge) regenerate it (command in `tool/scan_secrets.sh`); a merge or squash merge keeps it valid. **Recommendation to the owner:** restrict or rotate those client keys in the former project's console, because history cannot be unpublished.
- OBSOLETE_WITH_EVIDENCE removals made under this decision (zero references checked in lib, test, pubspec, native code, tools and CI): `firebase.json`, `android/app/google-services.json`, `ios/GoogleService-Info.plist` and `ios/Runner/GoogleService-Info.plist` (their consumers are now conditional/generated), `flutter_launcher_icons.yaml` and the `package_rename`/`flutter_launcher_icons` blocks of `pubspec.yaml` (a second producer of identity and icons), the 34 orphan app-icon files, the unreferenced splash/brand/onboarding art and the converted-video animation carrying a third-party brand, 508 unreferenced catalogue keys per language file, and the Firebase client-key allowlist in `.gitleaks.toml`.

## D-025 — One versioned manifest, one deterministic generator, an allow-list export (engineering decision under D-023; owner may overrule)
**Status matrix** - Owner decision: D-023 required it; this records the design. Design: `docs/architecture/MERCHANT-MANIFEST.md`, `SOURCE-GENERATION-AND-EXPORT.md`, `TEMPLATE-CONTRACT.md`. Code: implemented (`tool/merchant_generator/`, `tool/generate_merchant_source.dart`, `tool/verify_merchant_export.dart`). Tests: passed on Linux (about 700 tests under `test/generator`, `test/native`, mutation-checked). **Not built on Android or iOS** (no SDK, no macOS).
- The manifest (schema 1) is strict: unknown keys, secrets by name or by value, template identity and inconsistent Firebase files or ids are errors reported all at once. Asset slots for the logo, white logo, launch mark (an inert SVG), launcher, notification icon, iOS icon set and both splashes are **required**, so an export never keeps neutral art in a visible place.
- Export is an **allow-list** (`template.json`) with an independent `never_export` barrier; the generator works on an in-memory copy, never writes on failure, refuses output inside the template, and records the tree hash (identity of an export), manifest hash and file lists in `merchant-export.json`. The ZIP is deterministic; archive bytes can vary with zlib, the tree hash cannot.
- Output checks run before a tree is returned: forbidden files, the hashed denylist over file names and contents, template placeholder identity in the platform files.
- Images are validated (real PNG, checksums, exact size, alpha rule, size cap) and copied **unchanged**; resizing belongs to the producer.
- `ios/ExportOptions.plist` is generated from the publishing identity (identifiers only); signing material is never generated or exported.
- Meta SDK switches are manifest fields with privacy defaults (auto-init on because login needs it; event logging and advertiser id off); iOS and Android follow the same values. iOS tracking purpose text is a manifest field.

## D-026 — Native templates are data-driven; cleartext off; unconfigured is inert (engineering decision under D-023; owner may overrule)
**Status matrix** - Owner decision: D-023. Code: implemented; **text-verified only** except the two Gradle blocks, which run in a toy Gradle project (`tool/test_release_signing_guard.sh` 33/33, `tool/test_merchant_properties_block.sh` 37/37). Device/SDK verification: **pending**.
- Android: `android/merchant.properties` + a `merchant-config` block (outside the byte-stable signing guard) set `applicationId` and manifest placeholders; blank or missing keys mean the template value; the application id is validated by the Gradle block with the same rule as the manifest. Namespace/Kotlin package are the fixed `app.whitelabel.core`. The google-services plugin is applied only if the merchant's file exists. Three marker pairs hold permissions, deep links and the URL scheme. Cleartext is **off** in the main network-security config; a debug-only source set allows loopback names. Debug installs are `com.example.whitelabel`.
- iOS: `Template.xcconfig` (neutral defaults and code-signing constants) under a generated `Merchant.xcconfig`; the project and plists carry `$(VAR)` only; Google/Facebook/tracking keys, Sign in with Apple and associated domains are **inserted** by the generator only when the merchant has them (an empty `$(VAR)` would expand to an empty string, not to "absent"); App Transport Security is on; Firebase is configured natively only if the plist is in the bundle (a build phase copies it); Maps gets an inert key when none is set; deployment target 15.0.
- **Not decided here:** Swift Package Manager (Flutter 3.47 integrates it on the first macOS build; the fallback is documented in `TEMPLATE-CONTRACT.md`), iOS purpose strings for camera/photos/location (generic English; not configurable yet), adaptive Android icons, R8 rules.

## D-027 — Security evidence leaves the public tree (engineering decision under D-023; owner may overrule)
**Status matrix** - Owner decision: D-023 (repositories stay public; detailed unresolved security evidence is not published). Code: n/a. Documents: executed in Phase 2 (P2-9). Verification: independent reviewer per document group.
- The documents that `REPOSITORY-VISIBILITY.md` classed as Restricted were archived byte for byte (SHA-256 manifest included) and **handed to the owner out of band**; the public copies were reduced to IDs, coarse area, severity and status, with the one-sentence control for fixed items. Git history is not rewritten, so earlier versions remain visible in it; the owner can decide on GitHub support requests or branch replacement separately.
- Rule for the future (also in `.claude/rules/security.md`): a document that needs weakness mechanics to be useful is not written here.
- Defects of the Store Syria backend are tracked as `GAP-nnn` rows (class, priority, status) and the mechanics go to the owner, not to `BACKEND-GAP-REGISTER.md`.

## D-028 — Release gates refuse a former merchant's identity (engineering decision under D-023; owner may overrule)
**Status matrix** - Code: implemented (`checkMerchantBuild(legacyDenylist:)`, `tool/validate_build_config.dart --denylist`). Tests: passed, mutation-checked. CI: legacy-identity scan and secret-scan jobs added.
- A define, Firebase file or publishing identity that carries a denylisted identifier fails the build with `legacy_identity_present` (entry id only). A message from another check that quoted such a value is withheld, so no log echoes it. Without a denylist next to the tool (a generated export) the check is announced as skipped; the generator has already scanned the export.

## D-029 — Capabilities that need a store account or legal text are build-time opt-ins (engineering decision under D-023; owner may overrule)
**Status matrix** - Code: implemented (`lib/core/config/capability_gates.dart`, build defines `APPLE_SIGN_IN_ENABLED`, `ATT_REQUEST_ENABLED`, `META_TRACKING_ENABLED`, `LAUNCH_BACKGROUND`; derivation in `tool/merchant_generator/build_plan.dart`). Tests: passed (`test/core/config/`, `test/features/auth/`, `test/generator/build_plan_test.dart`).
- The shop's own backend flags can only **narrow** what the build allows. Sign in with Apple needs the define, the backend flag and iOS; Google needs a server client id in the build and the backend flag; the App Tracking Transparency prompt and Meta event logging happen only when the build opted in. All default off.
- The generator derives the defines from the manifest: `sign_in.apple.enabled`; a non-empty `ios.tracking_usage_description`; Facebook with `auto_log_app_events`; `branding.launch_background`. Google or Facebook sign-in without Apple draws the warning `apple_sign_in_recommended` (it cannot be an error: another equivalent option may exist).
- The launch colour is one value in three places (Android `colors.xml`, the iOS storyboard colour rewritten by the generator, the `LAUNCH_BACKGROUND` define for the first Flutter frame); the template default is `#1A237E`.

## D-030 — The generator trusts neither the template checkout nor the merchant's inputs (engineering decision under D-023; owner may overrule)
**Status matrix** - Code: implemented (`tool/merchant_generator/file_tree.dart`, `template_descriptor.dart`, `forbidden_files.dart`, `export_verifier.dart`, `cli.dart`). Tests: passed, mutation-checked.
- Template reading: tracked files only in a git work tree, names and modes from `git ls-files -s` (a tracked link or submodule that would be exported is refused; the executable bit is git's, not the checkout's), LF text, build output excluded; an unpacked archive has no git, so the descriptor excludes machine output and the output check refuses key material, environment files, credentials, foreign Firebase client files, archives and any file whose content is a PEM private key.
- Inputs: manifest strings that reach XML or plist files must not carry control characters or `$(`/`${`; reserved URL schemes, over-large build numbers, empty or duplicate hosts, number-like channel ids and deep nesting are refused; the asset bundle is read with a size cap and without name rewriting; images are checked structurally (PNG overflow-safe, colour-key alpha; the launch mark is an inert SVG).
- Outputs: output paths are resolved segment by segment before the "outside the template" check; the report is written after the outputs and says so when they could not be written; messages that would echo a denylisted name are withheld.
- The export verifier proves consistency with the metadata inside the export; only `--expect-tree-sha256` (the hash the platform recorded when it made the export) proves the tree is unchanged since generation. That limit is stated in `SOURCE-GENERATION-AND-EXPORT.md`.

## D-031 — The chrome palette is derived from the merchant's two brand colours; state colours are shared
**Date:** 2026-10-27 · **Status:** adopted · **Context:** P3-2, OI-057.

The template may not carry a brand palette (D-023), but the app needs some twenty colours (text, surfaces, night surfaces, hairlines, gradients, label colours) and a merchant's manifest should not have to name them all. **Decision:** the merchant configures a primary colour and optionally a secondary one; everything else is derived by a pure function (`lib/core/config/merchant_palette.dart`), with the WCAG ratio each role needs solved against the surface it sits on, so a very light, very dark or grey brand still gives a usable app. Colours that mean a **state** rather than a brand — success, danger, warning, info, shadows, rating stars — are shared by every merchant (`lib/theme/functional_colors.dart`). A build with no merchant document uses the template's own launch colour.

**Consequences:** two merchants cannot share an identity colour (tested); a colour pair published at runtime by the shop configuration overrides the palette for that theme only (it did nothing at all before); `lib/theme` may contain no colour literal, which a test enforces; the three former brand accents are gone from the reusable code.

## D-032 — A feature entry needs both the shop flag and the merchant capability
**Date:** 2026-10-27 · **Status:** adopted · **Context:** P3-1, feature-preservation rule.

Two independent switches now decide whether an account feature is offered: the backend's own flag (what the app has always read) and the merchant's capability in its runtime document. **Decision:** both must be on (`MoreEntryRules`); a merchant that did not buy the wallet shows no wallet entry, while the wallet screens, routes, repositories and tests stay in the code. A build with no merchant document behaves exactly as before, because every capability defaults to enabled.


## D-033 — The shopper's theme choice outranks the merchant's, and `system` means the device
**Date:** 2026-10-28 · **Status:** adopted · **Context:** BR-4, BR-12.

The theme preference was a single bool, so `branding.theme_mode` had only two reachable meanings and `system` silently meant light. **Decision:** the preference is a tri-state `ThemeMode` persisted as a word; precedence is **the shopper's stored choice, then the merchant's `branding.theme_mode`, then light**. `system` follows the device, which the widget layer reports to the controller because the controller cannot see the platform. A merchant can therefore choose where its app starts but cannot override a shopper who has chosen.

**Consequences:** the legacy bool is migrated once, so a shopper who had chosen dark keeps dark, and the bool is kept in step for the code that still reads it; a document **without** a `theme_mode` field keeps the historical light start (`BrandingTokens.themeModeConfigured` is what distinguishes "absent" from "`system`"), so no existing build changes its look; `MaterialApp` is handed `materialThemeMode`, which passes `system` through and resolves an explicit choice to `ThemeMode.light`, because the chosen `ThemeData` already sits in the `theme` slot owned by `animated_theme_switcher` — handing `ThemeMode.dark` as well would apply the dark palette twice and break the ripple animation.

## D-034 — A merchant selects a bundled type family; its own font file is build-time work
**Date:** 2026-10-28 · **Status:** adopted · **Context:** BR-11.

A font is an asset compiled into the app, so a runtime token cannot introduce one. **Decision:** `branding.font_family` **selects** among the families `pubspec.yaml` declares (`MerchantTypography.bundledFamilies`); a family outside that set keeps the template's and is reported (`branding_font_unsupported`), and the **generator refuses** such a manifest outright (`runtime_font_unsupported`) rather than exporting a build that would fall back to the platform font and look like a defect. Shipping a merchant's own font file stays build-time work for the generator (a new asset plus a `pubspec.yaml` entry) and is not promised by the runtime document.

**Consequences:** the two themes name no family (a test enforces it) and read `MerchantTypography.family`; adding a family to `pubspec.yaml` is what makes it selectable, and a test pins the two lists to each other so they cannot drift; the selection is installed once at startup like the palette, because a build serves one merchant.

## D-035 — A merchant that supplies no adaptive icon gets none, not the template's
**Date:** 2026-10-28 · **Status:** adopted · **Context:** P3-6.

Android 8.0 masks a legacy launcher bitmap into the launcher's shape, so the template needs a real adaptive icon — and the moment the template has one, an export that keeps it without replacing its layers would draw the **template's** neutral mark on the merchant's home screen, on nearly every device in use. **Decision:** `adaptive_icon_android` is an **optional** slot; a merchant that supplies its transparent foregrounds gets them plus its own background colour (`branding.adaptive_icon_background`, defaulting to the merchant's launch background), and a merchant that supplies none has `mipmap-anydpi-v26/*` **and** the unused template foregrounds **removed** from its export, so Android falls back to that merchant's own legacy bitmaps.

**Consequences:** the removal is listed in `removed_files`, which the export verifier checks, so it cannot happen silently; the slot requires an alpha channel, because an opaque foreground would draw a filled square over the background layer; synthetic merchant A supplies the layers and merchant B deliberately does not, so both paths have a committed fixture; and there is **no `<monochrome>` layer** — Android 13 tints that layer by alpha alone, which would turn a merchant logo that relies on colour into a flat silhouette, and themed icons are cosmetic where a wrong silhouette is a visible branding defect.

**Correction, 2026-10-28 (Session 7): the removal was incomplete and no test could see it.** The template's manifest declares `android:roundIcon="@mipmap/ic_launcher_round"`, and `ic_launcher_round` exists **only** as `mipmap-anydpi-v26/ic_launcher_round.xml` — there is no round *legacy* bitmap at any density. So removing the adaptive icon left the manifest pointing at a resource the export no longer contained, and `aapt2` refused the merchant's whole build:

> `error: resource mipmap/ic_launcher_round (aka com.bravo.mart:mipmap/ic_launcher_round) not found`

Every merchant that supplied no adaptive layers therefore received an export that **could not be built**, and nothing short of actually building the second merchant could reveal it: the Dart tests checked the removal, the `removed_files` list and the references *inside* the anydpi XMLs, but not the manifest's own references after removal. The generator now drops the `android:roundIcon` attribute in the same branch — which is also what this decision wants, since Android then uses `android:icon`, the merchant's own legacy bitmap set — and the new test walks **every** `@mipmap`/`@drawable` the exported manifest names and fails if the export does not provide it. The template keeps its round icon; only an export without adaptive layers loses the attribute.

## D-036 — Release shrinking is configured, and off until a device has run a shrunk binary
**Date:** 2026-10-28 · **Status:** adopted · **Context:** OI-029.

The release variant had no shrinking at all: no `isMinifyEnabled`, no resource shrinking, no keep rules. **Decision:** it is configured, behind `-PenableShrinking=true` / `ENABLE_SHRINKING=true`, and **off by default**. R8 renames and removes code, and what breaks is a runtime failure in a release binary — a plugin whose Java the native side reaches by name, a class a library deserialises reflectively. Nothing in this project has ever run on a device or an emulator, so a shrunk default would ship every merchant a binary whose behaviour nobody has observed.

**Measured on 2026-10-28, which settles the cost side:** a shrunk release APK of a generated merchant is **4,120 bytes larger** than the unshrunk one (47,290,139 against 47,286,019; dex 9,247,024 against 9,242,440), even though R8 really ran — 642,118 renamed members, 31,307 removed entries — and emitted **no warnings at all**. The artefact is dominated by the Flutter engine, the AOT snapshot and the assets, which R8 never touches. So the size argument for turning it on is nil and the runtime risk is real; the default stays off on evidence, not caution.

**Consequences:** the shrunk build can be measured and compared here, and the default flips **in the same change that records a device smoke test**; the keep rules follow their own rule — a library gets an app-level rule only when it ships no consumer rules, verified against the resolved release classpath, which is why gson, Firebase, Facebook and awesome_notifications appear nowhere in `proguard-rules.pro` and PdfiumAndroid does; and a test pins both the switch's default and the justification of every rule.

## D-037 — The Android toolchain upgrade target, and why it waits
**Date:** 2026-10-28 · **Status:** adopted (plan) · **Context:** OI-061.

Flutter 3.47.7's own version checker sets its **error** floors at AGP 8.11.1 and KGP 2.2.20 — exactly the versions this project uses — so the usual framing ("we are behind, there are warnings") understates it: there is no headroom, and the next Flutter that promotes its warn floors breaks the build outright. **Decision:** the target is **Gradle 9.3.1 + AGP 9.1.0 + Kotlin 2.4.0**, which is the only triple all three vendors state as mutually compatible and is Flutter 3.47.7's own template; the obvious-looking "Gradle 9.1 + AGP 9.0 + Kotlin 2.3" is **not** supported, because Kotlin documents KGP 2.3.x against AGP only up to 9.0.0, below Flutter's 9.0.1 floor. **It waits**, in this order: first remove the `com.android.build.gradle.BaseExtension` cast from `android/settings.gradle.kts` (AGP 9 documents it as a `ClassCastException` under the new DSL) and re-verify the current build; then raise all three versions in one commit with the wrapper's SHA-256 updated in both places; keep `android.newDsl=false`; then the full suite, both debug APKs, a signed release APK and the three signing-guard cases.

**Consequences:** the warnings stay for now, which is the cheaper of the two risks — breaking a working, verified Android build to silence them is the expensive one; `android.newDsl=false` and `enableJetifier` stay until something proves they can go, and AGP 10 removes the first of those opt-outs, which sets the real deadline.

### Outcome of the attempt, 2026-10-28 (same day): step one done, step two reverted, one blocker named

**Step one is done and kept** (`75929f6`): the `BaseExtension` cast is gone. Each module's Java 21 level is now forced through the **public** DSL (`com.android.build.api.dsl.ApplicationExtension` / `LibraryExtension` / `CompileOptions`), which both the old and the new DSL implement. Verified on the *current* toolchain, not only by reading: a real debug APK was built (`c17b17c1…`) and `:firebase_core:properties` reported `sourceCompatibility: 21` through the new path. Guarded by `test/native/agp9_readiness_test.dart` (4).

**Step two was attempted and reverted the same day.** Gradle 9.3.1 + AGP 9.1.0 + KGP 2.4.0 were put in place and the build was run. What worked: Gradle 9.3.1 downloaded and its checksum verified two ways (`17f27786…`, from `…/gradle-9.3.1-all.zip.sha256` cross-checked against the versions API); every plugin marker resolved once `gradlePluginPortal()` was put ahead of `mavenCentral()`; Flutter's own Gradle plugin compiled under KGP 2.4.0; and **more than forty plugin projects configured under AGP 9.1.0**.

What stopped it, exactly once, in a dependency:

> `flutter_inappwebview_android-1.1.3/android/build.gradle` line 44 calls `getDefaultProguardFile('proguard-android.txt')`, and AGP 9 removed that file — "no longer supported since it includes `-dontoptimize`".

Measured, not assumed: that is **1 of the 53 plugin `android/build.gradle` files** in the pub cache, and **no** plugin reaches into `com.android.build.gradle.*` at all. 1.1.3 is the current **stable** release of that package (2024-10-02); the fix exists upstream only in `1.2.0-beta.3`, which uses `proguard-android-optimize.txt`. Shipping a pre-release of the WebView stack in a commercial app is not a trade this project makes, and patching the pub cache is not a reproducible build.

**Decision (unchanged target, new trigger):** stay on the verified baseline — Gradle 8.14.3 (`ed1a8d68…`), AGP 8.11.1, KGP 2.2.20 — and retry when `flutter_inappwebview_android` **1.2.0 is stable**, or sooner if Flutter promotes its warn floors and forces the issue. A working, verified Android build is worth more than removing warnings. The evidence above is written into `android/settings.gradle.kts` and `android/gradle/wrapper/gradle-wrapper.properties` so the next attempt starts from it.

**Kept from the attempt:** `gradlePluginPortal()` now precedes `mavenCentral()` in `pluginManagement.repositories`. That is right on the merits (the block resolves plugin *markers*, whose canonical home is the portal) and it is what made marker resolution survive this container's rate limiting.

**One environment fact worth recording for CI:** `repo.maven.apache.org` answers **429** to this container after about six sequential requests, and the Plugin Portal proxies Maven Central, so a cold resolution of a new toolchain cannot complete here at all. The AGP 9 attempt only got as far as it did through a **local, uncommitted** init script that put the Google Cloud Storage mirror of Maven Central first (200 on 8 of 8 probes). No mirror was added to the committed build files: the declared supply chain stays canonical, and a hosted runner does not have this problem.

## D-038 — A merchant's export is generated from tracked files only, and an untracked one is a refusal
**Date:** 2026-10-28 · **Status:** adopted and implemented (`0cc766f`) · **Context:** the generator, Session 8.

The generator reads the template through `git ls-files`, which is the right source: it gives a defined, reproducible set and keeps build output, caches and local scratch files out of a merchant's package. The consequence had been left as a warning — a file that exists on disk but is **untracked** was simply absent from the export, and the merchant's build then failed at compile time on a missing import, far from the cause. That happened here: a signed release build stopped with `No such file or directory` on a file the session had just written and not yet staged.

**Decision:** the template descriptor now distinguishes modified or deleted exported files (which stay a `template_dirty` **warning**, because the export still contains them, in their committed form) from **untracked** ones, which become a `template_untracked` **error** that stops generation and names the files. Staging is enough to clear it; committing is not required.

**Consequences:** generation is fail-closed where it used to be silently incomplete, which is what a platform operator needs — an export that is missing a file is worse than an export that was not produced. A session working on the template must `git add` (or commit) before generating, which is now the first trap in `SESSION-HANDOFF.md`. 2 tests cover both directions.

## D-039 — The platform PDF renderer enters as a third engine; the default does not move without a device and the owner
**Date:** 2026-10-28 · **Status:** adopted · **Context:** LIC-3, OI-047, D-021.

`pdfx` 2.11.0 is in the tree, pinned exactly, selected only by `PDF_PREVIEW_ENGINE=platform`. It is the one candidate that ends the third-party-native-binary chain (it renders with `android.graphics.pdf.PdfRenderer` and `CGPDFDocument`, ships no binary, and needs no licence exception), and that was **measured**, not inferred: two real APKs with an identical native-library list, `pubspec.lock` matching `pdfium` zero times, and the licence inventory unchanged at 13 exceptions.

**Decision:** the production default stays `syncfusion`, and neither Syncfusion nor `flutter_pdfview` is removed, until (a) a device comparison of all three engines has actually run — Arabic/RTL, multipage, zoom, scanned and downloaded documents, authenticated files, error handling (`DEVICE-SMOKE-TEST.md` check 11) — and (b) the owner has accepted the functional trade-off, which is measured and real: a password-protected document fails to open on **both** Android and iOS, because the Dart API forwards the password and both native implementations drop it, and there is no text selection.

**Consequences:** three engines are maintained behind one abstraction for now, at the cost of ~180 KB of Dart in a build that selects the new one. No licence clearance is claimed for anything, and the compliance question OI-047 raises stays open until the owner chooses between ending the binary chain and funding notice work on a binary whose provenance cannot be established.

## D-040 — The short iOS bundle name is the merchant's, and the Xcode target keeps its own name
**Date:** 2026-10-28 · **Status:** adopted and implemented (`32320eb`) · **Context:** D-023, the iOS review of Session 9.

`CFBundleName` was `$(PRODUCT_NAME)`, and `project.pbxproj` sets `PRODUCT_NAME = "$(TARGET_NAME)"` in all three configurations, so every merchant's bundle carried the template's own Xcode target name, `Runner`. The home-screen name was always right (`CFBundleDisplayName`), but `CFBundleName` is what some system surfaces fall back to, and a merchant's app carrying the template's identity is exactly what D-023 forbids.

**Decision:** `CFBundleName` is `$(APP_DISPLAY_NAME)` — the value the merchant already supplies, capped at 30 characters by the manifest. The **product and executable names stay `Runner`**: renaming the Xcode target is churn that no merchant needs, it would ripple through the project file, the scheme and the build phases, and nothing a user sees reads it.

**Consequences:** Apple's guidance suggests ≤ 15 characters for `CFBundleName`, so a long display name may be truncated in Settings; that is better than naming the template. No build-level effect, since `PRODUCT_NAME` is unchanged. Pinned by `test/native/ios_template_test.dart`.

## D-041 — The verified Android toolchain stays, including the patch release
**Date:** 2026-10-28 · **Status:** adopted · **Context:** OI-061, D-037, Session 9's re-check.

Three facts, read from the vendors on 2026-10-28: `flutter_inappwebview_android` still has **no stable release above 1.1.3**, so D-037's retry trigger has not fired; the newest stable AGP is **9.4.1**, whose release notes document a **Gradle ≥ 9.6.0** minimum, so the triple recorded in OI-061 (Gradle 9.3.1 / AGP 9.1.0 / KGP 2.4.0) is already behind the vendors; and **Gradle 8.14.6** exists on the same 8.14 line this project pins at 8.14.3.

**Decision:** change nothing — not the AGP line, and not the Gradle patch. A wrapper bump is small but is still a toolchain change that would need the checksum updated in two places and a full Android re-verification (two builds plus the signing matrix) to be worth claiming, and this container has 2.6 GB of free disk and cannot resolve a cold toolchain at all. The baseline that produced two verified signed releases is worth more than a patch number.

**Consequences:** the warnings stay; OI-061 stays open with a retry trigger that is now two-part — `flutter_inappwebview_android` 1.2.0 **stable**, and a target triple re-derived against the vendors on the day of the attempt, not the one recorded in 2026.

## D-042 — An export says whether it is a test or a delivery, and names the record behind it
**Date:** 2026-10-28 · **Status:** adopted and implemented (`c47d9de`) · **Context:** Session 10, the commercial-delivery policy.

A developer's export and a merchant's package were byte-identical artefacts produced by the same command. Nothing in either said which it was, so the only thing separating a test tree from a delivery was the intention of whoever copied it.

**Decision:** the generator takes `--delivery internal|commercial`, defaulting to **internal**, and a commercial export must name the authorization record the supplier holds (`--authorization <file>`). The export carries the channel, and for a commercial one the record's base name, size and SHA-256 — never its contents. Both `merchant-export.json` and `BUILD-INSTRUCTIONS.md` state, in those words, that the generator **does not verify** the record, its contents or its legal effect.

**Why it is worded that way.** A flag cannot establish a right, and a document that read like a clearance would be worse than none: it would invite exactly the mistake it pretends to prevent. What the guard can honestly do is make an assertion checkable later — a reader asks for the named record — and make an internal artefact announce itself in its own first line.

**Consequences:** the default keeps every existing run, test and CI job unchanged. An internal and a commercial export of the same merchant have different tree hashes, because the channel is part of the generated files; that is intended, since they are different artefacts. Five fail-closed refusal codes exist and write nothing. This decision records a process; it does not answer the licence question, which is measured in `docs/legal/SOURCE-PROVENANCE-MATRIX.md` and asked in `LICENSOR-CONFIRMATION-REQUEST.md`.

## D-043 — The adaptive launcher icon is decided by the merchant's artwork, and needs both halves
**Date:** 2026-10-28 · **Status:** adopted and implemented (`33e90e7`) · **Context:** Session 11, generator integrity.

An adaptive launcher icon is two things: a transparent foreground and a background colour. The manifest carries them in two independent fields — `branding.assets.adaptive_icon_android`, which is optional on purpose, and `branding.adaptive_icon_background`, which falls back to `branding.launch_background` — and the generator decided whether to keep or remove the whole icon from the **colour** alone. The two could therefore disagree, in both directions, and a platform form that asks for the colour before the artwork upload produces the first disagreement by itself: the keep branch ran with no merchant foreground to write, so the export kept the **template's** own launcher mark and every launcher since Android 8 drew it over the merchant's colour. That is the outcome D-035 exists to prevent, and `verifyGeneratedTree` cannot catch it, because it compares text needles and a PNG is not one.

**Decision:** the keep/remove branch follows the **artwork** — whether `branding.assets.adaptive_icon_android` is present — and manifest validation refuses the two disagreements rather than resolving them silently:

* `adaptive_icon_background_without_slot` (**warning**): a colour was set and no adaptive foreground supplied, so the colour reaches nothing. The export is produced without an adaptive icon, and Android falls back to the merchant's own legacy bitmaps, which the required `launcher_icon_android` slot always provides.
* `adaptive_icon_background_missing` (**error**): an adaptive foreground was supplied and no colour is available from either field. Nothing is written. The alternative — picking a colour for the merchant — is a brand decision this project will not make, and the previous behaviour was worse than both: it deleted the adaptive XMLs and then let the asset transform write the merchant's five foregrounds back, leaving orphan files and discarding the artwork they uploaded.

**Consequences for a platform.** A merchant settings form must collect the adaptive foreground and a background colour **together**, or neither. A manifest that passed before and set only the colour now produces a warning and an export without an adaptive icon — which is what it always should have produced. No existing synthetic merchant changed: both set `launch_background` and supply the slot.

## D-044 — The Health Tools module is retired from the white-label core
**Date:** 2026-10-28 · **Status:** adopted, implementation in progress this session · **Context:** owner product decision, Session 13. Supersedes the preservation rule for this one module and the activation plan in OI-067.

The pharmacy "health" vertical — medication reminders, the pregnancy tracker, the cycle/sleep/water trackers, the BMI and body-measurement calculators, the health dashboards and the local stores behind them — was inherited with the 6Valley-derived application and kept under `.claude/rules/feature-preservation.md`, pending a `FeatureCapabilities` gate. The owner has decided the module is **not part of the Store Syria white-label product**. It is not a backend gap, not a quality problem and not a licence question: it is a product scope decision, so the usual "a missing API is never a reason to delete a feature" rule does not apply to it.

**Decision:** remove the Health Tools module from the reusable core — code, screens, routes, health-only services and storage wrappers, health-only notification channels and scheduling, health-only assets, and the dependencies no surviving feature imports. The capability key disappears from the feature surface; no merchant can enable it, and it appears in no future plan, backlog item or device smoke-test matrix.

**Scope — what is retired.** Medication tracking and reminders; period/cycle tracking; sleep and water tracking; BMI and body-measurement tracking; blood-sugar and other medical trackers; the health dashboards and their local data; health-specific notification channels and alarm scheduling; health-specific Hive and SQLite access.

**Scope — what is explicitly preserved.** Everything else, named so that no later session trims it by association: authentication and account management, the storefront, products and categories, cart and checkout, payments and orders, wallet and loyalty, coupons and promotions, order and commercial notifications, support and messaging, restock alerts, product comparison, Firebase messaging, the dynamic theme engine, languages and currencies, digital products and PDF previews. The general notification service stays functional; a dependency is removed only where no surviving feature imports it. Two name collisions are *not* this module and stay: `NotificationService` in `lib/features/notification/` (the commercial one), and the `AppHealthReporter` / `appHealthUri` / `AppFeature.appHealthReporting` family, which is application telemetry.

**Merchant configuration.** `health_tools` becomes a **retired key**, listed once in code as the single source of truth. A manifest or runtime document that *enables* it is refused with a named error; one that merely *carries* it disabled is accepted and the key ignored, so documents written before this decision still validate. Nothing re-enables it, and no new configuration surface advertises it.

**Historical data on users' devices.** Already-installed applications may hold private health records in local storage. This decision does **not** erase them: the retirement removes the code that writes and reads them, and the removal policy — what a merchant may do about residual local data, and why silent deletion is not the default — is written in `docs/architecture/HEALTH-DATA-OWNERSHIP.md` rather than executed in a migration. Deleting a person's own records without asking is a worse default than leaving an unreachable store on disk.

**Effect on OI-067.** Its storage-scoping work was delivered and verified in Session 12 and stays. Its remaining items — activating the module behind the capability gate and adding at-rest encryption for health records — are **cancelled as superseded**: there is no feature left to activate or encrypt. The shared-storage security regressions that OI-067 produced for non-health surfaces stay in the suite.

**Consequences.** The passing-test total drops, by the obsolete health tests deliberately removed; that difference is reported honestly and no dead code or test is kept to hold the previous number. Asset and dependency inventories, the licence inventory, the manifest schema and its fixtures, the Store Syria Flutter contract and the device smoke-test matrix all change in the same session. Historical records — the discovery dossiers, the feature matrix, earlier decisions and changelog entries — are **not** rewritten: they remain the history of a module that existed, now marked retired. Git history is not rewritten.
