# MySQL/MariaDB verification roster — the first run in CI MODE, and the three defects only that mode could find

**What this discharges.** The owner's residual item 9: *"`P05-03`/`GAP-151`: authorize a controlled
MySQL/MariaDB CI service using existing project-supported versions and test isolation; avoid
unnecessary CI duplication"*, plus the `J331`/`J74` dev/test backfill.

**What it does not discharge** is in the last section, and it includes everything about production.

---

## 1. `GAP-151` had stood open on a premise, and the obstacle was one character

The row's residual said a real MySQL was needed. `CLAUDE.md` §3 already records that premise being
wrong in both directions. The real obstacle was neither an engine nor a decision: the roster runner
read its socket as

```bash
SOCK="${MYSQL_SOCK:-/var/run/mysqld/mysqld.sock}"
```

`${VAR:-default}` substitutes on unset **or empty**. `${VAR-default}` substitutes only on unset. So
there was no way to ASK for TCP: an explicitly empty `MYSQL_SOCK` was replaced by a socket path, and
a runner with no local `mysqld` — which is every GitHub-hosted runner — could not reach the server
at all. The file's own comments describe a complete TCP mode, and the TCP mode was unreachable. One
colon.

---

## 2. HOW CI MODE WAS SIMULATED, AND WHY AN ORDINARY TCP RUN PROVES NOTHING

This development container **has** a mysqld socket, and **36 harnesses auto-detect one** — they try
`/run/mysqld/mysqld.sock`, `/var/run/mysqld/mysqld.sock` and `/tmp/mysql.sock` whenever their socket
option is absent. So asking for TCP on this machine and watching the roster pass measures the
*socket* path and says nothing about a runner.

The faithful simulation is a mount namespace:

```bash
unshare -m bash -c 'mount -t tmpfs tmpfs /run/mysqld && exec ./the-run.sh'
```

The tmpfs hides the socket from **one process tree only**, so the server keeps running for everything
else in the container. That is what a GitHub runner is: a server reachable over TCP, with no socket on
the client. **Every one of the three defect classes below was invisible to a run that skipped this
step**, and the first TCP run I attempted did skip it and produced false failures.

**One trap to expect when reproducing.** MariaDB resolves `127.0.0.1` to the name `localhost`, and a
`localhost` grant outranks a `127.0.0.1` one, so a local TCP connection as `root` matches
`root@localhost` — which authenticates by **unix socket plugin** here and therefore cannot succeed
over TCP at all (`[1698] Access denied`, which reads like a password problem and is not one). A
throwaway TCP account is needed locally. In CI the client arrives from outside the container and
matches the image's own root grant, so the job itself needs no such account.

---

## 3. THE RUN

| | |
|---|---|
| tree | `5a54f65a3` (content; `git commit` does not move files, and **0** files the roster reads changed mid-run — verified by mtime against the run's start) |
| mode | TCP, `127.0.0.1:3306`, no socket visible to the process tree |
| server | 10.11.14-MariaDB-0ubuntu0.24.04.1 |
| started / ended | 2026-12-04T23:22:31Z → 23:54:49Z, **32m18s** |
| invoked | **101** |
| passed | **100** |
| failed | **1** |
| **skipped** | **0** |

**The pass count is given here and deliberately nowhere else.** The 2026-12-01 note records the same
figure drifting from 92 to 93 inside one session because a harness was added after the run. A
duplicated figure is only safe if something checks it, and nothing checks this one.

### The one failure

```
>>> verify-ops-measurements-on-mysql
    FAIL  -- exit status 2
    PRECONDITION NOT MET: cannot reach the server -- SQLSTATE[HY000] [2002] No handler for this scheme
```

### And a second, correct failure at the end

The runner's own completeness guard — *"a script nobody runs is not evidence"* — reported
`verify-j74-legacy-backorder-backfill-on-mysql` as present and never invoked. That script was created
**at 23:45, during the run**, so the guard was right and the run's 100 harness results are unaffected:
the guard reads the DIRECTORY at the end, and the directory is the one thing that did change. Recorded
rather than quietly re-run, because "I added the file the check complained about" is exactly the
explanation a reader should be suspicious of.

---

## 4. DEFECT CLASS 1 — twelve harnesses could not speak TCP (repaired in `5a54f65a3`)

`$socket = getenv('X_MYSQL_SOCKET') ?: '/var/run/mysqld/mysqld.sock';` is the colon bug in PHP: an
explicitly empty value becomes a path. Twelve harnesses carried it. Repaired to
`$socket = getenv(...) === false ? '<path>' : getenv(...)`, so an **unset** value still defaults — a
hand-run on a developer machine is unchanged — and an **empty** one selects TCP.

Four of those twelve had no host branch at all and were given one. **Four others had been passing by
accident for their entire existence**: their caller passed connection flags they do not read, so they
fell back to `root` with an empty password, which socket authentication accepts. A PASS is the
dangerous outcome for that shape.

## 5. DEFECT CLASS 2 — the same bug in a FOURTH syntax, which my own census could not see

The failure in §3 is this class. Ten scripts take `--socket=` as a **command line flag** with `null`
as the sentinel for absent; an empty flag value sets the empty **string**, which is not null, so the
DSN reads `mysql:unix_socket=` and PDO answers with a message naming neither the socket nor the flag.
In five of them an empty string also **skips the socket auto-detection**, which is guarded by
`=== null`.

The census written alongside §4's repair enumerates the *environment-variable* spellings. A flag was
invisible to it. That is the dangerous-spellings trap `CLAUDE.md` §3 records, committed by the change
that was teaching it — **enumerate the safe set, because a list of dangerous spellings is always short
by the one nobody thought of.**

**One was live and six were latent, and the difference is the registration, not the parser.** The
runner's `CLI_CONN` array already branches: with no socket it omits `--socket` entirely. The seven
harnesses invoked through it therefore passed. `verify-ops-measurements` is registered separately with
`--socket="${SOCK}"` passed unconditionally — and that is the whole difference between a harness that
failed CI and six that fail the moment anyone registers them the same way.

All seven parsers are fixed (`da3362b00`), not just the live one.

**The server-free discriminator, in both directions** — useful because it needs no database:

```bash
php <harness> --socket= --host=127.0.0.1 --port=1
#  fixed:    SQLSTATE[HY000] [2002] Connection refused        <- the endpoint was used
#  reverted: SQLSTATE[HY000] [2002] No handler for this scheme <- the empty socket became a path
```

## 6. DEFECT CLASS 3 — the new census condemned two CORRECT harnesses, and that is the useful part

My first detector accepted exactly one resolution strategy (normalise at the parse) and flagged
`verify-ord008-migration`, which guards at the DSN with `!== null && !== ''`, and
`verify-gate-f-schema`, which relies on an empty string being falsy. **Both are correct.** The property
is *"emptiness selects TCP"*; which of the three spellings a file uses is style. The detector now
accepts all three, each exercised by its own fixture.

Worth carrying: the fixtures alone would not have caught my error — **the real population did.** Run a
census against the population before believing it. And this is the direction a safe-set census is
allowed to fail in: loudly, on a correct subject, rather than silently on a defective one.

---

## 7. THE CI JOB, AND THE OWNER'S "AVOID UNNECESSARY CI DUPLICATION" CONDITION

`mysql-verifications` in `.github/workflows/ci.yml`: a `mariadb:10.11` service container, PHP 8.3 with
`pdo_mysql`, and 15 steps. It runs **the roster and nothing else** — no PHPUnit suite is repeated on
MySQL, and that is an **asserted** property, not a promise:
`MysqlVerificationRosterIsCompleteTest::test_a_ci_job_runs_the_mysql_verification_roster` fails if the
job stops invoking the runner, stops passing `MYSQL_SOCK=` empty, or gains a `--testsuite`. The one
thing legitimately repeated is `composer install`, which is a precondition rather than a check.

Every premise the job rests on is **asserted at run time** rather than assumed:

| premise | how the job checks it |
|---|---|
| no local mysqld socket | a step that fails if any of the three candidate paths exists, naming the 36 auto-detecting harnesses |
| the server is up and authenticated | a PHP readiness loop, 40 × 3s, over TCP |
| it is the 10.11 series | `str_starts_with($version, '10.11.')` |
| the dead package is absent | an explicit check after the screened install |

Two deliberate choices stated rather than left to be found. There is **no `--health-cmd`** on the
service: the image's healthcheck script could not be verified here, because a Docker client is
installed with **no daemon**, so the readiness loop carries that job and the premise count is one
lower. And `timeout-minutes` is **120** as a *hang-stop, not a budget*: ~19s per harness measured on
this container idle, over twice that with a suite competing for the same cores, and a GitHub runner is
a third machine nobody has measured.

---

## 8. `J331` / `J74` — the prepared backfill, EXECUTED in dev/test, and what that found

Item 9 authorises this backfill in **development and test**. It had never run anywhere. Running it
disproved the sentence its safety rested on: *"the migration changes no behaviour at all on the day it
runs"*. **Three stored shapes flipped from permit to refuse** — `' allow'`, `' notify_customer'`, and
`' allow'` on a variant — i.e. the platform silently reversing a merchant's explicit decision to
accept backorders, which is what *"do not silently reinterpret existing production records"* forbids.

The cause is a predicate transcribed from PHP into SQL. `BackorderPolicy::recognised()` trims and
compares byte-exactly; `orWhereNotIn()` is resolved by the server under the column's collation, which
ignores *trailing* spaces on a PAD SPACE collation, never ignores *leading* ones, and is
case-insensitive on a `_ci` column. SQLite is byte-exact, so the suite cannot express the difference,
and `TestDatabaseGuard` aborts any PHPUnit run that is not on SQLite — no test could have caught it.

The engine made it look smaller than it is: on MariaDB's `utf8mb4_general_ci` the trailing-space row
was spared. Under byte-exact comparison **five** shapes flip. A NO PAD collation such as MySQL 8's
default would flip the trailing-space rows too; **that engine was not available here, so five is the
byte-exact measurement and the MySQL 8 statement is a prediction.**

The fix is not a cleverer `whereRaw` — SQL's `TRIM()` strips spaces only, while PHP's `trim()` also
strips tabs and newlines, so `"allow\t"` would flip for the same reason. `up()` now resolves each row
with `BackorderPolicy::forUpdate(null, $current)`, the shipped method the product itself calls when a
merchant saves. The two cannot disagree because they are the same predicate. **19 checks, 0 failures**,
and `' allow'` is now normalised to `'allow'` — the merchant keeps the choice they made.

**The draft is still `*.php.draft` in a subdirectory Laravel's non-recursive discovery cannot reach.**
The harness requires it by path and re-asserts that undiscoverability afterwards, so a run cannot leave
it one `artisan migrate` from a live database. Nothing was applied to production, and the draft's own
precondition 1 — an explicit owner decision to rewrite stored merchant choices on a live database — is
**not** satisfied by item 9 and is not claimed.

---

## 9. What this run does NOT establish

- **It is not a CI run.** Every measurement here is from this container, in a namespace built to
  resemble a runner. The job has never executed on GitHub; the first real run is the first evidence
  about a GitHub-hosted machine, and the `timeout-minutes` basis says so explicitly.
- **It says nothing about production.** No production access, no production migration, no credential
  rotation, no restored production copy — incident #120 forbids bringing one here.
- **It is not human acceptance.** No reviewer has signed anything, and nothing here is an attestation.
- **The `mariadb:10.11` image's healthcheck is unverified**, for want of a Docker daemon.
- **`P01-SEC-13` remains prepared, not applied.** Re-verified on this server (31 checks, 0 failures);
  applying it needs owner authorisation **and** the `APP_KEY` rotation, which is prepared in
  `docs/security/SECRET-ROTATION-CHECKLIST.md` and has not been performed. The production key was not
  rotated and must not be.
