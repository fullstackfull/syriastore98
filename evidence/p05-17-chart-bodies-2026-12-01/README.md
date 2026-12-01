# `P05-17` — the report chart bodies, measured in four combinations

**2026-12-01. 12 of 12 cells, 464 text nodes, 0 contrast findings, PASS.**

`P05-17` said the three chart-body rows had *"never been visually verified in any combination
because the dev fixture cannot render them"*, with the next action *"Stand up the MySQL dev fixture
so chart bodies can be rendered and captured at all"*, classified as a **dependency on an
environment**. Both halves of that turned out to be wrong.

## 1. The environment was available all along

| step | result |
|---|---|
| `which mariadbd` | **installed** — 10.11.14-MariaDB, the exact version CLAUDE.md records the MySQL verification scripts running against |
| `service mariadb start` | started; it was merely **stopped** |
| `CREATE DATABASE` + `php artisan migrate` | **162 tables, exit 0** |
| `database/seed-p2dev.php` through a bootstrap wrapper | **exit 0** — 6 users, 2 stores, 7 orders, 32 products |

Total elapsed: minutes. There was no environment to stand up — only a service to start.

One real obstacle, worth recording because it reads like a permissions failure: MariaDB's `root`
authenticates by **unix socket**, so `mysql -uroot` works from the shell while PDO over
`127.0.0.1` answers *"Access denied for user 'root'@'localhost'"*. `DB_SOCKET=/run/mysqld/mysqld.sock`
is the fix, and `config/database.php` already reads it.

## 2. The premise was exactly right, and is now measured on both sides

The three handlers carry **7, 2 and 4** occurrences of `MONTH(`/`YEAR(` in `selectRaw`, which SQLite
does not implement. Same merchant, same fixture data, same code:

| route | SQLite | MySQL |
|---|---|---|
| `/reports-chart` | **500** | **200** |
| `/order-reports-chart` | **500** | **200** |
| `/order-reports-chart-data` | **500** | **200** |

## 3. But "captured" names the wrong instrument — a page capture would have photographed JSON

All three routes return **`application/json`** carrying a rendered `html` string:

```
content-type: application/json   {"html":"<div class=\"col-12\">\n    <div class=\"ss-stats\" ...
```

They are **fragment producers, not navigable surfaces** — the same shape `P05-19` records for
`product-sales-body`: `$return['html']` comes from `view(...)->render()` and the parent screen's own
script puts it on screen with `$('.chart_data').html(data.html)`. So the three coverage-matrix rows
were never going to be closed by a page sweep, with or without MySQL.

## 4. Measured the way the product assembles them

| chart body | parent screen | container |
|---|---|---|
| `reports-chart` | `/reports` | `.chart_data` |
| `order-reports-chart` | `/order-reports` | `.chart_data` |
| `order-reports-chart-data` | `/order-reports-data` | `.chart_data` |

`measure-report-chart-bodies-live.cjs` navigates the parent screen normally and writes the fragment
into that container — the container and the method the view's own JavaScript uses. Real page, real
stylesheets, real load order, real ancestor chain, only the fragment under test placed there: the
same instrument as the `a.alert-link` cascade and the `x-ss.maintenance-notice` measurement.

**Two servers, deliberately.** The parent shell comes from the ordinary SQLite dev server, because
the shells render there and are already verified; only the fragment needs MySQL, and only for its
SQL. **The fragment is fetched per language**, because the markup carries translated labels —
measured, the Arabic fragments hold **260, 1289 and 1257** Arabic characters, so an English fragment
on an Arabic pass would measure a page the product never serves. All six fragments are committed
here so the measurement reproduces without standing MySQL up again.

## 5. The result

| | |
|---|---|
| cells | **12 of 12** (3 bodies × 4 combinations) |
| population | **464 text nodes** |
| contrast findings | **0** |
| tightest margin | **5.576:1** against a 4.5 floor — a `<th>` in `light-en order-reports-chart` |
| premise failures | 0 |
| `APP_DEBUG` | **off**, with `.phpdebugbar` roots asserted to be 0 per cell |

Per-cell readings in `measurements.json`; `run.log` is the run verbatim.

**The instrument proves itself in every combination** against a known-bad 1.6:1 pair, because
"0 findings" and "the arm is inert" print identically.

### And the control reported INERT first, correctly

Its first draft injected the known-bad `<p>` and scanned *that element* as the root. `SCAN` iterates
`root.querySelectorAll('*')`, which **never includes the root itself**, so it measured the
element's descendants and there were none — four INERT readings against a walk that was working
perfectly. The real cells were never affected, because their root is the `.chart_data` **container**
and the text sits beneath it. A control that cannot fail is worse than no control, and this one said
so before it was believed.

## What this does not establish

1. **No Phase 05 dashboard exists.** That half of `P05-17` is untouched; this closes the *existing*
   chart bodies' visual verification, which is the half the row said was impossible.
2. **No pixels.** This is a contrast and premise measurement, not a screenshot set. The three
   coverage-matrix rows ask for four captures each; those need `shoot-fragments.cjs` taught about
   these three containers, which is a harness change rather than a measurement.
3. **Not human acceptance.** Nobody has looked at these in Arabic or in dark mode. A measurement is
   not an acceptance.
4. **The fixture is a throwaway.** The database was created, migrated, seeded, measured and
   **dropped**; MariaDB was stopped again. Nothing shared was touched and no fixture was added to
   the repository — but that also means the next run stands it up again, and a permanent MySQL dev
   fixture is still not a thing this repository has.
5. **One new off-origin host appeared** on these screens: `www.googletagmanager.com`, 4 aborts
   (one per combination), alongside the usual `unpkg` and `cdnjs`. Blocked by the harness like the
   rest, so it cannot have affected a reading, but it is the first time a tag manager has shown up
   in a merchant-admin measurement and it is worth somebody knowing.

## Reproducing

```bash
service mariadb start
mysql -uroot -e "CREATE DATABASE p05_17_verify_chartbodies CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
MY="DB_CONNECTION=mysql DB_SOCKET=/run/mysqld/mysqld.sock DB_DATABASE=p05_17_verify_chartbodies \
    DB_USERNAME=root DB_PASSWORD= CACHE_STORE=file SESSION_DRIVER=file APP_DEBUG=false APP_ENV=local"
env $MY APP_KEY="$(sed -n 's/^APP_KEY=//p' .env.testing | head -1)" php artisan migrate --force
# seed-p2dev.php needs a booted application; wrap it with vendor/autoload + bootstrap/app.php
env $MY php artisan serve --host=127.0.0.1 --port=8933 &   # the FRAGMENT server
PORT=8934 docs/development/phase-2.5/tools/serve-dev.sh &  # the PARENT shell server
# sign in on 8933, fetch each route per language, write json .html to frag-<slug>-<lang>.html
node tests/Support/bin/measure-report-chart-bodies-live.cjs \
  --base http://127.0.0.1:8934 --frag-dir <dir> --out evidence/p05-17-chart-bodies-2026-12-01
mysql -uroot -e "DROP DATABASE p05_17_verify_chartbodies;" && service mariadb stop
```
