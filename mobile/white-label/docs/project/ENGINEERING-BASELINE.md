# Engineering baseline

**The one document that says what is verified and what is not.** Where any
other file in this repository disagrees with this one about readiness, this
one is right and the other is stale — say so and fix it. It is not a release
note and not a plan: everything here is a fact with a check behind it, or it
is marked as not verified.

| | |
|---|---|
| **Commit** | `c4d7d16` on `claude/nice-babbage-5zey5s` — the last commit that changes code, and the one every gate below was run at (343 commits ahead of the baseline `9b4206c`; `main` untouched). The documentation commits after it change no code, and this table is not re-measured for them. The previous version of this row named `e47af80`, a commit from session 11, which was wrong by two sessions. |
| **Measured** | 2026-10-28, session 13, in the cloud container |
| **Draft PR** | https://github.com/fullstackfull/app-unlock/pull/1 — **draft, never merged** |

## Status words used here

| Word | What it means |
|---|---|
| **VERIFIED LOCALLY** | A command was run in this container and passed. The command is named. |
| **VERIFIED WITH A REAL ANDROID BUILD** | A real APK was produced by Gradle on this machine. |
| **IMPLEMENTED BUT NOT DEVICE VERIFIED** | The code and its tests exist and pass; no phone has run it. |
| **BLOCKED ON OWNER** | Needs a decision or an account action nobody here can take. |
| **BLOCKED ON EXTERNAL ENVIRONMENT** | Needs hardware or a service this container does not have. |
| **DEFERRED TO BACKEND INTEGRATION** | Waits on Store Syria, which is not integrated. |

Nothing in this document says "production ready". Required verification is
missing — iOS entirely, every device check, and the commercial licence
confirmation — so this is **an engineering baseline, not a release
candidate**.

## 1. Toolchain

| Thing | Value | Status |
|---|---|---|
| Flutter / Dart | **3.47.7 stable / 3.13.5** | VERIFIED LOCALLY (`flutter --version`; `tool/setup_dev_env.sh` pins it, the cloud SessionStart hook installs it) |
| Lockfile | `flutter pub get --enforce-lockfile` resolves with no change | VERIFIED LOCALLY |
| Gradle | **8.14.3** (`android/gradle/wrapper/gradle-wrapper.properties`) | VERIFIED WITH A REAL ANDROID BUILD |
| Android Gradle Plugin | **8.11.1** (`android/settings.gradle.kts`) | VERIFIED WITH A REAL ANDROID BUILD |
| Kotlin Gradle Plugin | **2.2.20** | VERIFIED WITH A REAL ANDROID BUILD |
| JDK | **21** | VERIFIED WITH A REAL ANDROID BUILD |
| compileSdk / targetSdk | 36 / 36 | VERIFIED WITH A REAL ANDROID BUILD |
| Xcode / macOS | — | BLOCKED ON EXTERNAL ENVIRONMENT (no macOS in this container) |

**New at this commit, from the build itself:** Flutter now prints two
deprecation notices against this pinned baseline — one about the AGP version
and one saying *"Flutter support for your project's Kotlin version (2.2.20)
will soon be dropped. Please upgrade your Kotlin version to a version of at
least 2.3.20 soon."* The build succeeds; the check was **not** bypassed
(`--android-skip-build-dependency-validation` was not used). This does not
change the decision — the blocker is still upstream — but it puts a clock on
it, and belongs with OI-061. (Only the Kotlin notice's text was captured: my
own log tail truncated the AGP one's wording.)

The next vendor-supported step (Gradle 9.3.1 / AGP 9.1.0 / KGP 2.4.0) was
attempted and reverted: `flutter_inappwebview_android` 1.1.3, still the
latest stable, calls an AGP API that AGP 9 removed — the only one of 53
plugin build files that does. **OI-061, D-037: the baseline above stands and
is not to be retried** until that plugin ships a stable fix.

## 2. The generator and what it produces

| Thing | Value |
|---|---|
| Generator version | `1.0.0` (`tool/merchant_generator/generator.dart`, stamped into every export) |
| Manifest schema | **1** (`docs/architecture/merchant-manifest.schema.json`, `"schema_version": {"const": 1}`; anything else is refused by name) |
| Runtime document schema | **1** (`build_plan.dart`; `runtime_schema_unsupported` otherwise) |
| Canonical JSON | **version 1** (`test/fixtures/parity/index.json`; deliberately **not** stamped into an export — it describes the parity corpus a second implementation must match, not a merchant's tree) |
| Export format | a source tree plus `merchant-export.json` (per-file SHA-256 and a `source_tree_sha256` over the lot), optionally a ZIP; `--delivery internal\|commercial` records what the export is for (D-042) |

### Verified this session, on disk, with the real command line

Two independent synthetic merchants, generated from `test/fixtures/manifests/`
by `tool/generate_merchant_source.dart` and checked by
`tool/verify_merchant_export.dart` **before** anything ran inside them:

| | acme | bravo |
|---|---|---|
| Files generated | 1261 | 1252 |
| Merchant-specific | 85 | 74 |
| Removed from the template (feature set) | 0 | 7 |
| `verify_merchant_export.dart` on the pristine tree | **verified: 1261 files match** | **verified: 1252 files match** |
| Validation warnings | none | one, expected: `apple_sign_in_recommended` |

And on the artifacts themselves, not only in the test suite:

| Check | Result |
|---|---|
| **Determinism** — acme generated twice into different directories | `diff -r` reports **IDENTICAL** |
| **Cross-merchant isolation** — bravo's application id anywhere in acme's tree, and the reverse | **0 files** each way (`com.acme.shop` / `com.bravo.mart`) |
| **Former-merchant and vendor identity** — `scan_legacy_identity.dart` run inside each export | **0 hard findings** (1715 files scanned, 321 soft) in both |
| **Forbidden files** — `*.jks`, `*.p12`, `*.keystore`, `key.properties`, `.env` | **none present** in either export |
| **Delivery metadata** | `{"channel": "internal", "note": "… Not a commercial delivery."}`, and no `authorization` block, which is correct for an internal export (D-042) |
| **Hashes** | `source_tree_sha256` present over the whole tree; the template's own `tree_sha256` and the generator version `1.0.0` are stamped in |
| **Size** | 30 MB per export |

Status: **VERIFIED LOCALLY** — generated, verified pristine, and only then
inspected. Nothing was built inside either export this session: the Android
builds in §3 are from earlier sessions and the native inputs have not changed
since. The verifier's failure modes (a tampered file, a missing file, an
extra file) are covered by `test/generator/export_verifier_test.dart`.

## 3. Artifacts actually built

| Artifact | Status |
|---|---|
| Template debug APK | VERIFIED WITH A REAL ANDROID BUILD, **last built in session 12 at `b955a87`** and **not re-run in session 13**: the merchant export build below covers the same Dart, assets and Android manifest, and a second 7-minute build would have added nothing but disk pressure. Session 12's measurement: `assembleDebug` 345 s, first attempt, exit 0, `app-debug.apk` 160,583,579 bytes. `aapt2 dump badging`: `com.example.whitelabel`, versionName 1.0.0, minSdk 24, targetSdk 36, compileSdk 36 — the neutral template identity, from `white_label/dev.json`. Run because 4790 lines of Dart that every export carries changed this session, even though no native, dependency, asset or generator input did |
| Generated merchant debug APK | VERIFIED WITH A REAL ANDROID BUILD — **re-run at this commit** (session 13): the acme export's own tree, `flutter build apk --debug`, **444.9 s, first attempt, exit 0**, `app-debug.apk` **134,907,806 bytes**. `aapt2 dump badging`: `com.acme.shop`, versionCode 14, versionName 2.1.0, minSdk 24, targetSdk 36, compileSdk 36 — the merchant's identity, not the template's. Run because the retirement changed Dart, assets, dependencies and the Android manifest, all of which every export carries |
| Generated merchant **signed release** APK | VERIFIED WITH A REAL ANDROID BUILD, with a **disposable** key created outside the repository and deleted afterwards. No signing material is in the repository, in any export, or in any log. |
| App Bundle (.aab) for a store | not built here |
| Any iOS artifact | BLOCKED ON EXTERNAL ENVIRONMENT |

### Reproducibility limits — read before trusting a re-run

* **This is not a clean room.** The builds above used a warm ~11 GB Gradle
  module cache in this container. A fresh machine has to download the
  toolchain, and this network answers **429** from `repo.maven.apache.org`
  after roughly six sequential requests. Builds here therefore need
  `GRADLE_OPTS="-Dorg.gradle.parallel=false ..."` plus a retry loop, and
  `LANG=C.UTF-8` (the asset bundle has non-ASCII names and the root Gradle
  build refuses a machine that cannot read them).
* A **new** AGP or Kotlin version cannot be resolved here at all: the Plugin
  Portal proxies Maven Central too. The AGP 9 attempt needed a local,
  uncommitted mirror (`SESSION-HANDOFF.md` records it and its two traps).
* No clean-room verification has been performed, and none is claimed.
* A build needs about 2 GB of free disk; the Android SDK itself about 3.3 GB.

## 4. Tests, analyzer and scans

Run at this commit, in this container:

| Gate | Result |
|---|---|
| `flutter test --no-pub` | **3383 tests, 0 failures** (3 min 38 s). Down from 3494: 9 health test files (67 tests) and the parameterised manifest/schema cases that policed the retired `health_news_feed_url` field were deleted with the module, against 10 new tests for the retired-key contract and the session-isolation fix. Nothing was kept alive to hold a number. |
| `flutter analyze --no-pub` | **0 errors**, **70 warnings**, **145 infos** (215 issues). Down from 78/168: the retired module carried 8 warnings and 23 infos. Nothing was suppressed. |
| CI formatter check at its real exit code | passes |
| `dart run tool/scan_legacy_identity.dart` | **0 hard findings**, 321 soft |
| `./tool/scan_secrets.sh` (tree + full history) | **no leaks** |
| `python3 tool/licenses/license_inventory.py --check` | passes |
| `dart run tool/verify_merchant_export.dart` on both pristine exports | verified |

**The 70 warnings and 145 infos are inherited code and are not zero.** They
are tracked in `docs/discovery/08-TEST-BASELINE.md`. Nothing is suppressed to
make this table look cleaner: this session removed seven `avoid_print`
findings by deleting the prints, and rewrote its own code when a fix would
have added eighteen `use_build_context_synchronously` findings rather than
silencing them with `// ignore:`.

## 4a. What the Health Tools retirement changed (D-044, session 13)

An owner product decision, measured rather than estimated:

| | Before | After |
|---|---|---|
| Dart files under `lib/` for the module | 35 | 0 |
| Health test files | 9 (67 tests) | 0 |
| Tracked asset files / bytes | 373 / 20,107,442 | **312 / 6,960,052** |
| Packages in `pubspec.lock` | 357 (315 runtime) | **347 (304 runtime)** |
| Permissions declared by the template manifest | 14 | **11** |
| Uncleared asset surface (one owner document) | 341 files + 3 prose files | **281 files** |
| Analyzer warnings / infos | 78 / 168 | **70 / 145** |

Three of those lines are worth more than their numbers:

* `USE_EXACT_ALARM` and `SCHEDULE_EXACT_ALARM` are gone. Google Play restricts
  `USE_EXACT_ALARM` to alarm- and calendar-class applications, so every
  merchant built from this template was declaring a capability they would have
  had to justify at submission and did not use.
* The three authored clinical prose files (pregnancy EN/AR, first aid) left
  the tree. Their licence was **UNKNOWN** and first-aid text carries a
  correctness duty as well as a licence one; removal closes both, which no
  owner document could have done.
* **Measured in the APK, not inferred.** `aapt2 dump badging` on the merchant
  debug APK built at this commit lists **23** permissions, and
  `SCHEDULE_EXACT_ALARM`, `USE_EXACT_ALARM` and
  `BROADCAST_CLOSE_SYSTEM_DIALOGS` are **not among them** — the Play-restricted
  pair is really gone from what a merchant would upload.
  `RECEIVE_BOOT_COMPLETED` and `FOREGROUND_SERVICE` **are** still there, now
  contributed by `firebase_messaging` and `flutter_local_notifications` rather
  than by this project's manifest: removing a declaration does not remove what
  a surviving plugin declares, and saying otherwise would be false.

**Not deleted:** health records already on a device. The code that could read
them is gone, so nothing in the application touches them; the policy is
`docs/architecture/HEALTH-DATA-OWNERSHIP.md` §8, and no device in existence is
affected because nothing has shipped.

## 5. Licensing

| Item | Status |
|---|---|
| What a merchant receives, measured | 79.1% purchased code unchanged, 12.7% purchased code modified here, 6.8% first-party, 1.4% generated (`tool/provenance_census.py`, `docs/legal/SOURCE-PROVENANCE-MATRIX.md`) |
| Third-party licence inventory and in-app notices | VERIFIED LOCALLY (`docs/legal/THIRD-PARTY-LICENSES.md`, checked in CI) |
| Commercial redistribution of the purchased template | **BLOCKED ON OWNER.** The source was purchased legitimately; what is missing is the licensor's answer about redistribution in a white-label product. `docs/legal/LICENSOR-CONFIRMATION-REQUEST.md` is the four-question message to send. No legal conclusion is drawn here, and none can be drawn from file statistics. |
| Syncfusion (9 packages, still shipped) | **BLOCKED ON OWNER** (OI-065): every export ships `pubspec.lock`, so each merchant resolves them itself, and no licence key is registered anywhere. Two MIT alternatives are implemented behind `PDF_PREVIEW_ENGINE`; the default has not moved because the comparison needs a device (D-021, D-039). |
| Three Gradle-level dependency chains the pub inventory cannot see | recorded, OI-064 |
| Prebuilt PDFium inside `flutter_pdfview` | recorded, OI-047 — it links into every Android build whatever the engine define says |

## 6. What is implemented but no phone has run

Everything in this list has code and passing tests and **no device
evidence**. The checklist is `docs/project/DEVICE-SMOKE-TEST.md`.

* Firebase per merchant, push notifications, cold-start notification routing.
* Social sign-in (Google, Facebook, Apple), the blocked-account push path.
* The three PDF preview engines, and the bounded fetch added this session
  (check 11b) — OI-066.
* Release shrinking (R8) across PDFium, Firebase, Facebook, gson and
  WebView (`awesome_notifications` was in this list and is gone with D-044).
* Cleartext refusal, certificate behaviour, the signed APK installing.

## 7. Blocked, and on whom

| Item | Status | What unblocks it |
|---|---|---|
| CI on GitHub Actions (OI-060) | **BLOCKED ON OWNER** — jobs fail before any runner is allocated, re-checked this session and unchanged. The workflows themselves are valid and are not to be rewritten. | an account-level action by the repository owner (billing or Actions settings) |
| iOS, anything (OI-062) | **BLOCKED ON EXTERNAL ENVIRONMENT** | an authorised macOS machine with Xcode |
| Device pass | **BLOCKED ON EXTERNAL ENVIRONMENT** | a real Android phone (and later an iPhone) |
| Toolchain upgrade (OI-061) | **BLOCKED ON EXTERNAL ENVIRONMENT** (upstream plugin) | `flutter_inappwebview_android` shipping an AGP 9 compatible stable |
| Commercial licence clearance | **BLOCKED ON OWNER** | the licensor's answer |
| Store Syria adapters | **DEFERRED TO BACKEND INTEGRATION** | see §8 |

## 8. Store Syria readiness

Read-only throughout; nothing in that repository has been changed.

* Snapshot of record: `1eebc721`. It has drifted — `origin/main` is 305
  commits later, 85 of them in contract-defining paths. The snapshot is
  deliberately not moved, because every statement in `docs/integration/` is
  measured against it (`STORE-SYRIA-SNAPSHOT.md`).
* **0 of 167** distinct Flutter API calls are compatible with it today
  (`API-CONTRACT-MATRIX.md`); gaps are registered in
  `BACKEND-GAP-REGISTER.md`.
* The Flutter side of the handover is written as a contract
  (`docs/architecture/STORE-SYRIA-FLUTTER-CONTRACT.md`) and is **design
  only**. The platform side (dashboard, credential storage, signed download,
  API) is design only too and is not implemented from here.

The contract was re-read against the code at this commit (session 12) across
all twelve of its sections and **needed no change**: nothing this session
touched the manifest → generator → export boundary it describes. The
generator version, the manifest schema, the runtime schema, the canonical
JSON version, the export format, the validation codes, the bundle contents,
the signing line and the delivery records are all as written.
`test/docs/handoff_contract_test.dart` holds it to citing only codes, paths
and documents that exist, and passes. The one build-time define added this
session (`PDF_PREVIEW_BOUNDED`) is deliberately **not** in the contract: it
is a developer and device-pass switch, not a manifest field, and §2 is about
manifest fields.

Status: **DEFERRED TO BACKEND INTEGRATION.**

## 9. Owner decisions already taken

D-013 (no PII logging, even debug-guarded), D-018 (fail-closed release
configuration), D-019 (merchant-owned Firebase), D-020 (merchant-owned
signing), D-021 (free, redistributable components), D-023 (the template is
not a merchant; both repositories stay public), D-037 (the toolchain
baseline), D-039 (the PDF engine decision waits for a device), D-042 (an
export declares whether it is a test or a delivery). Full text and
reasoning: `DECISIONS.md`.

## 10. Where the rest lives

| For | Read |
|---|---|
| Open issues by ID, with status | `OPEN-ISSUES.md` |
| What happened when | `CHANGELOG.md`, and the per-session sections of `PROJECT-STATE.md` |
| What to do next | `IMPLEMENTATION-BACKLOG.md`, `SESSION-HANDOFF.md` |
| Device checklist | `DEVICE-SMOKE-TEST.md` |
| Health data ownership | `docs/architecture/HEALTH-DATA-OWNERSHIP.md` |
