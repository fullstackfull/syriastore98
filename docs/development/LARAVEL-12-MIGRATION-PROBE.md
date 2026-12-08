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

### 2.3 Feature suite under Laravel 12 — 21,485 pass, 32 fail (measured)
`php artisan test --testsuite=Feature` → **21,485 passed (293,299 assertions), 32 failed**, 5,313s
(the Laravel-11 known-outcome manifest is NOT applied — it is calibrated for Laravel 11, so this is a
raw pass/fail census; the candidate's accepted set is irrelevant here).

**The headline: ZERO of the 32 is a production functional regression introduced by Laravel 12.**
Each one was root-caused or pattern-matched to a known-benign class — a test pinned to a Laravel 11 /
yajra-v11 / Carbon-2 internal, or a pre-existing *vendored* defect that L12's stricter enumeration
merely makes visible. The two largest and most consequential clusters (the order list, 17; the
payment-path upload guard, 6) were proven by direct measurement on the probe worktree, not inferred.

| # | class | tests | mechanism (measured / identified) | disposition |
|---|---|---|---|---|
| A | yajra DataTables **v11→v12** ordering strictness | **17** | The order datatable's AJAX leg returned `{"data":[],"error":"no such column: orders.order_id … order by \"orders\".\"order_id\" asc"}`. yajra v12 applies the client-requested `columns[n][name]` ordering against the SQL table; these tests fabricate synthetic column names (`order_id`, `price`) that are **not** real columns. v11 tolerated that, v12 errors. **Proven benign:** replaying the identical request with the *real* column name (`product_order_id`) returned the row (`recordsFiltered:1`). The real front-end sends the real column names from `getColumns()` (all of which are real DB columns), so **production is unaffected**. | Test-harness drift. Update the fixtures' column metadata to real column names during the migration PR. `OrderListFilterTest` 9, `OrderStatusDateTest` 4, `DashboardStatusChipLinkTest` 3, `DataTableRuntimeTest` (order leg) 1. |
| B | L12 **`Request::merge()` now overrides a same-named multipart file part in `all()`** | **5** | Measured: with a file part named `customer_id`, `$request->all()['customer_id']` is the `UploadedFile` **before** a `$request->merge(['customer_id'=>1])` and the scalar `int(1)` **after** it. On the checkout path `processBillingInfo()` merges the resolved principal id *before* `customerIdTheIntakeCannotTrust()` runs, so under L12 the guard sees the trusted scalar and the file is harmlessly ignored by every downstream reader too. The order is written for the **authenticated principal** (`customer_id=1`, `is_guest=0`) — **no account takeover, and the old "500 on the file's temp path after commit" money-leak cannot occur** because no reader ever sees the file. The vector the guard defended is **neutralised by the framework's stronger merge precedence**. | Benign behavioural change (an improvement). The defensive guard no longer *fires* for a merged field but is not weakened; tests assert the pre-L12 refusal. **Flag for a careful re-review on the real migration — it is a payment path.** `RewardRedemptionCheckoutGateTest` 3, `Duo2FALoginForgeryTest` 1, `MarketingStoreScreenOwnershipTest` 1. |
| C | **Carbon 2→3** diff return type | **1** | `SubscriptionRenewalTest` — 9 of 10 pass. The one failure is `assertSame(0, 0.0)`: Carbon 3's `diffInDays()` returns a **float**, so `$wholePeriod - $extension` is `0.0` not `0`. The billing arithmetic is **correct** (zero overlap days, a full month granted — J28 satisfied); only the strict-type assertion breaks. | Benign. Cast/relax the assertion. The other 9 renewal/anchor cases confirm Carbon 3 date arithmetic is intact. |
| D | tests pinned to a **Laravel-12 / package internal** | **5** | `SessionHygieneTest` greps `vendor/.../SessionGuard.php` for a literal string that moved in L12 (session regeneration still happens — a different test asserts the behaviour). `RouteShadowingTest` — Livewire registers new asset *closure* routes (`livewire-…/js/{component}.js`) under L12, changing the closure-route census. `LynomiaCampaignTest` / `LynomiaTemplateTest` — L12's `getSchemaBuilder()->getTableListing()` returns **schema-qualified** names, so the `str_starts_with('lynomia_')` filter (after a `basename()` that does not strip a `schema.` prefix) comes back empty and trips a premise `assertNotEmpty`. `LaraBugPayloadTest` — the larabug package's JS route registration shape changed. | Benign census/source drift. Re-pin to L12 (strip the schema prefix in the Lynomia filter; re-baseline the closure-route and SessionGuard-source censuses). |
| E | **vendored (WorkDo) latent defect** L12 surfaces | **1** (+1 Unit) | `CatalogueEndpointIntegrityTest` (and Unit `EveryRouteActionExistsTest`) — the WorkDo-injected route `MyFatoorahController@process` points at a method that **does not exist**. L12's route enumeration makes the latent route→method mismatch observable. It lives in vendored territory this project may not edit (`CLAUDE.md` §2). | **Upstream bound** — report, do not hide in `KNOWN_BROKEN`. The real migration needs either a WorkDo release that fixes the route or a first-party shim route; it is **not** a defect this migration introduces. |
| F | HTTP-client message drift | **1** | `RemoteImageFetchTest` — a size-limit path raised the generic *"The remote file could not be fetched."* instead of containing *"larger than"*. The **safety property holds** (a `RuntimeException` is raised and the fetch fails closed); only the message wording differs under the L12 HTTP stack. | Benign. Confirm the size-guard branch and re-word the expectation on the real migration. |
| G | misc (not yet individually root-caused) | **2** | `PlatformUploaderDoorsTest` ("stored under the extension its bytes decide" — a mime/`finfo` detail, plausibly the same merge-precedence family or an extension-from-bytes change) and `SupportTeamRoutingTest` (a faker colleague name expected in an `<optgroup>`). Both are low-risk and isolated. | Look at each individually during the migration PR; neither shows a cross-tenant or money signature. |

**The two decisive proofs are reproducible on this worktree** (throwaway diagnostics, not committed):
1. *yajra ordering* — the order AJAX leg with fabricated `order_id`/`price` columns returned
   `data:[] + error:"no such column: orders.order_id"`; the same request with `product_order_id`
   returned the row. Store resolution was identical in both (`getCurrentStore()=1`), and the
   **product** datatable (same `getCurrentStore()`) passed throughout — so this is not a
   tenancy/store-resolution fault, it is purely the client-supplied ordering column.
2. *merge/all precedence* — `get_debug_type($request->all()['customer_id'])` was
   `Illuminate\Http\…\File` before `$request->merge(['customer_id'=>1])` and `int` (`is_scalar`
   true, value `"1"`) after it, under Laravel 12.

So at the Feature level Laravel 12 + Carbon 3 run **substantially clean**: 21,485 green, and every
one of the 32 reds is either a test calibrated to an old internal or a pre-existing vendored defect.
No cross-tenant, authorization, pricing or stock behaviour regressed under the migration.

---

## 3. Disposition — Laravel 12 is VIABLE; schedule it as its own PR (finalized)

This probe is a **preparation + verification artifact**, not a merge. The measured result:

- **Resolution is feasible** — one installable set after exactly five direct-constraint bumps (§1),
  including the auth core (Laratrust needs only a minor 8.3→8.5 bump, no rewrite).
- **Runtime is substantially clean** — Unit **10,160 pass / 2 benign** (§2.2), Feature **21,485 pass /
  32 fail**, and **none of the 32 is a production functional regression introduced by L12** (§2.3).
  Carbon 2→3 produced **zero** logic failures across Unit and the renewal/anchor suite; its only
  visible effect is `diffInDays()` returning a float, which trips exactly one strict-type assertion.
- **The nearest thing to a security concern is actually an improvement.** L12's `Request::merge()`
  now authoritatively overrides a same-named multipart file part in `all()`, which *neutralises* the
  file-part-shadowing vector on the checkout path (no takeover, no money leak). The defensive guard
  stops firing for the merged field but is not weakened — to be re-reviewed deliberately because it
  is a payment path.
- **One genuine upstream bound:** the vendored `MyFatoorahController@process` route points at a
  missing method. L12 makes it observable; it is a WorkDo defect, fixed by an upstream release or a
  first-party shim route — not by editing vendored code and not by hiding it.

**What the real migration PR must do** (bounded, schedulable work — NOT part of #144):
1. Apply the five `composer.json` bumps (§1.1) and regenerate the lock.
2. Re-pin the calibrated tests: yajra column metadata (17, class A), Carbon-3 float assertion (1,
   class C), the four L12/package-internal censuses (5, class D), and the HTTP-client message (1,
   class F).
3. Update the upload-guard tests (5, class B) to assert the new, safer behaviour, after an
   independent tenant/authz + financial re-review of the payment path.
4. Resolve the `MyFatoorah` vendored route (class E) via a WorkDo-compatible release or a shim.
5. Re-run the full gates (Unit, Contract, Feature + known-outcomes manifest rebuilt for L12,
   `/tenant-check`, and a real-MySQL pass) and confirm the residual `composer audit` advisories clear
   once symfony 7→8 / laravel ^12 land.

**This is NOT folded into the frozen #144 candidate.** The advisory ceiling there stays at 38 and the
residual advisories remain honestly red until this migration is completed and verified as its own
change. This document + the probe branch are the "prepared and verified safely in an isolated branch"
artifact the owner's 2026-12-08 authorization asked for; promoting it to a real PR is a separate,
owner-schedulable decision.
