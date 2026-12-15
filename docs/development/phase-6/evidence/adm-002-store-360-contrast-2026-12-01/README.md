# `ADM-002` — the Store 360 screens, measured in four combinations

**2026-12-01.** `ADM-002`'s gap (a) is the only thing that kept the row unpromoted, and it named
itself precisely: *"the two screens have had no four-combination (AR/EN × light/dark) visual
capture and **the contrast harness was not run**; bilingual *content* is asserted, bilingual
*appearance* is not."* It has now been run.

## Result

```
node tests/Support/bin/measure-superadmin-premium-live.cjs \
     --base http://127.0.0.1:8947 \
     --surfaces /platform/stores,/platform/stores/1

surfaces requested         2
combinations               4 (light-en, dark-en, light-ar, dark-ar)
measured (surface x combo) 8 of 8
premise failures           0
unreachable                0
contrast findings          0 in 0 groups
                                                                   PASS
```

| surface | light-en | dark-en | light-ar | dark-ar |
|---|---|---|---|---|
| `/platform/stores` | 0t/0c/0i | 0t/0c/0i | 0t/0c/0i | 0t/0c/0i |
| `/platform/stores/1` | 0t/0c/0i | 0t/0c/0i | 0t/0c/0i | 0t/0c/0i |

`t` text, `c` control label, `i` icon. Backgrounds observed: `rgb(249,250,251)` light,
`rgb(34,36,44)` dark; direction `ltr` for `en` and `rtl` for `ar`; the operator resolved as
`operator@example.test`, `type=super admin`. **`APP_DEBUG=false`** — the server banner prints the
setting the run used, and `.phpdebugbar` is excluded by ancestor, which is the control CLAUDE.md
names rather than subtracting a constant number of badges.

## The thing this run refutes is my own

I had recorded a lead rather than a finding, deliberately: both views draw their data in
`<table class="table">` — the vendored Bootstrap class — while `platform/approvals`,
`platform/maintenance`, `platform/feature_control` and `platform/content/index` all use
`.ss-table`; and over the comment-stripped design system **`.ss-table` has 29 rule blocks, 7 of
which set a colour, while the host `.table` has ZERO**.

Those counts are correct. **The inference from them was wrong.** `text-fail=0` on both screens in
**both** dark combinations: the vendored dark sheet styles `.table` to AA here, and the design
system's silence about it costs nothing on these two screens. **The class is not swapped** — which
is the lead's own instruction being obeyed, not overridden. CLAUDE.md's rule that *a quick colour
probe is NOT the instrument* generalises: counting how much CSS a class receives measures
attention, not contrast.

## Two findings in the instrument itself, not in the product

### 1. `--surfaces` could pass having measured nothing

The first run of this slice printed:

```
surfaces requested 0 - measured 0 of 0 - contrast findings 0            PASS
```

…because `/platform/stores` was not in the harness's hand-typed surface list, so `--surfaces`
filtered to the **empty set** and every assertion downstream was trivially satisfied. Exit 0.

That is CLAUDE.md's first named failure mode, and the same shape as `mutate.py`'s *"the filter
matched NO TEST, so this run proves nothing"* guard — which exists because six mutations once
reported SURVIVED against code that had not been mutated. An unknown `--surfaces` name is now a
**hard failure, exit 2**, printing the unknown names and the list's known spellings.

### 2. Five surfaces met the list's own derivation rule and were not on it — the second time

The list's docblock says it is *"DERIVED FROM THE ROUTE TABLE, NOT CHOSEN BY EYE"*. It was, once;
it is a hand-typed list now, and `NAV-004`'s own note directly above records **four** screens that
met the rule and were missing. **Five more had accumulated**, from three further workstreams, every
one a `PlatformOperatorOnly` page-rendering GET:

| surface | owner |
|---|---|
| `/platform/stores` | `ADM-002` |
| `/platform/stores/1` | `ADM-002` |
| `/platform/feature-control` | `CTRL-001`/`002` |
| `/platform/maintenance` | `CTRL-003` |
| `/platform/support-access` | `SUPPORT-004`(b)/`SUPPORT-005` |

All five added. **This is why `ADM-002`'s gap (a) existed at all**: the screens were built, gated,
tested and navigable, and the instrument that would have measured them did not know they existed.
`OperatorPlatformNavigationTest` solved exactly this problem for the *sidebar* by COMPUTING the set
from the booted route table so a new screen joins the census by itself and reddens it. **This
harness has the same problem and no such mechanism, and that is recorded rather than fixed here** —
it is a `.cjs` script that needs a browser and a dev server, so it cannot be a PHPUnit ratchet
without inverting the dependency. Naming it is the honest stopping point.

## The off-origin aborts are non-zero, and the harness says that needs checking

The run reports **9 aborted off-origin requests per combination**. The harness's own note says:
*"MEASURED on this instance before this block existed: zero off-origin requests on all 25 surfaces
… If it ever becomes non-zero, the aborted resource may change font metrics and therefore the
large-text floor, and the baseline must be retaken."* **That note is now stale**, and the
resources are not these screens': they are five pre-existing vendored CDN references the WorkDo
chrome loads on **every** admin page —

| resource | where | kind |
|---|---|---|
| `unpkg.com/nprogress@0.2.0/nprogress.css` | `partision/head.blade.php` | stylesheet |
| `unpkg.com/nprogress@0.2.0/nprogress.js` | `partision/head.blade.php` | script |
| `unpkg.com/leaflet/dist/leaflet.css` | `layouts/app.blade.php` | stylesheet |
| `cdnjs…/pickadate.js/3.5.3/picker.js` | `partision/footerlink.blade.php` | script |
| `cdnjs…/pickadate.js/3.5.3/picker.date.js` | `partision/footerlink.blade.php` | script |

**Measured rather than argued**, because the hazard the note names is specific. Both stylesheets
were fetched and parsed with comments stripped:

- **`@font-face` count: 0 in both.** The named hazard — aborted fonts changing metrics and
  therefore the large-text floor — cannot occur.
- **Rules setting `color` or `font-*` outside their own widget namespace: 0 in both.** Everything
  `nprogress.css` styles is under `#nprogress`; `unpkg.com/leaflet/dist/leaflet.css` without a
  version is a **46-byte redirect stub** (`Redirecting to /leaflet@1.9.4/dist/leaflet.css`) and
  carries no rules at all.
- The two `cdnjs` files are a date-picker's JavaScript and restyle no text they are not bound to.

Egress to both hosts works from this container (both answered 200 to `curl`), so the abort really
does remove them — the check above is what makes the measurement sound, not their absence.

## Reproducing

The fixture in the main checkout was **0 bytes** when this was run — the destruction
`serve-dev.sh` warns about, and it is gitignored so `git status` says nothing. Rebuilt from the
canonical recipe, with every variable **prefixed and never exported** (exporting them points the
whole test suite at this file and empties it):

```bash
rm -f database/p2dev.sqlite && touch database/p2dev.sqlite
DB_CONNECTION=sqlite DB_DATABASE=$PWD/database/p2dev.sqlite php artisan migrate --force
APP_ENV=local DB_CONNECTION=sqlite DB_DATABASE=$PWD/database/p2dev.sqlite CACHE_STORE=file \
    php artisan tinker --execute="require base_path('database/seed-p2dev.php');"
APP_ENV=local DB_CONNECTION=sqlite DB_DATABASE=$PWD/database/p2dev.sqlite CACHE_STORE=file \
    php artisan tinker --execute="require base_path('database/enable-p2dev-modules.php');"
APP_ENV=local DB_CONNECTION=sqlite DB_DATABASE=$PWD/database/p2dev.sqlite CACHE_STORE=file \
    php tests/Support/bin/grant-dev-operator-role.php
touch storage/installed

PORT=8947 docs/development/phase-2.5/tools/serve-dev.sh      # leave running
PLAYWRIGHT_BROWSERS_PATH=/opt/pw-browsers \
  node tests/Support/bin/measure-superadmin-premium-live.cjs \
       --base http://127.0.0.1:8947 --surfaces /platform/stores,/platform/stores/1
```

`seed-p2dev.php` refuses outside `local`/`testing`, hence `APP_ENV=local`. **This block already had
that prefix and is correct — recorded here because a 2026-12-02 sweep for the missing prefix
initially named this file as an offender and then withdrew it: the prefix is on the previous
PHYSICAL line of a shell continuation, so a line-by-line check reads it as absent. The ratchet that
enforces the prefix (`StorefrontFixtureStoreSetIsReproducibleTest`) now joins continuations before
testing, and this block is its control case.**

> **DO NOT SUBSTITUTE THE PHASE 03 FIXTURE RECIPE FOR THIS ONE: `/platform/stores/1` WOULD BE A
> DIFFERENT STORE.** This block runs `artisan migrate --force`, with **no `--seed`**, so
> `DatabaseSeeder` never issues its own two stores and `seed-p2dev.php`'s `Damascus Textiles` is
> **store 1** — measured 2026-12-02 on a clean database: `seeded: merchant=2 store=1`. The Phase 03
> storefront recipe (`docs/development/phase-3/tools/seed-storefront-fixture.php`) runs
> `migrate:fresh --seed`, which issues `my-store` (1) and `stylique` (2) first, so the same store
> becomes **3** — measured in the same session. The harness invoked below hard-codes
> `/platform/stores/1` and `measure-superadmin-premium-live.cjs` documents that id as *"the
> fixture's only store"*, so running the Phase 03 recipe and then this harness would photograph
> `my-store` under this document's name and satisfy every premise the harness asserts. The two
> recipes are not interchangeable and neither is wrong; this is the only Phase 06 evidence file that
> names a store id, which is why the warning is here and not in its siblings. `PORT=8947` because
`8899` was already serving **another worktree** — the harness's own note records a lane measuring
the wrong repository that way and getting "0 contrast failures" from a completely unstyled page.
`PLAYWRIGHT_BROWSERS_PATH=/opt/pw-browsers` because the browsers are installed outside the
worktree.

## What `ADM-002` still needs, and it is not engineering

Gap (a)'s **contrast half is discharged**. What remains: **(d) human acceptance** — nobody has
looked at these screens; **(c)** `GAP-358`, the deliberately pinned `StoreController::show()`
stub; and the owner-facing presentation of both screens. The second half of the row's next action,
removing one of the two `Route::resource('stores', …)` declarations, was done separately and is
recorded above the survivor in `routes/web.php`.

---

## Addendum, same day: the drift is now impossible to repeat silently

The second finding above — *five surfaces met the list's own derivation rule and were not on it, the
second time* — was recorded as **not fixable in PHPUnit**: *"it is a `.cjs` needing a browser and a
dev server, so it cannot be a PHPUnit ratchet without inverting the dependency."*

**That was wrong, and it conflated running the harness with reading its list.** The guard needs
neither a browser nor a server: it needs the route table, which `TestCase` boots, and the list's
text, which is a file. `tests/Feature/Ui/OperatorContrastSurfaceCensusTest.php` is that guard.

### Measured before building, because "statically parseable" is a claim about the file

Between `const TIER_A = [` and `const surfaceFilter` there is **no spread of a variable, no
`concat`, no `map` over anything but the three literals, no template literal and no `require`** —
every entry is a literal array whose first element is a single-quoted string. Cross-checked by
*executing* the slice in node and comparing the count: the regex parse and node's own `ALL` both
read **37**, and that figure is a premise, so a future rewrite into computed form reddens instead
of quietly emptying the census.

### The rule it encodes is the harness's, not the sidebar census's

`OperatorPlatformNavigationTest` takes `platform/<one segment>` with no parameter, because a
parameterised sub-page has no address to put in a menu. A contrast harness needs the opposite: the
detail screen is where the data renders. So this rule is **a GET + carrying `PlatformOperatorOnly`
+ that renders a page**, with no prefix or depth condition, and a parameterised route is matched by
**shape** (`platform/stores/{store}` is covered by `/platform/stores/1`).

### What it found on its first run

Eleven routes with no surface. Each was classified **by reading the handler**, never from the uri:

| route | verdict |
|---|---|
| `order_approve/{id}`, `order_reject/{id}`, `refund/{id}/{user_id}` | GETs that **write**; every return is `redirect()->back()`. No page. |
| `platform/analytics/export` | a download; the harness's own rule excludes exports by name. |
| `super-admin/lynomia-integration/links/{link}/remote-health` | every return `response()->json()`, both error arms included. |
| `zid/{storeId}/orders`, `zid/{storeId}/webhooks` | route-file closures returning `->json()`. |
| `plan-coupon/create`, `plan-coupon/{plan_coupon}/edit` | **false findings — a defect in my matcher**, see below. |
| `platform/incidents/{incident}` | **real**: `→ view('superadmin.platform_incidents.show')`. |
| `platform/documentation/{category}/{article}` | **real**, but not the admin chrome. |

**A name is no guide**, which is the reason each verdict names the return statement:
`platform/incidents/{incident}` sounds like an action and renders a full page, while
`order_approve/{id}` sounds like a page and renders nothing.

### Two corrections to the census itself, both caught by its own output

**A Tier C entry's uri is not a uri.** `['/plan-coupon#create', …, '/plan-coupon', '[data-url*=
"plan-coupon/create"]']` — the first element is a *label*, and no route has it. The real uri is in
the **trigger**, already filled with the fixture id, so it is read from there rather than
reconstructed; guessing that `#create` means `/create` would have been wrong for `/stores#user-create`,
whose uri is `stores/user/create`. The first attempt at this fix scanned the wrong array and
changed no output at all — *a correction that changes no output is a correction that did not run.*

**A surface and a uri it covers are two different things.** Folding the triggers into
`declaredSurfaces()` made the parse premise read 40 where node read 36, so the premise that exists
to catch a *shrinking* census began failing on one that had grown correctly.

### `platform/incidents/{incident}` is now measured, and clean

```
--surfaces /platform/incidents/1,/platform/stores,/platform/stores/1
measured (surface x combo) 12 of 12 | premise failures 0 | contrast findings 0      PASS
```

### The documentation preview is a real screen this harness cannot measure

It renders `platform.docs.article` in the **public** platform layout. Measured on the live page:
`data-ss-theme="auto"`, which follows `prefers-color-scheme`, where this harness drives the admin's
`cust_darklayout` **setting** — so both dark combinations fail its own theme premise (2 of 4
measured) and neither dark reading would be of a dark page.

Its two light findings are **a blind spot in the instrument, not a defect**, and the chain is
measured end to end: the walk reads `getComputedStyle(e).backgroundColor` and composites upward;
`.ss-ps-brand__mark`'s background is `var(--ss-brand-gradient)`, a `linear-gradient`, so
`backgroundColor` is `rgba(0,0,0,0)` and the walk composited through to the white header behind it —
hence `1:1, rgb(255,255,255) on rgb(255,255,255)`. The real stops measure white on `#335da8` at
**6.42:1** and white on `#0eafd2` at **2.60:1**, and the glyph is an `aria-hidden="true"` logotype
mark with the brand **name** as real text immediately beside it, which SC 1.4.3 exempts. Grepped:
`--ss-brand-gradient` has exactly **one** CSS consumer and that class exactly **one** usage, so the
2.60:1 stop carries no other text anywhere. **No product change, and none made on a guess** — the
same discipline the `.table` lead above required.

So it is declared in `NOT_THE_ADMIN_CHROME`, a **second** category, because `NOT_A_SURFACE` means
*there is nothing to look at* and that would have been a false statement about a screen with
plenty to look at. Collapsing the two would hide a real screen behind a reason that does not apply.

### Proved it can fail

`tests/Support/bin/mutate-operator-contrast-census.py` — **9 mutations, all caught**: a surface
dropped from the list (the whole point), the parameterised detail surface dropped, the incident
detail dropped *while its index stays* (the shape that hid it), the parse reading nothing, the route
census finding nothing, the matcher ignoring segment values, the matcher refusing a filled
parameter, a declared exception naming a dead route, and the second category being ignored.

**One of those survived first and was the most useful.** Deleting the segment-**value** comparison
from the matcher — leaving it matching on segment **count** alone — left the census green, because
every operator route happens to have *some* declared surface of the same depth. The census cannot
see its own looseness, so `test_the_matcher_distinguishes_segment_values_and_parameters` supplies
the same-length-different-screen inputs the route table does not provide.

### What is still not guarded

The census proves every operator screen is **on the list**. It does not prove anyone **ran** the
harness, and it cannot: that needs a browser, a server and a fixture. The remaining gap is a
scheduled or gated run, not a list.

---

## Second addendum: can the harness run in CI? Measured, and the answer is one decision

The first addendum closed the list half and named what it did not close: *"this proves every operator
screen is ON the list. It does not prove anybody RAN the harness... The remaining gap is a scheduled
or gated run, not a list."* This is the scoping of that run. **No CI job was built** — see *The
blocker* below.

### 1. Two prior CI decisions already cover this ground, and both deferred it

`.github/workflows/ci.yml` has **no node, npm, npx, `setup-node` or browser step anywhere** —
measured, zero occurrences. It records the question twice:

> **THE BROWSER HALF IS DELIBERATELY NOT HERE.** `docs/design-system/tools/browser-checks.cjs`
> covers focus rings, tab order, RTL geometry and overflow at 7 widths — 66 checks that all passed
> during the handover — but it needs Playwright, Chromium and eight rendered fixtures. **Adding that
> to every run is a dependency and a runtime decision for the owner**, not something to slip into a
> security sprint. It stays a documented manual run.

> Committing the 42 MB, or **regenerating those captures in CI with a browser and a served
> application, is a separate decision** — recorded here rather than hidden behind a flag.

The Pillow precedent in the same file shows how that resolves: *"adding an image library to every run
was a dependency decision deferred to the owner. **THE OWNER MADE IT on 2026-11-11.**"*

### 2. The fixture is settled and needs no decision

`Tests\Support\DevFixtureDatabaseGuard::ALLOWED_FIXTURES` is `['p2dev.sqlite']` and the connection
must be `sqlite`. So SQLite is not merely *sufficient* — it is the **only permitted** target, and
**`J64(a)`'s MySQL refusal is not on this critical path at all.** No credential, no MySQL service
container.

Verified end to end, not assumed: the fixture was **destroyed and cold-rebuilt** from the documented
recipe and the harness then measured 12 of 12 cells with 0 premise failures.

### 3. The browser download is probably avoidable — measured

The harness calls `chromium.launch()`, i.e. Playwright's own build (**392 MB** on disk here; 283 MB
for the headless shell). But `/usr/bin/google-chrome` exists in this container, GitHub's
`ubuntu-latest` image ships Chrome, and **Playwright 1.63.0 drives it**: with
`channel: 'chrome'` against Google Chrome for Testing 158, the full list produced
**147 of 148 cells byte-identical** to the Playwright-Chromium run.

That would shrink the ask from a 392 MB download per run to `npm i playwright@1.63.0`. **Playwright
is not declared anywhere** — not in `package.json` (which is the unused Vite/Tailwind toolchain) and
not in the global npm root; it resolves here only from a container-level `/opt/node-tools`.

**The one-line `channel` option was added temporarily to take this measurement and then reverted**,
so the instrument is byte-identical for every other lane. It belongs with the decision, not ahead
of it.

### 4. The cost, measured rather than estimated

| step | measured |
|---|---|
| `php artisan migrate --force` (sqlite) | **72 s** |
| `seed-p2dev.php` | **28 s** |
| `enable-p2dev-modules.php` | **1 s** |
| `grant-dev-operator-role.php` | **2 s** |
| `php artisan serve` start | ~5 s |
| harness, whole list — 37 surfaces × 4 combinations = **148 cells** | **238 s** (Playwright Chromium) / **284 s** (system Chrome) |
| **total, excluding any npm/browser install** | **≈ 346–392 s, 6–6.5 min** |

Against CI's existing test time — Unit ~5 min and Feature ~32 min — that is **roughly +16 %**, not a
doubling. `npm i` and any browser download on a GitHub runner **cannot be measured from here** and
are the only unknown in the column.

### 5. THE BLOCKER, and it is not the runtime: one surface is non-deterministic

Comparing the two engines' 148 cells showed **one** disagreement — `/setting` in light-ltr, where
Playwright's Chromium saw **15 controls and 2 `.ss-btn--primary`** and system Chrome saw **13 and
1**. That looked like an engine difference. It is not. Three runs of `/setting` on the **same**
engine:

```
pw-chromium run 1: control-fail=0/15 ... .ss-btn--primary=2
pw-chromium run 2: control-fail=0/15 ... .ss-btn--primary=2
pw-chromium run 3: control-fail=0/13 ... .ss-btn--primary=1
```

**The cause is a fixed-sleep race in the harness, not the page being wrong.**
`resources/views/setting/index.blade.php` carries **8** `ajax`/`.load(`/`setTimeout` sites, and the
harness navigates with `waitUntil: 'domcontentloaded'` — which waits for no ajax at all — and then
sleeps a fixed `page.waitForTimeout(900)`. On a slower run the late controls have not arrived.
`networkidle` is never used.

**Why this matters more than the engine or the runtime:** the **verdict** is stable — every run
reported `control-fail=0/…`, 0 findings — but the **coverage** is not. A run can silently examine
two fewer controls and still print PASS. That is the same family as the `--surfaces` hole this
evidence file already records, one step milder: not *passed having measured nothing*, but **passed
having measured less, undetectably.** A gate whose coverage varies run to run is a gate somebody
switches off, which is the failure this project has watched twice from the other side.

So the honest order is: **fix the race first, gate second.** The fix is a change to a shared
instrument (wait for a stable control count, or `networkidle`, instead of a fixed 900 ms) and is
engineering rather than a decision — but it is not this lane's instrument to change unasked.

### What is needed, precisely

1. **An owner decision** — add a pinned `playwright` devDependency and a node step to CI, which is
   a new dependency and new egress on every run. This is the same decision the workflow has already
   recorded twice. The measured cost is +6–6.5 min on ~37 min, and the browser download is probably
   avoidable via `channel: 'chrome'` (147/148 cells identical).
2. **One engineering fix, in another lane's file** — the fixed-sleep race on `/setting`.
3. **Nothing else.** The fixture, the server, the operator role and the surface list are all
   measured working, and the list itself is now guarded by
   `tests/Feature/Ui/OperatorContrastSurfaceCensusTest`.

**No job was wired, no gate weakened, and the instrument is unchanged.** Were a job to be wired, the
first step must be the vacuity premise — `--surfaces` naming an unknown surface already exits 2, and
a job must additionally assert that the measured-cell count equals surfaces × combinations, because
`measured 0 of 0` once printed PASS.

---

## Third addendum: the `/setting` race is fixed, and the premise now refuses a moving page

The scoping above ended with *"fix the race first, gate second"*. This is the fix. **Still no CI
job** — `J69` is unchanged and remains the owner's.

### What the premise now asserts

Both fixed sleeps are gone — the full-page `waitForTimeout(900)` and the Tier C dialog's
`waitForTimeout(500)`. In their place, a settler polls a **signature of the population `SCAN` will
walk** and proceeds only once it has been **identical four times in a row** (4 × 150 ms = 600 ms of
quiet, against the old flat 900 ms), with a 12 s deadline.

The signature is a faithful **superset** of what `SCAN` counts, not a guess at it: `SCAN` iterates
`root.querySelectorAll('*')` and takes `.btn-primary`, `.ss-btn--primary` and `.ss-btn` straight off
selectors, so the signature is those four counts plus the visible text length. If they are all
still, the set `SCAN` examines is still.

**A longer sleep was not an option.** It makes the symptom rarer and the measurement no sounder —
the same shape as subtracting a constant for the debug bar instead of turning `APP_DEBUG` off.

### What it refuses

If the signature is still moving at the deadline, the harness pushes a **premise failure** and
**does not measure the cell**. Measuring a moving page records whatever happened to have rendered,
which is the defect; "measure it and hope" is therefore not one of the outcomes.

**Proved, not asserted — and five green runs were explicitly not accepted as proof**, because the
old code also agreed with itself twice before it disagreed. The proof is a page that *will not*
settle. `tests/Support/bin/verify-contrast-harness-settles.cjs` drives the harness's **own exported
`makeSettler`** — not a copy, since a duplicate would be a different thing under test — against
`data:` URLs it builds itself, so it cannot be made green or red by the fixture, the surface list or
anything the application renders. **6 of 6 checks:**

| check | result |
|---|---|
| a static page settles (self-test: a settler that refused everything would also "work") | `settled=true`, 4 polls |
| a page growing for ~2,000 ms — **deliberately longer than the 900 ms this replaced** — still settles | `settled=true`, 17 polls |
| …and settles on the **FINAL** count, not the one a 900 ms sleep would have caught | settler saw **11**, page really has **11** |
| a page that never stops (`setInterval` every 120 ms) is **REFUSED** | `settled=false`, 78 polls |
| the refusal came from the **deadline**, not a crash | 12,135 ms |
| the refusal **carries evidence** a reader can act on | tail `99/0/0/94/738 → … → 105/0/0/100/786` |

### And a second hole, found while adding the vacuity premise

`bad` was `premiseFailures.length + grand`. **`reachFailures` were not in it.** So a surface that
stopped being reachable — an HTTP status, or `redirect()->back()` landing on the previous screen,
which is the failure this harness documents most carefully — printed `! …` under `unreachable` and
the run still exited **0**.

One assertion closes that, the `measured 0 of 0` hole and every future `continue` in the loop: the
measured-cell count must **equal** surfaces × combinations. Deliberately not a floor — a `>=` would
let a surface drop out quietly.

**Measured in both directions** by adding one unreachable surface to the list:

| | |
|---|---|
| **pre-fix** (`git show HEAD:…`, run in place so `__dirname` resolves) | `unreachable 1`, `measured 1 of 2` → **PASS, exit 0** |
| **post-fix** | `FAIL (0 premise, 0 contrast, 1 unreachable, 1 vacuity)` → **exit 1** |

So the second hole was real rather than theoretical, and it is now shut.

### The cost of determinism, and the regression check

| | |
|---|---|
| full list, 148 cells, before | **238 s** |
| full list, 148 cells, after | **332 s** |
| all 148 cell readings | **byte-identical to the pre-fix baseline** |

The fix changed no reading — it made the readings deterministic. +94 s is the honest price of
waiting on evidence instead of a clock, and it moves `J69`'s per-run figure from ~6 min to **~7.3
min**, still roughly +20 % on CI's real ~37 min rather than a doubling.

`/setting`, the formerly flaky cell, now reports `control-fail=0/15  .ss-btn--primary=2` on five
consecutive runs — which is **not** the evidence; the refusal case above is.

### What it still cannot see

- **A page that settles into the WRONG state.** The premise proves the DOM stopped changing, not
  that it stopped at the right content. A screen that silently renders an empty table settles
  perfectly, and only the reachability and theme premises next to it have anything to say about
  that.
- **A population `SCAN` walks that the signature does not track.** They are tied today by the four
  selectors plus text length; if `SCAN` were extended to count something orthogonal — an attribute,
  a pseudo-element, a shadow root — the signature could be still while the new population moved.
  Nothing asserts that correspondence, and it is the weakest joint in this fix.
- **Whether anybody ran the harness at all.** Unchanged: `OperatorContrastSurfaceCensusTest` proves
  every operator screen is on the list, and nothing proves a run happened. That is `J69`.

---

## Fourth addendum: the floor — a negative, pinned, and added anyway

The premium lane hit the same race in a different harness and measured something this lane's run
could not show: `/customer` read **16, 37, 16** controls across three identical runs — two of three
measured an **empty grid**, the 21 missing controls being the ajax table's whole payload. In a
before/after inventory that reports a **21-control capability loss that does not exist**.

**And their first repair was structurally the one shipped here** — *"unchanged across two
consecutive samples"* — and made things worse: `/setting` went from a stable 28 to a stable **25**,
because the condition was satisfied *before the ajax started* and returned sooner than the sleep it
replaced. Their generalisation is the correction this settler needed:

> **Stability is not completion. A quiescence test with no floor measures the quiet before the
> work.**

### The measurement, and it is a negative

A `900 ms` floor was added behind an env flag and the readings compared with and without it:

| surface | no floor (3 samples) | 900 ms floor (3 samples) |
|---|---|---|
| `/setting` | `0/15`, `0/15`, `0/15` | `0/15`, `0/15`, `0/15` |
| `/users` | `0/2` ×3 | `0/2` ×3 |
| `/stores` | `0/5` ×3 | `0/5` ×3 |
| `/countries` | `0/0` ×3 | `0/0` ×3 |
| `/currency` | `0/0` ×3 | `0/0` ×3 |

**30 runs, identical.** And the whole 148-cell list came back **byte-identical** both ways — and
identical to the original fixed-sleep baseline. Cost is **within run-to-run variance** on this
shared container: **332 s** without the floor, **295 s** with it, **274 s** on the final
unconditional run, **238 s** for the original sleep. The floor is not measurably expensive.

### So why it was added anyway

Because that negative is **observational** — a property of what today's pages do, not of the
instrument — and the mechanism is not covered without it.

The four-sample requirement is **600 ms of continuous quiet measured from the last change**. An ajax
that *starts* more than 600 ms after `domcontentloaded` completes the streak **before it begins**.
That is precisely the failure the premium lane measured, on **`/setting`** — a surface on *this*
harness's list, and the same eight-ajax-site view. The floor is what makes *"nothing has happened
yet"* and *"nothing is happening any more"* different answers.

**Not an env flag.** It was one while the measurement was taken and is now a constant: a floor
somebody can switch off is a floor that will be switched off on the run that needed it.

### What was deliberately not copied

The premium lane's condition also counts `xhr`/`fetch` **in flight**, and **they report that arm
inert** on all eight of their surfaces — disabling it alone changes no reading — keeping it only for
an XHR slower than 750 ms. Adding machinery here that its own authors measured as inert, on
surfaces where the floor plus 600 ms of quiet already spans the window, would read as load-bearing
while asserting nothing.

**Recorded as a known gap instead:** an XHR that starts after 900 ms *and* outlasts the remaining
quiet window would still be missed, and the honest fix for that is their in-flight count — not a
bigger number here.

### What this does not change

Nothing about `J69`: the per-run figure moves within noise, the two defects it was held on remain
closed, and whether a CI job exists is still the owner's. And the weakest joint named in the second
addendum is unchanged — the signature tracks `SCAN`'s population through four selectors plus text
length, with nothing asserting that correspondence.
