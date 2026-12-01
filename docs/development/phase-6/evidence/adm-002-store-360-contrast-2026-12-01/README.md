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

`seed-p2dev.php` refuses outside `local`/`testing`, hence `APP_ENV=local`. `PORT=8947` because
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
