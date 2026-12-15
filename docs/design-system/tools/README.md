# Design system verification tools

The checks behind the numbers quoted in [`../README.md`](../README.md).

**BOTH HALVES ARE NOW WIRED INTO CI (2026-12-06), and this paragraph used to say the opposite.** It
read *"They are run by hand, not wired into CI — Sprint 01 deliberately changed no CI
configuration"*, which was true of Sprint 01 and became the reason nothing ran the browser half
again. `check-contrast.py` has been in the `static` job for a long time; `browser-checks.cjs` is now
the `browser-checks` job, through `run-browser-checks.sh`. `P01-LEDGER-OWN-05` (c).

**WHAT ONE YEAR UNRUN DID TO IT**, because it is the argument for the wiring rather than a footnote:
when it was first driven again, `render-preview.php` exited 255 on *every* fixture — `Class
App\Support\DesignSystemAssets not found`, a class extracted out of a Blade view, the third time
that has happened (`OrderStatusTone`, `MerchantDashboardAbilities`, now this) and the second time it
produced a FALSE GREEN rather than a red, because the previous run's HTML was still on disk and
still being served. Three checks were also keyed on counts taken at the handover (13 tab stops, 10
row actions) which the pilot screen outgrew; two are now read out of the DOM, and one is declared
failing with its reason. **A manual harness does not merely go unrun — it rots, and nothing says
so.**

| File | What it does | Needs |
|---|---|---|
| `check-contrast.py` | Resolves every `--ss-*` `var()` chain and computes real WCAG 2.1 ratios for 20 foreground/background pairs, in light and dark separately, and fails if the `auto` scope drifts from `dark`. | Python 3 only |
| `render-preview.php` | Renders a Blade view outside Laravel, with a stand-in layout that mirrors `layouts/app.blade.php`'s real chrome, the real `public/` stylesheets (all four light/dark × LTR/RTL branches), `@include`d partials and the real `resources/lang/<locale>.json` strings. | PHP 8 |
| `preview-server.php` | Router for `php -S`: serves rendered previews while asset requests fall through to `public/`. Also provides an iframe wrapper for true mobile viewports and an element-level overflow probe. | PHP 8 |
| `run-browser-checks.sh` | **The entry point, and what CI runs.** Renders the fixtures, serves them, drives the suites, reads each verdict out of the suite's own output, carries a non-vacuity floor, and asserts the declared-failure set in both directions. | PHP 8 + Node + Playwright + Chromium |
| `browser-check-known-outcomes.json` | The declared failing checks, keyed by LABEL, each with its measurement, why it is not a product defect, and what would close it. The same discipline as `.github/known-test-outcomes.json`: a resolved entry must be deleted. | — |
| `assert-known-browser-outcomes.py` | The gate over that manifest. An undeclared failure fails the run; so does a declared failure that has started passing, or one naming a check that no longer runs. | Python 3 only |
| `browser-checks.cjs` | Keyboard traversal, focus-ring presence and contrast (measured at steady state, after the host's colour transitions), tab order, accessible names from Chromium's accessibility tree, horizontal overflow at 7 widths, RTL mirroring, preserved-functionality contract, permission gating, the host's dark layout and its runtime toggle, and a before/after comparison. Prints the Chromium version it ran. | Node + Playwright + Chromium |

## Running them

Contrast — no setup:

```bash
python3 docs/design-system/tools/check-contrast.py public/css/store-syria-ds.css
```

Browser checks — one command, the same one CI runs:

```bash
docs/design-system/tools/run-browser-checks.sh
```

It renders every fixture the suite actually loads (through
`docs/development/phase-2/tools/render-all-fixtures.sh`, which is the only place the full set is
written down and which empties its output directory first so a failed render cannot be served as
last run's green), serves them, drives the suite, reads the verdict out of its output, and asserts
the declared-failure set in `browser-check-known-outcomes.json` in both directions.

`SS_PREVIEW_PORT` moves the loopback port; `SS_CHROMIUM` overrides the browser path (unset, the
suite uses the container's Chromium if present, else Playwright's own). **Both suites run by
default from 2026-12-13**: the Phase 02 suite's `dashboard-after` fixture — which used to stop on
`CaveatedFigure`'s "Received NULL for Order value" guard — now builds a real figure through the real
metric layer, and the runner measured **160 passed, 0 failed** beside the design-system suite's 67
and its one declared failure. `SS_RUN_P02=0` skips the Phase 02 suite; that is an explicit choice,
not a standing condition of the tree.

<details><summary>The old manual recipe, kept because it is what the wiring replaced — and note it named the WRONG baseline revision</summary>

```bash
export SS_PREVIEW_DIR=/tmp/ss-preview && mkdir -p "$SS_PREVIEW_DIR"

php docs/design-system/tools/render-preview.php \
    resources/views/attribute_option/index.blade.php en full "$SS_PREVIEW_DIR/new-en-full.html"
# ...repeat for ar/full, en/empty, ar/empty, en/noperm; add a 5th argument `dark` for
# new-en-full-dark / new-ar-full-dark; and render the pre-sprint view (git show
# 5f7fbcc4:resources/views/attribute_option/index.blade.php) as orig-en-full,
# orig-ar-full and orig-en-full-dark for the baseline and before/after sections

php -S 127.0.0.1:8099 -t public docs/design-system/tools/preview-server.php &
node docs/design-system/tools/browser-checks.cjs
```

Eleven commands with the fixture names spelled correctly by hand — and `5f7fbcc4` is not the
revision the before/after checks were calibrated against. `render-all-fixtures.sh` uses
`c54b4442`, *"the last commit in which the pilot screen still carried its ORIGINAL markup"*; both
revisions carry pre-redesign markup, so rendering from the wrong one produces a plausible baseline
and a quietly different comparison. That is why the fixture list and the baseline revision live in
one script rather than in prose.

</details>

## What these do and do not prove

`render-preview.php` implements only the Blade subset these screens use, and it stubs `route()`,
`asset()`, `__()`, the Laratrust `@permission` directive and the `Form` facade. It is a **preview
harness, not the application**.

**Covered:** the view's own markup, the real stylesheets, the real translation strings, real
`dir` handling, real focus and keyboard behaviour, real layout at real viewport widths.

**Not covered here:** routing, authentication, tenancy, subscription entitlement, the yajra
DataTables stack, and the controller queries behind each screen.
The page's own pushed scripts are emitted inside an inert `<template>`, so the checks can read
what they would send, but the host's jQuery, Bootstrap and jQuery UI never run here: a drag, a
modal opening and a delete confirmation are not exercised. Those need a booted Laravel
application and the PHPUnit suites.
