# Health data ownership (OI-067) — the module is retired (D-044)

Status: **HISTORICAL, except section 8.** The Health Tools module was retired
by owner decision D-044 in session 13, and the code this document describes —
the owner-scoped Hive stores, `health.db`, the free-text preference key, the
alarm withdrawal on logout — was removed with it. Nothing in the application
reads or writes health data any more.

Two things keep the document: it is the only record of what the application
stored, up to and including the build that removed it; and **section 8 is
live** — what happens to data already on a device, which the retirement
deliberately did not delete.

Read sections 1 to 7 as history, in the present tense of the build that had
them. What is no longer true in them: "the implemented policy", "the module
stays closed pending an owner decision", and every reference to enabling the
module. OI-067's two remaining items — activation behind the capability gate,
and encryption at rest — are **cancelled as superseded**: there is no feature
left to activate or encrypt.

The health tools keep their data on the device. This document says **whose**
data it is, what happens to it when a session ends, what happens to data that
was written before ownership existed, and what "protected at rest" does and
does not mean here.

## 1. What the data is

| Surface | What it holds | Where |
|---|---|---|
| 7 Hive stores | medication list, water goal and streak, BMI height/weight/target and 7-day weight history, sleep times and history, cycle start and length, challenge points, blood-sugar readings | `bmi`, `water`, `medications`, `sleep_tracker`, `period_tracker`, `health_challenges`, `health_readings` |
| 1 SQLite database | daily summary (water, sleep, mood, steps, calories, weight, score) and a record history (blood pressure, blood sugar) | `health.db`, tables `daily_health_summary`, `health_records_history` |
| 1 preference key | **free text**: chronic conditions, allergies, past surgery, current medication, personal notes | `health_records` |
| OS-held schedule | medication alarms whose title and body are the drug and dose the user typed | `medication_channel`, `health_reminders` |

This is health information about an identifiable person. It is the most
sensitive data the application stores locally.

## 2. What was wrong

Every surface above was **per device**, not per user:

* each Hive store was opened by a bare literal name, so the same drawer was
  shared by everyone who signed in on that phone;
* `health.db` had no user column and no delete path;
* the free-text records lived under one global preference key;
* the medication alarms were never cancelled — nothing in `lib/` called any
  `cancel`, and a schedule survives logout **and** a restart, because the
  operating system holds it.

The session teardown (`SessionTeardown`) removed the token, the Dio session,
the login preference keys and the HTTP cache rows, and touched none of this.
So on a shared phone the next person to sign in opened the previous person's
medication list, and their alarm went on announcing it from the lock screen.

## 3. The ownership rule

One owner at a time, decided from what is on the device **at the moment a
store is opened** — not pushed in at login, so an account switch is caught
even if nothing called a setter.

| On the device | Owner |
|---|---|
| login token **and** account id | that account (`signedIn`) |
| login token, **no** account id | **nobody** — every store is refused |
| no token, guest id present | that guest (`guest`) |
| neither | **nobody** — every store is refused |

The owner key is `sha256(salt \| kind \| identity)`, truncated, with a
per-install random salt in `SharedPreferences` (`health_owner_salt_v1`). It
is used as the suffix of each store name, of the database file name and of the
preference key. Consequences, all deliberate:

* the key is opaque: a store name, a file listing or a log line reveals no
  account id, phone number or e-mail (requirement 9);
* it is stable for one account on one install, so the same person keeps their
  own history across logins;
* the same account on two installs gets different keys — these stores are
  device-local and are not synchronised, so that costs nothing;
* a guest and an account whose id happens to be the same string get different
  keys (the kind is part of the input).

**Not** the bearer token (it changes on every login, so the user would lose
their own history, and a credential has no business in a file name) and
**not** the e-mail address (only stored with "remember me", and it is
somebody's identity).

"Signed in but not identified yet" is the fail-closed case: the token is
there, the profile has not come back, and the app does **not** know whose
data this would be. It refuses rather than deciding on no evidence.

`lib/features/profile/controllers/profile_contrroller.dart` now records the
account id (`AppConstants.userId`) when the profile arrives; before this
session it was computed into a field on a controller registered as a factory
and dropped. A profile that arrives without an id writes nothing.

## 4. Ending a session

`HealthStorageGateway.release()` is called by `SessionTeardown` (logout, and
the 401 path), and:

1. raises an epoch **synchronously, before any `await`** — every handle a
   screen is already holding stops working at that instant, which is what
   makes an un-awaited logout safe (requirement 5);
2. closes the Hive boxes and the SQLite database, forgetting the cached
   handle, so a query after an account switch cannot be served from the
   previous owner's file;
3. cancels the medication alarms — both the schedule and anything already
   displayed — for the health channels only, never the merchant's own push.

A reminder left by a **different** owner is also cancelled at open time,
including after a restart: the last owner is recorded on the device, so the
same person coming back keeps their own alarms (that is the feature) and
anybody else's are withdrawn before the first store opens.

**It deletes nothing.** A logout ends a session; it does not destroy the
owner's records, which are there when they sign in again. Account deletion is
a separate concern and is not implemented here.

### Re-arming reminders

Cancelling on logout means a signed-out user's alarms do not fire. Re-arming
them when that owner signs back in is **not implemented** and is an explicit
item in the enabling checklist (§7): today the schedule is written only when
the user edits a medication.

## 5. Data written before ownership existed (policy)

The seven Hive stores, `health.db` and the global `health_records` key may
exist on a device that ran an older build. **Their owner is unknown and
unknowable**: nothing recorded who wrote them, and on a shared phone they may
be a mixture of several people's data.

The implemented policy is **fail closed**:

* the new owner-scoped stores start empty;
* the legacy stores are **never read, never written, never migrated and never
  deleted** by the application (`HealthStorageScope.findLegacyUnscopedStores`
  reports their presence and nothing else);
* assigning them to whoever signs in first would be a guess, and the one
  guess that cannot be undone — it would hand one person another's medical
  history, which is exactly the defect being fixed.

Recovery, if the owner wants it, requires a user-visible decision and is
**not** a silent migration. The options, in order of preference:

1. **Leave them.** Costs some disk; nothing else. Recommended for the
   template, which has never shipped.
2. **Offer an import.** The signed-in user is shown what is there and asked
   "is this yours?" before anything is copied into their store. Only
   defensible on a single-user device, and it still shows one person's data
   to whoever answers — so it needs an explicit owner decision.
3. **Delete on first run of the new build.** Clean and irreversible; it
   destroys real data the user may want.

Not decided here: this is a product decision, recorded as an open item
(`OI-067` closure notes and `docs/project/OPEN-ISSUES.md`). The template has
no users, so no device in existence is affected today.

## 6. Protection at rest — what is actually true

**The data is not encrypted.** Hive supports an encrypted box, SQLite can be
encrypted with an extension, and neither is in use.

Why not, honestly: a cipher needs a key, and a key stored next to the data
protects nothing. The key belongs in the platform keystore
(`flutter_secure_storage` or the platform APIs directly), and this project has
no such dependency. Adding one requires the tooling rule's gate — source,
licence, install-script and telemetry review, pinned version, registry entry
— which is a separate, deliberate change, not a side effect of a storage fix.

What is true today:

* the data is in the application's private storage, which on Android is
  readable only by this application's UID on a non-rooted device, and
  `android:allowBackup="false"` keeps it out of ADB and cloud backups;
* a rooted device, a device-level compromise, or a platform backup path that
  ignores the flag defeats this entirely;
* **nothing here resists an attacker with the device and root.** Claiming
  "encryption at rest" would be false.

Recommended next step, if the owner wants encryption: a pinned secure-storage
dependency, a per-install key in the platform keystore, `Hive.openBox` with a
cipher and an encrypted SQLite build — and a migration for data written
before it, which is the same problem as §5 and should be decided with it.

## 7. The module stays closed

OI-067 is a storage fix. It is **not** a decision to ship the health tools,
and it does not enable them:

* nothing outside `lib/features/health/` constructs `HealthHomeScreen`;
* no route in `lib/helper/route_healper.dart` points at the module;
* `AppFeature.healthTools` exists and, like every capability, defaults to
  **enabled** (feature preservation) — so the flag is not what holds the door;
  unreachability is, and `test/features/health/health_storage_ratchet_test.dart`
  holds it there.

Before the module is reachable, all of these are required:

1. the device checks in `docs/project/DEVICE-SMOKE-TESTS.md` for storage
   isolation (two accounts on one device, logout, restart, alarm withdrawal),
   run on real hardware;
2. a decision on §5 (legacy data);
3. a decision on §6 (encryption at rest);
4. medication reminders re-armed on sign-in (§4);
5. a product decision on the module itself — which screens ship, in which
   verticals, with what medical disclaimer, and the content provenance in
   `docs/discovery/07-DEPENDENCY-AUDIT.md` resolved.

## 8. Where the code is

| Thing | File |
|---|---|
| ownership primitive, epoch, legacy inventory | `lib/core/health_storage/health_storage_scope.dart` |
| who the owner is, scoped names, session end | `lib/core/health_storage/health_storage_gateway.dart` |
| what a screen does with a refusal | `lib/features/health/widgets/health_store_host.dart` |
| the owner-scoped database | `lib/features/health/data/health_database_helper.dart` |
| alarm withdrawal policy | `lib/features/health/domain/services/notification_service.dart` |
| account identity recorded | `lib/features/profile/controllers/profile_contrroller.dart` |
| session teardown hook | `lib/features/auth/domain/services/session_teardown.dart` |
| wiring | `lib/di_container.dart` |

Tests: `test/core/health_storage/` (ownership, the logout race, restart,
legacy stores, key opacity, storage errors), `test/features/health/`
(the owner's story through the real `SessionTeardown` over real Hive, screen
behaviour, the ratchets, the reminder policy).

## What is not verified here

* **No device run.** Every test above is a Dart test on the host. Hive file
  layout, SQLite file placement, `allowBackup`, and above all whether
  `cancelSchedulesByChannelKey` actually withdraws an armed alarm are
  platform behaviour and are listed as device checks.
* **iOS**: nothing in this area is verified at all (no macOS, no Xcode in
  this environment).
* The §5 and §6 decisions are the owner's and are not made here.

## 8. After the retirement: data already on a device (D-044)

The retirement removed the code, not the files. On a device that ran a build
with the module, the stores in section 1 can still exist, and nothing in the
new build will touch them: there is no code left that knows their names.

**Who is affected today: nobody.** The template has never shipped and no
merchant application has ever been published from it, so no device in
existence holds any of this data. This section is a policy for a case that
does not exist yet, written now because the decision is easier to make while
the facts are fresh than after the first complaint.

**If a merchant ever ships an update over a build that had the module**, the
options, in order of preference:

1. **Leave the files.** They are inert — unread, unwritten, unreachable — and
   cost some private storage. The user can remove them themselves by clearing
   the app's data or reinstalling. Recommended.
2. **Offer a deletion.** A one-time screen that says what is there and deletes
   it on the user's word. Defensible, and it needs the code that reads the
   store names, which this repository no longer has.
3. **Delete silently on first run.** Rejected as a default: it destroys
   medical records the person may want, with no way back and no notice. It
   needs an explicit owner decision per merchant, not a template default.

**The one residue that is not a file.** Two things lived outside the app's
storage:

* **Scheduled medication alarms.** They cannot fire after such an update
  (INFERRED, not device-verified — it would need an installed old build, and
  none exists): Android drops an app's alarms when the package is replaced,
  the receiver the plugin registered is no longer in the package, and
  `RECEIVE_BOOT_COMPLETED` is gone, so a reboot cannot restore them either.
* **Notification channels do survive an update.** Android keeps a channel
  until the application deletes it or the data is cleared, so an upgraded
  install would still show the reminder channels in the system notification
  settings, with nothing ever posting to them. Deleting a channel by id is a
  single call and destroys no user data; it is **not implemented here**,
  because there is no install to clean up. If a merchant ever ships that
  upgrade, this is the one piece of code to add, and it belongs with their
  upgrade rather than in a template that never had the channels.
