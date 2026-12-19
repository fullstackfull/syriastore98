# Phase 05 — the bilingual / appearance acceptance condition, and its register

**Requirement `P05-16` · gap `GAP-164` · the condition is enforced by
`tests/Unit/Governance/Phase05BilingualAppearanceGateTest`.**

---

## 1. The condition

The owner's next action on `GAP-164`, verbatim:

> Make AR/EN plus light/dark a per-slice acceptance condition at P5-4, as Phase 03 M7 did for the
> storefront.

Operatively, and this is the wording the gate enforces:

> **No Phase 05 slice is accepted until every surface it renders has been driven in all four
> combinations — Arabic RTL and English LTR, light and dark — and the record of that run is
> committed beside the slice.**

It is a **gate, not a feature**: there is nothing to build, and `GAP-164`'s own "what is missing"
column says so — *"Applies to work not yet begun. Carry it as a standing acceptance condition for
every Phase 05 surface rather than a separate task."* A standing condition carried as a habit is
the thing that fails. Phase 03 M7 is the precedent the action names, and M7's lesson is the whole
argument: the three defects it found — a public site following the merchant admin's dark-mode
setting, 15 brand-text contrast nodes, a mis-placed landmark — were **all invisible in the
source**, and `StorefrontThemeCoverageTest` is what keeps M7's coverage claim true without anybody
remembering to re-check it.

### §4.9 of the execution plan

The condition is the **ninth point** of `PHASE-05-EXECUTION-PLAN.md` §4 *Verification standard, per
slice*. The other eight stand unchanged.

---

## 2. How a slice satisfies it

Three steps. The whole thing takes a few minutes per surface.

**1 — capture.** Serve the dev fixture and drive the surface in four combinations. Use a **copy**
of `database/p2dev.sqlite` if anything else might be serving it: the harness rewrites the
principal's theme, direction and language between rows.

```bash
php artisan serve --host=127.0.0.1 --port=8917          # DB_DATABASE=<a copy of p2dev.sqlite>
node docs/development/phase-2.5/tools/render-matrix.cjs \
  --base http://127.0.0.1:8917 \
  --out docs/development/phase-5/evidence/<slice>-four-combinations-<date>/<principal> \
  --paths /your-surface --email merchant@example.test
```

One directory **per principal**: the record carries no principal field, so the directory is what
says whose session a row is, and two principals' captures of the same path collide by filename.

**2 — register.** Add a row to **Table B** naming the route, the view, the principal, the English
`h1` the page prints (the content marker), the status and the evidence directory. Add the surface
to the slice's **Table A** row. If the slice touches a new file that reads `App\Support\Metrics\`,
or changes how many times an existing one does, update **Table C**.

**3 — run the gate.**

```bash
php artisan test --filter=Phase05BilingualAppearanceGateTest
```

### What the gate checks about a capture

Everything in this list is a way a capture run has **actually lied in this repository**:

| check | the failure it refuses |
|---|---|
| four rows, one per combination | a combination that was never driven |
| HTTP 200, no premise failure, no console error | four of the five ways a capture lies answer 200 (M7 §3) |
| rendered `dir` matches the language | 22 Arabic loads once came back `dir="ltr"` — a raw `LANGUAGE` cookie fails `EncryptCookies` and is discarded (M7 §5) |
| four **distinct** stylesheets | one sheet serving two combinations means the run never changed state |
| four **distinct** screenshots by SHA-1 | the first P5-R8 run: the operator's four images byte-identical in light/dark pairs — four pictures about to be committed as eight states |
| English `h1` equals the declared marker | a permission refusal redirects, and the page it lands on photographs perfectly |
| Arabic `h1` present and **different** | a screen that renders under `dir="rtl"` without being translated |
| every `__()` key declared in `ar.json` | `__()` returns its key, so an undeclared sentence renders in English on the Arabic page |
| no undeclared physical-direction construct | a physical margin is invisible in an English capture and wrong in Arabic |

---

## 3. Table A — every slice carries the condition

The gate asserts this table's slice ids against the `### P5-n` headings of
`PHASE-05-EXECUTION-PLAN.md` **in both directions**: a slice with no row has no acceptance
condition, and a row with no slice is a condition against nothing. A seventeenth slice is red until
it says what it renders.

`SURFACES-IN-TABLE-B` names at least one surface below. `NO-RENDERED-SURFACE` is a claim that the
slice puts no pixels on any screen, and the surfaces cell must then be empty.

<!-- GATE-TABLE: SLICES -->

| slice | surfaces | appearance | note |
|---|---|---|---|
| `P5-1` | `finance` | SURFACES-IN-TABLE-B | admits `cancelled`/`refunded` to the finance screens and their validators |
| `P5-2` | — | NO-RENDERED-SURFACE | the metric layer. Deliberately wired to nothing: "no merchant-visible figure has changed" |
| `P5-3` | `finance-reports` | SURFACES-IN-TABLE-B | one report surface re-pointed so far. Each further re-point takes a Table B row — see §6 |
| `P5-4` | `analytics` | SURFACES-IN-TABLE-B | the slice this condition is attached at |
| `P5-5` | `analytics` | SURFACES-IN-TABLE-B | the `Coupon discounts given` tile |
| `P5-6` | `analytics` | SURFACES-IN-TABLE-B | the `Repeat purchase` tile |
| `P5-7` | `platform-analytics` `operator-dashboard` | SURFACES-IN-TABLE-B | the operator dashboard's Top Selling Store / Most Popular Store took `MetricScope::stores()` in this slice. **Both surfaces changed again on 2026-12-06 (`P05-14`, the cross-tenant parity close), and the reader count above moved 6 -> 7 with it:** `platform-analytics` gained a `Conversion` tile and four panels (`Coupon discounts given`, `Referring pages`, `Devices by referring page`, `Campaign traffic`), and `operator-dashboard`'s Top Selling Store basis sentence changed with `D-N31`. **Both capture records predate all of it, and that is stated rather than hidden**, on the same terms as `P5-9` below: the gate asserts a record EXISTS, not that it is current. The AR/EN evidence for the new figures is `PlatformCrossTenantBreakdownTest`'s rendered-page assertions (the Arabic page asserted by Arabic literal with the English label absent, in both directions) and `OperatorDashboardTopStoresTest`'s, not a new four-combination capture. The five figures introduce **no new CSS, no new colour and no new class** -- measured against the committed view, every class they use (`ss-muted`, `ss-stat__hint`, `ss-visually-hidden`, `table-responsive`, `col-12`, `h5`) already appears in it and no `style` attribute was added -- so they add no contrast surface and a re-capture would show the same tokens further down the page |
| `P5-8` | `analytics` `platform-analytics` | SURFACES-IN-TABLE-B | the CSV itself has no appearance. This slice's **pixels** are the export control and the schedule panel on both analytics screens, so those are the surfaces it owns here |
| `P5-9` | `analytics` | SURFACES-IN-TABLE-B | **the display half is now built (2026-11-29, `P05-11` / §17): the `Loyalty points` panel.** This row read `NO-RENDERED-SURFACE` with the note *"takes a Table B row when it is"*, which is what this change does. The earlier half — a division-by-zero fix on eleven payment paths — still renders nothing of its own. **`analytics`'s capture record predates this panel**, and that is stated rather than hidden: the gate asserts a record EXISTS, not that it is current, so the AR/EN evidence for the panel itself is `LoyaltyPanelTest`'s rendered-page assertions (`dir="rtl"`, the Arabic labels asserted as Arabic literals, and the English label asserted absent from the Arabic page) and not a new four-combination capture. The panel introduces **no new CSS and no new colour** — it is the existing breakdown markup, classes included — so it adds no contrast surface; a re-capture would show the same tokens one card lower |
| `P5-10` | `finance` | SURFACES-IN-TABLE-B | the profit figures |
| `P5-11` | `analytics` `finance` | SURFACES-IN-TABLE-B | `<x-ss.stat>`'s caveat slot, measured in Chromium at the time (`evidence/p5-11-stat-hint-2026-11-17/`) |
| `P5-12` | — | NO-RENDERED-SURFACE | a vendored reward listener; no first-party view |
| `P5-13` | — | NO-RENDERED-SURFACE | server-side redemption eligibility. The checkout it decides for is Phase 03's surface, not a Phase 05 screen |
| `P5-14` | `finance` | SURFACES-IN-TABLE-B | an audit of PR #140's deletions, whose one UI restoration was the `/finance` status filter (`order_cancelled` / `order_refunded`) |
| `P5-15` | — | NO-RENDERED-SURFACE | the consent store is built and **unwired**; wiring it to a screen takes a Table B row |
| `P5-16` | `finance` | SURFACES-IN-TABLE-B | D1 and D2 on `/finance`. The slice recorded "I did not capture screenshots for this slice" — that is what `finance`'s row below now closes |

<!-- /GATE-TABLE -->

---

## 4. Table B — the Phase 05 surfaces, and their four-combination evidence

`marker` is the English `h1` the page prints; the gate asserts it against the capture record, and
asserts the Arabic `h1` is present and different.

Status is a closed vocabulary pinned in the test, not in this document: `CAPTURED`, or
`BLOCKED:<reason>` from `SQLITE-MYSQL-ONLY-SQL` / `NO-DEV-FIXTURE-DATA` /
`OWNER-DECISION-PENDING`. A new blocker is a change to the test file, which a reviewer reads.

<!-- GATE-TABLE: SURFACES -->

| surface | route | view | principal | marker | status | evidence |
|---|---|---|---|---|---|---|
| `analytics` | `GET /analytics` | `resources/views/analytics/index.blade.php` | merchant | `Analytics` | `CAPTURED` | `docs/development/phase-5/evidence/p05-16-four-combinations-2026-11-26/merchant` |
| `platform-analytics` | `GET /platform/analytics` | `resources/views/platform/analytics.blade.php` | operator | `Platform analytics` | `CAPTURED` | `docs/development/phase-5/evidence/p05-16-four-combinations-2026-11-26/operator` |
| `finance` | `GET /finance` | `resources/views/finance/index.blade.php` | merchant | `Finance` | `CAPTURED` | `docs/development/phase-5/evidence/p05-16-four-combinations-2026-11-26/merchant` |
| `finance-reports` | `GET /finance-reports` | `resources/views/reports/finance_report.blade.php` | merchant | `Finance Report` | `CAPTURED` | `docs/development/phase-5/evidence/p05-16-four-combinations-2026-11-26/merchant` |
| `merchant-dashboard` | `GET /dashboard` | `resources/views/dashboard.blade.php` | merchant | `Dashboard` | `CAPTURED` | `docs/development/phase-5/evidence/p05-16-four-combinations-2026-11-26/merchant` |
| `operator-dashboard` | `GET /dashboard` | `resources/views/superadmin/dashboard.blade.php` | operator | `Dashboard` | `CAPTURED` | `docs/development/phase-5/evidence/p05-16-four-combinations-2026-11-26/operator` |

<!-- /GATE-TABLE -->

**The blocked ceiling is asserted as an EXACT figure, in both directions** — the
`assert-known-test-outcomes.php` pattern, where an undeclared failure and an unexpectedly-passing
declared failure both fail the gate. A ceiling that only bounds from above lets blocked rows
accumulate; one that is not asserted downwards stays stale after the blocker clears.

<!-- GATE-BLOCKED-CEILING: 0 -->

**Zero, and it is a real zero.** `/finance-reports` was expected to be `BLOCKED:SQLITE-MYSQL-ONLY-SQL`
like the three Phase 2.5 report chart bodies; it was driven instead of assumed and it renders in all
four combinations, because `ReportController@financeReport` reads `FinanceLedgerFigures` rather than
raw `MONTH()`.

---

## 5. Table C — who reads the metric layer, and what it feeds

**This is the arm that makes a new Phase 05 surface impossible to add quietly.** §1 of the
execution plan forbids a controller computing money inline, so every Phase 05 figure reaches a
screen through `App\Support\Metrics\`. The gate counts the references to that namespace — comments
stripped — in every first-party file under `app/` and `resources/views/` outside the layer, and
asserts this table matches **exactly**, both the set of files and each file's count.

The count matters as much as the set. Re-pointing an existing screen at the metric layer, which is
what `P5-3` does, adds no file and no `view()` call; it adds a reference. A changed number is a red
test naming the file and asking what it now puts on a screen.

**2026-11-26 (GAP-152 / P05-04, the adoption half). A ROW WAS DELETED AND TWO COUNTS MOVED, and the
deletion is the interesting one.** `resources/views/dashboard/overview.blade.php` no longer reads
the metric layer at all: the merchant dashboard's `Order value` tile composed its hint inside a
thirty-line raw-PHP block in the view, which read the `MetricResult`'s `currencies()` and
`totalIn()` and never its `caveats()` -- so `GrossMerchandiseValue`'s own `FLOAT_PRECISION`
(measured: GMV is the one money metric that cannot read `store_order_financials`' DECIMAL and must
come off `orders.final_price`, which is FLOAT) reached the busiest money figure in the product on no
screen. The composition moved to `App\Support\Metrics\DashboardOrderValueFigure`, beside the
metric, and the view renders `<x-ss.figure>`, which has no `hint` prop to forget. **The view reading
the layer FEWER times is the improvement**, not a regression: it now reads no figure logic at all.
`HomeController.php` 7 -> 8 for the new producer call, and
`app/Support/Reports/ReportFigureNote.php` 1 -> 2, because its five composites now derive their
words from one declared caveat list through `CaveatedFigure` instead of each ending with its own
`MetricCaveat::message(FLOAT_PRECISION)` literal. The surface is unchanged -- `merchant-dashboard`
is still the screen and its four-combination evidence still covers it -- so no SURFACES row moves.
Pinned by `DashboardOrderValueStatesItsPrecisionTest` and `AnalyticsTilesCarryTheirCaveatsTest`.

<!-- GATE-TABLE: READERS -->

| file | references | feeds |
|---|---|---|
| `app/Http/Controllers/HomeController.php` | 8 | `merchant-dashboard`, `operator-dashboard` |
| `app/DataTables/CouponDataTable.php` | 1 | the `Redemptions` column on the coupon list (`GET /coupon`) — `MKT-001` (d), the per-coupon redemption count. **Its four-combination capture is NOT taken**: `P05-16`'s captures cover the six surfaces in Table B and this screen is not one of them, so no row is added there and nothing here claims one. What IS verified, by `CouponListShowsRedemptionsTest::test_the_coverage_sentence_is_bilingual_and_the_page_mirrors`, is the BILINGUAL half in both directions — `lang`, `dir` and the translated sentence, driven through a real request with the merchant's own `language`. The APPEARANCE half (light/dark) is unverified, and the column adds no colour of its own: the cell is plain text in `.ss-dt-num`, whose alignment is the logical `end` |
| `app/Http/Controllers/CouponController.php` | 1 | as above — it resolves the coverage once per page load and hands it to the view; it computes no figure |
| `resources/views/coupon/_redemption_coverage.blade.php` | 6 | as above — the sentence that states what the counts cover. The six references are two `CouponRedemptionsByCoupon` coverage constants and the two `MetricCaveat` constants with the `message()` call on each; the wording is `MetricCaveat`'s, so this screen and `analytics` say the same sentence about the same subject |
| `resources/views/coupon/show.blade.php` | 2 | the unreliable-records disclosure above the per-coupon redemption **Amount** list (`GET /coupon/{coupon}`) — `P05-10` / `GAP-542`. The two references are the `MetricCaveat::COUPON_REDEMPTION_UNRELIABLE` constant and the `message()` call on it; the wording is `MetricCaveat`'s, so this screen says the same sentence `analytics` does about the same subject. **Its four-combination capture is NOT taken**, as with the coupon list above: the disclosure is plain `.ss-muted` text and adds no colour of its own, so it opens no appearance surface. The BILINGUAL half is verified by `CouponRedemptionAmountDisclosureTest::test_the_disclosure_is_printed_through_the_translator` |
| `app/Http/Controllers/MerchantAnalyticsController.php` | 3 | `analytics`; `GET /analytics/export` (CSV, no rendered page); and, from 2026-12-06, `analytics-custom-reports` (`GET /analytics/reports`) and `GET /analytics/reports/export` (CSV). 2 -> 3 for the `MoneyText` call that renders a custom report's money cells in the merchant's own currency formatting — the same helper `analytics` uses, so the two screens cannot format one amount two ways |
| `app/Http/Controllers/Api/CustomReportDefinitionApiController.php` | 1 | `ANA-003`, 2026-12-19 — the admin app's custom-reports doors (`api/admin/custom-reports*`, JSON). **Not a screen, and not a screen in this repository either**, the same stance the summary door below holds. The one reference is `use App\Support\Metrics\MoneyText` — the SAME helper `analytics` and the custom-reports web screen (`MerchantAnalyticsController` above) use to render a report's money cells in the merchant's own currency formatting, so the app and the web cannot format one amount two ways. **No SURFACES row is added and none is claimed**: the renderer is a Flutter screen in `StoreSyria_app98`, recorded on the `ANA-003` delivery, not counted as a web surface here |
| `app/Http/Controllers/Api/MerchantAnalyticsSummaryApiController.php` | 2 | `GET api/admin/merchant-analytics` (JSON) — **not a screen, and not a screen in this repository either**, which is the whole of its appearance position, the same stance `app/Support/Api/DashboardFigureNotes.php` holds below. `ANA-SUMMARY`(a): the admin app's merchant analytics-summary door. The two references are the `CaveatedFigure` import and the one `MerchantAnalyticsFigures::forStore()` call — **the SAME single reader the `analytics` screen calls** (`MerchantAnalyticsController` above), so the app and the web screen cannot compute one figure two ways nor disagree about its caveats. It introduces **no wording of its own**: every caveat sentence is `MetricCaveat`'s, resolved through `CaveatedFigure`, and whose bilingual declaration is the whole-metric-layer half of `AnalyticsMessagesAreDeclaredTest`. **No SURFACES row is added and none is claimed**, because the renderer is a Flutter screen in `StoreSyria_app98`; that client half is recorded on the `ANA-SUMMARY` delivery, not counted as a web surface here |
| `app/Http/Controllers/PlatformAnalyticsController.php` | 5 | `platform-analytics`; `GET /platform/analytics/export` (CSV, no rendered page). **7 -> 5 on 2026-12-13 (`D-N35` / `P05-02` / `P05-03` / `P05-04`, commit `c5455e88d`), and it went DOWN because a figure was ADDED — which is the one direction a reader of this column will not expect.** `export()` held three hand-rolled `FigureCsv::currencyRows()` calls, one per currency block, and the five `D-N35` figures would have made it eight. They are one loop over `currencyBlockLabels()` now, so the count fell by two while the screen gained five figures: **this column counts REFERENCES to the layer, not figures, and consolidating duplicated call sites is exactly what it should reward.** Re-measured by the test below, which reads the file. Previously 6 -> 7 on 2026-12-06 (`P05-14`), for the five operator figure groups that closed the merchant/operator parity — `conversion`, `channels`, `deviceChannels`, `campaigns` and `redemptions` — which read the layer through one added call rather than five. **Both this row and the one above moved on 2026-12-06, on two branches, from the same base of 6 and 2: each side's table was right about its own row and carried the OTHER row's base figure, so taking either whole would have reverted a measured count.** The two were merged as a union and then re-measured by `Phase05BilingualAppearanceGateTest::test_each_declared_reader_carries_its_measured_reference_count`, which reads the files rather than this table |
| `app/Http/Controllers/ReportController.php` | 5 | `finance-reports`; the period window and sales tile it shares with report surfaces `P5-3` has not re-pointed yet. **3 -> 5, `ANA-003`(c), 2026-12-15** — `finance_report_export` adds `Metrics\FigureCsv` (the import) and a second `Metrics\WalletEntitlementFigure::forStore()` call, both comment-stripped, measured with the same `substr_count` rule this column is asserted by. **NO SURFACES ROW IS ADDED AND NONE IS CLAIMED:** the two references put the same three figures `finance-reports` already shows into a CSV, which renders no markup, has no direction and no theme -- the position `AnalyticsExportRows` and `CustomReportCsv` already hold below. The BILINGUAL half is still real and is covered where it can be: `__()` has run before `FigureCsv` sees a cell, so an Arabic session exports Arabic labels, periods and disclosures, and `FigureCsv` strips the bidi isolates that are correct in HTML and wrong in a spreadsheet cell |
| `app/Http/Controllers/StoreFinanceController.php` | 6 | `finance` |
| `app/Services/Reports/ScheduledReportRunner.php` | 2 | the scheduled analytics **e-mail** (`ScheduledAnalyticsReport`), not a screen — see §6 |
| `app/Services/SaasRevenueFigures.php` | 2 | `PlanController` and `SuperAdminRevenueController`: **Phase 06** surfaces, whose appearance acceptance is Phase 06's |
| `app/Support/Analytics/AnalyticsExportRows.php` | 1 | the two CSV exports above |
| `app/Support/Analytics/AnalyticsPeriod.php` | 1 | the period selector on `analytics` |
| `app/Support/Analytics/MetricThreshold.php` | 4 | the threshold panel on `analytics`; `RecoveryQueueController` (Phase 04 surface) |
| `app/Support/Api/DashboardFigureNotes.php` | 1 | `POST api/admin/dashboard` (JSON) — **not a screen, and not a screen in this repository either**, which is the whole of its appearance position. `ANA-007`(f): it adds the `figure_notes` key carrying a period, a basis sentence, a caveat list and an authoritative flag for each dashboard figure the admin app is served. The one reference is `MetricCaveat`, used only to resolve a caveat KEY to its sentence and to ask whether it is blocking — the same wording `analytics` and `finance` print, so the app cannot say something different about the same subject. It introduces **no wording of its own**: every sentence is a `ReportFigureNote` method, enrolled in `ReportFigureNoteIsTheOnlySourceTest`. **No SURFACES row is added and none is claimed.** The BILINGUAL half is structural rather than captured — the sentences go through `__()` at request time, and both languages hold all seven keys (`LoyaltyStringsAreTranslatedTest`'s sibling census covers the file-level claim); the APPEARANCE half does not apply, because the renderer is a Flutter widget in `StoreSyria_app98` that does not exist yet. That client half is recorded as outstanding on the `ANA-007` row rather than counted as delivered |
| `app/Support/Customers/CustomerMoneyFigures.php` | 4 | the customer detail money tiles: **Phase 02 / 2.5** surface; and `Api\DashboardController` (JSON) |
| `app/Support/Customers/CustomerMoneyTiles.php` | 5 | as above |
| `app/Support/Operator/StoreThreeSixty.php` | 5 | `platform-stores-360` — the operator's Store 360 screen (`GAP-232` / `ADM-002`): **Phase 06** surface, whose appearance acceptance is Phase 06's. It reads `GrossMerchandiseValue` through `MetricScope::store()` for one tenant and renders the per-currency rows and the metric's own caveats; it adds no new figure of its own |
| `app/Support/Reports/CustomReportAccumulator.php` | 1 | `analytics-custom-reports` — ALL the arithmetic of a merchant-defined report (`ANA-003`(b)), and the one reference is `MetricCaveat`: the caveats a custom report carries are the SHARED vocabulary, not new wording, so a mixed-currency period says on this screen what it says on `analytics`. **Its four-combination capture is NOT taken** — `P05-16`'s captures cover the six surfaces in Table B and this screen is not one of them, so no SURFACES row is added and nothing here claims one; CLAUDE.md records browser capture as memory-bound (`P05-17`). What IS verified, by `CustomReportSurfaceTest` and `CustomReportScheduleTest` driving real requests: the BILINGUAL half in both directions (through the session, because `SetLocate` resolves the locale per request), and every figure by hand against a fixed window (`CustomReportArithmeticTest`). The APPEARANCE half (light/dark) is unverified and the screen adds no colour of its own: it renders `x-ss.attention`, `x-ss.empty`, `ss-badge--warning` and `.ss-num` from `public/css/store-syria-ds.css`, whose two themes are pinned elsewhere |
| `app/Support/Reports/CustomReportCsv.php` | 1 | the custom-report CSV (`GET /analytics/reports/export`) and the scheduled send of the same file — **not a screen**, so it needs no appearance evidence, the same position `AnalyticsExportRows` holds above. The one reference is `MetricCaveat`, for the identical reason: the file repeats the screen's own caveat wording rather than inventing export-only prose |
| `resources/views/analytics/custom-reports.blade.php` | 3 | `analytics-custom-reports` — the screen itself. The three references are `AnalyticsPeriod::MAX_SPAN_DAYS` in the period hint and two `MoneyText` calls in the table body and its `tfoot`. Capture position, and what is verified instead, exactly as the accumulator row above states |
| `app/Support/Reports/DimensionPeriodRevenue.php` | 1 | the by-dimension report bodies (`ReportController`) |
| `app/Support/Reports/FinanceReportCsv.php` | 1 | the finance report's CSV (`GET /finance-report-export`, `ANA-003`(c)) — **not a screen**, so it needs no appearance evidence, the same position `CustomReportCsv` and `AnalyticsExportRows` hold. The one reference is `FigureCsv`, and that is the whole of it: this file chooses three LABELS (the screen's own `:label` strings, asserted equal to them by `ReportExportRowsTest`) and hands the figures it was given straight to that writer. It computes nothing, re-reads no ledger and re-implements no clamp, so it can introduce no figure and no wording of its own |
| `app/Support/Reports/ReportCurrencyNarrowing.php` | 1 | `order-reports-chart` and `order-reports-chart-data` — the two order-report chart bodies (AJAX fragments of `reports/order_report` and `reports/bar_chart_order_report`), whose four money figures it narrows to the store's own currency (`P05-05`). The one reference is `MoneyText`, and that is the whole of its appearance surface: the sentences it builds are `DimensionPeriodRevenue`'s OWN four translation keys, so no new wording is introduced and a mixed-currency period says on these two screens exactly what it says on the by-dimension reports. It renders no markup of its own — the text reaches the page as the `:hint` of `<x-ss.stat>` in `reports/_sales_stats.blade.php`, whose light/dark rendering is pinned by `StatHintIsVisibleTest`, so **no SURFACES row is added and none is claimed**. The BILINGUAL half is verified in both directions by `OrderReportChartsCurrencyTest` driving real requests through the session (`SetLocate` resolves the locale per request), and every figure by hand against a fixed window |
| `app/Support/Reports/ReportFigureNote.php` | 2 | the disclosure note under a report figure, and the carrier its five composites now derive their words from |
| `app/Support/TopSellersByRevenue.php` | 1 | the top-sellers panel shared by the dashboards and the reports |
| `resources/views/components/ss/figure.blade.php` | 2 | the shared figure component rendered on `analytics`, `finance` and the dashboards |
| `resources/views/finance/index.blade.php` | 3 | `finance` |
| `resources/views/order/brand_category_chart.blade.php` | 1 | the brand/category chart body (AJAX fragment of the order reports) |
| `resources/views/reports/order_brand_chart.blade.php` | 1 | the brand sales chart body (AJAX fragment) |
| `resources/views/reports/order_category_chart.blade.php` | 1 | the category sales chart body (AJAX fragment) |
| `resources/views/reports/order_product_chart.blade.php` | 1 | the product sales chart body (AJAX fragment) |

<!-- /GATE-TABLE -->

### Table D — the declared physical-direction constructs

A registered surface must not pin a side. The exceptions are pinned **exactly**: an undeclared hit
fails, and so does a declared hit the view no longer carries, because a stale exception is a claim
nobody re-reads. Logical properties — `margin-inline-start`, Bootstrap 5's `ms-*`/`me-*`, `text-end`
— flip with the document and are not hits.

<!-- GATE-TABLE: DIRECTION-EXCEPTIONS -->

| view | hit | count | reason |
|---|---|---|---|
| `resources/views/analytics/index.blade.php` | `dir="ltr"` | 1 | **correct bidi, not a defect.** The scheduled-export clock time (`H:i`) must not reorder inside an Arabic sentence. An isolated LTR run for a time is the right markup, and removing it would be the bug |

<!-- /GATE-TABLE -->

**ONE ROW LEFT THIS TABLE ON 2026-12-06 BECAUSE THE FINDING WAS FIXED, AND THE GATE HAD BEEN RED
FOR IT.** The row read: *"`resources/views/dashboard.blade.php` | `text-right` | 1 | a finding, not
an exemption with a reason. … The fix is one word: `text-end`"*. The heading no longer carries it
at all — it is `class="sort ss-dt-num"`, a logical numeric treatment, which is better than the
`text-end` the row prescribed. The only `text-right` left in that view is inside a Blade comment
explaining the change, and this gate strips comments before it counts, so it correctly saw none.

The row's own paragraph above says a declared hit the view no longer carries **fails**, *"because a
stale exception is a claim nobody re-reads"* — and that is exactly what happened: whichever slice
fixed the heading did not delete the row, so `test_no_registered_surface_pins_a_side_except_where_
the_register_says_why` was red in the required Unit suite, naming the remedy in its own failure
message. Found 2026-12-06 by lane K running `tests/Unit/Governance` for an unrelated slice, which is
the third time `CLAUDE.md` §3's register-decay hazard has been found by a lane that did not cause
it. The deletion is the whole fix; no view changed.

---

## 6. What this gate does NOT catch

Stated rather than implied, because a gate that overstates its reach is worse than one that states
its limits.

- **It does not look at pixels.** It reads the capture's own record. A premise line can be typed by
  a person exactly as a JSON file can; what the gate makes impossible is the **absence** of a
  record, not its forgery.
- **It computes no contrast ratios.** `render-matrix.cjs` records what rendered.
  `audit-merchant-screens.cjs` is the tool that composites a colour against its first opaque
  ancestor and measures; the 2026-11-24 run of it over `/analytics` and `/platform/analytics` found
  **zero** failures in all four combinations. `finance`, `finance-reports` and the two dashboards
  have **not** been re-audited for contrast under this gate, and no row here claims they have.
- **AND THE `APP_DEBUG` SETTING IS STATED ON THE WRONG ONE OF THE TWO RECORDS — recorded 2026-12-01
  under `P05-06`.** The render record (`p05-16-four-combinations-2026-11-26`) states `APP_DEBUG=false`
  and computes no ratios. The contrast record (`p5-r8-four-combinations-2026-11-24`) computes the
  ratios and states its viewport and `deviceScaleFactor` but **not** its debug setting — and the
  render record's own README reports that the FIRST run of that capture carried a debug bar *"and it
  covered the foot of every image"*, which can both overlay content and hide a node from the audit.
  So *"`/analytics` passes the compositing contrast harness with `APP_DEBUG` off"* was not evidenced,
  although both halves were evidenced separately.
  **CLOSED FOR `/analytics` ON 2026-12-01 —** `evidence/p05-06-app-debug-off-2026-12-01/`. The
  harness was re-run over `/analytics` in all four combinations with `APP_DEBUG=false` on both the
  server and the run: **0 overflow, 0 broken images, 0 nameless controls, 0 low contrast** in every
  combination, and `APP_DEBUG` **observed** rather than declared — `.phpdebugbar` roots counted
  **0** per combination, beside `data-ss-theme`, the rendered `dir`/`lang`, the computed `body`
  background (`rgb(249,250,251)` light, `rgb(34,36,44)` dark) and a different discriminating
  stylesheet for each of the four. *(Superseded reading: "Closing it needs a re-shoot, and a
  re-shoot needs the shared dev fixture frozen: `audit-merchant-screens.cjs` hard-codes the
  repository path and drives `set-admin-preview-state.php`, which rewrites the principal's theme,
  direction and language between rows.")* It no longer hard-codes it: the repository root is
  resolved from the harness's own location with a `--repo` override, the run holds an exclusive lock
  on the fixture it mutates, and a missing fixture or state tool is refused — so the re-shoot ran
  from a worktree on a fixture built there, freezing nothing shared.
  **Two limits of that closure, stated here so it is not read wider than it is:** it covers
  `/analytics` only — `/platform/analytics` and the four screens named in the bullet above are still
  unaudited under this clause — and the harness asserts **no theme premise of its own**, so the
  record supplies one beside it rather than the instrument carrying it.
  `OWNER-DECISION-PACKAGE.md` §6 already owns the same class for the Store 360, KYC,
  CTRL and operations screens.
- **IT MEASURES TAP TARGETS AND THE RECORD THAT REPORTED THEM MIS-ATTRIBUTED 13 OF 16 TO ACCEPTED
  SHARED CHROME — refuted 2026-12-02, `GAP-541`, owner question `J131`.** This is stated here, in
  the section about what the gate does not catch, because the gate reads a capture's own record and
  **cannot tell a correct count from a wrong attribution of that count**. The 2026-11-24 contrast
  record (`p5-r8-four-combinations-2026-11-24`) reports 16 small targets on `/analytics` and says
  *"Every small target belongs to the SHARED CHROME, not to either screen"*, tying them to
  *Phase 2.5's 24 PREMIUM VERIFIED surfaces went through owner visual acceptance with that chrome as
  it is*. Measured by executing the harness's own predicate:

  | record | count | what the record says they are | what they are |
  |---|---|---|---|
  | `p5-r8-four-combinations-2026-11-24` (`audit-merchant-screens.cjs`, 2026-11-24) | **16** | 3 named chrome controls **+ 13 `a.dash-link 224x43` sidebar entries** | 3 chrome controls **+ 13 of `/analytics`'s own `.form-control`/`.ss-btn` controls** |
  | `p05-06-app-debug-off-2026-12-01` (the same harness, predicate byte-identical) | **13** | `/analytics`'s own controls, named one by one | the **same** 13; the 3 chrome ones were raised to 44px by `D-25`/`P05-16` on 2026-11-30 |

  The rule is `((w < 44 || h < 44) && tagName !== 'A') || (w < 24 || h < 24)`. It **exempts an `A`
  element unless a dimension is under 24**, and `a.dash-link` is 224×43, so **the shape the earlier
  record credits 13 of its 16 to cannot be flagged at all.** The two counts are therefore the same
  population measured twice, not a before and after.

  **AN ACCEPTANCE THAT COVERED SHARED CHROME DOES NOT COVER A SCREEN'S OWN CONTROLS, and that is the
  sentence this bullet exists to put in front of a reader.** Phase 2.5's visual acceptance was of the
  merchant layout every surface renders. The thirteen are `/analytics`'s period control, saved-period
  form, scheduled-export form and three alert-threshold fields — **Phase 05 forms built after that
  acceptance**, nine `.form-control` at **41px** and four `.ss-btn … w-100` at **38px** against the
  44px floor, failing on **height** in every case (every width is ≥ 184px), identical in all four
  combinations. They have had **no acceptance of any kind**, and nothing in this gate or in the
  `D-25`/`P05-16` tap-target slice covered them.

  **Nothing was changed in response, deliberately:** 38/41px are the shipped `.ss-btn` and
  `.form-control` metrics, so raising them is a design-system decision whose blast radius is every
  form in the product. `J131` states it in four options and names no recommendation.
  **Re-runnable:** `evidence/p05-06-app-debug-off-2026-12-01/reconcile-small-target-attribution.cjs`
  — 11 shapes, 0 verdicts changed, with a premise step that re-reads the predicate out of the live
  harness and fails if the copy has drifted.
- **A view that receives figures as plain variables never names the metric layer** and is invisible
  to the Table C census. Two measured examples on this tree: `superadmin/dashboard.blade.php` and
  `reports/order_report.blade.php` name it **only in comments**. Such a view is reached through its
  controller, which does name it, and Table C's `feeds` column is the human-written bridge. The
  gate checks that the bridge's view files exist; it cannot derive the bridge.
- **The scheduled analytics e-mail is a rendered Phase 05 artefact with no Table B row.**
  `ScheduledReportRunner` sends `ScheduledAnalyticsReport`, whose body is a Blade view. It is not a
  `GET` route and has no light/dark of its own, so the appearance half does not apply — but the
  **bilingual half does**, and nothing here checks it. Recorded as an open item.
- **It cannot tell which principal produced a capture.** The record has no such field. The register
  declares the principal and the directory name carries it; the content marker catches a capture of
  a *different screen*, not of the same screen by the wrong principal.
- **A slice that renders a screen and never writes its route down escapes the anti-escape arm.**
  That arm reads the slice's own section of the plan, so it can only make the requirement stricter
  — it stops `P5-4` declaring it renders nothing, because `P5-4`'s text says `/analytics`. `P5-1`,
  `P5-3` and `P5-11` each render a surface and name no route; their rows are honest rather than
  forced. A slice is still free to be written in a way that avoids the tripwire. What it is not
  free to do is touch the metric layer silently: that is Table C's count, and it is not prose.
- **Evidence nobody cites is not flagged.** A capture directory under `evidence/` that no row
  points at is left alone, because three such directories belong to other records
  (`p5-11-stat-hint-2026-11-17`, `p5-r8-four-combinations-2026-11-24`, `mkt-008-batch2`) and a
  gate that demanded a citation for each would be asserting other slices' filing, not this
  condition.
- **It says nothing about whether the Arabic reads like Arabic**, or whether a label describes its
  control. That is human review, outstanding here exactly as M7 §7 records it for the storefront.
- **Further `P5-3` re-points are caught by the reference count, not by name.** When a report
  surface is re-pointed at the metric layer, `ReportController`'s count moves and the gate reddens;
  the author then adds that surface's Table B row. The three report chart bodies Phase 2.5 recorded
  as `BLOCKED` on SQLite (`reports-chart`, `order-reports-chart`, `order-reports-chart-data`) are
  **not** Phase 05 surfaces yet and deliberately have no row.
