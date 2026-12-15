# `P05-06` — `/analytics` through the compositing contrast harness with `APP_DEBUG` **off**

**Measured 2026-12-01, from the worktree `/home/user/wt/l3-ana`, on a fixture built in that
worktree.** This record exists to close one narrow residual and claims nothing wider.

## What the residual was

`P05-06` had two committed four-combination records and the honest gap between them:

- `p05-16-four-combinations-2026-11-26/` states **`APP_DEBUG=false`** and computes **no contrast
  ratios**.
- `p5-r8-four-combinations-2026-11-24/` computes the ratios and states its viewport and
  `deviceScaleFactor` but **not its debug setting** — and record (i)'s own README proves a debug bar
  was present in at least one run that week.

So *"`/analytics` passes the compositing contrast harness with `APP_DEBUG` off"* was **not**
evidenced, although both halves were evidenced separately. `CLAUDE.md` §6 is explicit about why
that matters: with the bar on, a contrast harness measures `span.phpdebugbar-badge` at 3.89:1 and
reports **however many badges the bar happens to show**, so the control is the setting and never a
number.

## Why it had not been re-shot, and what changed

`audit-merchant-screens.cjs` hard-coded `REPO = '/home/user/syriastore98'`. Both paths it derives
leave the checkout it is started from — the `set-admin-preview-state.php` it **executes**, and the
`DB_DATABASE` it hands that tool — and that tool rewrites the principal's theme, direction and
language and flushes the cache **once per combination**. A run from a parallel worktree therefore
mutated a fixture other concurrent lanes read, four times, mid-run.

That is no longer a reason not to run it: the harness now resolves its repository from its own
location (`--repo` to override), refuses when the state tool or `database/p2dev.sqlite` is absent,
and holds an exclusive run lock at `database/p2dev.sqlite.lock` for the whole run.
`tests/Unit/Ci/MerchantScreenAuditIsRunnableFromAWorktreeTest` holds all of it.

**The hazard was not theoretical.** Handing the *unfixed* harness a flag it did not know (`--check`)
did not refuse: the flag was dropped, the run fell through to its defaults, launched Chromium, drove
the dev server on `127.0.0.1:8899` and executed the state tool against
`/home/user/syriastore98/database/p2dev.sqlite`. That is why an unrecognised flag is now a refusal.

## Preconditions of this run, stated rather than assumed

| | |
|---|---|
| repository | `/home/user/wt/l3-ana` (a git worktree, **not** `/home/user/syriastore98`) |
| fixture | `database/p2dev.sqlite`, **built in this worktree for this run** — 164 tables |
| server | `php artisan serve --host=127.0.0.1 --port=8913`, **not 8899** (a sibling lane serves that port) |
| `APP_DEBUG` | **`false`**, passed on both the server and the harness, and **observed** per combination |
| `APP_ENV` | `local` |
| cache | `CACHE_STORE=file`, `SESSION_DRIVER=file`, cleared before the server started |
| principal | `merchant@example.test` (type `admin`, `current_store=1`), the fixture merchant |
| viewport | 1440×900, the harness's own |
| browser | Playwright 1.63.0, Chromium 158.0.8127.36, `--no-sandbox` |

```
php artisan migrate --force                                              # 164 tables, exit 0
php artisan tinker --execute="require base_path('database/seed-p2dev.php');"
php artisan tinker --execute="require base_path('database/enable-p2dev-modules.php');"
php artisan serve --host=127.0.0.1 --port=8913
node docs/development/phase-2.5/tools/audit-merchant-screens.cjs \
     --base http://127.0.0.1:8913 --paths /analytics          # exit 0
node measure-theme-premise.cjs /home/user/wt/l3-ana http://127.0.0.1:8913
```

every command prefixed with
`APP_ENV=local APP_DEBUG=false APP_KEY=<throwaway> DB_CONNECTION=sqlite DB_DATABASE=$PWD/database/p2dev.sqlite CACHE_STORE=file SESSION_DRIVER=file`
— prefixed, never `export`ed, for the reason `serve-dev.sh` records.

**`--trace off` was NOT passed, and the reason is measured, not a preference.** `--trace` is a
`playwright test` runner flag; this harness is a plain script. It calls
`chromium.launch({ args: ['--no-sandbox'] })` and `newContext({ viewport })`, and the string `trace`
appears **zero** times in the file — it starts no trace, records no video and writes no artefact, so
there is nothing to turn off. Passing it would now be **refused** by the unrecognised-flag guard,
which is the correct behaviour: a flag that is silently ignored is how this run's first attempt
reached a browser.

## Result — `audit-analytics-four-combinations.txt`

| combination | overflow | broken images | nameless controls | **low contrast** | small targets | controls | text nodes |
|---|---|---|---|---|---|---|---|
| `en/ltr/light` | 0 | 0 | 0 | **0** | 13 | 45 | 115 |
| `ar/rtl/light` | 0 | 0 | 0 | **0** | 13 | 45 | 115 |
| `en/ltr/dark` | 0 | 0 | 0 | **0** | 13 | 45 | 115 |
| `ar/rtl/dark` | 0 | 0 | 0 | **0** | 13 | 45 | 115 |

The harness flags only a category it finds, so a row reading `13 small targets` and nothing else
**is** zero overflow, zero broken images, zero nameless controls and zero low-contrast text. The
figures it computes are the ones its docblock describes: contrast composited against the first
**opaque** ancestor, clipped `.visually-hidden` text excluded, a broken image judged by
`naturalWidth === 0`, accessible names read as the audit computes them.

## The premise the harness does **not** assert, asserted here — `theme-premise.txt`

Four identical rows are exactly the symptom of the failure `set-admin-preview-state.php`'s own
docblock records: *"every 'dark' run of every dashboard harness silently measured the LIGHT theme
and reported it as dark: eight configurations that were really four, each measured twice."*
`audit-merchant-screens.cjs` carries **no theme premise** — unlike `measure-shared-chrome.cjs`,
which fails loudly on one. So the state change is measured separately, per combination:

| combination | HTTP | `data-ss-theme` | `dir` | `lang` | `body` background | discriminating stylesheet | `h1` | `.phpdebugbar` roots |
|---|---|---|---|---|---|---|---|---|
| `en/ltr/light` | 200 | `null` | `ltr` | `en` | `rgb(249, 250, 251)` | `style.css` | `Analytics` | **0** |
| `ar/rtl/light` | 200 | `null` | `rtl` | `ar` | `rgb(249, 250, 251)` | `style-rtl.css` | `التحليلات` | **0** |
| `en/ltr/dark` | 200 | `dark` | `ltr` | `en` | `rgb(34, 36, 44)` | `style-dark.css` | `Analytics` | **0** |
| `ar/rtl/dark` | 200 | `dark` | `rtl` | `ar` | `rgb(34, 36, 44)` | `rtl-style-dark.css` | `التحليلات` | **0** |

Four states, four distinct discriminators, and each combination's own state-tool summary line is in
the file. `rgb(34, 36, 44)` is the same dark-premise value `measure-shared-chrome.cjs` asserts.

**`.phpdebugbar` roots = 0 in every combination is the whole point of this record.** `APP_DEBUG` is
*observed* off rather than declared off, per combination, so the zero low-contrast readings above
cannot be the debug bar's absence being assumed.

## The one divergence from the 2026-11-24 record, reported rather than resolved

`p5-r8` reported **16 small targets** on `/analytics` and recorded that they are **all shared
chrome** — sidebar search 188×39, rail toggle 30×30, breadcrumb 35×20, the sidebar links and the
filter form — *"which Phase 2.5 took through owner visual acceptance as it is and which this row
must not change."*

This run reports **13**, and **not one of them is shared chrome.** All thirteen are this screen's
own controls: nine `.form-control` inputs and selects at **41px** high, and four
`.ss-btn ... w-100` buttons at **38px**, against the harness's 44px floor for a non-anchor control.
The sidebar search, rail toggle and breadcrumb are **absent from the list**, i.e. they now pass —
consistent with the `D-25`/`P05-16` shared-chrome slice of 2026-11-30, whose evidence directory
measures those three controls by name.

**So the sentence "its small targets are all shared chrome, covered by owner visual acceptance" is
no longer true of this screen**, and the thirteen that remain are not covered by that acceptance.
Nothing here changes them: a control height is a design-system decision and `38px`/`41px` are the
shipped `.ss-btn` and `.form-control` metrics, so raising them is a design-system change with a
blast radius far wider than one screen. **Recorded as a finding for whoever owns that decision.**

## What this record does NOT claim

- **Not acceptance.** No person has looked at these screens. It is a machine measurement.
- **No hover, focus, error or loading state** is measured — the same limit the earlier records state.
- **Not the same data as the 2026-11-24 record.** That fixture is not in this container; this one
  was seeded fresh (32 products, 7 orders, 1 refund). Tile *values* therefore differ. Contrast is a
  property of the colours and the composited surfaces, which are the same; a figure's *text* is not.
- **No screenshots.** The harness computes; it does not capture images. The image record is
  `p05-16-four-combinations-2026-11-26/`.
- **Nothing about the owner's three decisions** on this row (`D-N32`, `D-N21`, `D-N22`).
- **A gap in the instrument, not closed here:** `audit-merchant-screens.cjs` still asserts no theme
  premise of its own. This record supplies one beside it; the harness itself remains able to report
  four "distinct" combinations that are really one, and giving it a premise would change what it
  reports for every other lane that drives it.
