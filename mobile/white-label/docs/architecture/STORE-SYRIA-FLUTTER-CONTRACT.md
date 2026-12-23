# The Flutter ⇄ Store Syria contract

**Status: DESIGN, and the Flutter side of it is IMPLEMENTED.** This is the single page the Store Syria platform team programs against when the time comes. It says what this repository provides, what it requires, and what it will never do. It does **not** describe or contain backend code: no PHP, no dashboard, no API, no worker, no storage. `fullstackfull/syriastore98` is read-only to this project and nothing here is implemented there.

**Nothing on this page is implemented on the Store Syria side.** Every "the platform does X" below is a requirement on code that does not exist yet, written so it can be built against a Flutter side that does. Read it as a specification handed over, not as a description of a working integration.

Where a section would duplicate an existing document, it cites it instead. The documents are the detail; this page is the interface. The twelve sections are the twelve things a platform team has to know, in the order they meet them.

| Area | Where the detail lives |
|---|---|
| The manifest schema, field by field | `MERCHANT-MANIFEST.md`, `merchant-manifest.schema.json` |
| Generation and the export package | `SOURCE-GENERATION-AND-EXPORT.md` |
| What is build-time and what is runtime | `BUILD-TIME-VS-RUNTIME.md` |
| The template's own obligations | `TEMPLATE-CONTRACT.md` |
| Signing and publishing | `MERCHANT-SIGNING-AND-PUBLISHING.md`, D-020 |
| The platform side, as designed | `STORE-SYRIA-PLATFORM-INTEGRATION-DESIGN.md` |
| What a delivery claims to be | `SOURCE-GENERATION-AND-EXPORT.md` § *internal or commercial*, D-042 |
| Where the code comes from | `docs/legal/SOURCE-PROVENANCE-MATRIX.md` |

## 1. Merchant manifest fields — the only input that carries merchant intent

The platform collects merchant settings however it likes and serialises them into **one JSON manifest, schema 1**. There is no second channel, no environment override and no hidden default: a value that is not in the manifest is not in the merchant's app.

Eleven groups, with the required fields named. The authoritative table — every rule, length and pattern — is `MERCHANT-MANIFEST.md` § *Fields*, and the machine-readable form is `merchant-manifest.schema.json`; a platform that duplicates the rules in its own form validation should generate them from that file rather than retype them.

| Group | Required in it | What it decides |
|---|---|---|
| `schema_version` | `1` | the contract version of the document itself |
| `meta` | `id`, `revision` | which package everyone is talking about; `revision` increases per stored change |
| `store` | `key` | the opaque, stable store identity (never a numeric id or a slug) |
| `app` | `name`, `version`, `build_number` | launcher name, version, Android `versionCode` |
| `android` | `application_id` | the Play identity, the Maps key, the permission set |
| `ios` | `bundle_id` | the App Store identity, push environment, the ten permission purpose strings (plain or per locale) |
| `api` | `base_url` | the backend the app talks to; `https` only, never local or private |
| `links` | `url_scheme` | the custom scheme, the verified deep-link hosts and path prefixes |
| `firebase` | `android_client_file`, `ios_client_file` | **the merchant's own** `google-services.json` and `GoogleService-Info.plist` (§6) |
| `sign_in`, `notifications`, `branding`, `integrations` | `branding.assets` (8 slots) | social sign-in ids, the FCM channel and topic, the art (§6), the vendor portal |
| `runtime`, `publishing` | `publishing` | the wire document bundled into the app, and the publishing **identifiers** — never a secret (§9, §11) |

Two properties of this list are part of the contract:

* **Identity is the merchant's, not the template's.** `android.application_id` and `ios.bundle_id` are refused if they are the template's own; the store key must not look like a numeric id; the URL scheme may not be a system scheme, an `fb<digits>` scheme or a Google reversed client id.
* **The manifest holds public client configuration only.** A key name that asks for secret material, and a value that looks like secret material, are refused anywhere at any depth (§11).
* **A retired key stays valid and cannot be switched on.** A capability or field an owner decision has retired — today `features.health_tools` and `integrations.health_news_feed_url`, both retired by D-044 — is still **accepted**, so a manifest stored before the decision keeps validating; it is reported as a warning (`runtime_feature_retired_ignored`, `field_retired`) and reaches nothing: no define, and no key in the generated runtime document. Asking for a retired capability to be **enabled** is an error (`runtime_feature_retired`), because no build can deliver the feature and a merchant would discover that in their store listing. A platform that already stores such a setting should stop offering it; it does not have to migrate the stored value. The register is `retiredFeatureKeys` in `lib/core/config/feature_capabilities.dart`, which the app, the manifest reader, the generator and the release validator all read.

## 2. Build-time versus runtime configuration — what a change costs

Today: **nothing from the manifest is runtime.** The app resolves its merchant document from exactly one source, the bundled asset, so every manifest field needs a new export and a new release. `BUILD-TIME-VS-RUNTIME.md` classifies every field as `DEFINE`, `NATIVE`, `DOC` or `SERVER`, and the `SERVER` column is empty.

| Class | Reaches the app as | Changing it costs |
|---|---|---|
| `DEFINE` | a `--dart-define` baked into the binary | a rebuild |
| `NATIVE` | a file in `android/` or `ios/` (Gradle properties, `Info.plist`, xcconfig, resources) | a rebuild |
| `DOC` | `assets/config/merchant.json`, bundled | a rebuild **today**; the seam for a server is already there |
| `SERVER` | — | nothing is in this class yet |

The seam: when Store Syria serves configuration, a third `MerchantConfigSource` goes beside the bundled one and the `DOC` rows become `SERVER` without touching `DEFINE` or `NATIVE`. Until that exists, **a dashboard must say "applies to your next app update" rather than "applies now"** — the one promise this contract asks the platform not to make early.

Genuinely server-driven today, and unrelated to the manifest: the legacy shop configuration and the dynamic-theme engine (home sections, banners, published styling).

## 3. Canonical JSON and versioning

* **Canonical form.** The platform must store and send the manifest as the canonical JSON the generator produces: object keys sorted by UTF-16 code unit, two-space indent, LF line ends, **one** trailing newline, UTF-8. The digest recorded in an export is taken over those bytes, so the stored bytes and the sent bytes must be identical.
* **Proving an encoder before trusting it.** The parity corpus `test/fixtures/parity/` exists for this: three cases with their expected bytes, SHA-256 and UTF-8 length (`acme-manifest` 4,629 bytes, `bravo-manifest` 3,263, `edge-shapes` 702 — one value per documented rule). A PHP (or any other) encoder can be proved byte-equal against it before a single export is generated; `test/fixtures/parity/README.md` is the procedure. Regenerate with `dart run tool/generate_parity_fixtures.dart`; `test/generator/parity_fixtures_test.dart` keeps the corpus honest on this side.
* **Two version numbers, with different jobs.** `schema_version` in the manifest is the contract version of the *input*. `canonical_json_version`, in the parity corpus's `index.json`, is the contract version of the *encoding*; it is deliberately not stamped into an export, because an export's identity is its tree hash and a changed encoding would change that hash anyway. A consumer that does not recognise either version must **refuse rather than guess**. When the encoding contract changes, that number is bumped, the corpus regenerated, and this side fails first — a red build here rather than a merchant's failed download.
* **`meta.revision`** is the merchant-facing version of their settings; it travels into the export metadata and the build instructions, and it is how a merchant and a support engineer agree on which package they are discussing.

## 4. Source generation — the command

```
dart run tool/generate_merchant_source.dart \
  --manifest <merchant.manifest.json> --bundle <dir> --out <dir> \
  [--zip <file.zip>] [--report-json <file>] [--check] \
  [--delivery internal|commercial] [--authorization <file>] \
  [--template-root <dir>] [--denylist <file>]
```

* **Inputs:** the manifest, and a bundle directory holding the merchant's own art and their two Firebase client files, at the bundle-relative paths the manifest names. Each bundle file is read with an 8 MiB limit, checked before reading.
* **Determinism:** the same template, manifest and bundle produce a byte-identical tree and an identical `source_tree_sha256`. Verified every session; two `--check` runs per merchant reproduced the recorded hashes exactly in Session 9.
* **Isolation:** the template is never written to. Output paths must lie outside the template, outside every input and outside each other; they are resolved segment by segment before that check.
* **`--check`** runs the whole pipeline in memory and writes nothing — the mode a platform uses to validate a merchant's settings before offering a download.
* **Nothing is partially generated.** A failed run writes nothing and removes what it had created.

## 5. Validation and error reporting — the API the platform programs against

Validation is **not** a separate step the platform can skip: generation validates and refuses. A platform that wants to validate without producing anything calls the same command with `--check`.

Three layers run, in this order, and all of them report through one vocabulary:

1. **Schema and field rules** — types, lengths, patterns, enumerations, reserved values. Identity fields have the shapes their platforms require (`android.application_id` lower-case reverse-DNS; `ios.bundle_id` reverse-DNS, alphanumerics and hyphens).
2. **Cross-field rules** — the runtime document must agree with the defines it duplicates (`store.key`, `api.base_url`); the push environment must match the publishing record and be `production` for an export; a Firebase client file must contain a registration whose application id equals the manifest's.
3. **Template rules** — every define must be one the template reads (`define_unknown_to_template`), every asset slot must be one it has, and no exported file may be missing or untracked.

```
--report-json <file>
```

writes a deterministic result, **on failure as well as success**, after the outputs are written — so `ok: true` always means the package exists:

```
ok                       bool
legacy_denylist_applied  bool   (false means that scan did not run)
issues[]                 severity, code, field, message
file_count               int
changed_files[]          paths
removed_files[]          paths
source_tree_sha256       string
```

* **Exit codes:** `0` generated (or valid with `--check`), `1` validation failed — issues printed, nothing written, `2` usage or I/O error, including any unexpected exception, reported **by type only**.
* **Codes, not sentences.** A platform should branch on `code` and show `message`; the codes are stable, the wording is not. They read as `<area>_<problem>`: `api_base_url_not_https`, `firebase_ios_bundle_mismatch`, `define_unknown_to_template`, `template_untracked`, `delivery_authorization_missing`, `runtime_feature_retired`, and so on. The full set is whatever `ConfigIssue.error`/`.warning` constructs in `tool/merchant_generator/` and `lib/core/config/`; it is enumerated there rather than duplicated here, because a copy would go stale.
* **Redaction is part of the contract.** Messages never carry a secret, and a value matching the legacy-identity denylist is replaced by a note naming the entry id. An operator's typed value is not echoed unless it is flag-shaped. A platform may therefore log these messages as they are, and show them to a merchant.
* **Warnings do not stop a run**; errors do. A warning means an export exists and a human should read something (an unused bundle file, a missing optional slot, a recommended capability absent).
* **Every problem is reported at once**, never as the first exception. A merchant fixing their settings sees the whole list.

## 6. Merchant branding and Firebase files — what the bundle must contain

The manifest names paths; the **bundle** carries the bytes. Both are the platform's responsibility to assemble, and neither is optional.

**The eight required asset slots.** `app_logo`, `app_logo_white`, `launch_mark`, `launcher_icon_android`, `notification_icon_android`, `app_icon_ios`, `splash_android`, `splash_ios`. They are required so that an export can never keep the template's neutral art in a place a user sees at first launch. `onboarding_1..3` are optional and fall back to the template's art. The authoritative table of sizes, densities and file names is `MERCHANT-MANIFEST.md` § *Asset slots*, generated from `tool/merchant_generator/asset_slots.dart`.

Three rules a platform's upload form has to respect:

* **The generator validates and copies bytes unchanged.** It checks that a PNG is a real PNG with valid chunk checksums, the exact size the platform fixes, the alpha rule for that slot, and ≤ 8 MiB — and then copies it. It never resizes or re-encodes, so **whoever produces the bundle owns image quality**. A platform that lets a merchant upload one logo must do the resizing itself.
* **`launch_mark` is an SVG with a hard shape rule:** a single-colour, inert SVG with a `viewBox`, no scripts, no `<style>`, `<image>`, `<a>` or animation elements, no `on*` attributes, no reference outside a fragment of itself, ≤ 256 KiB. It is inert by validation, not by convention.
* **`app_icon_ios` has no alpha.** The 21 `Icon-App-*.png` of the appiconset are rejected with transparency, because the App Store rejects them.

**The two Firebase client files.** `firebase.android_client_file` and `firebase.ios_client_file` are **required**, and they must be the merchant's own project's files:

* The generator derives both the files *and* the `FIREBASE_*` defines from them, so the two cannot disagree — there is no way to configure a Firebase project in the manifest and ship a different one in the binary.
* A client file whose registration does not contain the manifest's `android.application_id` / `ios.bundle_id` is an error (`firebase_android_package_mismatch`, `firebase_ios_bundle_mismatch`), not a warning.
* **No template Firebase project exists.** Missing Firebase configuration is an explicit unconfigured state in development and a **validation failure in a production build** — never a fallback to somebody else's project (D-023).
* Any *other* Firebase client file found in an export is a forbidden file (§11): the only two that belong there are the two the generator wrote.

## 7. Deterministic export verification — how anyone checks a package

Every export carries `merchant-export.json`:

```
schema                 1
generator              name, version
template               id, version, tree_sha256
manifest               id, revision, sha256 (over the canonical bytes)
delivery               channel; for a commercial export, authorization {name, bytes, sha256}
merchant_files[]       what was written or changed for this merchant
removed_files[]        what the template has and this merchant does not
source_tree_sha256     the identity of the export (every file except this one)
source_tree_excludes   "merchant-export.json"
```

```
dart run tool/verify_merchant_export.dart <extracted export>
```

recomputes the tree and manifest hashes, checks that every listed file is present, that no removed file came back, that nothing forbidden is inside (§11), and that the metadata parses. Exit `0` verified, `1` mismatch, `2` usage or I/O.

**An operational rule worth putting in the platform's runbook:** verify a *pristine* export. Running `flutter pub get` or a build inside the tree writes `android/local.properties`, `ios/Flutter/ephemeral/…` and `.dart_tool/`, and the verifier will then correctly report a tree-hash mismatch and forbidden files. Keep the downloaded package; build in a copy.

## 8. Download package format — what the merchant receives

A source tree plus, optionally, a deterministic ZIP of it. The rules that matter to a platform serving the file:

* **The tree hash is the identity, not the archive digest.** The ZIP's own bytes may differ between zlib versions. Serve and compare `source_tree_sha256`.
* **`BUILD-INSTRUCTIONS.md` is written into every export** — it is not a document in this repository, it is generated per merchant, so a platform never has to compose it. It opens with what the package claims to be (internal or commercial, §10) and then the toolchain, signing set-up, validation and build steps. The toolchain it names is the one this project verifies against: Flutter 3.47.7, JDK 21, Gradle 8.14.3, AGP 8.11.1, KGP 2.2.20.
* The package contains the merchant's own Firebase client files, their art, their generated defines and their runtime document — **and the template's code**, which `docs/legal/SOURCE-PROVENANCE-MATRIX.md` measures: about 92% of its files are the purchased application, modified or not. That measurement is why the delivery record in §10 exists.
* `pubspec.lock` travels with the package, so a merchant resolves the same package versions this project verified. The native side is pinned the same way where a dependency left a range open (`docs/legal/NATIVE-DEPENDENCIES.md`, OI-064).

## 9. Signing and publishing ownership — the line that does not move

**Each merchant owns and publishes their own application** (D-020). The export contains no keystore, no certificate, no provisioning profile, no password and no store credential, and the generator has **no field that could carry one**. The export's own `BUILD-INSTRUCTIONS.md` tells the merchant to create their own signing material on their own machine; `android/key.properties.example` shows the shape and the real file is git-ignored. Store Syria does not publish merchant apps and does not hold merchant signing material.

What the manifest *does* carry is the **publishing identity**: the upload key alias and its fingerprint, the Apple team id, the profile name — references, never secrets — so a build can be checked against the right identity before it is submitted. A `publishing` value may name a secret (`secret:<name>`); it may never contain one.

Each merchant therefore owns: their Android application id, their iOS bundle id, their Firebase project, their branding, their native configuration, their signing credentials, and their Apple and Google developer accounts.

## 10. Internal versus commercial delivery records

`--delivery` defaults to `internal`. A package meant for a merchant is generated with `--delivery commercial --authorization <record>`, and the export then names that record's **base name, size and SHA-256** — never its contents.

Three properties of this mechanism are the contract, and the third is the important one:

* It is **recorded, not inferred.** An internal export says so; a commercial export names the record it was generated against. A support engineer can tell the two apart from `merchant-export.json` alone.
* It is **fail-closed on its own terms:** `--delivery commercial` without a readable authorization file is an error (`delivery_authorization_missing`), and nothing is written.
* **It is an audit trail, not proof of licence.** The generator cannot verify anyone's licence; it records what the operator asserts. A commercial delivery record does **not** mean the licensing questions in `docs/legal/SOURCE-PROVENANCE-MATRIX.md` § 8 and `docs/legal/SYNCFUSION-STATUS.md` have been answered, and a platform must not present it as though it did (D-042). Those answers come from the owner and the licensors, out of band, and this repository does not claim them.

## 11. Security boundaries and forbidden secrets

Four boundaries, each enforced by code rather than by convention:

1. **No secret enters a manifest.** A key *name* that asks for secret material is refused at any depth, and a *value* that looks like secret material is refused too: a PEM block, a JWT, an AWS/Stripe/GitHub/Slack/Google OAuth token shape, credentials inside a URL, a base64 blob of 80+ characters, or a multi-line base64 block. Public client identifiers (a Firebase `apiKey`, a Maps key, a Facebook app id, a certificate fingerprint) are not secrets and pass. The `publishing` subtree is checked by the stricter publishing-identity validator instead, which allows `secret:<name>` references and nothing else.
2. **No secret leaves in an export.** The verifier refuses, by name at any depth and blind to backup suffixes (`.bak`, `.old`, `~`, …): `*.jks`, `*.keystore`, `*.p12`, `*.pfx`, `*.p8`, `*.pem`, `*.mobileprovision`, `*.cer`, `*.key`, `*.env`, `key.properties`, `local.properties`, `.env*`, `credentials.json`, `*-adminsdk-*.json`, `firebase-adminsdk*`, `play-api-key*`, `service[-_]account*` — and any Firebase client file other than the two the generator wrote. It also refuses by **content**: a `-----BEGIN … PRIVATE KEY-----` block with a body, including inside a JSON string with escaped newlines, and including UTF-16 files.
3. **No merchant's data reaches another merchant.** The generator writes each export from the template, never from another export; output paths must be disjoint from the template, from every input and from each other; and the legacy-identity denylist scan (hashed, so the tree never carries the plain values) runs over every generated export. `legacy_denylist_applied: false` in a report means that scan did **not** run, and a platform should treat that as a failed delivery.
4. **No insecure transport is re-opened to make something work.** `api.base_url` must be `https` and not a local or private address. Android cleartext is off (the debug source set allows `localhost`, `127.0.0.1`, `10.0.2.2` only), iOS App Transport Security is on, and the legacy global TLS bypass is off in every release binary and under `APP_ENV=production` (D-018). A backend or asset host still on plain `http` fails until it has a certificate (OI-004).

The secrets a platform **will** hold — its own API credentials, a merchant's store credentials if the merchant ever volunteers them, the authorization records of §10 — stay on the platform side. The Flutter side has no field, no file and no define that would accept them.

## 12. Platform responsibilities versus Flutter responsibilities

| Step | Store Syria platform (**not implemented**) | This repository (implemented) |
|---|---|---|
| Collect merchant settings | the forms, the validation hints, the preview | the rules those hints must match (`merchant-manifest.schema.json`) |
| Produce the manifest | serialise to canonical JSON, store it, increase `meta.revision` | the canonical encoder, the parity corpus that proves another encoder equal |
| Produce the bundle | collect and **resize** the merchant's art; hold their two Firebase client files | validate every file strictly and copy the bytes unchanged |
| Validate before offering a download | call `--check`, branch on `code`, show `message` | the three validation layers, the stable codes, the redaction |
| Generate | invoke the command, keep `--report-json`, store `source_tree_sha256` | determinism, isolation, all-or-nothing writes |
| Record what the delivery is | choose `internal`/`commercial`, hold the authorization record | record its name, size and digest — and nothing else (§10) |
| Serve the package | serve the tree or the ZIP, compare the tree hash, keep the pristine copy | `verify_merchant_export.dart`, the forbidden-file and content rules |
| Build, sign, publish | **nothing** | instructions only; the merchant does this on their own machine with their own credentials |
| Operate the app's backend | the API at `api.base_url`, and one day a configuration endpoint | the client, and the seam a configuration endpoint would plug into (§2) |

Two asymmetries worth stating plainly, because they are where an integration usually goes wrong:

* **The platform owns image quality and the merchant owns signing.** Neither is something this repository can do for them, and neither is something it will accept a secret for.
* **The platform may not promise runtime effect.** Until a `SERVER` source exists (§2), every manifest field needs a new export and a new release, and a dashboard that implies otherwise is making a promise the app cannot keep.

## What this page does not do

It does not define a backend API, a queue, a storage layout, a dashboard screen or an authentication model for Store Syria; those belong to that project and are sketched, for orientation only, in `STORE-SYRIA-PLATFORM-INTEGRATION-DESIGN.md`. It does not promise a runtime configuration channel that does not exist (§2). It does not claim that Store Syria implements any of the twelve sections above. And it does not decide the licensing question for a commercial delivery — that is measured in `docs/legal/SOURCE-PROVENANCE-MATRIX.md`, asked in `LICENSOR-CONFIRMATION-REQUEST.md`, and answered by the owner and the licensors, not here.
