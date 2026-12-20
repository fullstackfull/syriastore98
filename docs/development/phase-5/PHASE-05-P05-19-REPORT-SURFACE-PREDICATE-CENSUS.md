# Phase 05 — `P05-19`: the report surfaces' store predicates, measured by value SOURCE

**Executed 2026-11-30 on `ws/p9-anacensus`, forked from `3fa8b59ed`. Nothing is deployed.**

`P05-19`'s next action, verbatim:

> A census of every read of `Order`, `Visit` and the other unscoped models in the analytics and
> report controllers, asserting a store predicate **derived from the principal** on each — the
> raw-query inventory's rule applied to Eloquent, and to the predicate's SOURCE rather than the
> appearance of a column name.

The Eloquent half of that was already built (`AnalyticsEloquentTenancyCensusTest`, 354 sites). This
slice is the remainder, and — because the instrument found three live defects — the repairs.

---

## 1. What the two existing instruments do not answer

| instrument | population | rule | the hole |
|---|---|---|---|
| `RawQueryTenancyInventoryTest` | every `DB::table('literal')` in `app/` and `packages/` | **does the word `store_id` appear** in the statement (its own stated LIMIT 1) | a predicate built from request input, or from a column that can be empty, counts as "aware". `P05-19`'s row records the measured cost: a visit-log read saying `whereNotNull('store_id')` and `pluck('store_id')`, filed as aware, filtering nothing |
| `AnalyticsEloquentTenancyCensusTest` | 7 named files + 4 producer directories, at **Eloquent** `Model::call(` sites | the predicate's **value expression**, traced to the principal — the right rule | its window is a text window around such a site, so a `DB::table()` statement is not one. `ThemeAnalyticController` contributes **zero** sites to it while its entire screen is raw |

Both are keyed on the **controller**. `ReportController::OrderDownlodableReport()` queries nothing:
it type-hints `App\DataTables\SalesDownloadableProductDataTable`, which holds the row set **and**
every cell. `app/DataTables/` is in neither population — the tenancy skill's §7 census failure,
keyed on spelling rather than on the handler.

## 2. The new instrument

`tests/Support/Analytics/ReportSurfaceRawPredicateCensus.php` and
`tests/Feature/Tenancy/ReportSurfaceRawPredicateCensusTest.php`.

Population: the six controllers `AnalyticsTenancyCensus` reads (asserted identical, so neither can
shrink while the other claims coverage), the same four producer directories, **plus** the report
DataTable. Site kinds: every `DB::` statement, every static read of an unscoped model in a DataTable
file, and `->newQuery()` — the shape a DataTable's row set is really written in.

**The safe set is enumerated, not the dangerous one.** CLAUDE.md §3: a list of dangerous spellings
is always short by the one nobody thought of — a concatenation census keyed on `'literal' . $var`
reported one dynamic raw-SQL site where there were fifteen. So `PRINCIPAL_EXPRESSIONS` is a closed
list of five expressions and **anything else is dangerous by default**, arriving as a failing test
that names itself rather than passing.

**`getCurrentStore()` is deliberately NOT in the safe set**, and that is the sharpest edge. It *is*
derived from the principal — the Eloquent census counts it as `principal` and is right to — but it
has two documented failure limbs that `OperatorStoreSelection::reportStoreId()` exists to close, so
on a **report** surface it gets its own verdict, `current_store_helper`, and every site carrying it
must be read. That verdict is how defect (a) below was found, nine days after the sweep that was
supposed to have closed it.

### Verdicts

`principal` · `ownership_checked` · `parameter` · `stored_row` · `current_store_helper` ·
`principal_column` · `request` · `none` · `unknown`. Defined in the class docblock; the weakest limb
of a multi-predicate statement decides.

### The measurement, both ways

| | pre-repair | at this head |
|---|---|---|
| sites | 41 | 39 |
| `principal` | 5 | **11** |
| `current_store_helper` | **1** | 0 |
| `principal_column` | **4** | 0 |
| `none` | 13 | 10 |
| `ownership_checked` | 6 | 6 |
| `parameter` | 9 | 9 |
| `stored_row` | 3 | 3 |
| `unknown` | 0 | 0 |

28 non-principal sites, every one dispositioned with its count and its reason: **26 vouched for, 2
declared NOT VOUCHED FOR**, both counted by their own test so the two kinds cannot be conflated.

### Five limits, stated in the class

1. `principal` says where the value came from, not that the predicate is the right one. Every
   non-principal column is a **lower** bound on exposure.
2. The statement is a text window, delimited by bracket depth rather than by the first `;` — a
   closure inside the statement does not end it early, which the Eloquent census records as a real
   cause of a wrong verdict.
3. Variable tracing is lexical, **per method**, one level. A value threaded in through a parameter is
   `parameter` and its call sites are dispositioned by hand.
4. Comments are stripped through PHP's own tokenizer. Not hypothetical here: the docblock written
   for repair (b) quotes the defective expression verbatim, so an unstripped census would report
   four repaired sites as still defective.
5. The population is named, not globbed **at the file level**. `app/DataTables/` contributes one
   file, and that choice is **measured** rather than asserted: a repository-wide search for the open
   shape finds four sites in that file and one in the operator's billing list, which is declared
   with its reason.

### The standing cost, named before anyone hits it

The four **producer directories** *are* globbed, exactly as `AnalyticsTenancyCensus` globs them (the
two lists are asserted identical). So **a new file under `app/Support/{Metrics,Analytics,Reports}` or
`app/Services/Reports` moves this census's totals**, and whoever adds it must edit the figures and
add a disposition for its shape — the same bargain CLAUDE.md records for the `app/Models/` caching
census. That is the ratchet working: a new analytics producer is exactly the thing that should not
arrive unread. It is written down here so the next workstream meets it as a known cost rather than
as a surprise red check, and the failure message names the file and the verdict that moved.

---

## 3. What it found

Three defect classes, all in Phase 05's own surfaces, all repaired here. Full write-up:
`docs/security/P01-SECURITY-WORK-QUEUE.md` §P1-SEC-92.

### (a) `SalesDownloadableProductDataTable::query()` — `getCurrentStore()`

**Live for any principal whose `current_store` is empty — a state the owner has ruled must never
default to store 1 — and the independent review of this slice refused "live and unconditional",
which is what this sentence used to say.** Measured by that review and worth carrying, because it
narrows the claim without weakening the reason to fix it: **no registration or seed path produces
the principal.** `RegisteredUserController::store()` writes `current_store` in both branches;
`UserController::store()` copies the parent's; `PermissionTableSeeder` gives the seeded operator
store 1 as *its own* store, so `unchosen()` is false there and the literal-1 fallback never fires
for the operator the seeder makes. Reaching it needs a hand-made row or a schema upgrade from before
the column — or `StoreController::DeleteStore()`, which on a merchant's LAST store has no null guard,
500s, and leaves a stale deleted id that selects nothing.

**WHAT IS UNIMPEACHABLE IS THE INCONSISTENCY, and it is why this was still a defect worth closing:**
the owner ruled on this exact principal on 2026-11-21, and `ReportController` (~28 sites via
`OperatorStoreSelection::reportStoreId()`), `MerchantAnalyticsController::resolveStore()` and
`StoreFinanceController` (9 sites) all carry the control. **This DataTable was the one report surface
that did not** — because the predicate is not in `ReportController`, and the sweep read that file.

Two limbs:

* a platform operator who has selected **no** store read **store 1's** downloadable-sales report —
  order references, customer names, product names, downloadable-file URLs — because the helper ends
  in a hard-coded literal 1 for that principal. The owner's direction of 2026-11-21 is that this
  must never happen;
* a principal who resolves **no** store got `store_id IS NULL`, which selects the platform's
  **orphaned** orders (there is a standing report script for them). A type-`admin` merchant with no
  store is admitted to the report by `ReportAccess::permits()`'s owner limb.

### (b) The same report's two cell formatters — no store predicate at all

`Product::find()` / `ProductVariant::find()` over the order's own `product_json`, printing a foreign
product's **name** and — through the `attachment` column — the stored **path** of a foreign tenant's
downloadable product file as an `<img src>`. `Product` registers `StoreScope` and is absent from
`scoped_models`, so the scope adds nothing for any principal; `ProductVariant` registers nothing.
The `products` join had no predicate either, so the table's sort key came from any tenant.

**Premise stated rather than implied:** reaching it needs an order in the reader's own store whose
stored json names a foreign product id. The current writers bind the two, and those predicates are
recent, so this is defence-in-depth plus legacy data — and the report's own resolution was the only
control on the read side, which CLAUDE.md's standing rule requires to exist whatever the writers do.

### (c) `ThemeAnalyticController::index()` — the principal's `current_store` COLUMN

Four of the screen's six `shetabit_visits` reads took the store from the column while the gate and
the chart used `getCurrentStore()`. The helper falls back to the owned store when the column is
empty — a case `OperatorStoreSelection` records as legitimate and keeps — so for a merchant who has
never switched, the gate resolved their real store and the four reads resolved **null**.
`shetabit_visits.store_id` is nullable and the application writes null rows, so the screen served
the platform's unattributed traffic: request URLs, device, browser and platform strings, and a
distinct-IP count.

`P1-SEC-82`'s own table is where this hid — it reads "all filtered by `getCurrentStore()` /
`current_store`", one phrase for two expressions that differ exactly when the column is empty.

---

## 4. Evidence, and what reddens when each repair is reverted

**The mutation battery is a script, not a sentence:**
`tests/Support/bin/mutate-p05-19-report-predicates.py` — **10 mutants, all 10 behaved as declared,
every file restored by checksum.** It fails in both directions: a SURVIVOR means the repair is not
covered, and a mutant declared to survive that is unexpectedly caught means the declaration is the
stale thing. It also refuses to measure at all when a search string does not occur exactly once,
because `tests/Support/bin/mutate.py`'s own docblock records a harness that reported six mutations
as SURVIVING when the pattern had never matched — the most dangerous possible result.

`D6` (the join predicate deleted) **survived the first six cases**, which is why
`test_the_products_join_is_confined_to_the_report_store` exists: the joined `products.name` is the
table's sort key and never reaches the response, so the only place that property can be asserted is
the statement the database runs. `D7` — the same condition moved from the `ON` clause to a `WHERE` —
is the trap rather than a simplification, and it is killed by the case that asserts the merchant
keeps their own order. `D2` separates which half of the repair does which job: with the `(int)` cast
retained it kills the storeless-operator case ONLY, so the cast closes the null limb and the helper
closes the store-1 limb.


| test | scale | mutants |
|---|---|---|
| `tests/Feature/Security/DownloadableReportTenantScopeTest` | **8 tests, 69 assertions** | **7 / 7 killed** (D1–D7) |
| `tests/Feature/Security/ThemeAnalyticVisitPredicateTest` | **3 tests, 77 assertions** | **3 / 3 killed** (T1–T3) |
| `tests/Feature/Tenancy/ReportSurfaceRawPredicateCensusTest` | **18 tests, 218 assertions** | the census itself, asserted in both directions against the pre-repair tree (41 sites / `principal` 5, with `current_store_helper` 1 and `principal_column` 4 reported), plus an eight-case self-test of the predicate pattern — four spellings it must SEE and four it must REFUSE, `whereNotNull('store_id')` and `pluck('store_id')` among them |
| `tests/Support/Security/bin/verify-theme-analytic-visit-predicate-on-mysql.php` | **31 checks, 0 failed** on 10.11.14-MariaDB | against the **exact pre-repair source**: 31 checks, **10 failed — `4 of 34` statements compiled to `store_id IS NULL`**, the merchant's own four dimensions absent from their page and the platform's four unattributed ones present |

### Why (c) needs a MySQL script at all

`/themean-alytic` answers HTTP 500 under the suite, and not for the usual reason: its URL filter ends
in an `orWhere` on the `regexp` **operator**, which SQLite does not implement.
`KnownUnrenderableRoutesTest` already lists the route as one of two "ENVIRONMENT, NOT DEFECTS"
members. That statement is the **first** of the six reads, so the other three in `index()` never run
on SQLite. The Feature test reaches what it can — the first read's bindings via
`DB::beforeExecuting()`, which fires *before* the refusal where `DB::listen()` would not fire at all,
and the chart's two by a direct call — and the script covers the rest with the screen rendering.

**Two preconditions of that script are recorded because each first arrived as a run reporting every
absence green for a screen it had never rendered:** `SESSION_DRIVER=array` (the ANA-005 reason) and
an `APP_KEY`, which it now generates randomly per run because it drives the real route through the
HTTP kernel. Its **positive controls** caught both. Without them it would have printed a clean bill
of health twice — the exact failure mode CLAUDE.md's "a test that passes for the wrong reason"
catalogue describes.

---

## 5. Leads recorded rather than fixed, and one refuted

Both leads are in `Api/DashboardController.php`, which belongs to another workstream, and neither is
an analytics read.

1. **`DeleteCategory`'s product count carries no store predicate**, immediately after a sibling
   child-category count that does. Another tenant's product pointing at this category id inflates
   the count, which **refuses** the owner's delete and returns the inflated number: an
   existence-and-count oracle over a foreign catalogue. Fail-closed, low severity.
2. **Five settings writers re-read `$request->store_id` after gating it** with
   `resolveOwnedStore()`. The two reads cannot disagree inside one request, so not a live defect —
   but binding the resolved `$store->id` would make it structural, which matters because a multipart
   FILE part named like a merged field replaces it for every later reader.

**Refuted by reading:** the merchant dashboard's page-view series reads `$store->id` where
`$store = Store::find($user->current_store)`, which looked like (c) again. `dashboard()` carries
`if (! $store) { return $this->error(...); }` before those lines, added for exactly that reason.
Not a defect.

---

## 6. What this does NOT close

* The **59** declared-but-unvouched Eloquent sites in `AnalyticsEloquentTenancyCensusTest`'s table
  are untouched. All of them are in `Api/DashboardController.php` and `HomeController.php`, whose
  product, coupon and storefront handlers are a different piece of work from the analytics subject
  this row names.
* `P05-19`'s gap (2) — "review every metric with the `tenant-authz-reviewer` as one pass over the
  layer" — **DONE 2026-12-19.** The reviewer read every data-reading class under
  `app/Support/{Metrics,Reports,Analytics}` and `app/Services/Reports`, plus the shared base
  `Metric` and the predicate value `MetricScope`, and returned **CLEAN (certain)**: no tenant-table
  read is unconfined. The layer holds *by construction* — `Metric`'s four `final` accessors
  (`orders()`/`financials()`/`transactions()`/`wallets()`) bind `whereIn('store_id',
  $scope->storeIds())` in the same expression that names the table, and `MetricScope` has no `all()`
  constructor and throws on empty (so it can never compile to `whereIn('store_id', [])` → `0=1` → a
  silent zero). The hand-written raw producers (`LedgerCoverage`, `CouponRedemptionCoverage`,
  `WalletEntitlementFigure::siblings`, `CouponRedemptionsByCoupon::forStore`) each carry their
  predicate in-statement and fail closed on `storeId <= 0`, and the operator path
  (`PlatformAnalyticsFigures`) enumerates stores from the `Store` table, never request input. This
  qualitatively confirms the census's two negative findings (0 unscoped analytics reads, 0
  request-sourced store predicates). Two hardening notes came out of the pass, **neither a tenancy
  hole**:
  * **H2 (fixed):** `Metric`'s raw-query enumeration docblock named three raw `DB::table` producers
    in the namespace and `CouponRedemptionsByCoupon::forStore()` (added for `P05-10`/`MKT-001(d)`
    after the 2026-12-04 re-measurement) was a fourth, unnamed there — the enumeration-drift the
    docblock itself warns about. The site was already pinned (`RawQueryTenancyInventoryTest`'s
    per-table ledger, and `CouponRedemptionsByCouponTest::test_it_counts_only_this_store`); the
    docblock now names it with its predicate and pin, proved by deleting `->where('orders.store_id',
    $storeId)` and watching that case red, then restoring byte-identical.
  * **H1 (documented caller-contract, no change):** `AppliedCouponDiscountPerOrder::of()` reads
    `order_coupon_details` by a caller-supplied order-id set with no store predicate (that table has
    no `store_id`); every current caller primes from `Order::newSales()->where('store_id',
    OperatorStoreSelection::reportStoreId())`, so it is only ever asked about store-scoped ids, and
    its own docblock states the dependence. Safe today; the residual is a future caller passing an
    unscoped order id. Left as a preserved caller-contract rather than refactored (adding a
    `MetricScope` parameter would change the signature and every `ReportController` call site).
* `P05-19`'s gap (3) — independent acceptance — is not something engineering can grant.
* No request-sourced store predicate exists anywhere in the report and analytics surfaces this
  workstream owns. Measured: zero `request` verdicts in 39 sites, and a direct search for
  `$request->store_id` / `request('store_id')` / `input('store_id')` across `ReportController`,
  `MerchantAnalyticsController`, `PlatformAnalyticsController`, `ThemeAnalyticController`,
  `app/Support/{Metrics,Analytics,Reports}` and `app/Services/Reports` finds **none**. That is a
  positive finding and it is the one half of this row that was already sound.
