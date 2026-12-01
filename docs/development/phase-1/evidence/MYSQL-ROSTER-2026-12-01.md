# MySQL/MariaDB verification roster — the first run with NOTHING skipped, and two defects it found

**Head:** `912e11e0ce07232006b3f619bd65465d35b9c52a` (`912e11e0c`, branch `wk/prem`, merged from `wk/stage` at `3b89bedab`)
**Date:** 2026-12-01
**Engine:** 10.11.14-MariaDB-0ubuntu0.24.04.1
**Command:** `MYSQL_SOCK=/run/mysqld/mysqld.sock MYSQL_USER_NAME=root MYSQL_PASS= tests/Support/Security/bin/run-mysql-verifications.sh`
**Result:** `passed: 93   failed: 0   skipped: 0`, runner exit `0`, completeness ratchet green.

**The log beside this file is the FINAL run, at 93.** An earlier run on the same day at `354ea6792`
read `passed: 92` — the difference is one harness this lane added after it
(`verify-p0523-residual-metrics-on-mysql`), not a flake. Both are stated because the 92 is quoted
in several rows that were written between the two runs, and a figure that changes for a known
reason should say which reason.

Compare the previous recorded run, `MYSQL-ROSTER-2026-11-30.md` on `3fa8b59ed`:
`passed: 80   failed: 0   skipped: 1` over 81 scripts on disk.

## What the three new numbers mean, because none of the +12 is "a lane wrote twelve harnesses"

| | 2026-11-30 | 2026-12-01 | why |
|---|---|---|---|
| passed | 80 | **93** | see the four rows below |
| skipped | **1** | **0** | the skip was a script defect, not an environment one |
| failed | 0 | 0 | but **two scripts failed on the first run of this head** — both fixed here |

* **+4 scripts that previously asserted NOTHING.** `verify-reserved-role-name-collation-on-mysql`
  (the "1 measured skip" of 2026-11-30), `verify-dashboard-rankings-on-mysql`,
  `measure-j48-ranking-rule` and `measure-popular-coupon-ranking-rules`. All four could not reach a
  server that was running. MariaDB's `root` authenticates over the **unix socket**, so PDO over
  `127.0.0.1` answers *"[1698] Access denied for user 'root'@'localhost'"* — and the first printed
  that as `SKIP: no MySQL reachable at 127.0.0.1` while the runner had been handing it `MYSQL_SOCK`
  all along, while the other three required an `ssprobe` TCP account that nothing in this repository
  creates. **The diagnosis in their own docblocks was right and the remedy was wrong:** the answer
  to socket authentication is to pass the socket. 13, 13, 18 and 16 checks respectively.
* **+2 scripts newly on the roster.** The two `measure-*` probes above were invisible to the closing
  ratchet, which globs `*-on-mysql.php`, so being named `measure-` kept them off a run that claims
  to cover the production engine. (They are the same two as the bullet above; counted once here and
  once there because they were failing *both* conditions.)
* **+2 new harnesses.** `verify-settlement-reconciliation-strict-mode-on-mysql` — see below — and
  `verify-p0523-residual-metrics-on-mysql`, which takes `P05-23` point 6's three remaining
  measurements (`CouponRedemptionCoverage`, `CustomerRetention`, `NudgeLedger`'s duplicate-key limb
  and race) at **36 checks, 0 failed**. The `NudgeLedger` half was the closest of the three to a
  live defect: `isUniqueViolation()` keys on MySQL driver code **1062** and **only the SQLite limb
  had ever executed**, so a double-click would have rethrown — a 500 in production and nowhere else
  — had MariaDB answered anything else. It answers 1062; a broken write answers **1364**, not the
  **1048** the method's own comment names. The race forks eight children through a filesystem
  barrier: **allowed=1, duplicates=7, crashed=0, one row**.
* The remainder arrived with merges from other lanes between the two dates and were each registered
  by the lane that added them, so the ratchet stayed green rather than being satisfied afterwards.

**THE HEADLINE IS THE ZERO, NOT THE 93.** A script count drifts on every merge and is not quoted as
a live figure anywhere. `skipped: 0` is the first time every harness on disk has measured something
in one run.

## THE TWO FAILURES ON THE FIRST RUN OF THIS HEAD

The run that produced these numbers was the **second**. The first, at the merge-base, reported
`passed: 86  failed: 2  skipped: 0` — the failures appeared only because the socket fix had
stopped two of them skipping. Both are recorded here because a later reader comparing logs will see
the discrepancy.

### 1. `verify-ana005-sales-collection-on-mysql` — 22 checks, **4 failed**, and the product was right

Section 4 drove `chart_data=this-month` with its "before the clamp" payment seeded at
`startOfMonth()+3` and its unrowed order at `$today->subDay()`. On **2026-12-01** both anchors left
the window — one into the FUTURE, one into the PREVIOUS month — so there was no clamp to observe and
four assertions failed against **correct** behaviour: the tile answered `This month (December 2026)`
/ `204.00 USD`, which is the right answer to the question the fixture had accidentally asked.

**Same commit, same server, a different date:** 22/4 today, 22/0 in the 2026-11-30 roster. A harness
whose verdict depends on the day of the month is worse than no harness, because the required run
reads as a *money* regression and sends the next reader after a defect that is not there. It is the
date-boundary class CLAUDE.md records 18 sites of in `ReportController` itself.

It could not be fixed by shifting the dates — on day 1 there is no elapsed part of the month, so no
offset inside `this-month` can seed "before the clamp". The scenario now uses an **explicit window**
and a **store of its own**: store 2's month-anchored 140.00 falls inside a trailing-7-day window on
days 4 to 10 and outside it on the rest, which is the same bug with a narrower calendar. Every date
is relative to today. Now 22 checks / 0 failed, clamped label `28 November 2026 to 1 December 2026`,
figure `64.00 USD`; with the fix reverted the same four assertions fail again.

### 2. `verify-dashboard-rankings-on-mysql` — a precondition, fixed at the root this time

It reported `PRECONDITION NOT MET ... as ssprobe` because the runner *forced*
`SS_PROBE_USER=ssprobe`. `P04-EV-01` records the same script failing on 2026-11-29 and being
resolved by **creating the account**; that account does not survive a container restart, so the same
failure returned. The runner now passes the socket and leaves the account alone unless
`SS_PROBE_USER` is set explicitly. 13 checks, 0 failed.

## THE NEW HARNESS FOUND A REAL FAULT THAT TWO ROWS HAD CARRIED UNVERIFIED FOR NINE DAYS

`verify-settlement-reconciliation-strict-mode-on-mysql` — 21 checks, 0 failed.

`P05-GATE-01` and `GAP-173` both ask for *"the reconciler's strict-mode fault and a MySQL harness
for it"*, from an adversarial review of 2026-11-22: *"executed its third leg under
ONLY_FULL_GROUP_BY and got a SQL error on an empty database — the CLI wrapper escapes it only by
turning strict mode off."* **Both clauses are confirmed.**

    SQLSTATE[42000] 1463  Non-grouping field 'currency_code' is used in HAVING clause

raised by `SettlementEntitlementReconciliation::ledgerVersusEntitlement()` — the D2 leg, which is
exactly the third leg the review named — with **no rows in the database**, schema built by this
repository's own migrations.

**The mechanism, isolated rather than guessed.** Both compared columns ARE in that leg's `GROUP BY`.
The trigger is that `currency_code` exists on all **three** tables in its FROM
(`store_order_financials`, `store_wallets`, `store_wallet_transactions`, confirmed against
`information_schema`), and MariaDB resolves a `HAVING` field by its **bare name** against the
grouping list, discarding the table qualifier; an ambiguous bare name matches nothing there and is
reported as non-grouping. On a two-table fixture: the same column name on both tables FAILS whether
or not the SELECT aliases it; two DIFFERENT names pass; the SELECT aliases in `HAVING` pass; `MAX()`
around each side passes; one qualified side against a literal still FAILS. So it is name ambiguity
— not aliasing, not the LEFT JOIN, not the aggregate, not functional dependency on the primary key.
Three hypotheses, each killed by that bisect.

**Why nothing caught it, which is the half that matters.** BOTH instruments were blind.
`report-settlement-entitlement.php`, the only tool that runs this reconciler against a real server,
ships `'strict' => false`, so the mode is off there; and SQLite has no `ONLY_FULL_GROUP_BY`, so
`SettlementEntitlementReconciliationTest` cannot fail on it. Section D measures it: every leg answers
identically with the mode off, so the `false` was **hiding** the fault rather than needing it.

The fix names the SELECT aliases (`financial_currency <> wallet_currency`) — exact rather than a
workaround, since both columns are grouped and SQLite accepts a result alias in `HAVING` too, so one
expression still serves the fixture suite and a real restore.

### Severity, calibrated down by the independent review — this was never a production fault

`config/database.php` ships `'strict' => false` for mysql, which makes Laravel set the session mode
explicitly and **drop `ONLY_FULL_GROUP_BY`**; and `SettlementEntitlementReconciliation` is
`Tests\`-namespaced under `autoload-dev`, with **zero** references anywhere in `app/`. The accurate
statement is *"an operator-run script raised under a mode stricter than the one the product
configures"* — which still matters, because the mode is a server setting a host can change and this
is the very tool `D-N40` asks the owner to run against a production replica, and because the claim
it discharges was genuinely unverified for nine days. It is **not** "production was broken", and the
first write-up of this said so too strongly. The harness's failure banner is corrected to match.

### And the sharper finding: the limb had no coverage in any blocking gate

`test_a_mixed_currency_order_is_bucketed_as_not_comparable_rather_than_divergent` reads like this
limb's test and is not — it seeds a USD wallet *and* a USD financial row, so
`financial_currency = wallet_currency` and the row is reported by the
`COUNT(DISTINCT t.currency_code) > 1` limb instead. The other D2 case is reported by the amount
limb. `makeWallet()` and `makeFinancial()` both default to `'USD'` and no test varied them, so the
limb could be reverted to anything at all and the whole SQLite suite stayed green — a money
divergence class guarded only when a human runs the roster on a machine with MariaDB.

**The repair's own justification carried the same hole.** *"SQLite accepts a result alias in HAVING
too"* was shown by a green suite, which proves SQLite **accepts** the statement (a parse error would
redden every D2 test) and proves nothing about whether the alias **matches** — the exact distinction
drawn correctly for MySQL and then not applied to SQLite. Closed by
`SettlementEntitlementReconciliationTest::test_a_financial_row_whose_wallet_holds_another_currency_is_reported`:
a SYP wallet against a USD financial row with one matching ledger credit, so this limb is the only
one that can report it, **in the blocking Feature gate**. Mutation-proved — with the limb neutered,
1 failed / 16 passed, and both pre-existing D2 tests stay green, which is precisely how the hole was
invisible.

### And three of the bisect's first readings were wrong, the same way

The probes were read with `mysql ... | head -2`. **This client echoes each statement before running
it**, so the echo filled both lines and the `ERROR 1463` below was cut off: **six probes read as PASS
that had every one of them FAILED**, and the alias hypothesis was "refuted" on that basis before
being re-confirmed. A truncated read of a tool whose output you have not characterised is not a
measurement — read the **exit code**. Same family as CLAUDE.md's `tail` warning, in a different tool.

## The LIKE half of `P05-06` is now covered too

`verify-analytics-breakdowns-on-mysql` gained a section **E** — 19 checks, 0 failed (was 12).
`P05-06`'s Gap asks for *"a MySQL harness for the screen's own GROUP BY **and LIKE** reads"*; the
word `LIKE` did not appear in that file. The screen's only `LIKE` is `campaigns()`'s `%utm%`
pre-filter. Measured:

* `LIKE '%utm%'` is case-**insensitive** here, so a link written `?UTM_SOURCE=` passes the
  pre-filter — and `campaignTags()` reads `$parameters['utm_source']`, a case-**sensitive** PHP array
  key, so it is then dropped having spent a row-cap slot. The "superset, deliberately" its docblock
  claims is now measured in both halves, the `/products/autumn-outmoded-hat` example included.
* **The finding, recorded rather than changed.** `GROUP BY url` folds case under a `_ci` collation,
  so `?utm_campaign=Spring` and `?utm_campaign=spring` are **one** group here and **two** on SQLite
  — and `campaigns()` keys its PHP buckets on the value the engine returned, so the breakdown shows
  one row reading 2 here and two rows reading 1 each in the suite. `sources()` folds its bucket key
  and `channels()` reduces to a host, both agreeing across engines by construction; `campaigns()`
  does **neither**, and nothing said so. A suite test asserting two campaign rows is green and wrong
  about production. It is the `GAP-227` shape in a second breakdown; not changed here because the
  label IS the value, a visitor wrote it, and deciding that two spellings are one campaign is a
  judgement about a merchant's data rather than a dialect fact — the same reason section B leaves the
  device breakdown alone.

## What this run does NOT establish

It is a throwaway MariaDB in a container, created and dropped by each script. It proves dialect,
collation and arithmetic behaviour on the production **engine**; it says nothing about the state of
any live database, and no production access of any kind was used or implied. Rows that need a
**restored production copy** — `P04-FIN-04`, `verify-gate-f-schema-on-mysql`,
`verify-p1sec44-reconciliation-on-mysql` — are still blocked, by data rather than by an engine, and
incident #120 forbids bringing such a dump here.

Nor is this run gated by CI: no `.github/` job invokes the runner. The *completeness* half is in the
blocking Unit suite (`MysqlVerificationRosterIsCompleteTest`), so an unregistered harness fails CI;
whether the runner itself becomes a CI job needs a MySQL service in the workflow and is the owner's
(`D-N40` / `P05-23`).
