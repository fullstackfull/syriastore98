# Phase 2.5 — the three report bodies, clipped in place (2026-12-17)

These three AJAX fragments were the last `PENDING` rows in the coverage matrix, and they had been
unclaimable for five weeks for a reason that was real and then stopped being real:

| when | state | why |
|---|---|---|
| 2026-11-10 | **BLOCKED** | the route sweep got HTTP 500 from all three. `ReportController` built its buckets out of `MONTH(`, `YEAR(`, `DATE_FORMAT(` and `DAYNAME(` — MySQL-only — against the SQLite dev fixture, so the host page's `fetchData()` had nothing to inject and `.chart_data` stayed empty. |
| 2026-12-01 | **PENDING** | the controller was rewritten to portable builder calls. The blocker was gone and the capture was *owed* — which is neither "blocked" nor "done", and collapsing it into either would have been a false claim in one direction or the other. |
| 2026-12-17 | **REDESIGNED AND VERIFIED** | driven and captured here, in all four combinations. |

`shoot-fragments.cjs` clips each fragment to its container's own bounding box, after driving the
parent page and waiting for the fragment to land. The capture is therefore evidence for the
**fragment**, not for the page hosting it — the same standard `brand-sales-body` and
`category-sales-body` already meet in `web-fragments-2026-11-10/`. The 2026-11-10 captures of these
three host *pages* are claimed by their own page rows and are **not** reused here: those show the
page with an empty body, because the fetch behind it was answering 500.

## Captured — 3 surfaces × 4 combinations = 12

| surface | host route | container | rendered text |
|---|---|---|---:|
| `customer-report-body` | `GET /reports` | `.chart_data` | 1,160 chars, 2 captioned tables |
| `sales-report-body` | `GET /order-reports` | `.chart_data` | 2,631 chars, 2 captioned tables |
| `sales-report-bar-body` | `GET /order-reports-data` | `.chart_data` | 1 captioned table, 2,587 chars |

Those figures were measured twice by two instruments that did not share code — a standalone
container probe written before these targets existed, and the harness itself — and they agree.

Every `.png` carries an `.assert.json` sidecar recording claimed-versus-observed route, theme,
direction, language, HTTP status, landmark presence, text length and a content hash. Each records
`debugbarRoots: 0`: `APP_DEBUG` was off, which a contrast-sensitive capture requires, because with
it on a harness measures `span.phpdebugbar-badge` and reports findings that are not in the product.

**What these captures do not establish.** They are automated evidence that the surface renders,
in both languages and both themes, with real fixture data. Human visual acceptance is a separate,
deferred gate and nothing here anticipates it.
