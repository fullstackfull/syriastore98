# MySQL verification roster — full re-attestation on the integration head, 2026-12-20

**Head:** `5072e6dc0` (branch `claude/focused-shannon-23zfkl` = `claude/admiring-goldberg-74e7u4`).
**Engine:** MariaDB `10.11.14-MariaDB-0ubuntu0.24.04.1`, installed in-container per CLAUDE.md §3
(`apt-get update` first, then `mariadb-server`), root over the unix socket
`/run/mysqld/mysqld.sock`. Strict `sql_mode` (`ONLY_FULL_GROUP_BY,…`).
**Runner:** `tests/Support/Security/bin/run-mysql-verifications.sh`
(`MYSQL_SOCK=/run/mysqld/mysqld.sock MYSQL_USER_NAME=root MYSQL_PASS=`).

## Result

```
passed: 133   failed: 0   skipped: 0
every MySQL verification script on disk is accounted for, and every script that measured
anything reported all assertions held.
```

The runner's own completeness guard fired (every `*-on-mysql.php` on disk is either invoked or
exempt-with-reason), so this is the whole roster, not a subset. RC=0.

## Operational note worth carrying — the server must live in the roster's own process tree

The FIRST attempt reported **20 "failures"**, every one `SQLSTATE[HY000] [2002] Connection refused`
on the socket, beginning at the SECOND harness. The cause was not 20 defects and not any one
harness: the server had been started in a prior shell as a backgrounded `nohup mariadbd &`, and that
process was reaped between tool calls, so the roster ran against a dead socket. Re-run with
`mariadbd` and the runner bundled into **one** process tree (start server → wait for readiness →
run roster → stop server), the same 20 and the other 113 all pass: **0 connection-refused, 133/0/0.**
This is the CLAUDE.md §3 hazard — a harness failure that is an environment artefact, not a product
defect — and it is recorded here so the next roster run starts the server the surviving way. A mass
of identical `[2002] Connection refused` across a roster means the server went down, not that the
code regressed; re-verify on a live server before believing any of it.

## What this discharges

- **`P01-G9`/`P01-G10`** — "re-run the MySQL roster + re-attest green at the acceptance commit":
  the roster is 0-fail at the current integration head.
- **`P05-23`** measurement half — the roster runs and every harness measures (CI-service wiring
  stays the owner's CI-MySQL decision → W10).

CI-green / engine-correctness evidence only; not acceptance, not a release decision.
