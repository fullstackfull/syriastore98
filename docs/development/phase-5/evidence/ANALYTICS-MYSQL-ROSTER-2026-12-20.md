# Wave 06 (Phase 05) — analytics report layer re-attested on a real MariaDB, 2026-12-20

**Why this file exists.** The suite runs on SQLite `:memory:` (`phpunit.xml`), and CLAUDE.md §3
records that SQLite's type affinity and missing MySQL constructs hide real defects on the analytics
money path — which is how a report handler with no `payment_status` predicate and an 18-site
date-boundary bug once survived thousands of green tests. The analytics VERIFY residuals
(`P05-03`/`P05-17`/`P05-18` MySQL DECIMAL / `ONLY_FULL_GROUP_BY` evidence, and the measurement half
of `P05-23`) are discharged only by running the real-engine harnesses. This is that run.

**Engine.** MariaDB `10.11.14-MariaDB-0ubuntu0.24.04.1`, installed in this container per CLAUDE.md
§3 (`apt-get update` first, then `mariadb-server`), root over the unix socket
`/run/mysqld/mysqld.sock` (TCP root is socket-auth-denied, as §3 documents). Strict `sql_mode`
observed: `ONLY_FULL_GROUP_BY,STRICT_TRANS_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION`.
Each harness creates and drops its own throwaway database.

**Integration head:** `614b71c74` (branch `claude/focused-shannon-23zfkl` =
`claude/admiring-goldberg-74e7u4`).

## Result — 11 report/analytics harnesses, 303 checks, 0 failed

| harness | checks | failed |
|---|---:|---:|
| `verify-p0502-inline-chart-money-on-mysql` (P05-02: the two chart handlers' money figures, series/tile agreement, tenant isolation, and the D1/D2 inclusion gap stated in units) | 111 | 0 |
| `verify-report-chart-dialect-equivalence-on-mysql` (MySQL↔SQLite figure equivalence for the three chart handlers) | 42 | 0 |
| `verify-report-chart-bodies-on-mysql` (the harness that found `GAP-1438`) | 13 | 0 |
| `verify-ana005-sales-collection-on-mysql` (ANA-005 sales-collection clamp) | 22 | 0 |
| `verify-top-five-reports-on-mysql` | 19 | 0 |
| `verify-dashboard-top-sales-scope-on-mysql` | 13 | 0 |
| `verify-report-window-boundary-on-mysql` (the 18-site date-boundary class) | 12 | 0 |
| `verify-order-chart-operator-branch` | 9 | 0 |
| `verify-dn35-settlement-and-coupon-rows-on-mysql` (D-N35 settlement + coupon rows) | 23 | 0 |
| `verify-coupon-redemption-coverage-on-mysql` (coupon-performance coverage) | 19 | 0 |
| `verify-null-store-order-report-on-mysql` (`P1-PLT-02`; `PLT02_MYSQL_SOCKET`) | 20 | 0 |
| **total** | **303** | **0** |

**What this attests.** The report/chart money layer computes the same figures on MariaDB as on
SQLite (dialect equivalence), every chart body renders without a MySQL-only-construct 500, the
money figures are arithmetically consistent with their own per-day series and the orders table,
the ledger-vs-report inclusion gap is exactly the unpaid+cancelled total (owner decision D1/D2,
unchanged here — this run decides nothing about it), and a decoy tenant's money and units appear in
no figure, series or rendered card. All under strict `ONLY_FULL_GROUP_BY`, which SQLite cannot
enforce and which is where `P05-GATE-01` found a real `HAVING`-clause defect historically.

**What this is NOT.** Not acceptance, not a release decision, and not a statement about the
owner-gated inclusion rules (D1/D2, D-N35/36, J24, J81). It is engine-level correctness evidence for
the analytics layer, nothing more.

**Reproduce.** `export FRESH_MYSQL_SOCKET=/run/mysqld/mysqld.sock FRESH_MYSQL_USERNAME=root` (and
`PLT02_MYSQL_SOCKET` / `SEC13_MYSQL_SOCKET` likewise for the harnesses that read those prefixes),
then run each `tests/Support/Security/bin/verify-*-on-mysql.php`.
