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
