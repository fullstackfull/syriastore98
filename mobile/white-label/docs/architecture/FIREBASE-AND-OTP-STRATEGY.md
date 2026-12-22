# Firebase and OTP Strategy

Status 2026-10-21, status lines updated at `4bd3b48`. **Parts A and B are VERIFIED** facts at the audited commits: Part A about this repository **as of `edead79`** (**superseded in part by FB-3..FB-6**, see the [C1 implementation status](#c1-firebase-project-custody) and the banner under part A), Part B about Store Syria at `1eebc721`. **Parts C, D and E are PROPOSED**, with these exceptions: C1 records the approved owner decision D-019 (Option M) and its implementation-status table (IMPLEMENTED + TESTED unless stated; device and Xcode verification BLOCKED), and the items of D and E that this decision or those commits settled are marked where they appear. Scope: Firebase (core, messaging, auth), FCM, customer OTP, social sign-in for the white-label customer app (Dart package `syriapharmacy`, unchanged per D-001). Detail of open weaknesses is withheld from this public document (D-023); see the owner's private security record.

| Reference | Value |
|---|---|
| Flutter lineage | baseline `9b4206c0`; document written at `28340be`; branch head at independent review `edead79` (`git log --oneline -1`). Code differs from `28340be` only by the logging cleanups `c567fd8` and `7e9c58a` (9 files: `git diff --stat 28340be edead79 -- lib android ios pubspec.yaml pubspec.lock firebase.json white_label`). Line references kept below were re-read at `edead79` (VERIFIED 2026-10-21); line references that located a weakness are withheld (D-023). **Later commits moved many of them** and were not re-based: FB-3..FB-6 changed `lib/main.dart`, `lib/firebase_options.dart`, `ios/Runner.xcodeproj/project.pbxproj` and added `lib/core/firebase/`; API-1 moved the endpoint paths from `app_constants.dart` to `lib/core/network/legacy_endpoints.dart` |
| Store Syria | `fullstackfull/syriastore98` at `1eebc721`, HEAD re-confirmed read-only at write time; drift since then UNKNOWN (procedure: [STORE-SYRIA-SNAPSHOT.md](../integration/STORE-SYRIA-SNAPSHOT.md)) |
| Evidence | [push_notifications_firebase.md](../discovery/evidence/architecture/push_notifications_firebase.md) · [ios_native.md](../discovery/evidence/integrations/ios_native.md) · [android_native.md](../discovery/evidence/integrations/android_native.md) · [git_history_secrets.md](../discovery/evidence/integrations/git_history_secrets.md) · [reader_customers_auth.md](../integration/evidence/reader_customers_auth.md) · [matrix_auth.md](../integration/evidence/matrix_auth.md) · [BACKEND-GAP-REGISTER.md](../integration/BACKEND-GAP-REGISTER.md) |
| Related | [OPEN-ISSUES](../project/OPEN-ISSUES.md) (OI-001, 003, 013, 022-024) · [BACKLOG](../project/IMPLEMENTATION-BACKLOG.md) · [DECISIONS](../project/DECISIONS.md) · [CONFIGURATION-CONTRACT](CONFIGURATION-CONTRACT.md) · [BUILD-AND-RELEASE-STRATEGY](BUILD-AND-RELEASE-STRATEGY.md) · [FEATURE-CAPABILITIES](FEATURE-CAPABILITIES.md) · [SECURITY-AUDIT](../discovery/06-SECURITY-AUDIT.md) |

Masking convention (`.claude/rules/security.md`, D-023): client identifiers (project numbers, app ids, OAuth client ids, API keys, team ids) are not reproduced in this document; the tables use `[legacy:<id>]` placeholders or say that the value is withheld. Firebase project **ids** are named only through placeholders (`[legacy:fb_project_id_current]`, `[legacy:fb_project_id_retired]`). No secret value exists in this document (gitleaks, 0 findings). No **server-side** secret (service account, admin key, keystore) was found in the app repository or its history (VERIFIED, [git_history_secrets.md](../discovery/evidence/integrations/git_history_secrets.md) section 1); the handling of client-side identifiers is tracked as OI-008 (secrets handling; status as recorded in the private record; details withheld from the public repository, D-023).

**Contents**

| Section | What it answers | Label |
|---|---|---|
| [0 Summary](#0-summary) | five-line state of play | mixed |
| [A Current state](#a-current-state-verified) | A1 identity matrix, A2 packages, A3 Firebase initialisation and iOS client file, A4 FCM, A5 OTP flows, A6 social client config | VERIFIED as of `edead79`; A1/A3 superseded in part by FB-4..FB-6 |
| [B Store Syria reality](#b-store-syria-reality-verified-at-1eebc721) | what the backend can and cannot do for login, OTP, push (capabilities kept; weakness detail withheld, D-023) | VERIFIED at `1eebc721`; weakness detail withheld |
| [C Proposed strategy](#c-proposed-strategy-proposed) | C1 project custody, C2 build files and validator, C3 FCM, C4 OTP, C5 social | PROPOSED; C1 carries the approved D-019 and an implementation-status table (IMPLEMENTED + TESTED) |
| [D Phased plan](#d-phased-plan-proposed) | order of work with backlog and gap ids | PROPOSED |
| [E Open owner decisions](#e-open-owner-decisions) | OD-1 to OD-10 | PROPOSED; OD-1 superseded by D-023, OD-2 resolved by D-019, OD-6 decided by D-019/D-020 |
| [F Verification log](#f-verification-log-2026-10-21) | what was re-read, and review corrections | VERIFIED |
| [Evidence index](#evidence-index-paths-and-retained-product-anchors) | cited paths and the retained product anchors (line numbers that locate weaknesses are withheld, D-023) | VERIFIED |

## 0. Summary

| # | Statement | Label |
|---|---|---|
| 1 | OI-001 (configuration, availability; P0): Firebase initialisation and the iOS Firebase client configuration; status as recorded in the private record; details of the audited state withheld from the public repository (D-023). The Android Firebase setup was consistent as of `edead79`. The control enforced now is stated once, in A3; the Xcode build and a device boot are BLOCKED (no macOS). | FB-4/FB-6 IMPLEMENTED, device proof BLOCKED |
| 2 | The app uses Firebase for **FCM and phone-OTP SMS only**; Firestore is a dead dependency; no Firebase credential or admin key is in the app. | VERIFIED |
| 3 | Store Syria's API currently offers no customer login route, no phone-based registration or login, no customer device-token table and no current customer push sender, and social sign-in needs server-side token verification (C5); these capability gaps, and the findings in the authentication, OTP, social-login and push areas, are recorded as gap ids in B and in the register (weakness details withheld from the public repository, D-023). | VERIFIED |
| 4 | Recommendation: platform-operated Firebase project(s) with per-store topics and direct token sends; backend-driven 6-digit hashed OTP as the primary channel; Firebase Phone Auth kept as an optional capability; social tokens verified server-side. | PROPOSED |
| 5 | Everything that needs a console, a device, Android SDK or macOS cannot be proven here (ENV-1/ENV-2). | BLOCKED |

---

## A. Current state (VERIFIED)

> **As of `edead79`, before FB-3..FB-6.** Superseded in part: `lib/main.dart` now calls `initializeFirebase` (FB-4), `lib/firebase_options.dart` reads the `FIREBASE_*` defines (FB-5), and FB-6 changed the Xcode project's client-file reference. Only the weakness analysis and the consequences of the audited state in A1 and A3, and the detail of verification-log items 1 to 5, are withheld (D-023); the A1 identity matrix is kept, with aliased identifiers. Items 1 to 3 are superseded by FB-4 and FB-6, items 4 and 5 are withheld without being superseded. See the C1 implementation status for what exists now.

### A1. Firebase project and identity matrix

The table records the audited state at `edead79`; identifiers appear only as `[legacy:<id>]` placeholders or as withheld. None of the four legacy-shop client files it lists (`android/app/google-services.json`, `firebase.json`, `ios/GoogleService-Info.plist`, `ios/Runner/GoogleService-Info.plist`) is in the template tree any more (removed under D-023/D-024); a merchant's files enter a build through the generator.

| Source (path) | Project id | Project no. | App id | Bundle / package | API key | OAuth client(s) | Used at runtime? |
|---|---|---|---|---|---|---|---|
| `android/app/google-services.json` | `[legacy:fb_project_id_current]` | `[legacy:fb_project_number_current]` | `[legacy:fb_app_id_android_current]` | `[legacy:pkg_current]` | `[legacy:fb_api_key_current]` | Android clients per signing certificate (`[legacy:oauth_android_1]`, `[legacy:oauth_android_2]`, `[legacy:oauth_android_3]`); further clients withheld (D-023) | As of `edead79`: yes (Gradle plugin, `build.gradle.kts`); not in the template tree now (D-023) |
| `lib/firebase_options.dart` android | `[legacy:fb_project_id_current]` | `[legacy:fb_project_number_current]` | `[legacy:fb_app_id_android_current]` | - | `[legacy:fb_api_key_current]` | - | As of `edead79`: yes; now reads the `FIREBASE_*` defines and embeds no values (FB-5, D-023) |
| `lib/firebase_options.dart` ios | `[legacy:fb_project_id_current]` | `[legacy:fb_project_number_current]` | `[legacy:fb_app_id_ios_current]` | `[legacy:pkg_current]` | `[legacy:fb_api_key_current]` | withheld (D-023) | As of `edead79`: passed to `initializeApp` on iOS; now reads the `FIREBASE_*` defines (FB-5, D-023) |
| `ios/Runner/GoogleService-Info.plist` | `[legacy:fb_project_id_current]` | `[legacy:fb_project_number_current]` | `[legacy:fb_app_id_ios_current]` | `[legacy:pkg_current]` | `[legacy:fb_api_key_current]` | withheld (D-023) | Not in the template tree (D-023): a merchant's file is copied into the app bundle by an Xcode build phase (`test/native/ios_template_test.dart`); Xcode build unverified |
| `ios/GoogleService-Info.plist` | `[legacy:fb_project_id_retired]` | `[legacy:fb_project_number_retired]` | `[legacy:fb_app_id_ios_retired]` | `[legacy:pkg_retired_ios]` | `[legacy:fb_api_key_retired]` | `[legacy:oauth_retired_ios]` | Not in the template tree (D-023; same test) |
| `ios/Runner/Info.plist` | - | withheld (D-023) | - | - | - | `GIDClientID` and Google URL scheme (values withheld, D-023); `[legacy:url_scheme_01]` | Google Sign-In on iOS |
| `firebase.json` | `[legacy:fb_project_id_retired]` | `[legacy:fb_project_number_retired]` | android `[legacy:fb_app_id_android_retired]`, ios `[legacy:fb_app_id_ios_retired]` | - | - | - | Tooling only (stale `flutterfire` state); not in the template tree (D-023) |
| `BuildDefines.googleServerClientId` (`lib/core/config/app_build_config.dart`), `white_label/dev.json` | withheld (D-023) | - | - | - | - | withheld (D-023) | Build define for the Google server client id (validation rule V7, C5) |
| `BuildDefines.firebaseProjectId` (`lib/core/config/app_build_config.dart`) | `[legacy:fb_project_id_current]` | - | - | - | - | - | As of `edead79`: informational only. Now the merchant's project id; empty means Firebase is unconfigured (D-023) |

Consequences (VERIFIED unless marked): (1) Firebase project and platform-file consistency findings OI-001 (configuration, availability) and OI-003 (authentication, configuration); status as recorded in the private record; details withheld from the public repository, D-023; (2) `GOOGLE_SERVER_CLIENT_ID` is empty in effect until a merchant supplies an id from the **same** project as the native files; (3) the Facebook client token and Meta ids are separate per-merchant inputs (OI-005, OI-008), not Firebase.

### A2. Firebase features actually used

| Package (locked) | Use | Evidence |
|---|---|---|
| `firebase_core` 4.15.0 | `Firebase.initializeApp` | `initializeFirebase`, `lib/main.dart:137` (FB-4) |
| `firebase_messaging` 16.7.0 | token, topics, `onMessage`, `onMessageOpenedApp`, background handler | `auth_repository.dart:92-120`, `notification_helper.dart`, `lib/main.dart` |
| `firebase_auth` 6.7.0 | `verifyPhoneNumber` **only** (SMS send); the app never signs in to Firebase | `auth_controller.dart:510` (single importing file) |
| `cloud_firestore` 6.10.0 | **nothing**: zero imports in `lib/` and `test/` (declared in `pubspec.yaml`); OI-024, backlog DEP-2 | `grep -rn cloud_firestore lib test` |
| Analytics, Crashlytics, Remote Config, App Check, Dynamic Links | absent from `pubspec.lock`; both plists set `IS_ANALYTICS_ENABLED=false` | VERIFIED |

Also present: `google_sign_in` 7.2.0, `flutter_facebook_auth` 7.2.0, `sign_in_with_apple` 7.0.1. Config plumbing: `PUSH_TOPIC`, `GOOGLE_SERVER_CLIENT_ID`, `FIREBASE_PROJECT_ID`, `STORE_KEY` defines (IMPLEMENTED); topic grammar `[a-zA-Z0-9-_.~%]+` validated (`app_build_config.dart:158-163`, TESTED `app_build_config_test.dart:42,49,102`). `AppFeature.phoneOtp/emailOtp/firebaseAuth/socialLogin*/pushNotifications` exist (`feature_capabilities.dart:40-57`) but gate no UI yet (IMPLEMENTED register, gating PROPOSED CAP-1).

### A3. Firebase initialisation and iOS client file (OI-001)

OI-001 (configuration, availability; P0): Firebase initialisation and the iOS Firebase client configuration. What is enforced now: a failure of Firebase initialisation does not prevent `runApp` (FB-4, `lib/core/firebase/firebase_initializer.dart`, `test/core/firebase/firebase_initializer_test.dart`), and the template tracks no iOS Firebase client file while a build phase copies the merchant's (`test/native/ios_template_test.dart`). Xcode build and device boot: BLOCKED (no macOS), so the issue status is as recorded in the private record. The analysis of the audited behaviour is withheld from the public repository (D-023); see the owner's private security record.

### A4. FCM token lifecycle and topics

| Aspect | Fact (VERIFIED) | Evidence |
|---|---|---|
| Token registration | `getToken()` then `POST /api/v1/customer/cm-firebase-token` (`_method=put`, `guest_id`, token) from eight call sites after auth and on each launch of a logged-in user; guests never register | `auth_repository.dart:92-110`, `auth_controller.dart:137,158,235,356,388,682,746,958`, `app_constants.dart:138` |
| Refresh / cleanup | Session teardown FIXED (SA-007; SEC-6, session-teardown part): `SessionTeardown` clears the session token, the `Authorization` header and the API caches on logout, on a 401 for an authenticated session and on account deletion (`test/session_teardown_test.dart`). Push-token deletion, topic unsubscribe and token refresh are not part of that fix; they are requirements of the new subscription manager (SS-6, C3 "App side" row) | SA-007, SEC-6 (session-teardown part) |
| Topics | as of `edead79`, the app makes six `subscribeToTopic` calls in four files, among them: broadcast `PUSH_TOPIC` (default `[legacy:push_topic]`, subscribed **twice**: `AppConstants.topic` and `demoTopic` both equal `BuildDefines.pushTopic`; `auth_repository.dart`, `app_constants.dart`); `maintenance_mode_start_user_app` and `theme_updates_user_app` on every config load incl. guests (`splash_controller.dart`); per-product restock topics (`restock_controller.dart`). Requirement for the new subscription manager: every subscribe call site, including any that takes its topic name from a server payload, moves behind `PushSubscriptionManager`, which subscribes only to names inside the `STORE_KEY` namespace (C3 allow-list) | SA-024 (status as recorded in the private record; details withheld, D-023) |
| Foreground / tap | foreground presentation and cold-start tap routing: OI-023 (availability; status as recorded in the private record); details withheld from the public repository (D-023). Requirements (NTF-1): a notification tap that starts the app must open the target route, and iOS must present a notification while the app is in the foreground (C3) | OI-023 |
| Native | Target: the Android notification icon and default-channel metadata and the iOS push entitlement are release-pipeline inputs (C2, REL-1; OI-013); Gradle dependency tidy-up: DEP-2 | `AndroidManifest.xml`, `Runner.entitlements`, `build.gradle.kts` (line numbers withheld) |
| Payload vocabulary | legacy 6Valley `data.type` set (order, wallet, chatting, restock, block, maintenance, theme beacon) | OLD_BACKEND_DEPENDENT, `notification_helper.dart:410-441` |

### A5. OTP flows in the app

Runtime switch: legacy `GET /api/v1/config` object `customer_verification {status, phone, email, firebase}` (`config_model.dart:1018-1046`) and `customer_login.login_option {manual_login, otp_login, social_login}`. Dispatch is `sendVerificationCode` (`auth_controller.dart:420-441`): `status==1` and email -> `check-email`; phone with `firebase==1` -> Firebase (**takes precedence**); phone with `phone==1` -> `check-phone`. With `status==0` nothing is sent.

| Flow | Client steps | Backend endpoints (legacy) | Evidence |
|---|---|---|---|
| Backend OTP (email / phone) | `VerificationScreen`, 6-digit pin, resend countdown from `otp_resend_time` | `check-email`, `verify-email`, `check-phone`, `verify-phone`, `verify-otp`, `registration-with-otp` | OTP length fixed at 6: `otp_verification_screen.dart:153`, `auth_controller.dart:1038` |
| Firebase phone auth | `FirebaseAuth.verifyPhoneNumber` sends the SMS; `codeSent` posts the `verificationId`; user types code; app posts `{sessionInfo, phoneNumber, code, is_reset_token}` to the backend, which must verify (INFERRED: via Identity Toolkit REST, server-side) | `firebase-auth-token-store`, `firebase-auth-verify` (`app_constants.dart:192-193,251`) | `auth_controller.dart:489-597,698-760` |
| Password reset | phone or email, then `verify-token`, `reset-password`; Firebase path when `firebase==1` | `forgot-password`, `verify-token`, `reset-password` | the forgot-password screen accepts digits only (`forget_password_screen.dart`) and the reset code is typed into the 6-digit numeric PIN field (`otp_verification_screen.dart`), so a server-issued reset code must be numeric (6 digits, C4) |
| Social | Google sends the **access token** (legacy contract) although the app already captures the ID token client-side, so the Store Syria adapter (C5) only has to change the request to send the ID token; Facebook UI is compiled out (`if (false)`); Apple sends `authorizationCode` as `unique_id` and the identity token as `token`; Apple credential values are no longer logged (commit `c567fd8`, IMPLEMENTED) | `social-customer-login`, `existing-account-check`, `registration-with-social-media` | `lib/features/auth/widgets/social_login_widget.dart`, `lib/features/auth/controllers/google_login_controller.dart`; the account-reconciliation sheet is classified BROKEN (details withheld, D-023) |

Classification: EXISTING_UNVERIFIED, OLD_BACKEND_DEPENDENT, SECURITY_SENSITIVE, AWAITING_STORE_SYRIA. The auth screens depend on the legacy config keys, so a config adapter is a prerequisite (CFG-3, GAP-140).

### A6. Social login client configuration

| Provider | Client inputs today | Status / requirement |
|---|---|---|
| Google | Android: package + signing-certificate SHA-1 in `google-services.json`; iOS: `GIDClientID` + URL scheme; `serverClientId` from define | configuration requirement: on iOS the Google Sign-In client id and the Firebase phone-auth reCAPTCHA fallback depend on the bundled `GoogleService-Info.plist`, and the `REVERSED_CLIENT_ID` URL scheme in `Info.plist` must match that plist (rule V6); OI-003; status as recorded in the private record; details withheld from the public repository (D-023) |
| Facebook | Meta app id and client token, supplied per merchant as native-resource build inputs | a per-merchant Meta app is required; OI-005, OI-008; status as recorded in the private record; details withheld from the public repository (D-023) |
| Apple | entitlement `com.apple.developer.applesignin` (`Runner.entitlements`); capability must exist on each merchant App ID | payload (legacy contract): `unique_id` is the one-time `authorizationCode` (the legacy backend exchanges it) and the identity token goes as `token`; requirement: the Store Syria adapter takes the stable subject from the verified token's `sub` (C5) |

---

## B. Store Syria reality (VERIFIED at `1eebc721`)

Reduced for the public repository (D-023, see `docs/project/REPOSITORY-VISIBILITY.md`): the per-area detail of the Store Syria findings is withheld. A row about a weakness keeps its id (a gap id, or the owner-decision id OD-9 for the secrets-handling row) and a coarse area; severity and status are as recorded in the private record. A row about a missing or needed capability states the capability and its gap id. Capability facts that an adapter author needs (what exists, what is absent) are kept. See the owner's private security record.

Sources: [reader_customers_auth.md](../integration/evidence/reader_customers_auth.md), [matrix_auth.md](../integration/evidence/matrix_auth.md), gap ids from the register; the Store Syria code was re-read for this document (read-only).

| Area | Fact | Evidence (Store Syria paths) | Gap |
|---|---|---|---|
| Login | capability needed: a store-slug-prefixed customer login route (`{slug}/login`) that returns a Bearer token; a customer can register through the API today but cannot sign in again; the API `AuthController` already holds a login handler that no route exposes today, and the route line was replaced upstream in Store Syria commit `f33e8525` (intent UNKNOWN: the removal may have been deliberate), so the gap work is to confirm that intent with the Store Syria owner and then route the existing handler rather than to write login; severity and status as recorded in the private record; details withheld (D-023) | `routes/api.php`, `app/Http/Controllers/Api/AuthController.php` | GAP-020 |
| Guest | capability: the API issues no guest token and its guest-flow routes require a Bearer, so a guest token source is a requirement for new work; authentication; severity and status as recorded in the private record; details withheld (D-023) | withheld (D-023) | GAP-001 |
| API OTP | capability: the API has an e-mail OTP and password-reset flow whose verify step returns a Bearer token; the adapter targets the C4 design instead (GAP-022, GAP-023); compatibility fact: the API flow issues a 4-digit code whereas the app's PIN field is fixed at 6 digits (A5); authentication; severity and status as recorded in the private record; details withheld (D-023) | withheld (D-023) | GAP-022 |
| Web OTP | capability: a store-scoped 6-digit OTP (generated with `random_int`, stored hashed, 5-minute expiry) with SMS/WhatsApp delivery through the per-store `OtpIntegration` exists in the web login only (the reference pattern for the API; the API equivalent is GAP-023) | `CustomerLoginController.php` | GAP-023 |
| OTP gateway table | requirement for new work (GAP-023): a migration for the per-store OTP gateway settings table, which has no migration yet, and a customer OTP column type able to hold a hash, because stored OTP values are hashed (C4) | `database/migrations` | GAP-023 |
| Phone registration / login | capability: the API has no phone-based registration or login (`mobile` is a plain profile field, not a login key); authentication; severity and status as recorded in the private record; details withheld (D-023) | withheld (D-023) | GAP-023, 021, 027 |
| Email verification | capability needed: a customer e-mail verification step in the API (requirement in C4/SS-2); severity and status as recorded in the private record; details withheld (D-023) | withheld (D-023) | GAP-024 |
| Social | capability needed: server-side verification of Google, Facebook and Apple tokens (requirements in C5); `laravel/socialite` and `google/auth` are installed and the web social addons are redirect flows; severity and status as recorded in the private record; details withheld (D-023) | `composer.json` | GAP-025 |
| Firebase phone auth | requirement if the owner enables GAP-026 (OD-4): server-side verification of the Firebase ID token, which needs a Firebase Admin dependency in the API; severity and status as recorded in the private record; details withheld (D-023) | `composer.json` | GAP-026 |
| Device tokens | capability baseline for SS-6 (register, refresh, unregister): a customer's device token is one text column (`firebase_token`) on the `customers` table, written only at customer registration, and the API has no update or unregister route; merchant devices live in `store_devices` and courier devices in `DeliveryBoyDevice`; push device registration (capability gap); severity and status as recorded in the private record; details withheld (D-023) | `2023_12_15_112855_create_customers_table.php` | GAP-008 |
| Push senders | capability: an FCM HTTP v1 sender exists for the merchant and courier apps (single-token sends only: no topic send, no batch), is configured for a single Firebase project from environment settings rather than per store (the tenancy fact behind Option M, C1), and fixes the Android notification channel id in its payload, so a per-store `channel_id` (C3) is a requirement for the new sender; the customer-app push path is on a different, older send path and does not use it; push sending (capability gap); severity and status as recorded in the private record; details withheld (D-023) | `FirebaseNotificationService.php` | GAP-008 |
| Secrets handling | secrets handling; priority and status as recorded in the private record; details withheld (D-023) | withheld (D-023) | OD-9 (see E) |
| Logging | logging/privacy; severity and status as recorded in the private record; details withheld (D-023) | withheld (D-023) | GAP-005 |
| Sessions | capability baseline for OD-8 and SS-6: the API uses Bearer personal-access tokens and logout revokes all of a customer's tokens, so per-device revoke and multi-device sessions are requirements for new work (C4); session; severity and status as recorded in the private record; details withheld (D-023) | withheld (D-023) | GAP-030 |

---

## C. Proposed strategy (PROPOSED)

C1 records the approved owner decision D-019 and an implementation-status table (IMPLEMENTED + TESTED unless stated); the rest of C is PROPOSED unless a row says otherwise.

### C1. Firebase project custody

> **Owner decision D-019 (approved 2026-10-21): Option M is adopted** - one independent, merchant-owned Firebase project per merchant (Android and iOS apps of the same merchant share it through separate platform registrations). The comparison below is kept as the record of why; the *Recommendation* paragraph that follows it (Option S) is **superseded**. Design: documented here and in CONFIGURATION-CONTRACT. Code: **Flutter-side validation and initialisation implemented and tested (FB-3..FB-5, `lib/core/firebase/`); FB-6 changed the Xcode reference** (see "Implementation status" below). Device verification: pending. Store Syria App Studio / remote credential storage / configuration endpoints: deferred, not invented.
>
> What each merchant app needs (all **client-public**, safe in a distributed app): Android `google-services.json`, iOS `GoogleService-Info.plist`, project id, the platform app ids, FCM sender id, API keys restricted by package/bundle id, the Google OAuth client ids when Google Sign-In is enabled, and the Auth/Phone-OTP setup where applicable. **Never in the app**: Firebase Admin service accounts, FCM HTTP v1 server authentication, OAuth client secrets (category C). Store Syria will later hold the confidential ones per tenant, encrypted, with restricted access and an audit trail.
>
> Consistency rules a merchant build must satisfy (validated by Flutter-side code, FB-3): both platform files name the **same project id and project number**; the Android package name equals `ANDROID_APPLICATION_ID` and the iOS bundle id equals `IOS_BUNDLE_ID`; the app ids belong to that project number; the project id equals `FIREBASE_PROJECT_ID`; the `FIREBASE_*` defines (app ids, sender id, API keys, storage bucket, OAuth client ids) agree with the files (a define that differs from its file is an error, `firebase_defines_differ_from_files`); there are no defaults, so an unset define is the explicit "Firebase unconfigured" state (D-023); no service-account or private-key material is present in a client file; nothing is shared with another merchant.

**Implementation status (Session 2, IMPLEMENTED + TESTED unless stated):**

| Piece | Where | What it does |
|---|---|---|
| Client-file parsers | `lib/core/firebase/firebase_client_config.dart` | Lenient parsers for `google-services.json` and `GoogleService-Info.plist` (untrusted input, never throw); extract project id/number, app ids, package/bundle id, API-key shape, OAuth client ids; detect service-account / private-key material and report it **without echoing it** |
| Merchant build check | `lib/core/firebase/merchant_build_check.dart` | Cross-checks the two files with each other and with `FIREBASE_PROJECT_ID`, `ANDROID_APPLICATION_ID`, `IOS_BUNDLE_ID` and `GOOGLE_SERVER_CLIENT_ID`, and compares these defines with the files: both app ids, `FIREBASE_MESSAGING_SENDER_ID`, both API keys (equal to the file's key), `FIREBASE_STORAGE_BUCKET` (equal to the file's bucket when it has one), both OAuth client ids (project number of the files; the iOS one also equal to the plist `CLIENT_ID` when the plist lists one; an empty value means "none"). A define that differs from its file is reported as `firebase_defines_differ_from_files` (error). Refuses retired project ids and placeholder values; messages mask identifiers (first 4 characters) |
| Build defines | `lib/core/firebase/firebase_build_defines.dart`, `lib/firebase_options.dart` | `FIREBASE_MESSAGING_SENDER_ID`, `FIREBASE_STORAGE_BUCKET`, `FIREBASE_{ANDROID,IOS}_{APP_ID,API_KEY,CLIENT_ID}`; there are no defaults: an unset value is the explicit "Firebase unconfigured" state (D-023, `lib/core/firebase/firebase_runtime.dart`) |
| Initialisation | `lib/core/firebase/firebase_initializer.dart`, `lib/main.dart` | Uses the native default app when it already exists, reports `FirebaseInitStatus` and whether the project matches the expected one; a failure at this call no longer prevents `runApp`. Availability of the other Firebase call sites without a default app: OI-001 (availability; status as recorded in the private record); details withheld (D-023) |
| CLI | `tool/validate_build_config.dart --firebase-android <json> --firebase-ios <plist>` | `--strict` **requires** both files (and `--publishing`, PUB-1, and a non-blank `STORE_KEY`); CI runs it against `test/fixtures/firebase/` and `test/fixtures/publishing/` (fictional merchant "acme"); the exact CI command is in BUILD-AND-RELEASE-STRATEGY.md |
| Xcode reference (FB-6, then D-023) | `ios/Runner.xcodeproj/project.pbxproj` | the project holds no reference to a Firebase client file; a build phase copies the merchant's `GoogleService-Info.plist` into the app bundle; `test/native/ios_template_test.dart` guards both |

Not done, deliberately: registering a real iOS app; any Store Syria dashboard, credential storage or endpoint (DEFERRED, not invented); any Xcode or device run (no macOS here). The legacy-shop client files were removed from the template tree under D-023/D-024.

Tokens and topics are project-scoped; an FCM sender needs the credentials of the project that issued the token (INFERRED, platform behaviour). Today Store Syria's push senders serve the merchant and courier apps from platform-level projects, not from per-store settings.

| | **Option M: merchant-owned project** | **Option S: platform-owned, one shared project per environment** | **Option P: platform-owned, one project per merchant** |
|---|---|---|---|
| Who creates the console assets | merchant, in their Google account | Store Syria operator registers one Android + one iOS app per merchant | operator creates a project per merchant (automation via Firebase Management API, INFERRED available) |
| Server secrets | N service accounts held by Store Syria (new per-store secret store; see the register's global constraints) | **one** service account per environment | N service accounts |
| Isolation | strongest (quota, abuse, consent screen, deletion) | weakest: shared FCM/Auth quotas, app-count caps (current limit UNKNOWN), one blast radius, topics must be namespaced | strong, same as M for quotas |
| Ops cost | highest; merchants must complete console steps (SHA-1, APNs, plist) | lowest | medium; automation needed |
| Merchant exit / app transfer | easy | requires new Firebase files and an app update (tokens change) | same as S |
| Eligibility risk | whether Syria-based merchants can hold Google/Apple developer accounts is UNKNOWN to this project | operator holds accounts | operator holds accounts |
| Fit with `FIREBASE_PROJECT_ID` + native files | identical: the build treats the three Firebase files as opaque per-merchant inputs | identical | identical |

**Recommendation (PROPOSED, SUPERSEDED by D-019: Option M was chosen):** start with **Option S** for the customer apps, in a project **separate** from the merchant-app and courier projects and with a staging twin; build the pipeline so a merchant can later be moved to **Option P** (or M) by swapping the three files, with no code change. Rules that make S safe: (a) transactional messages (orders, chat, tickets) go to **device tokens of the authenticated customer**, never to topics; (b) topics carry only non-sensitive broadcasts, because topic subscription is not authenticated per user (INFERRED, platform behaviour) and a client can subscribe to any name it knows; (c) every topic name starts with the opaque `STORE_KEY` namespace and the app subscribes only to topics inside it (allow-list by prefix; any other name, including one supplied by a server, is ignored); (d) if backend OTP (C4) is primary, Firebase Phone Auth quotas are not shared at all. APNs auth keys are Apple-team-scoped but uploaded **per iOS app** in Firebase (INFERRED), so differing Apple teams do not by themselves block Option S (nuance to the statement in push_notifications_firebase.md section 10.4).

**FB-1 (SUPERSEDED by D-023):** the question of which of the legacy shop's two Firebase projects was authoritative, and from which project its backend sends pushes, is withdrawn by D-023: the template carries no legacy Firebase project and the legacy-shop client files were removed from the tree. The related findings OI-001 (configuration, availability) and OI-003 (authentication, configuration) keep the status recorded in the private record; their details are withheld (D-023).

### C2. Build-time files and pipeline responsibilities

```mermaid
flowchart LR
  subgraph PIPE["Release pipeline, per merchant build"]
    FP["Firebase project and apps"] --> GS["google-services.json + GoogleService-Info.plist"]
    GS --> GEN["firebase_options generator"]
    GS --> VAL["BLD-2 validator (file parsing, no network)"]
    P8["APNs .p8 + key id + team id (vault)"] -.upload.-> FP
  end
  subgraph APP["Flutter app: client-safe ids only"]
    GEN --> INIT["Firebase.initializeApp"] --> TOK["FCM token"]
  end
  subgraph SRV["Store Syria server: secrets"]
    SA["FCM service account (vault)"] --> SND["FCM v1 sender"]
    DEV[("customer_devices")] --> SND
  end
  TOK -->|"register, refresh, unregister (Bearer)"| DEV
  SND -->|"messages:send token or store topic"| FCM[("FCM / APNs")] --> APP
```

| Artifact | Producer | Consumer | Secret? |
|---|---|---|---|
| Firebase project, Android app (package, **SHA-1/256 of every signing key incl. Play App Signing**), iOS app (bundle id) | operator (console or API) | - | no |
| `android/app/google-services.json` | console download **after** SHA registration | Gradle plugin | no (client-safe) |
| `ios/Runner/GoogleService-Info.plist` (the merchant's file, copied into the app bundle by a build phase) | console download | Xcode | no |
| `lib/firebase_options.dart` | generated **from the two files** (or `flutterfire configure --project=<id>`; flags to be checked against the installed CLI) | Dart | no |
| URL scheme (`REVERSED_CLIENT_ID`), `GIDClientID`, `GOOGLE_SERVER_CLIENT_ID` (web client of the same project) | pipeline writes into `Info.plist` and defines | iOS, Dart | no |
| APNs auth key `.p8`, key id, team id | publisher's Apple account; uploaded to the Firebase iOS app (dev + prod) | Firebase | **yes**: release vault, never the repo |
| `aps-environment=production`, `remote-notification` background mode | signing pipeline | entitlements, `Info.plist` | no (OI-013, REL-1) |
| Android small icon (alpha only), accent colour, `default_notification_channel_id` = the Dart channel id | asset generator | manifest | no |
| FCM service account (FCM send permission only) | operator | Store Syria server | **yes**: server vault; never in `white_label/*.json`, the repo or the app |
| `firebase.json` | none for merchant builds (delete or regenerate with `--project`) | dev tool | no |

Validation rules (BLD-2 extension; PROPOSED as written and partly IMPLEMENTED since FB-3..FB-6, see the status in D phase 2; pure file parsing so they run on Linux CI, closing the "None" test-coverage cells in ios_native.md and android_native.md):

| Id | Rule | Severity |
|---|---|---|
| V1 | `google-services.json` `project_id` == `FIREBASE_PROJECT_ID`; one client whose `package_name` == `ANDROID_APPLICATION_ID` | error |
| V2 | plist `PROJECT_ID` == define; `BUNDLE_ID` == `IOS_BUNDLE_ID`; `GCM_SENDER_ID` == `project_number` | error |
| V3 | **SUPERSEDED by D-023** (originally: exactly one `GoogleService-Info.plist` reference resolving to `ios/Runner/`): `pbxproj` holds no client-file reference and a build phase copies the merchant's file into the app bundle; guard `test/native/ios_template_test.dart` | error |
| V4 | iOS app-id platform segment is `ios`, Android's is `android`, and their hash suffixes differ | error |
| V5 | `firebase_options.dart` values equal the native files (app id, key, project, sender, bundle); `iosClientId` == plist `CLIENT_ID` | error |
| V6 | `Info.plist` `GIDClientID` == plist `CLIENT_ID`; `REVERSED_CLIENT_ID` present in `CFBundleURLSchemes` | error when Google or phone auth is enabled |
| V7 | `GOOGLE_SERVER_CLIENT_ID` ends `.apps.googleusercontent.com` and its project number == `project_number` | error |
| V8 | production: `aps-environment` == `production`; `UIBackgroundModes` contains `remote-notification` | error |
| V9 | no `YOUR_*` / `1234567890` placeholders (existing list `platform_configuration.dart:50-55`) in manifest, plist, entitlements | error |
| V10 | `firebase.json`, if present, names the same project | warning |
| V11 | no file in repo or `white_label/` contains `"type": "service_account"` or `private_key` | error |
| V12 | iOS and Android API keys identical | warning |

Manual gates that no offline rule can prove (BLOCKED, ENV-1/ENV-2): APNs key uploaded, Phone provider enabled (if used), API-key restrictions by package/bundle (status as recorded in the private record), SHA of the release key registered, device boot on both platforms.

### C3. FCM design

| Topic | Design |
|---|---|
| Sending | Store Syria server only, FCM HTTP v1 (`projects/{id}/messages:send`); extend the existing `FirebaseNotificationService` pattern with topic and batch sends and a queue; per-store Android `channel_id` in the payload; no PII in bodies or topic names |
| Credentials | the new sender holds the FCM service account in a secret store outside the repository and the deployed application tree |
| Devices | new `customer_devices` (store, customer or guest principal, platform, token, installation id, app version, locale, last seen, revoked); upsert on register and **token refresh**; delete on logout; deactivate on `UNREGISTERED`; fan out to all active devices of a customer. Identity from the Bearer principal (GAP-004), store from the slug (GAP-006/007) |
| Topic names | `store_<STORE_KEY>` (broadcast), `store_<STORE_KEY>_maintenance`, `..._theme`, `..._restock_<ref>`; always inside the FCM grammar already validated by `AppBuildConfig`; replaces the global `[legacy:push_topic]`, `maintenance_mode_start_user_app`, `theme_updates_user_app` for Store Syria builds only; legacy constants stay for the legacy backend |
| App side | `PushSubscriptionManager` behind an interface (new, `lib/core/`): `onTokenRefresh`, explicit permission request, unsubscribe + token deletion + server unregister on logout (SS-6; the session-teardown part of SEC-6 is already done, see A4), topic allow-list by the `STORE_KEY` prefix (names outside the namespace are ignored, whatever their source), awaited calls with error handling, topic list from runtime config (`push.topics`, additive field in schema 1), iOS foreground presentation options (a notification must be shown while the app is in the foreground on iOS), cold-start routing so that a notification tap opens the target route (NTF-1) |
| Contract | `data.type` vocabulary and ids defined as a versioned payload schema in the adapter (SS-6), pinned by fixture tests; no endpoint is hard-coded until the matrix says `EXISTS_COMPATIBLE` (D-008) |
| Never | no Firebase Admin credential, server key, or service-account JSON in the app, `white_label/`, CI logs or docs |

### C4. OTP options

| | **Backend-driven SMS / WhatsApp OTP** | **Firebase Phone Auth** |
|---|---|---|
| Control | full: templates (ar/en), sender, channel fallback, throttles, per-store gateway (`OtpIntegration` concept already exists) | Google controls SMS, templates, abuse heuristics |
| Server work | OTP service, gateway migration, limits (GAP-023, 022, 010) | verify Firebase **ID token** or session code server-side (GAP-026) |
| App work | repository adapter only; UI already 6 digits and `resend_time` | none for send; today's `sessionInfo/code` hand-off is legacy-specific |
| Build coupling | none: login does not depend on a correct plist, APNs key or SHA | high: wrong plist, missing APNs key or SHA breaks phone login |
| Cost / quota | gateway cost per store; fraud via SMS pumping needs budgets | per-project SMS quota and billing (plan limits UNKNOWN); shared in Option S |
| Syria fit | channel mix (SMS, WhatsApp) is a merchant choice; delivery to +963 depends on the gateway (UNKNOWN) | +963 SMS region support and Google-services availability on target devices UNKNOWN |

**Recommendation (PROPOSED, OD-3/OD-4):** backend-driven OTP is the **primary** channel for registration, login, reset and contact change; Firebase Phone Auth stays in the code base behind `AppFeature.firebaseAuth` (default behaviour preserved) and is enabled per merchant only if the owner decides GAP-026. Config mapping for Store Syria: `customer_verification {status:1, phone:1, firebase:0}`.

Security requirements for the backend OTP service (PROPOSED): CSPRNG 6 digits (`random_int`); stored as a keyed hash (HMAC with a server pepper) with TTL 5 minutes, single use, at most 5 verify attempts then invalidation, resend cooldown 60 s; the submitted code is validated as a string of exactly 6 digits and then compared in constant time (`hash_equals`); purpose-bound (`register|login|reset|change_contact`) and phone-bound (E.164, unique per store); verify returns a Bearer token (login) or a short-lived **reset proof** (reset), and a password change is a separate authenticated step that the reset proof authorises; uniform responses for unknown identities where the flow allows; limits per phone, per IP, per device and per store per day, destination allow-list (+963 by default) against SMS-pumping cost; client attestation before send (Play Integrity / App Attest, decision); codes, phone numbers and tokens never logged (GAP-005); gateway secrets per store, server-side only; Bearer tokens with expiry and per-device revoke (GAP-030). Limit of the design: a keyed hash of a 6-digit code resists a database leak only as long as the pepper does, so TTL, attempt cap and rate limits are the primary defences.

```mermaid
sequenceDiagram
    participant A as App
    participant S as Store Syria API
    participant G as Per-store gateway
    A->>S: otp/send (phone, purpose) + attestation
    S->>S: throttle, normalise, random_int 6 digits, store HMAC, expiry 5 min
    S->>G: localized SMS or WhatsApp
    S-->>A: resend_time and pending_handle
    A->>S: otp/verify (pending_handle, code)
    S->>S: strict compare, attempts+1, single use
    S-->>A: Bearer token (login) or reset proof (reset)
```

### C5. Social login

| Provider | Client sends | Server verifies | Notes |
|---|---|---|---|
| Google | **ID token** (not the access token) | signature against Google keys, `iss`, `exp`, `aud` in {web, iOS, Android client ids of the merchant build}, `email_verified` | `google/auth` is installed; client-id validation is rule V7 |
| Facebook | access token | Graph token inspection with the **app secret held server-side**, per-merchant Meta app | iOS Meta ids are a per-merchant input (OI-005); Facebook UI is compiled out and must be re-enabled by flag, not deleted |
| Apple | identity token + nonce (the stable subject comes from the verified token's `sub`, not from client-supplied ids) | JWKS signature, `iss`, `aud` = bundle id, `exp`, nonce; token revocation on account deletion if the authorization code is also exchanged (GAP-029) | Apple expects Sign in with Apple wherever third-party login is offered (INFERRED store policy); Apple credential values are no longer logged (`c567fd8`, IMPLEMENTED) |

Server rules: link a provider identity to an existing account only after proof of ownership (OTP or password) through an explicit confirm step; identities in one table keyed `(store, provider, subject)`; same envelope as password login; social sign-in for Store Syria stays behind its capability flag until GAP-025 ships (status as recorded in the private record; details withheld, D-023).

---

## D. Phased plan (PROPOSED)

| Phase | Work (backlog ids) | Gap ids | Depends on | Exit evidence |
|---|---|---|---|---|
| 0 Decide | **FB-1** (superseded by D-023) authoritative project for the legacy app (OI-001, OI-003); custody model; OTP primary; eligibility check | GAP-008 (custody), GAP-026 | owner, console access | decisions recorded in DECISIONS.md |
| 1 Stabilise (legacy backend, no Store Syria dependency) | **FB-2**: change the Xcode client-file reference (IMPLEMENTED as FB-6, replaced by the D-023 copy phase, `test/native/ios_template_test.dart`) and wrap the Firebase initialisation defensively (IMPLEMENTED as FB-4); the legacy-shop items that waited for FB-1 (the legacy-shop iOS client files and `firebase.json`) are superseded by D-023 (files removed from the tree); NTF-1; HLT-1; DEP-2 (`cloud_firestore`, redundant gradle line); (Apple credential values no longer logged, `c567fd8`, IMPLEMENTED) | - | Phase 0; macOS for device proof (BLOCKED ENV-2) | parser tests (partly IMPLEMENTED, see phase 2); iOS device boot manual (BLOCKED) |
| 2 Parameterise | **BLD-1** Firebase/Google/Meta inputs (the `FIREBASE_*` defines feeding `lib/firebase_options.dart` are IMPLEMENTED as FB-5), native identity, channel ids, `PUSH_TOPIC` from `STORE_KEY`; **BLD-2** validator V1-V12 (partly IMPLEMENTED in `checkFirebaseFiles`/`merchant_build_check.dart`: V1, V2, V4 without the hash comparison, V7 and V11, and V9 for the given client files; V3 is superseded by D-023 (the project holds no client-file reference; guard: `test/native/ios_template_test.dart`); V5 only as defines-versus-files; V6, V8, V10, V12 are not implemented); CFG-2/3 config adapter (IMPLEMENTED: CFG-2 resolves the configuration at startup, CFG-3 maps the legacy config, which no app code calls yet) | GAP-007, GAP-140 (config incl. verification and login flags) | Phase 1 | validator in CI; fixture merchant passes and a broken one fails |
| 3 Push adapter | **SS-6** device register/refresh/unregister, `PushSubscriptionManager`, topic allow-list (`STORE_KEY` prefix), push cleanup on logout (the session-teardown part of SEC-6 is already done, see A4) | GAP-008, GAP-001, GAP-004, GAP-006, GAP-142, GAP-143 (beacons) | Phase 2; Store Syria `customer_devices` + sender | contract tests on fixtures with a fake `FirebaseMessaging` |
| 4 Auth adapter | **SS-2** login, register, OTP send/verify, reset, logout, delete account, social | GAP-020, 021, 022, 023, 024, 025, 027, 028, 029, 030, 002, 004, 005, 010 | Phase 2; Store Syria security fixes first (wave 0 of the register) | recorded-fixture tests; no real SMS or provider call |
| 5 Optional Firebase Phone Auth | server ID-token verification, per-merchant enablement | GAP-026 | OD-4 | only if the owner opts in |
| 6 Release gates | APNs key upload, production entitlement, SHA registration, device tests | - | **REL-1**, owner secrets, ENV-1/ENV-2 | manual checklist signed off |

SS-2 and SS-6 are DEFERRED by D-008 until the matrix marks the endpoints `EXISTS_COMPATIBLE` and a fixture contract test exists ([INTEGRATION-DEFERRED-WORK](../integration/INTEGRATION-DEFERRED-WORK.md)); phases 3 and 4 are specification until then. Store Syria work stays in the register (read-only repository). Phase ordering is a planning aid, not a commitment.

---

## E. Open owner decisions

| Id | Decision | Recommendation | Blocks |
|---|---|---|---|
| OD-1 | Authoritative Firebase project for the current app (`[legacy:fb_project_id_current]` vs `[legacy:fb_project_id_retired]`) and which project the legacy backend sends from (UNKNOWN) | **SUPERSEDED by D-023** (FB-1/OD-1 withdrawn; no legacy Firebase project in the template) | FB-1, FB-2, OI-001, OI-003 |
| OD-2 | Custody model: M, S or P (C1) | **RESOLVED by D-019: Option M, merchant-owned project per merchant (owner, 2026-10-21)** | GAP-008, BLD-1, SS-6 (now: per-tenant confidential credential storage design) |
| OD-3 | Primary OTP channel and gateway product (`otp_integrations.base_url` is UNKNOWN), who pays SMS/WhatsApp | backend-driven, SMS + WhatsApp | GAP-023, SS-2 |
| OD-4 | Keep Firebase Phone Auth as an optional capability or declare it unsupported | optional, default off | GAP-026 |
| OD-5 | Do guests register devices (GAP-001 outcome)? | topics only for guests | SS-6 |
| OD-6 | Can Syria-based merchants hold Google (Firebase, Play) and Apple developer accounts; who publishes under which team | **Decided as a business rule by D-019/D-020: every merchant owns and publishes with their own accounts.** Whether each target merchant is *eligible* to hold such accounts remains a business/legal question outside the code | C1, REL-1 |
| OD-7 | Social providers at launch and per-merchant Meta/Apple setup | Google + Apple; Facebook behind a flag | GAP-025 |
| OD-8 | Session policy: token lifetime, multi-device, revoke on password change | expiry + per-device revoke | GAP-030 |
| OD-9 | Secrets handling on the Store Syria side (area: secrets handling); details withheld from the public repository (D-023); see the owner's private security record | do now, Store Syria side | security hygiene |
| OD-10 | Privacy: retention of phone numbers, SMS content, device tokens; per-merchant privacy policy | define before Phase 4 | store review |

---

## F. Verification log (2026-10-21)

Claims re-read against code before writing, **as of `edead79`** (no secret printed; keys compared by SHA-256 prefix). Detail of the items that concern open weaknesses is withheld (D-023). Items 1 to 3 describe the audited state and have been superseded by FB-4 and FB-6 (control: see A3); items 4 and 5 are withheld without being superseded:

| # | Claim | Result |
|---|---|---|
| 1 | Firebase initialisation robustness (OI-001) | CONFIRMED as of `edead79`; control: see A3; details withheld (D-023) |
| 2 | iOS Firebase plist reference in the Xcode project (OI-001) | CONFIRMED as of `edead79`; control: see A3; details withheld (D-023) |
| 3 | Firebase plugin behaviour at initialisation and default-app availability to the other call sites (OI-001) | CONFIRMED as of `edead79`; control: see A3; the `ios_native.md` statement on this point is corrected; details withheld (D-023) |
| 4 | Firebase identity consistency across the platform files (OI-003) | CONFIRMED; details withheld (D-023) |
| 5 | Google server client id handling (configuration) | CONFIRMED; details withheld (D-023) |
| 6 | `cloud_firestore` zero imports; `firebase_auth` imported by one file | CONFIRMED |
| 7 | Push notification handling and topic lifecycle (OI-023, SA-024, SS-6) | CONFIRMED with refinements; details withheld (D-023) |
| 8 | Store Syria authentication, OTP, social-login, device-token and push-sender gaps (ids in B) | CONFIRMED; wording of two points corrected by the review below; details withheld (D-023) |
| 9 | OD-9 (Store Syria secrets handling) | CONFIRMED, raised as an owner decision; details withheld (D-023) |

**Independent review (2026-10-21, head `edead79`).** Re-checked against code and corrected in place; the evidence reports named here were not edited and are stale on these points:

| # | Finding | Action |
|---|---|---|
| R1 | The reference table named head `28340be` and called the code diff "empty"; head is `edead79` and `lib/` changed in `c567fd8` and `7e9c58a` | lineage row rewritten |
| R2 | Line numbers shifted by those commits in two files | kept line references re-based; those that located a weakness are withheld (D-023) |
| R3 | Apple credential logging was reported as still present (also in [git_history_secrets.md](../discovery/evidence/integrations/git_history_secrets.md) section 1, stale); `c567fd8` fixed it | A5, C5 and phase 1 now say IMPLEMENTED |
| R4 | A Store Syria authentication finding (GAP-024) was imprecise | B row corrected; details withheld (D-023) |
| R5 | A Store Syria authentication finding (GAP-025) was imprecisely worded | B row corrected; details withheld (D-023) |
| R6 | "No secret in repo or history" overstated: no server-side secret, but the handling of client-side identifiers is tracked as OI-008 | header paragraph corrected |
| R7 | Unchanged and re-confirmed: locked versions (`firebase_core` 4.15.0, `firebase_messaging` 16.7.0, `firebase_auth` 6.7.0, `cloud_firestore` 6.10.0), eight token call sites, Store Syria HEAD `1eebc721`, all relative links resolve, gitleaks 0 findings | none |
| R8 | Final review of the branch (head `4bd3b48`): this document contradicted itself and the code (Parts A, B and F in the present tense and Part C "nothing implemented" against the C1 status table; the build check described as comparing all `FIREBASE_*` defines when it compared three) | status line, part A banner, A1/A2/A3 and F items 1-3 now say "as of `edead79`"; C1 and D mark what FB-3..FB-6 implemented; the build-check row lists exactly what is compared |

---

## Evidence index (paths and retained product anchors)

This index lists paths and the retained `:line` product anchors. Line numbers that locate weaknesses are withheld (D-023). The anchors that remain point at plain product code and are as of `edead79` (VERIFIED 2026-10-21); later commits moved many of them and they were not re-based: `lib/main.dart` (the Firebase initialisation is now `initializeFirebase`, `:137`), `lib/firebase_options.dart` and `ios/Runner.xcodeproj/project.pbxproj` (FB-4..FB-6), `lib/utill/app_constants.dart` (API-1 moved the endpoint paths to `lib/core/network/legacy_endpoints.dart`), `lib/core/config/app_build_config.dart` and `white_label/dev.json` (both rewritten under D-023), and the native files listed below (template identity, D-023). Re-locate by symbol, not by number.

App: `lib/main.dart` · `lib/firebase_options.dart` · `lib/core/config/app_build_config.dart:34-47,56-58,152-163` · `lib/core/config/feature_capabilities.dart:40-57` · `lib/features/auth/controllers/auth_controller.dart:420-441,489-597,698-760` · `lib/features/auth/domain/repositories/auth_repository.dart:92-120` · `lib/features/auth/widgets/social_login_widget.dart` (Facebook entry guarded by `if (false …)`; Apple request built from `authorizationCode` and the identity token) · `lib/features/auth/controllers/google_login_controller.dart` · `lib/features/auth/screens/forget_password_screen.dart` · `lib/features/auth/screens/otp_verification_screen.dart` (6-digit PIN) · `lib/features/splash/controllers/splash_controller.dart` (topic subscription on config load) · `lib/features/splash/screens/splash_screen.dart` · `lib/helper/route_healper.dart` · `lib/features/splash/domain/models/config_model.dart:947-1046` · `lib/push_notification/notification_helper.dart:410-441` · `lib/utill/app_constants.dart:138,192-193,251,312-323` (endpoint constants, now `lib/core/network/legacy_endpoints.dart`; topic constants `topic`, `demoTopic`, `maintenanceModeTopic`, `themeUpdatesTopic` at `:312-323`) · `test/core/config/app_build_config_test.dart:42,49,102` · `test/core/firebase/firebase_initializer_test.dart` · `test/native/ios_template_test.dart`.
Native: `ios/Runner.xcodeproj/project.pbxproj` · `ios/Runner/AppDelegate.swift` · `ios/Runner/Info.plist` · `ios/Runner/Runner.entitlements` · `android/app/src/main/AndroidManifest.xml` (notification icon and channel metadata) · `android/app/build.gradle.kts` (line numbers of these three files withheld, D-023) · `white_label/dev.json:8-13`. The legacy-shop client files cited by earlier audits (`android/app/google-services.json`, `firebase.json`, both `GoogleService-Info.plist`) were removed from the tree (D-023).
Plugins: `firebase_core_platform_interface` 8.1.1 (package only; locators withheld, D-023).
Store Syria (`1eebc721`, read-only): the B table names the files of the capabilities it states: `routes/api.php` · `app/Http/Controllers/Api/AuthController.php` (login handler, GAP-020) · `app/Http/Controllers/Customer/Auth/CustomerLoginController.php` (web OTP reference flow) · `app/Services/FirebaseNotificationService.php` · `database/migrations/2023_12_15_112855_create_customers_table.php` · `composer.json`. Lines, and the paths that locate weaknesses, are withheld (D-023); see the owner's private security record.
