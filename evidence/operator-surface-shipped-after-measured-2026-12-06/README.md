# Which operator screens shipped after the last run that measured them — 2026-12-06

A targeting pass, not an audit. The question is **not** "what does a row say is missing" but
**"which operator screens changed after the last contrast run that measured them"**, because a row
records what somebody asked about, and nobody asks about a screen that shipped *after* the evidence.

`SUPPORT-004` is why the question exists: its operator queue shipped 2026-12-05, the 2026-12-01
control-views run covered `feature-control` and `maintenance` only, and **no bullet in either
SUPPORT row said so**. Both halves were individually correct, so no census could see it.

## Method

* surfaces: every entry in `tests/Support/bin/measure-superadmin-premium-live.cjs`'s list (34 views
  plus the vendored Lynomia entry).
* *last measured*: the most recent evidence directory in which the surface appears **as a result** —
  a result-table row, a `surface theme=…` line, or a measured cell in a `measurements.json`.
  Appearing only in prose does **not** count, which is the distinction that keeps
  `/platform/support-access` honest: it was added to the harness list on 2026-12-01 and named in
  that run's README, and **not measured by it** (`--surfaces /platform/stores,/platform/stores/1`).
* *view changed*: `git log -1 --date=short` on the view the harness names.
* a surface is named when it was never measured, or when its view changed afterwards.

**The recogniser was wrong on its first pass and the correction is worth recording.** It accepted
only two result shapes and read `/platform/feature-control` and `/platform/maintenance` as NEVER
MEASURED, because `evidence/control-views-contrast-2026-12-01/` stores cells in
`measurements.json` rather than in a Markdown table. That is CLAUDE.md's dangerous-spellings
failure arriving in the instrument built to avoid it: a list of recognised result shapes is always
short by the one nobody thought of.

## What it named

**Never measured (4):** `/platform/support-access`, `/platform/incidents/1`,
`/platform/release-notes`, `/platform/decisions`.

**Shipped after its measurement (9):** `/platform/stores/1`, `/platform/feature-control`,
`/platform/maintenance`, `/platform/verification`, `/platform/incidents`, `/dashboard`,
`/plan/create`, `/plan/1/edit`, `/setting`.

**Not on the list at all (1):** `/platform/operator-access` — `IAM-001`'s screen, shipped
2026-12-06 by the slice that then built this instrument. The harness's own 2026-12-01 note records
five surfaces accumulating unmeasured, and four before that, and stops at naming the cause because
a `.cjs` needing a browser cannot be a PHPUnit ratchet. **The missing direction can be**: comparing
the list with the booted route table needs no browser.
`OperatorContrastSurfacesStayMeasuredTest::test_every_operator_page_route_is_on_the_harnesss_surface_list`
now does it, with the action and export GETs declared not-a-page each with a reason. Its first run
named this screen.

## The measurements

All fourteen, four combinations each, `APP_DEBUG=false`, `DEBUGBAR_ENABLED=false`, docroot confirmed
through `/proc/<pid>/cwd` on a port no other worktree was using before any figure was read.

```
measured (surface x combo) 56 of 56
premise failures        0
unreachable             0
contrast findings       0 in 0 groups      <- after the one fix below
off-origin requests aborted 180            <- 9 per cell, the vendored chrome's CDN refs
                                              (leaflet, nprogress, pickadate); none paints text
PASS
```

### One live defect, fixed

`/platform/decisions` — never measured — failed **6 of 6 controls** in dark mode in both
languages: the `Open` link on every queued decision, `rgb(108,117,125)` on `rgb(38,43,51)`,
**3.03:1** against a 4.5 floor. That is the whole action column of an operator screen, illegible in
dark mode, on a surface no instrument had ever looked at.

The ink is Bootstrap's `btn-outline-secondary`, a fixed grey: legible on a light card, not on a dark
one — so a light-only reading calls the screen clean. Replaced with `.ss-btn--secondary`, whose
`var(--ss-fg)` flips with the theme and which is what `platform/feature_control.blade.php` uses on
the equivalent control, the surface that measured clean. `btn` and `btn-sm` are kept; only the pure
colour utility was replaced. Re-measured: 6 controls per cell, 0 failures, all four combinations.

Pinned by `OperatorContrastSurfacesStayMeasuredTest::test_the_decisions_queue_action_does_not_use_the_fixed_outline_ink`,
with comments stripped — the fix's own Blade comment names the utility while explaining its removal.

`PlanCouponScreenLegibilityTest` already pins `btn-outline-primary` at **3.07:1** for the same
reason, so this is the second member of a family: **the `btn-outline-*` utilities should be treated
as known-bad on any dark operator surface.**

### A lead, named and deliberately not pursued here

Three views still on the harness list carry `btn-outline-primary` with comments stripped —
`platform/analytics.blade.php`, `store/index.blade.php`, `module/index.blade.php` — and **all three
measured clean**, including on 2026-12-02. The consistent explanation is that the control is
conditional and this fixture does not render it, which means the clean reading is about an absent
element rather than a legible one. The comparison did not name these three, so pursuing them would
be expanding the pass; it needs a fixture that renders the control, not a sweep.

### Why controls, not only text

Both Store 360 screens report `0/0` controls — zero measured, not zero failing. `/platform/decisions`
reports `6/6` failing, and the difference is entirely whether the fixture renders the control. The
support-access run was given two invented grants pointed at a **second** operator so the viewer is
not the grantee and the approve/decline/revoke controls exist; without that it would have
photographed an empty queue and passed. Every zero in this file is a zero over something that
rendered.

### Falsification

A `#b9bcc2`-on-white span injected into `support_access_queue.blade.php` was reported at **1.9:1**
with an overall FAIL by the same harness, same surface, same combination; the same probe in
`store_360.blade.php` likewise. Both reverted with `view:clear` either side, per CLAUDE.md's
compiled-Blade mtime trap. The zeros are the screens being legible, not the harness seeing nothing.

No fixture data is real: every row seeded for this pass is invented, per the brief.
