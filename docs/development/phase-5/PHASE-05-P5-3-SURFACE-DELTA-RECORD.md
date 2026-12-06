# P5-3 — the before/after figure record, per surface

**Row:** `P05-05` (P5-3 ReportController predicate replacement) · **measured 2026-11-30** on
`ws/p9-stat`, forked from `3fa8b59ed`.

The owner's wording for this slice, quoted in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`:

> "Point the existing report surfaces at the P5-2 metric layer, one surface at a time, **with a
> before/after figure recorded for each**. This changes numbers merchants currently see — every
> surface needs its delta stated, not just its code changed."

The row's gap, as re-measured on 2026-11-24, was exactly that record: *"The before/after figure
record per surface, which the requirement asks for explicitly and which no surface has."* This
document is that record. It is produced **from measurement of the current tree**, not from the git
log of the changes that did the re-pointing.

---

## 1. The record is executable, and that is the point

Every delta below is recomputed on each test run by
`tests/Feature/Analytics/RepointedSurfaceDeltaRecordTest`.

A delta written only in prose is a figure duplicated with nothing checking it — the failure mode
CLAUDE.md §4 states in terms ("a duplicated figure is only safe if something checks it") and which
this repository has already hit on the model-caching census, the per-phase requirement counts and
eleven stale docblocks. It is also worse than merely decaying: **a surface silently re-pointed back
to an unfiltered sum would leave every written number in this file intact.** So the "before" is
recomputed from the legacy formula and the "after" is read off the live surface.

**Where the "before" comes from.** Each legacy formula is still LIVE in this tree, in the same file,
computing the tile printed beside the re-pointed one. The comparison is therefore a measurement of
the current product. It is also what makes the delta meaningful to a merchant: on
`reports/_sales_stats` the old figure and the new figure render **on the same card, a few pixels
apart**, so a merchant who expects them to agree is misreading the screen in exactly the way the
delta describes.

**The shared fixture** is the shape that separates the two definitions — money *demanded* and money
*collected* differ precisely when an order is unpaid, cancelled, or paid in a different period from
the one it was placed in:

| order | `final_price` | `delivery_price` | `tax_price` | ledger |
|---|---|---|---|---|
| paid | 100.00 | 10.00 | 5.00 | `paid`, `paid_amount` 100.00, `paid_at` inside the window |
| unpaid | 200.00 | 20.00 | 10.00 | `pending`, nothing captured |
| cancelled | 300.00 | 0.00 | 0.00 | `cancelled`, nothing captured |
| earlier | 400.00 | 0.00 | 0.00 | `paid` in February 2025 |

A fixture of fully-paid orders would record a delta of zero for every surface and prove nothing in
either direction, so the premise case asserts the separation before any delta is claimed.

---

## 2. Surface 1 — `Payments received` on the sales report (ANA-005)

The tile the slice added to `reports/_sales_stats` beside the six demand tiles already there (`SalesReportCollectionFigureTest`'s docblock counts the same six).
Legacy formula, still live in `ReportController::order_reports_chart()` and
`::order_reports_chart_data()`, verbatim:

```php
$TotalgrossSale  += (float) $order->final_price;
$TotalNetSale    += (float) ($order->final_price - $order->delivery_price - $order->tax_price);
```

— over every order the window selected, whatever its payment state.

| | figure |
|---|---|
| before — `Order value, including shipping and tax` | **600.00 USD** |
| before — `Order value` | **555.00 USD** |
| after — `Payments received` | **100.00 USD** |
| **delta** | **−500.00 / −455.00 USD** |

The direction is always downward and never upward: `CollectedCustomerPayments` reads the entitlement
ledger for captured money, which is a subset of the orders the demand tiles sum. A delta of zero
would mean every order in the window had been paid in full within it.

The tile is also **qualified, not bare** — the test asserts the carrier's `hint()` is non-empty,
because a changed number with no disclosure beside it is the half of this slice `P05-04` owns.

---

## 3. Surface 2 — the same figure over a window the ledger cannot vouch for

D1 Option A's second half: *"A merchant asking for last year gets a refusal with a reason instead of
a figure."* Here the delta is not a number.

| | figure |
|---|---|
| before — `Order value`, a February 2025 window | **400.00 USD**, computed off `orders` |
| after — `Payments received`, a January 2025 window, **bounded** coverage | **a refusal naming the date it can answer from** |
| **delta** | a number replaced by a stated absence |

`0.00` here would be a claim about the business; the refusal is a claim about the record.

**The other direction is measured, and it corrected this document's first draft.** With a
**complete** ledger, `FinanceLedgerFigures` answers that same empty January 2025 window with
`0.00 USD` — and is right to: every order has a ledger row, so the record can speak for the period
and the honest answer is that nothing was collected. **The refusal is a property of BOUNDED
coverage, not of an empty window.** A test that drove only the complete-ledger case would have
recorded the opposite rule, so the committed test drives both, in order.

---

## 4. Surface 3 — Top Category / Top Brand (ANA-TOP) and the per-product report (P5-R7-A)

The defect these re-points closed was **adding currencies together**. The accumulator in those eight
period branches was `+= (float) ($product['final_price'])` with no reference to
`orders.currency_code`, so a store that had taken 25 EUR and 90 USD was shown `115.00` behind one
symbol — which `DimensionPeriodRevenue`'s own docblock calls *"not a quantity of anything"*.

| | figure |
|---|---|
| before | **115.00** behind the store's single configured symbol |
| after | **90.00 USD**, with **25.00 EUR** listed separately and never added |
| **delta** | **−25.00** on the printed total, plus one amount that was previously invisible |

So the delta is **downward on the figure and upward on what the merchant is told**, which is the
shape of this whole slice.

`CategoryBrandReportCurrencyTest::test_two_currencies_are_not_added_into_one_figure` already drives
the real routes for the *after* half, through all five period branches. What the delta test adds is
the *before* figure, **computed rather than remembered**, so the record states the number a merchant
used to read.

---

## 5. Surfaces 4 and 5 — already executable in both directions, and said so here

These two were re-pointed earlier in the slice and their deltas are already driven by committed
tests. Nothing is re-asserted here; the record names where each direction is executed, by **method**
rather than by line, so a grep finds it and the citation cannot drift.

**Surface 4 — period filters on the five genuinely unfiltered report screens (ANA-002 / `GAP-221`).**
The delta is "all time" → "the window the merchant chose", and both directions run:

| direction | where it is executed |
|---|---|
| after — a requested period narrows the figures | `CountryOrderReportPeriodTest::test_a_requested_period_narrows_the_per_country_counts`, `::test_the_total_is_windowed_with_the_chart`, `::test_the_unmapped_count_follows_the_window` |
| before — the unasked case still covers all time | `CountryOrderReportPeriodTest::test_with_no_period_requested_the_report_still_covers_all_time`, `::test_choosing_all_time_in_the_control_is_not_a_period` |

Equivalent pairs exist for the other four screens, each with its own "no period requested" limb
asserting the before state: `OrderStatusReportPeriodTest::test_with_no_period_requested_the_report_still_covers_all_time`,
`DownloadableProductReportPeriodTest::test_with_no_period_requested_every_order_is_still_drawn`,
`FinanceReportPeriodTest::test_with_no_period_requested_the_figures_are_unchanged` and
`TopSalesReportPeriodTest::test_with_no_period_requested_the_screen_answers_exactly_as_before`
(the fifth screen's tests live under `tests/Feature/Analytics/`, not `tests/Feature/Reports/`).
Three of the four also carry `::test_choosing_all_time_in_the_control_is_not_a_period`, which is the
distinction between asking for everything and asking for nothing.

**Surface 5 — the six export handlers, matched to their on-screen twins.** The invariant re-pointing
established is that an export carries the same figure and the same caveats as the screen it came
from, which is executed by `ReportExportsCarryTheScreensCaveatTest`,
`SalesExportCarriesTheCollectedFigureTest`, `SalesExportCarriesTheLedgerCaveatsTest` and
`CategoryBrandReportCurrencyTest::test_the_export_replay_carries_the_currency_disclosure`.

**What is NOT recoverable from the current tree, stated rather than invented:** the *historical*
number each export printed before it was matched to its screen. Those handlers no longer hold a
second copy of the arithmetic, so there is no live formula to recompute a "before" from — unlike
surfaces 1 to 3, where the legacy formula is still in the file. The delta for surface 5 is therefore
recorded as an **invariant** (export equals screen, caveats included) and not as a pair of numbers.
Reconstructing the numbers would mean reading the pre-change code out of git, which is what this
record was asked not to do.

---

## 6. What this record does not decide

No inclusion rule is settled here. Every delta above is a consequence of definitions the owner has
already approved (D1 Option A; D2's four labels). Nothing in the test or in this document adds a
`payment_status` predicate to a surface that has none — which remains `D1`/`D2`'s to settle for the
**53 of 70** inventoried surfaces that still lack one (`PHASE-05-REPORTING-SURFACE-INVENTORY.md`).

Why the rest of the slice is blocked, and on what, is §1 and §4 of this file's companion,
`PHASE-05-P5-3-PREREQUISITES-AND-FINDINGS.md`; §5 of that file is the export-vs-screen comparison
surface 5 above reports as an invariant.

**One further measured constraint on finishing clause (1) of `P05-02`**, recorded here because it
decides the method and not just the schedule. All **32** surviving `+= (float)` money accumulations
in `ReportController` (comments stripped by PHP's own tokenizer, 2026-11-30) sit inside exactly two
handlers — `order_reports_chart()` (16) and `order_reports_chart_data()` (16) — and those two hold
**5** and **12** MySQL-only constructs (`MONTH(`, `YEAR(`, `DATE_FORMAT(`, `DAYNAME(`) respectively,
so under SQLite they answer HTTP 500 and the suite cannot reach them. `order_category_reports()` and
`order_brand_reports()` hold **0** such constructs and **0** accumulations in code: the single raw
grep hit in that range is a comment *about* this formula, which is CLAUDE.md §3's
census-reads-comments trap firing on the very census that measures it.

So re-pointing those 32 sites cannot be done test-first in this suite, and per CLAUDE.md §1 the
evidence for a suite-unreachable handler belongs in `tests/Support/Security/bin/`, never in a test.
That is the next executable step for `P05-02` clause (1), and it is a different shape of work from
the three surfaces recorded above.

### 6.1 The paragraph above went stale, and it is quoted rather than deleted because five rows were sequencing against it

**Re-measured 2026-12-06 at the integrated head, comments stripped by PHP's own tokenizer:
`order_reports_chart()` and `order_reports_chart_data()` hold ZERO MySQL-only constructs, and so
does every other handler in the file.** They were rewritten on 2026-12-01 — the month is read by
`ReportController::monthOf()` and the `DATE()` alias by reading the source column — with the 18
(handler, arm) figures proved identical on MariaDB before and after, and then identical between
MariaDB and SQLite (`verify-report-chart-dialect-equivalence-on-mysql.php`). The sentence *"those
two hold 5 and 12 … so under SQLite they answer HTTP 500 and the suite cannot reach them"* was true
when it was written and false when it was relied on, which is the whole hazard CLAUDE.md §3 records
for a figure nothing asserts: **a premise about reachability decays silently, and a document is
where it decays.**

**So re-pointing them CAN be done test-first, and it was.** `P05-05` drove both handlers from the
suite and the driving found two live defects, neither of which any census over source could have
reported:

1. **Four money figures added two currencies together and printed the total behind one symbol.**
   `ReportController` held **zero** occurrences of `currency_code`, `CurrencySymbol` or `MoneyText`
   across its whole file, while `reports/_sales_stats.blade.php` glued
   `Utility::GetValueByName('CURRENCY')` — the store's single configured SYMBOL — onto four figures
   accumulated over every order in the window whatever currency it was taken in. A store that had
   taken 100 USD and 5,000 EUR was shown `$5100`. Fixed by `App\Support\Reports\ReportCurrencyNarrowing`,
   which carries the rule `P5-R7-C`, `ANA-TOP` and `P5-R7-A` each settled on the same arithmetic, so
   **no new inclusion rule is decided here either** — §6's first sentence still holds.
   The subtle half was not "exclude the foreign order": it is that **a count is not denominated**,
   so `Orders`, `Items ordered` and both per-bucket count series still count every order and only
   the money narrows. Pinned in both directions by
   `tests/Feature/Reports/OrderReportChartsCurrencyTest` (9 tests, 169 assertions, 8 of 8 mutants
   caught), which holds the money and the counts apart in separate cases because one combined
   assertion would be satisfied by a fix that narrowed both.
2. **The money included orders cancelled after they were placed and only the COUNT tile said so.**
   `delivered_status` occurs **three** times in the whole controller, all three inside
   `showOrderStatusReport()`, so no money figure on any of these report surfaces carries the
   `F257`/`J48` exclusion. `ReportFigureNote::ordersPlaced()` had declared that basis for the
   `Orders` tile since `ANA-007`(h) and the four money tiles beside it had not — the same defect
   that row fixed for the count. **The sum is deliberately unchanged** and the basis is stated
   instead, by one sentence from `ReportFigureNote::cancellationsIncluded()` that reaches the two
   screens and the two files they download from one source; narrowing it would make the money
   disagree with the count on the same card, which is the `GAP-223`(a) shape introduced on purpose.
   `tests/Feature/Reports/ReportMoneyDisclosesCancellationsTest` asserts both halves.

**The count of accumulations went UP, 32 → 40, and that is the fix rather than a regression.** The
`seven-day` branch of each handler computed its four money figures with eight
`Order::newSales()->whereDate(...)->get()->sum(...)` queries per date — **56 per request** over rows
the branch had already hydrated into `$ordersForDate` two statements above under identical
predicates — and a `->sum('final_price')` cannot ask which currency each order was taken in. Each
branch now accumulates in the loop it already had: **+8 of the shape `P05-02` clause (1) counts,
−18 queries**, and `AnalyticsEloquentTenancyCensusTest`'s `principal` total moved 183 → 165 by those
eighteen deletions with no surviving read becoming invisible. So clause (1) is further from
satisfied *by that instrument* and the figures are closer to correct; moving the 40 into the metric
layer remains open and is now a pure refactor with the definitions already settled.

**The general lesson, which is why this subsection exists rather than an edit above:** a document
that records *why something cannot be done* must be re-measured before it is believed, exactly like
one that records a figure. Five Phase 05 rows were sequencing against the stale sentence, and the
cheapest check — running the handler — was available the whole time.

### 6.2 `P05-04` — the customer list's average order value, and the API keys that came with it

**What a merchant sees change on the customer surfaces** (`2026-12-06`, lane L). Every item is a
behaviour a capture would show; none of it is a new screen.

| surface | before | after |
|---|---|---|
| customer list, `AOV` column | header read the bare acronym **`AOV`** | header reads **`Average Order Value`** (`Customer::$fields`'s filter value stays `AOV`, because a merchant's saved segment carries that string) |
| the same cell, customer with no orders | `0` | **`Not available`** — the words the two ledger columns on the same row already print |
| the same cell, customer trading only in another currency | `0` | **`Not available`**, with the foreign amount named in the figure's note |
| the same cell, mixed-currency customer | the cross-currency quotient | the store-currency average |
| the grid's filter fragment (`customer/filter.blade.php`) | its own copy of the quotient, so it could disagree with the table above it | the same `Customer::aov()`, and the label spelled out |
| `AOV` filter axis | a customer whose orders come to exactly `0.00` was excluded; one with no orders compared as `0` | an average exists or it does not; `null` is never compared, in either direction |
| `api/admin/customerlist`, `api/admin/customer/orders` | `orders`/`total_spend`/`aov` counted `customer_id` alone | all three attribute through `Customer::ownStoreOrders()`, so a guest-only customer's orders are in them |
| the same two responses | nothing said when `aov` was not an average | **two new keys**, `aov_available` (bool) and `aov_note` (string) |

**No key was removed, no type changed and no status code is new**, which is the whole of the
Flutter-compatibility check for this slice. `aov` is still a formatted string on both endpoints and
still formatted per endpoint exactly as it was (digits on the list, symbol on the detail) — see
`PHASE-05-METRIC-DEFINITIONS.md` §15.4 for why the shape is deliberately *not* unified while the
quantity is. The app renders `aov` as it always did and ignores the two new keys until it is changed
to read them; printing *Not available* on the phone is a Flutter change and is **not** in this
slice.

**ONE DEFECT THIS SLICE INTRODUCED AND ITS OWN TEST CAUGHT, recorded because it is a measured
instance of a hazard `CLAUDE.md` §1 describes and nothing else in the suite would have reported.**
The store-level denomination note was first written into `customer/index.blade.php` with the
one-line `@php(...)` form. That file already contains two paired `@php … @endphp` blocks, and
`storePhpBlocks()` ignores *which* form opened a block — so the one-line directive paired with the
`@endphp` of the `@push('custom-script')` block at the foot of the page and swallowed its fourteen
lines of assignment. **`GET /customer` answered HTTP 500**, with the message
`Undefined variable $ssFilterLabels` — naming neither Blade nor the directive that caused it.

Two things worth carrying from it. **The grid-cell cases did not notice**, because they drive
`CustomerDataTable` directly and never request the page. And the first version of the page-level
case asserted only `assertStringContainsString`, which **Ignition's error page satisfied**: that
page renders the failing test file's own source, so the strings it looked for were all present on a
broken screen. The case now asserts the status first, and says why in as many words.

**Appearance and contrast captures of these surfaces are not this lane's** (coordinator, 2026-12-05).
Both strings this slice puts on screen are existing translation entries plus two appended ones, and
the cell they land in is `.ss-dt-num`, which `CustomerDataTable` already uses for the two ledger
columns — so the row this change touches is a row whose rendering was captured when those columns
were added, not a new one.

### 6.3 `D-L-CUR-1` — the denomination sentence an unconfigured store was never shown

**Surfaces touched:** the customer list footer, the three report screens (category, brand, product)
and the three report exports they feed. Full record and reasoning: `PHASE-05-METRIC-DEFINITIONS.md`
§15.5.

**NOTHING IN THIS SLICE IS EXECUTABLE IN THE SENSE §1 MEANS, AND THAT IS THE POINT.** The surfaces
above already resolved the merchant's configured currency; every figure's value is unchanged, and
`UnsetStoreCurrencyDisclosureTest::test_no_figure_moves_when_the_disclosure_arrives` asserts the
worked example rather than asserting the absence of a change in prose. What changed is what the
surfaces SAY when the setting is empty: one sentence where there had been silence.

**THE ONE DELTA THAT IS NOT MINE TO DECIDE, STATED SO IT IS NOT MISSED AT MERGE.** The three report
exports had been dropping the denomination sentence for a **configured** store as well — the screens
showed it, `figureNote` did not carry it, and
`ReportExportsCarryTheScreensCaveatTest::test_every_sentence_the_screen_renders_is_in_the_file`
could not see it because its fixture store configures no currency. `ReportFigureNote::withDenomination()`
closes both branches at once, so a merchant who has set `SYP` and downloads a category report now
finds `Amounts are counted in SYP.` in the disclosure column where the file used to say nothing
about denomination. **That is a visible change to an existing file's contents for stores that were
already configured** — additive, no figure moved, no column added or removed, and the sentence is
the one their own screen was already showing. Flagging it because "the export says more than it did"
is the kind of delta a merchant notices in a spreadsheet they diff.

**Appearance and contrast captures of these surfaces are not this lane's** (coordinator, 2026-12-05).
The customer-list sentence lands in the existing `ss-help` block added by `D-L-AOV-3`, and the three
report screens render it inside `p.ss-stat__hint`, an element whose rendering those screens already
had — so no new component or layer is introduced by this slice.

### 6.4 `D-L-CAV-2` — a refund amount changes the currency it is labelled in

**Surface touched:** the refunded-amount cell on `order/refund_details`, fed by the JSON
`OrderRefundController::updateFinalPrice()` answers. Full record and reasoning:
`PHASE-05-METRIC-DEFINITIONS.md` §15.6.

**THIS IS A MERCHANT-VISIBLE CHANGE AND IT IS THE POINT OF THE SLICE RATHER THAN A SIDE EFFECT.**
The amount was formatted in the **store's** currency and is now formatted in the **order's**. For a
store trading in one currency nothing changes at all — both formatters read the same store's
settings for separators, decimals, symbol position and spacing, and the order is guaranteed to
belong to the current store, so only the currency NAMED can differ. For an order carrying a currency
snapshot the store's setting does not match, the symbol changes: a refund on a €90 order read
`$90.00` and now reads `€90.00`.

**NO AMOUNT MOVES.** The number is untouched; only the currency it is attributed to changes, from
one that was wrong to the one the money was actually in. A merchant who had learned to read that
cell as store currency will see a different symbol on exactly the orders where the old symbol was
false.

**Appearance and contrast captures of this surface are not this lane's** (coordinator, 2026-12-05).
The cell, its markup and its typography are unchanged — the handler answers the same JSON key and
the page writes it into the same `<b>` inside the same cell.

### 6.5 `D-L-MKT-006-1` — two rows join the loyalty panel, and a third figure stops being wrong

**Surfaces touched:** the **Loyalty points** panel on `/analytics`
(`MerchantAnalyticsFigures::loyalty()`) and its operator counterpart
(`PlatformAnalyticsFigures`), plus the analytics CSV export, which builds from the same rows. Full
definition and reasoning: `PHASE-05-METRIC-DEFINITIONS.md` §17.4.

**TWO ROWS ARE ADDED** — *Points taken back when an order was undone* and *Times points were taken
back* — in both languages. They are additive: no existing row's label, order or value changes.

**AND ONE EXISTING ROW'S VALUE IS PROTECTED RATHER THAN CHANGED, which is the reason this entry
exists at all.** `MKT-006`'s reversal writes a negative movement attributed to an order, and
*"Times points were spent"* is keyed on `kind = 'redeem'`, which is exactly what the ledger observer
labels a negative attributed movement from the delta alone. So shipping the reversal without a fifth
ledger kind would have made that row rise every time a merchant cancelled an order — a row a
merchant has been reading, moving for a reason that is not a spend. With `LoyaltyLedger::REVERSE` in
place the row's value is **unchanged for every existing movement** and the reversals land in the two
new rows instead.

**No figure a merchant has already seen takes a different value from this slice.** The reversal is a
new event in the product, so the first reversal row a panel shows is also the first cancellation
that reversed any points; nothing recomputes history, and §3d's reservation against touching
historical balances is why.

### 6.6 `ANA-007`(f) — one key joins the admin app's dashboard contract

**Surface touched:** `POST api/admin/dashboard`, the Flutter admin app's dashboard payload. Not a
rendered screen in this repository. Full record: the `ANA-007`(f) clause on the traceability row.

**ONE ADDITIVE KEY, `figure_notes`, AND NOTHING ELSE MOVES.** Every published key keeps its name,
its position and its type. The notes are a **sibling** object describing the figures, never a wrapper
around them, and that is the boundary the whole change rests on rather than a style preference: the
shipped client declares `int? products; int? sales; int? order;` and assigns each with a bare
`json['sales']` out of a `dynamic` with **no type check**, so an object where a scalar is declared is
a Dart `TypeError` at parse time and the merchant's dashboard stops rendering — and the app cannot be
redeployed alongside this server.

**NO MERCHANT SEES ANYTHING DIFFERENT TODAY**, which is why this is a contract delta and not an
appearance one. `DashboardData.fromJson` reads named keys only and ignores the new one, so every
installed build renders exactly what it rendered before. The merchant-visible half arrives when
`StoreSyria_app98` gains the widget slot, and that is recorded as outstanding.

**A FIGURE THE CALLER WAS REFUSED GETS NO NOTE.** The notes are built from the payload that is about
to be returned, so a staff member without `Manage Products` receives neither the `products` figure
nor a note for it — otherwise the note set would publish which figures exist to somebody refused the
figures themselves.

**No new 401 and no new refusal shape**, asserted rather than assumed: the shipped app force-logs-out
on any 401, so a refusal path is the one place where an additive change could still be a user-visible
regression.
