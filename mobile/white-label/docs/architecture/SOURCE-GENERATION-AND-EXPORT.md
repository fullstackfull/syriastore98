# Source generation and export

Status: **IMPLEMENTED and TESTED on Linux** (`tool/merchant_generator/`, `tool/generate_merchant_source.dart`, tests `test/generator/`). Nothing generated here has been **built** on Android or iOS (no Android SDK, no macOS in this environment): see "What is and is not verified". Owner directive: D-023. Companion documents: `MERCHANT-MANIFEST.md` (the input), `TEMPLATE-CONTRACT.md` (what the native files of the template promise), `BUILD-TIME-VS-RUNTIME.md`, `STORE-SYRIA-PLATFORM-INTEGRATION-DESIGN.md` (the platform side, PROPOSED).

## Purpose

One reusable Flutter application core (the **master template**, this repository) becomes one customised, complete source tree **per merchant**, with no manual edits, and every change of the merchant's settings is a new, versioned, reproducible export. The merchant builds, signs and publishes the app with their own accounts; the generator never touches signing material and never publishes anything.

```
 merchant manifest ─┐
 asset bundle ──────┼─►  generator  ─►  source tree  ─►  ZIP  +  merchant-export.json
 master template ───┘   (deterministic,                      (hashes, file list)
 hashed denylist ───────  template never modified)
```

## Inputs

| Input | What it is |
|---|---|
| Master template | The files this repository **tracks** (`git ls-files -s`; untracked machine files such as `ios/Flutter/Generated.xcconfig` are not source), filtered by `tool/merchant_generator/template.json`. Git's recorded mode decides the executable bit (not the checkout's permissions), a tracked symbolic link or submodule that would be exported is refused, and text files are read with LF endings (`.gitattributes` asks for LF checkouts; CRLF checkouts give the same tree). Without git (an unpacked template archive) every regular file is a candidate, none is executable, and build output directories are excluded. |
| Manifest | `MERCHANT-MANIFEST.md`. Parsed strictly; every problem is reported at once. |
| Asset bundle | A directory of the merchant's files: images per slot and the two Firebase client files the manifest names. Symbolic links are refused. |
| Denylist | `tool/merchant_generator/legacy_identity_denylist.json`: SHA-256 hashes (with a four-character mask) of identifiers of a former merchant and of the template vendor. Never exported. |

## The template descriptor (`tool/merchant_generator/template.json`)

The export is an **allow-list**: only a path matched by `include` and not by `exclude` can reach a merchant; `never_export` is a second, independent barrier.

| Key | Meaning |
|---|---|
| `include` | `lib/`, `assets/`, `android/`, `ios/`, `pubspec.yaml`, `pubspec.lock`, `analysis_options.yaml`, `.gitignore`, `.metadata`, `tool/validate_build_config.dart`, the two licence documents. |
| `never_export` | key and certificate material (`*.jks`, `*.keystore`, `*.p12`, `*.p8`, `*.pem`, `*.mobileprovision`, `*.cer`), `key.properties`, `local.properties`, `.env`, service-account and Admin SDK files, generated plugin registrants, the denylist, and the template's own tests, documents, project memory, CI and agent configuration. Matched without regard to case; in addition `forbidden_files.dart` refuses by NAME (any depth, any case, with `.bak`/`~`/`.old` variants) key and certificate files, `.env*`, `credentials*.json`, service-account and Admin SDK files and any Firebase client file other than the two the generator writes. |
| `exclude` | Besides `assets/config/merchant.json`: build output and machine directories at any depth (`**/build/`, `**/.gradle/`, `**/.dart_tool/`, `**/Pods/`, `ios/Flutter/ephemeral/`, …). |
| `generator_owned` | Files the generator writes whole (the output check lets them through even where `never_export` would match, e.g. the merchant's own `google-services.json`). |
| `markers` | Marker pairs the generator fills (`merchant:permissions`, `merchant:deeplinks`, `merchant:queries`, `merchant:url-scheme` in `AndroidManifest.xml`); each must occur exactly once, begin before end. |
| `residue_scan` / `residue_allow` | Where the output is scanned for the template's own placeholder identity, and the three files allowed to hold neutral defaults (`ios/Flutter/Template.xcconfig`, the inert Maps fallback in `AppDelegate.swift`, the Gradle block's defaults in `android/app/build.gradle.kts`). |
| `toolchain` | Flutter and Dart versions printed in `BUILD-INSTRUCTIONS.md`. |

Patterns are root-anchored globs: `dir/` is a prefix, `*` stays inside a path segment, a leading `**/` matches any depth. A completeness test forces every new top-level entry of the repository to be classified on purpose.

## What the generator changes

Everything not listed here is copied byte for byte.

| Area | Files written or edited | How |
|---|---|---|
| Build inputs | `white_label/merchant.defines.json`, `white_label/publishing.json` | written whole (canonical JSON) from the manifest and the Firebase files |
| Runtime document | `assets/config/merchant.json` | written whole; the app bundles it and the live values then sync at run time |
| Version | `pubspec.yaml` | the one `version:` line |
| Android | `android/merchant.properties`; `res/values/strings.xml` and `colors.xml` (the named entries); the four marker pairs in `AndroidManifest.xml`; `android/app/google-services.json`; `android/.gitignore` (drops the template-only rule) | `merchant.properties` is read by the `merchant-config` block of `android/app/build.gradle.kts`, which sets `applicationId` and the manifest placeholders. String resources are escaped for aapt. |
| iOS | `ios/Flutter/Merchant.xcconfig` (written whole, after `Template.xcconfig` so it wins); keys added to `Info.plist` and `Runner.entitlements` only for capabilities the merchant has (Google, Facebook, tracking, Sign in with Apple, associated domains); `ios/Runner/GoogleService-Info.plist`; `ios/.gitignore` | `Merchant.xcconfig` must set exactly the variables `Template.xcconfig` declares, so a variable added to the template without the generator is a reported defect and never a silent neutral default. |
| Images | files under `assets/images/`, Android `res/`, iOS `Assets.xcassets/` | validated, then copied unchanged over the template's neutral art |
| Export metadata | `merchant.manifest.json`, `merchant-export.json`, `BUILD-INSTRUCTIONS.md` | written whole |

Files that carry no merchant data and are generated nowhere: the signing guard block in `android/app/build.gradle.kts` (byte-stable, owned by `tool/test_release_signing_guard.sh`), `android/key.properties.example`, `ios/ExportOptions.plist.template`.

A transform that finds a template defect (a missing file, an anchor that is absent or occurs twice, a marker pair out of order) reports it as an issue and **stops**; it never skips silently.

## Output checks (run before a tree is returned)

1. **No forbidden file** (`forbidden_file_in_export`): nothing matching `never_export` or the secret-name rules unless the generator wrote it; and no file whose content is a PEM private key (`private_key_material_in_export`).
2. **No former-merchant identifier** (`legacy_identity_in_output`): the whole tree, file names included, against the hashed denylist; reported by entry id, file and line, never by value.
3. **No template placeholder identity** left in the platform files (`template_identity_in_output`).
4. The manifest's own release gate (Firebase consistency, publishing identity, version) already ran when the build plan was derived.

## Determinism, isolation and the template

* The tree is built in memory (`FileTree`: sorted paths, LF text, per-file hashes). Nothing is written unless generation succeeded; the output directory must be empty and outside the template.
* No timestamp, host name, user name or absolute path enters any file. Canonical JSON (sorted keys). The ZIP has sorted entries, a fixed 1980 timestamp and fixed permissions.
* **Identity of an export** = `source_tree_sha256` in `merchant-export.json` (every file except that one). The archive's own bytes can differ between zlib versions; the tree hash cannot.
* The template is never modified: transforms work on a copy; tests assert the template tree hash is unchanged after success **and** after failure, and the CLI refuses an output path inside the template (symbolic links resolved).
* **Isolation tests** (`test/generator/end_to_end_test.dart` and the per-platform tests): for two fictional merchants with disjoint identifiers, no identifier of A appears in anything the generator wrote for B, and vice versa; two runs are byte-identical; the full pipeline passes the real hashed denylist.

## The export package

```
<source tree>                 the files above, ready for  flutter pub get / flutter build
merchant.manifest.json        the canonical manifest the tree was generated from
merchant-export.json          schema, generator + template versions, template tree hash, manifest id/revision/hash,
                              delivery record (channel + authorization name/size/digest, when commercial),
                              list of merchant-specific and removed files, source_tree_sha256
BUILD-INSTRUCTIONS.md         toolchain, signing set-up (the merchant's own), validate, build, what needs a regeneration
```

It contains **no secret**: no keystore, certificate, provisioning profile, password, Firebase Admin credential or backend API secret, and the manifest cannot carry one. The merchant's signing material is supplied on their own machine or CI.

## Command line

```
dart run tool/generate_merchant_source.dart --manifest <manifest.json> --bundle <dir> --out <dir> [--zip <file>] [--check] [--template-root <dir>] [--denylist <file>] [--delivery internal|commercial] [--authorization <file>]
```

Exit codes: `0` generated (or valid with `--check`), `1` validation failed (issues printed, nothing written), `2` usage or I/O error (also any unexpected exception, reported by type only). Directories may be given relative or with trailing slashes; an output path is resolved segment by segment (links followed, `.`/`..` applied) before the "outside the template" check, and a dangling link in it is refused. `--check` runs everything in memory. A missing denylist is announced, never skipped silently.

`--report-json <file>` writes a deterministic machine-readable result for a pipeline (schema 1: `ok`, `legacy_denylist_applied`, `issues[]` with severity/code/field/message, `file_count`, `changed_files`, `removed_files`, `source_tree_sha256`), on failure too. It is written **after** the outputs: if the tree or the ZIP cannot be written the report says `ok: false` with the issue `output_write_failed`, so `ok: true` always means the package exists. `legacy_denylist_applied` is `false` when no denylist was found (the scan did not run). Messages never carry a secret, and a message or field that matches the denylist (an unknown key, group, slot or file name an operator typed) is replaced by a note naming the entry id. The asset bundle is read with a size limit (8 MiB per file, checked before reading) and a file name with a backslash is refused.

### What an export claims to be: internal or commercial

Every export states its channel, because a developer's test artefact and a merchant's package are one `cp` apart and used to be byte-identical.

* `--delivery internal` is the **default**: development, testing, review, CI. `merchant-export.json` records `delivery.channel = "internal"`, and `BUILD-INSTRUCTIONS.md` opens with *"Internal export … not a commercial delivery and must not be handed to a merchant as one."* Nothing else changes, so every existing pipeline keeps working untouched.
* `--delivery commercial` requires `--authorization <file>`: the record the supplier holds for this delivery — a purchase record, a licence certificate, the vendor's written answer (`docs/legal/LICENSOR-CONFIRMATION-REQUEST.md`). The export records that file's **base name, size and SHA-256** and nothing else: its contents never enter the package, and a test asserts that.

**What this is not.** The generator cannot verify a licence, and this guard does not pretend to: both the metadata and the instructions state that it *records what the operator asserted and does not verify the record, its contents or its legal effect*. Its value is that a reader six months later can ask for the named record instead of trusting a flag — and that an internal artefact says so in its own first line.

Refusals are fail-closed and write nothing: `delivery_unknown` (an unknown channel), `delivery_authorization_missing` (commercial without a record), `delivery_authorization_unexpected` (a record attached to an internal export, which could only mislead), `delivery_authorization_empty`, `delivery_authorization_unreadable`. Each exits `1` with the code leading the message.

Because the channel and the record are part of the generated files, an internal and a commercial export of the same merchant have **different** `source_tree_sha256` values — they are different artefacts and are not meant to be interchangeable.

### Verifying an export offline

```
dart run tool/verify_merchant_export.dart <extracted export directory>
```

Recomputes the tree hash and the manifest hash from the files and compares them with `merchant-export.json`, checks that every file the metadata lists is present, that no removed file came back, that no key material, environment file, credential, `key.properties`, `local.properties` or foreign Firebase client file is inside (by name), and that no file contains a PEM private key. Malformed metadata is an issue (`export_metadata_invalid`), never a crash. Exit `0` verified, `1` mismatch, `2` usage or I/O error.

**What it proves.** The metadata is inside the export, so on its own the check proves the files are *consistent with that metadata* (it catches accidental or careless change). Someone who edits files and rewrites `source_tree_sha256` produces a tree that verifies. Pass `--expect-tree-sha256 <hex>` with the value recorded when the export was made (the platform keeps it with the manifest revision) to prove the tree is unchanged since generation (`export_tree_hash_unexpected` otherwise). Names are compared byte for byte, so an extractor that renames files into another Unicode normal form shows up as a mismatch. It builds nothing. The platform runs it on what it stores, a merchant on what they downloaded.

## Adding a merchant-specific variable (checklist)

1. A key in the manifest parser **and** `merchant-manifest.schema.json` (the schema test fails until both agree).
2. A neutral default in the template (or an anchor/marker the generator fills) and a line in `TEMPLATE-CONTRACT.md`.
3. The transform that writes it, with a test on the real template for two merchants.
4. If it is a Dart define: `BuildDefines`, `buildDefineKeys`, the build plan. If it differs per merchant it must never have a merchant-looking default.
5. Run the end-to-end test: it fails if the neutral default survives in a generated tree or one merchant's value leaks into the other.

## Versioning and upgrade path

An export is identified by (template version, manifest revision). `template.json` carries `template_version`; the generator records it. A merchant upgrades to a newer core by generating again from the **same manifest** against the new template: build-time settings are re-applied automatically, so no merchant edit is ever lost. A template change that needs a new manifest key makes the key optional with a safe default first, required only in a later schema version.

## What is and is not verified

| Verified here (Linux, no SDK) | Not verified (needs Android SDK / Xcode / a device) |
|---|---|
| Manifest parsing and schema agreement; Firebase file consistency; the generated text of every native file (well-formed XML/plist, anchors and markers, variable closure, escaping); image validity and exact sizes; determinism, isolation, template non-mutation; the hashed denylist over the whole output; the Gradle `merchant-config` and signing-guard blocks in a toy Gradle project | Gradle/AGP compiling `app/build.gradle.kts`; manifest merging and placeholder substitution; aapt2 resource linking; Xcode opening, signing and archiving the project; `$(VAR)` expansion in plists; Flutter's Swift Package Manager migration; behaviour on a device with Firebase, Facebook or Maps absent |

Every claim of "builds" must wait for those runs; `BUILD-INSTRUCTIONS.md` says so in each export.
