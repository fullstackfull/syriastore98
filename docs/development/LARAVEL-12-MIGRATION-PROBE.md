# Laravel 12 migration — isolated-branch probe (measured)

**Date:** 2026-12-08 · **Branch:** `claude/laravel12-migration-probe-*` (isolated; NOT the #144
candidate) · **Author:** engineering (assistant) · **Status:** measurement in progress.

**Why this exists.** The owner's 2026-12-08 authorization: *"If a major-version migration is
necessary, prepare and verify it safely in an isolated branch rather than performing an uncontrolled
upgrade."* The residual 40 `composer audit` advisories on the merge candidate require major-version
crossings (chiefly `laravel/framework ^12`). This document records what an actual Laravel-12
resolution requires and whether it is viable — measured on a throwaway worktree, with **no change to
the candidate branch** and **no ceiling raised**.

---

## 1. Resolution feasibility — RESOLVES (measured)

`composer update --with-all-dependencies --dry-run` against `laravel/framework ^12.0` **resolves to
an installable set** (exit 0, 361 package operations: 119 upgrades, 241 installs, 1 removal) after
exactly **five** direct-constraint bumps. Everything else — including the packages feared to be
blockers — resolved automatically.

### 1.1 The five constraints that must change
| package | from | to | why |
|---|---|---|---|
| `laravel/framework` | `^11.9` | `^12.0` | the migration itself (resolves to v12.75.0) |
| `yajra/laravel-datatables` | `^11.0` | `^12.0` | v11 pins `illuminate/view ^11`; v12 supports Laravel 12 |
| `tzsk/sms` | `^8.0` | `^9.0` | v8 caps `illuminate/support ^11`; v9.0.0 supports `^8…^12` |
| `milon/barcode` | `^11.0` | `^12.0` | v11 caps at Laravel 11; v12.0.0 supports `…^12.0` |
| `webklex/laravel-imap` | `^5.3` | `^6.0` | 5.3.0 pins old `nesbot/carbon`; Laravel 12 needs `carbon ^3.8.4`, 6.x allows carbon 3 |

### 1.2 The feared blockers that are NOT blockers (measured)
- **`santigarcor/laratrust` (the core auth system — Laratrust, per `CLAUDE.md` §1).** `8.5.6` is
  inside the existing `^8.3` constraint and already requires `laravel/framework ^10|^11|^12|^13`. So
  the migration needs only a **minor** bump (8.3.1→8.5.6), **no auth-package major rewrite**. (Do
  **not** jump to laratrust `9.0.0`: it requires Laravel **13** only.)
- **`laravel/socialite`** `^5.16` already resolves to v5.33.0 (`illuminate ^12|^13`) — no change.
- **`lab404/laravel-impersonate`** `^1.7` resolves to 1.7.8 (`framework …^12|^13`) — no change.
- **`pragmarx/google2fa-laravel`** `^2.2` resolves to 2.3.1 (`framework …^12|^13`) — no change.
- **`codexshaper/laravel-woocommerce`** v3.0.4 (locked) requires only `automattic/woocommerce` — it
  does not constrain illuminate/Laravel at all; framework-agnostic, not a blocker.

### 1.3 Notable version moves in the resolved plan
- `laravel/framework` v11.57.1 → **v12.75.0**
- `nesbot/carbon` 2.73.0 → **3.15.2** — a **Carbon 2→3 major**, the single most likely source of
  runtime breakage (date formatting/serialization, `diffInX` signatures, immutable defaults). This
  is the first thing the runtime verification below must exercise.
- `laravel/sanctum` v4.0.5 → v4.5.0 · `laravel/socialite` v5.16.0 → v5.33.0 · `phpunit/phpunit`
  stays 11.x (11.5.58).

---

## 2. Runtime verification — the real question (vendored WorkDo + first-party code under Laravel 12)

Resolution existing does **not** mean the code runs. 70 vendored `packages/workdo/` modules (which
this project may **not** edit as a shortcut, `CLAUDE.md` §2) plus first-party code must execute under
Laravel 12 + Carbon 3. This section is filled from a real install + suite run on the probe worktree.

### 2.1 Install — SUCCEEDED
`composer update --with-all-dependencies` installed the full set on the probe worktree; `php artisan
--version` reports **Laravel Framework 12.75.0**. (In this container GitHub *dist* zip downloads fail
proxy auth and composer falls back to source clones — slower, but it completes with exit 0. The
pre-existing psr-4 autoload warnings about two mislocated test-support/controller classes are present
on Laravel 11 too and are unrelated.)

### 2.2 Unit suite under Laravel 12 / Carbon 3 — 10,160 pass, 2 fail, 1 skip (measured)
`php artisan test --testsuite=Unit` → **10,160 passed (364,729 assertions), 2 failed, 1 skipped**,
732s. Both failures are **inventory/census drift or a vendored-module issue — not a first-party
framework-compatibility crash**, which is the result that matters: the 10,160 cover the real logic.

- `Tests\Unit\Kyc\KycExpirySweepCadenceTest > premise the application declares a schedule at all` —
  *"actual size 15 matches expected size 14"*: Laravel 12 registers **one additional built-in
  scheduled entry**, so the pinned schedule count moves 14→15. Pure census drift; re-pin the count.
- `Tests\Unit\Routing\EveryRouteActionExistsTest > every controller route points at a method that
  exists` — surfaces `App\Http\Controllers\MyFatoorahController@process`, a route action whose
  `process` method **does not exist** (confirmed by grep). This route is **WorkDo-injected** (see the
  note in `routes/web.php` recording that WorkDo overwrote `MyFatoorahController`), so it is in
  vendored territory this project may not edit (`CLAUDE.md` §2). Laravel 12's route enumeration makes
  the latent route→method mismatch observable; it is a **vendored-module defect**, not a regression
  this migration introduces, and must not be hidden in `KNOWN_BROKEN`.

So at the Unit level Laravel 12 + Carbon 3 run essentially clean. **Carbon 2→3 produced zero Unit
failures** — the date-handling code in `app/` tolerates the major.

### 2.3 Feature suite under Laravel 12 — measurement in progress
`php artisan test --testsuite=Feature` is running on the probe worktree (the Laravel-11 known-outcome
manifest is NOT applied — it is calibrated for Laravel 11, so this is a raw pass/fail census). Result
and any Carbon-3 / query-builder / HTTP-routing breakage will be recorded here.

<!-- FEATURE-RESULTS-PLACEHOLDER -->

---

## 3. Disposition (to be finalized after §2)

This probe is a **preparation + verification artifact**, not a merge. Whatever §2 shows:
- The five constraint bumps and the carbon 2→3 note are the concrete "prepared" plan.
- If the suites pass substantially, Laravel 12 is viable and can be scheduled as its own PR (clearing
  the residual advisories), never folded into the frozen #144 candidate.
- If vendored WorkDo modules break at runtime under Laravel 12 / Carbon 3 and cannot be fixed without
  editing vendored code, that is an **upstream bound**: the migration waits on WorkDo shipping
  Laravel-12-compatible module releases. That is a finding to report, not a gate to force.

The advisory ceiling on the candidate stays at 38; the residual advisories remain honestly red there
until this migration is completed and verified as its own change.
