# Phase 2.5 — the seven report pages, four combinations each (2026-12-17)

`render-matrix.cjs` drove every merchant report page in `en-LTR` and `ar-RTL`, light and dark:
`/reports`, `/order-reports`, `/order-reports-data`, `/top-all-reports`,
`/Brand-order-sale-reports`, `/category-order-sale-reports`, `/product-order-sale-reports`.
**28 rows, 0 not clean** — every row HTTP 200, the right `<html dir>`, the right theme stylesheet,
the landed title in the expected language, and zero console errors.

`after/_top_all_reports__*` is the claimed capture set for the **Top Sales Report** row, which was
the fourth and last `PENDING` surface. It is claimed on a page capture rather than a clipped one
because it *is* a page: it has no `.chart_data` container at all (measured: count = 0), unlike the
three report bodies, which are clipped in `web-report-bodies-2026-12-17/`.

## Why this run exists at all, and what it caught

The run that preceded it reported *"16 rows, 0 not clean"* while printing
`pageerror: Error: Element not found` twenty times underneath. Five of these pages initialised
ApexCharts on a `.traffic-chart` / `.myChart` **class** that no report view renders, so each threw
an uncaught exception on every load, in every language and theme — while answering HTTP 200 with a
correct server-rendered body and a correct title. Every premise the harness checked was genuinely
satisfied; a thrown exception simply was not one of them.

Both halves were fixed: the dead initialisations were removed (the accessible `<x-ss.bar-chart>`
table is the surface this project chose — `chart_data.blade.php` records that decision as *"One
chart mechanism, not two"*), and a console error now makes a row **not clean**, verified in both
directions by injecting a chart initialisation back into one view (4 rows, 4 not clean) and
restoring the file byte-identically (4 rows, 0 not clean).

The earlier 16-row capture is deliberately not kept: it photographs a page that no longer exists.

**What these captures do not establish.** Automated rendering evidence only. Human visual
acceptance is a separate, deferred gate.
