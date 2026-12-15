# `P05-17` — the report chart bodies: the dependency settled, the capture blocked, and why

**Date:** 2026-12-01 · **Branch:** `wk/store` · MariaDB 10.11.14

`P05-17` records three Phase 2.5 surfaces as **BLOCKED** — `reports-chart`, `order-reports-chart`
and `order-reports-chart-data` each answered **HTTP 500 in all four combinations**, because
`ReportController` builds raw SQL with `MONTH()`/`YEAR()`, which SQLite does not implement. The row
classifies this as a **dependency, not an owner decision**, and asks for a seeded MySQL fixture plus
a browser capture in four combinations.

**The dependency is settled. The capture is not, and the thing blocking it is a safety control
rather than unfinished work** — which is the distinction this file exists to make precisely.

---

## 1. SETTLED: the dialect was the blocker, and the fixture removes it

`tests/Support/Security/bin/verify-report-chart-bodies-on-mysql.php` — **16 checks, 0 failed**, on a
throwaway MySQL database it creates and drops itself.

| | measured |
|---|---|
| the real migrations against MySQL | run |
| fixture | 12 orders (guest and signed-in) and 6 customers across **6 months**, so the `MONTH()` grouping has more than one bucket |
| `reports_chart()` on MySQL | **returns rendered chart HTML** |
| `order_reports_chart()` on MySQL | **returns rendered chart HTML** |
| `order_reports_chart_data()` on MySQL | **returns rendered chart HTML** |
| all three on SQLite `:memory:`, same schema | **raise `no such function: MONTH`** |

**THE NEGATIVE CONTROL IS THE RESULT.** A green MySQL run alone would prove only that these
handlers work somewhere. Driving them on both, with the same schema and the same shape of fixture,
is what proves the **dialect** is what blocked them — and the script fails if SQLite ever *stops*
raising, because that would mean the row's premise had changed and a dependency was being reported
that no longer exists.

Counted per handler rather than taken from CLAUDE.md's sentence about `ReportController` — the same
file records that *"AT ALL was too strong and cost a real disposition"* — these three hold **21, 6
and 16** MySQL-only constructs. All three are genuinely suite-unreachable, so the row's claim holds
for each of them.

**And the whole merchant journey works, not just the handlers:** signed in over HTTP as the fixture
merchant, `GET /reports-chart` answers **200**.

---

## 2. A FINDING THAT NARROWS THE ROW: all three are JSON fragments, not pages

Measured over HTTP as the signed-in merchant:

| route | content type | bytes |
|---|---|---|
| `/reports-chart` | **`application/json`** | 3,060 |
| `/order-reports-chart` | **`application/json`** | 10,803 |
| `/order-reports-chart-data` | **`application/json`** | 9,215 |

**None of the three is a page.** They are AJAX fragment endpoints returning `{"html": "…"}`, injected
by the pages that consume them. So Phase 2.5 recorded them as BLOCKED *surfaces* because its harness
fetched them as if they were screens — and `P5-4`'s *"contrast-checked in light and dark"* cannot
meaningfully apply to a JSON response.

**The capturable surfaces are the two pages that embed them**, and both render as real HTML on
MySQL:

| page | status | bytes |
|---|---|---|
| `/reports` (the hub, `reports/index.blade.php`, consumes `reports-chart`) | 200 `text/html` | 71,919 |
| `/order-reports` (consumes the other two) | 200 `text/html` | 78,342 |

The row's shells were already captured in Phase 2.5 — but with the fragments **failing**, so those
captures show the shells *without* chart bodies. Capturing them on MySQL would show the bodies
populated for the first time. That is the real remaining work, and it is narrower than three
BLOCKED surfaces.

---

## 3. NOT SETTLED: the capture, and the files that would have lied

`render-matrix.cjs` over `/reports` and `/order-reports`, four combinations each:
**8 rows, 6 not clean.** `capture-attempt-premise-failures.txt` is the run's own output.

The premise failures, in the harness's words:

- **`dir=ltr wanted rtl`** on every Arabic row — the Arabic locale did not apply;
- **`sheet=style.css wanted dark`** on every dark row — the dark appearance did not apply;
- **a console `500`** on every `/order-reports` row — one fragment still fails.

**THE SCREENSHOTS WERE DELETED RATHER THAN COMMITTED, AND THAT IS THE POINT.** The harness wrote
files named `_reports__ar_rtl_dark.png` while reporting `dir=ltr wanted rtl` — so the filenames
claim combinations the images do not show. Committing them as four-combination evidence would be
the defect this project has already shipped once: *"four pictures of the dashboard, correctly
flagged"*. The honest artefacts are the JSON record and the run log, both of which carry the
failures.

**The console 500 is diagnosed and it is my fixture, not the product.** The failing view iterates
`$product->DefaultVariantData->variant` with `$variant` null: a report row partial that assumes
product variants. My minimal fixture seeds **orders and customers and no products**, so that
partial has nothing to iterate. A null-safety gap in that partial may be real, but this run cannot
claim it.

---

## 4. WHAT BLOCKS THE CAPTURE IS A SAFETY CONTROL — this is the escalation

The capture needs a fixture richer than a hand-seeded minimum: **products with variants** (for the
report row partials) and **the settings rows the panel's locale and appearance controls read** (for
AR/EN × light/dark to apply at all). The script that creates that richness is
**`database/seed-p2dev.php`**.

**It refuses MySQL by design.** `Tests\Support\DevFixtureDatabaseGuard` rule 2 requires the target
to be *"sqlite AND its filename must be one of the known dev fixtures"*, and that guard exists
because **the development fixture was once emptied through a gap in its read-side counterpart** —
its docblock carries the measured values from inside the destroying run. The refusal is not
incidental; it is the control.

**So the blocker is not `uploads/`** — nothing in this work writes a file, and owner Decision 11's
443 tracked files are untouched. **The blocker is that making the merchant dev fixture
MySQL-targetable means widening a guard written after real data loss**, which is a decision about a
safety control and not a mechanical change. **It was not done, and it is not engineering's to
take.**

Three ways forward, for whoever takes that decision:

1. **Teach `seed-p2dev.php` a MySQL path gated the way the `bin/` scripts are** — a database name
   that must contain `verify`, which is the convention eighteen scripts in
   `tests/Support/Security/bin/` already use, and which the guard currently has no notion of.
   Narrowest change; still a change to the guard.
2. **Seed SQLite then copy the rows into the throwaway MySQL database.** Leaves the guard alone
   entirely, at the cost of a transfer step that can drift from the seeder.
3. **Extend this script's own fixture** with products, variants and the settings rows. No guard
   change, but it duplicates part of `seed-p2dev.php`, and a second seeder is a second thing to
   drift — the defect this project measures most often.

Engineering's recommendation is **(1)**, because the `verify`-name convention is already the
project's answer to "this database is a throwaway" and the guard not knowing it is the actual gap.
**It is a recommendation, not a decision.**

---

## 5. Reproducing what IS settled

```
service mariadb start
tests/Support/Security/bin/verify-report-chart-bodies-on-mysql.php          # 16 checks
tests/Support/Security/bin/verify-report-chart-bodies-on-mysql.php --keep   # leaves the DB standing
```

Registered in `run-mysql-verifications.sh`, whose completeness guard requires every
`*-on-mysql.php` to be invoked or exempted with a reason.

**It tidies up after itself even when it dies, and that was a measured leak rather than a
precaution.** Three early drafts died after `CREATE DATABASE` and before the drop — a missing
autoloader, then `orders.price` which is not a column, then `Auth::login()` reaching for a session
table — and left **four** `report_charts_verify_*` databases standing on a container whose disk had
just been reclaimed. A `register_shutdown_function` now drops the database on any exit, proved by
forcing a mid-run throw: **0 databases left behind**. A script that only tidies up on the happy
path leaks precisely when it is being debugged, which is when it runs most often.

Two incidental notes, both of which cost a run:

- `Auth::login()` writes the session, whose driver is `database` on the **default** connection, so
  it dies on `database/database.sqlite does not exist`. Setting `session.driver` after
  `->bootstrap()` does not help — the manager is already resolved. `Auth::guard('web')->setUser()`
  touches no session and is what a script wanting `getCurrentStore()` to resolve actually needs.
- The fixture dates use `subMonthsNoOverflow()` **from today**. A first draft used
  `startOfMonth()->addDays(3)` and produced a date in the **future** for the current month, which
  renders but would quietly sit outside every "to date" window a reader assumes.
