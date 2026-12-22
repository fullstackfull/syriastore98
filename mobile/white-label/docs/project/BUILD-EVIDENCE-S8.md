# Android build evidence, Session 8 (2026-10-28)

What was actually built in this container, with the numbers a reviewer can re-derive. Nothing here is a device test, an iOS build or a store submission; those remain blocked (`DEVICE-SMOKE-TEST.md`, OI-060, OI-062).

The container is ephemeral and CI cannot run (OI-060), so the **artefacts themselves cannot be preserved anywhere durable**. What is preserved is this page: sizes, SHA-256 digests, and the `aapt2` / `apksigner` output they came from. No signing material, no password and no merchant data is recorded here, by rule.

## Toolchain

Flutter 3.47.7 / Dart 3.13.5 · Gradle **8.14.3** · AGP **8.11.1** · KGP **2.2.20** · JDK 21 · Android SDK platform 36, build-tools 36. `LANG=C.UTF-8` and serial Gradle downloads, as `CLAUDE.md` requires. The AGP 9 upgrade was **not** retried: its blocker, `flutter_inappwebview_android`, still has no stable release above 1.1.3 (OI-061 / D-037).

## 1. The template, debug, with the new PDF engine

| | |
|---|---|
| Command | `flutter build apk --debug --dart-define-from-file=white_label/dev.json --dart-define=PDF_PREVIEW_ENGINE=platform` |
| Size | **160,512,107 bytes** |
| SHA-256 | `24d15b2ba292c7c41fd81d827fc598eabcb4dfd7236d89fac341128718a3e448` |
| Identity | `package com.example.whitelabel`, label `White Label App`, `versionCode 1`, `targetSdk 36` |
| ABIs | arm64-v8a, armeabi-v7a, x86_64 |
| Native libraries | `libflutter.so`, `libdartjni.so`, `libsqlite3.so`, `libdatastore_shared_counter.so`, `libVkLayer_khronos_validation.so`, `libpdfium.cr.so`, `libpdfiumandroid.so` |

Compared with the same template built before `pdfx` existed (160,333,819 bytes, Session 7): **+178,288 bytes** and an **identical** native-library list. So the new engine contributes no native binary; the two PDFium objects are `flutter_pdfview`'s and are in every build today (OI-047).

The identity in it is the neutral template's — no merchant's — which is what D-023 requires of the reusable core.

## 2. Merchant A (`acme`), release, signed

| | |
|---|---|
| Command | `flutter build apk --release --target-platform android-arm64 --dart-define-from-file=white_label/merchant.defines.json`, run **inside the generated export** |
| Size | **58,470,186 bytes** |
| SHA-256 | `2820266d79d5ae74bdc118b0131eb0a44d69b23b6fe227f29872bb9994046802` |
| Identity | `package com.acme.shop`, `versionCode 14`, `versionName 2.1.0`, `targetSdk 36`, `compileSdk 36` |
| Signer | `CN=Session 8 Throwaway Build Test, OU=Verification, O=app-unlock, C=XX` |
| Certificate SHA-256 | `9301efffb89ed8b80971bfd9794ad81487c4bad27e5b28a59a2a61c9842330ee` |
| Key alias used | `acme-upload` — the alias this merchant's own publishing document declares |
| Permissions (20) | INTERNET, WAKE_LOCK, ACCESS_WIFI_STATE, ACCESS_NETWORK_STATE, READ/WRITE_EXTERNAL_STORAGE, ACCESS_COARSE/FINE_LOCATION, POST_NOTIFICATIONS, VIBRATE, RECEIVE_BOOT_COMPLETED, SCHEDULE_EXACT_ALARM, USE_EXACT_ALARM, BROADCAST_CLOSE_SYSTEM_DIALOGS, FOREGROUND_SERVICE, USE_BIOMETRIC, USE_FINGERPRINT, c2dm RECEIVE, READ_GSERVICES, AD_ID |

**Why the certificate line matters:** `keytool` reported `93:01:EF:FF:B8:9E:D8:B8:09:71:BF:D9:79:4A:D8:14:87:C4:BA:D2:7E:5B:28:A5:9A:2A:61:C9:84:23:30:EE` for the alias `acme-upload` when the throwaway keystore was created, and `apksigner` reports the same digest for the APK's signer. So the release variant really was signed with the **release** key for **this merchant's** alias — not the debug key, and not the other merchant's.

## 3. Merchant B (`bravo`), release, signed

| | |
|---|---|
| Command | identical to merchant A's, inside **B's** generated export |
| Size | **58,504,698 bytes** |
| SHA-256 | `ecce8c11ff9491db61f44689ce758a0634593f0a353714710232cf0281f7ff1e` |
| Identity | `package com.bravo.mart`, `versionCode 9`, `versionName 1.4.2`, `targetSdk 36`, `compileSdk 36` |
| Signer | `CN=Session 8 Throwaway Build Test, OU=Verification, O=app-unlock, C=XX` |
| Certificate SHA-256 | `a8aa0b0df77001e83a2e547936b92a35cfa02affa7c76fad0aabac07f0bc794b` |
| Key alias used | `bravo-upload` — B's own alias, and a **different certificate** from A's |

## 4. The field-by-field comparison

| Field | Merchant A | Merchant B |
|---|---|---|
| `apksigner verify` | **Verifies**, 1 signer, v2 only (v1 and v3 false) | **Verifies**, 1 signer, v2 only |
| Certificate SHA-256 | `9301efff…2330ee` | `a8aa0b0d…bc794b` |
| Matches the alias `keytool` reported | yes (`acme-upload`) | yes (`bravo-upload`) |
| Application id | `com.acme.shop` | `com.bravo.mart` |
| Version | 14 / 2.1.0 | 9 / 1.4.2 |
| `targetSdk` / `compileSdk` | 36 / 36 | 36 / 36 |
| Firebase project in the binary | `acme-shop-1a2b3`, bucket `acme-shop-1a2b3.firebasestorage.app`, app id `1:482915037264:android:…` | `bravo-mart-7c8d9`, bucket `bravo-mart-7c8d9.firebasestorage.app`, app id `1:590173824461:android:…` |
| Deep-link schemes | `acmevendor` **and** `https` | `https` only |
| Permissions | 20, including `READ/WRITE_EXTERNAL_STORAGE`, `SCHEDULE_EXACT_ALARM`, `USE_EXACT_ALARM` | a **different** set: no storage, no exact-alarm pair, and the four `ACCESS_ADSERVICES_*` entries |
| The other merchant's identifiers | **0 hits** | **0 hits** |
| `key.properties`, `.jks`, `.keystore`, `storePassword` entries inside the APK | **0** | **0** |

Two things in that table are the ones worth having built both: the **certificates differ and each matches its own merchant's declared alias**, so per-merchant signing is real rather than configured; and the **permission sets differ**, so the manifest's permission groups reach the native manifest of a release binary rather than only the template's.

Not comparable with Session 6's acme release artefact (47,286,019 bytes): that one was built with different flags. These two were built identically to each other, which is what the comparison needs.

## 5. The signing material, afterwards

One throwaway JKS keystore with two aliases (`acme-upload`, `bravo-upload`), 2048-bit RSA, **two days** validity, created outside every repository, its password generated at random, written to a 0600 file and never printed or logged. `android/key.properties` was written inside each export, `chmod 600`, and deleted with that export's build directory. The keystore and its password file are deleted at the end of the session. Nothing of it is in any commit, any export or any ZIP — which `tool/verify_merchant_export.dart` and the export's own forbidden-file rules also enforce.

## What this evidence does not establish

Rendering, gestures, notification delivery, deep links, TLS behaviour and anything else that happens at runtime: those are the 25 observations in `docs/project/DEVICE-SMOKE-TEST.md`, and no device or emulator can run here (re-checked this session: no `adb`, no `/dev/bus/usb`, no `/dev/kvm`, no `vmx`/`svm`). iOS is untouched: the host is Linux with no `xcodebuild`.
