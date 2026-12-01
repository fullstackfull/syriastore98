# `CTRL-001` / `CTRL-002` — the three control views, measured in four combinations

**Run 2026-12-01 on `wk/prem` at `5a52ef5af` + this change. `APP_DEBUG=false`.**

What these two rows owed was a pixel contrast reading. Both carried the same caveat, in
`MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`:

> the decision package is explicit that the three control views are asserted to declare **no colour
> at all** — *"That is a census, not a measurement"*: nobody has run the compositing contrast
> harness with `APP_DEBUG` off, and nobody has looked at the RTL rendering.

That is now run. **240 measurements, 0 contrast findings, 12 of 12 cells, 0 premise failures.**

## The result

| | |
|---|---|
| instrument | `tests/Support/bin/measure-control-views-live.cjs` (the compositing text-node walk) |
| combinations | `light-en`, `dark-en`, `light-ar`, `dark-ar` — 4 |
| surfaces | 3 (`/platform/feature-control`, `/platform/maintenance`, `<x-ss.maintenance-notice />`) |
| cells | **12 of 12** measured |
| population | **220 text nodes, 12 control labels, 8 badge dots = 240 readings** |
| findings | **0** |
| tightest text margin | **5.049:1** against a 4.5 floor — `a.ss-breadcrumb__link`, `dark-en` |
| tightest badge dot | **8.245:1** against a 3 floor — the notice's `info` dot, `dark-en` |
| `APP_DEBUG` | **off**, and asserted per cell: `.phpdebugbar` roots must be **0** |
| principal | `operator@example.test`, `users.type = super admin` |
| premise failures | 0 |

Per-cell readings, including the observed `data-ss-theme`, `dir`, body background and landed path,
are in `measurements.json`; `run.log` is the run verbatim.

## Why there are three surfaces and only two routes

`CTRL-001`'s next action named **three** control views, from
`FeatureControlMessagesAreDeclaredTest::SURFACES`. Two are routes. The third,
`components/ss/maintenance-notice.blade.php`, **cannot be navigated to**, and that is correct
behaviour rather than a gap — its own docblock:

> RENDERS ABSOLUTELY NOTHING WHEN THERE IS NOTHING LIVE, and that is the first requirement rather
> than a nicety

`layouts/app.blade.php` includes it on all 334 merchant screens, so an empty wrapper would be a
layout change to every one of them. The dev fixture holds **zero** rows in
`platform_maintenance_announcements`, so in every combination it contributes no element at all —
and a contrast run over it would report "0 findings" having measured nothing.

**Seeding the shared fixture was not available.** `database/p2dev.sqlite` is a symlink target shared
with the historical checkout and every other lane's harness; a published announcement would put a
banner on all 334 merchant screens and move the baseline other lanes measure against.

So `tests/Support/bin/render-maintenance-notice-markup.php` seeds **a throwaway copy** — it refuses
the shared fixture by realpath comparison — renders the component's own output through the real Blade
compiler, and asserts `MaintenanceAnnouncements::live()` returns the two it seeded before printing
anything. `notice-en.html` and `notice-ar.html` are that output, committed here so the measurement
is reproducible without re-seeding anything. The harness injects it into a real admin page: real
stylesheets, real load order, real ancestor chain, only the element under test placed there — the
same instrument as the `a.alert-link` cascade measurement.

**At the layout's own insertion point, not merely inside the right parent.** `app.blade.php` puts
the component inside `.dash-content` *after* the page-header block and immediately before
`@yield('content')`, so the harness injects it after `:scope > .page-header` and prints which path
it took. All four combinations report *"after .page-header (the layout's own point)"*. The ancestor
chain deciding the painted background is the same either way, but the row also owes the banner's
placement, and a probe in the wrong place cannot speak to it.

**Both severities, every time.** The component's two tones come from different design-system tokens,
so one measured is not two. A cell whose injected markup does not carry both
`ss-badge--info` and `ss-badge--warning`, and exactly 2 badge dots, is a premise failure.

## The instrument proves itself in every combination

"0 findings over 240" and "0 findings because the arm is inert" print identically. Before any cell,
each combination injects a **known-bad** pair — 1.6:1 body text and a 1.2:1 badge dot — and the walk
must report both. All four report `text arm CAUGHT, non-text arm CAUGHT`. An uncaught control is a
**premise failure**, so the run would read FAIL rather than clean.

## The off-origin aborts, named and dispositioned

Three distinct URLs, 5 navigations each per combination: **60 aborts in total.**

| URL | kind | can it have changed a measured colour? |
|---|---|---|
| `unpkg.com/leaflet/dist/leaflet.css` | stylesheet | **no** — asserted per cell: `[class*="leaflet"]` is **0** on every surface, so no rule in it can match anything the walk read |
| `cdnjs.cloudflare.com/.../pickadate.js/3.5.3/picker.js` | JavaScript | no — carries no CSS |
| `cdnjs.cloudflare.com/.../pickadate.js/3.5.3/picker.date.js` | JavaScript | no — carries no CSS |

`measure-superadmin-premium-live.cjs` says in its own docblock that an off-origin abort invalidates
a baseline, which is why this is measured rather than waved through. The leaflet element count is a
per-cell premise: a surface that grows a map makes its cell unsound and says so.

Those five candidate references exist on every admin page, but only three load here:
`partision/head.blade.php`'s two `nprogress` tags are **not** reached, because
`layouts/app.blade.php` includes `partision.header` and `partision.footerlink` and not
`partision.head`.

## What this discharges, and what it does not

**Discharged:** the contrast measurement, in all four combinations including both RTL ones, with a
population and a margin rather than a bare pass.

**NOT discharged, and not mine to discharge:**

- **Human acceptance.** `P06-08` records that *no human acceptance exists for any Phase 06 surface*,
  and that no row in this family may be marked `VERIFIED COMPLETE` on the register's ordered reading
  alone. Both rows therefore stay `IMPLEMENTED - VERIFICATION INCOMPLETE`. A measurement is not an
  acceptance.
- **"The RTL rendering, looked at."** The harness measured RTL contrast and confirmed the Arabic
  strings really rendered (`الرئيسية`, `تنويه`), so the combination was live and not a mislabelled
  LTR pass. A human looking at the RTL *layout* is a different item and is still owed.
- **The banner on a dashboard, order list or product form.** The placement measured here is the
  layout's own insertion point on the operator's maintenance screen. Seeing it above a real
  merchant's content on those three screens needs the fixture seeded, which is held.
- **`J44`–`J47`.** Owner decisions, lodged, unaffected by this.

## What keeps the reading from going stale

A browser harness cannot run in the suite, so the property that MADE the reading true is asserted
instead: these three views declare **no colour of their own**, and every colour on them comes from a
`store-syria-ds.css` token. `tests/Unit/Ui/ControlViewsDeclareNoColourTest.php` — 6 tests, 54
assertions — pins that, with the view list READ from `FeatureControlMessagesAreDeclaredTest` rather
than restated, a class **safe set** rather than a list of dangerous spellings, and a measured
class-attribute floor per file.

`tests/Support/bin/mutate-p25-ctrl-views-no-colour.py`: **13 mutants, ALL CAUGHT**, plus one
must-survive control that survived correctly — a hex inside a `{{-- --}}` comment, which matters
because `feature_control.blade.php`'s own docblock contains `#e83e8c` and `.btn btn-primary` as the
record of the host colour it stopped using. A census over raw bytes fails on the prose explaining
why the file is clean.

One mutant survived the premise arm's first draft and is recorded in the script: rewriting the
notice's `<section class="ss-maintenance-notice">` to `class="alert alert-info"` passed an assertion
that *some* `ss-` class survived stripping, because two other elements in the same file still carried
one. A measured floor per file does not have that hole.

## Reproducing it

```bash
# a server on a port NO OTHER LANE IS USING, and verify the docroot before trusting a number
PORT=8931 docs/development/phase-2.5/tools/serve-dev.sh &
cp -L database/p2dev.sqlite /tmp/throwaway.sqlite
for L in en ar; do
  php tests/Support/bin/render-maintenance-notice-markup.php /tmp/throwaway.sqlite $L > /tmp/notice-$L.html
done
node tests/Support/bin/measure-control-views-live.cjs \
  --base http://127.0.0.1:8931 \
  --notice-en /tmp/notice-en.html --notice-ar /tmp/notice-ar.html \
  --out evidence/control-views-contrast-2026-12-01
```

The run restores the admin to `light / ltr / en` on the way out. It is reproducible: two
consecutive runs produced byte-identical `measurements.json`.
