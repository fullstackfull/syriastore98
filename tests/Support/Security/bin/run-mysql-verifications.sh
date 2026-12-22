#!/usr/bin/env bash
#
# P1-PLT-01 — run every MySQL verification script against one throwaway server.
#
# WHY THIS EXISTS. The Feature suite runs on SQLite `:memory:` (phpunit.xml) and
# tests/Support/TestDatabaseGuard.php ABORTS any PHPUnit run whose connection is not sqlite,
# because RefreshDatabase would migrate:fresh and drop every table in the target database. That
# guard is correct and must not be weakened — so MySQL-specific evidence lives in standalone
# scripts that create and drop their OWN database. This runner points all of them at one server
# and reports per script.
#
# SQLite's type affinity and its NOT NULL handling have hidden real defects here in BOTH
# directions:
#   - P01-SEC-13: customers.password_otp is INTEGER while the web reset writes a 60-char bcrypt
#     hash. SQLite stores it happily; MySQL coerced it to 0 and the reset could never complete.
#   - P1-INV-01 / S37-1: ProductController::update writes NULL into NOT NULL columns from unposted
#     request fields. SQLite REFUSES the write, which masked a cross-store update; MySQL with
#     `strict => false` (config/database.php:55 — the production setting) coerces and the write
#     lands. Production was more exposed than the test database.
#   - P1-INV-14 / S39-5: `WHERE id = '5abc'` returns row 5 on MySQL and no row on SQLite, so a
#     guard that fell through to the route parameter on such a value authorised the caller's own
#     order while the handler mutated another store's — and the suite no-opped the attack
#     silently. Found by review after 23 green tests.
#   - P1-INV-18: MySQL's default collation is case- and accent-INSENSITIVE and SQLite's is BINARY,
#     so `whereIn('lottery_code', ['ABC-1'])` matches a victim's 'abc-1' on MySQL only. A guard
#     that verified the requested VALUE therefore allowed a request whose handler matched a wider
#     row set. Found by thinking the predicate through, not by a test — no test could.
#
# USAGE
#   tests/Support/Security/bin/run-mysql-verifications.sh
#
#   MYSQL_SOCK=/var/run/mysqld/mysqld.sock   # or MYSQL_HOST/MYSQL_PORT_NUM
#   MYSQL_USER_NAME=root
#   MYSQL_PASS=
#
# PROVISIONING A THROWAWAY SERVER (an ephemeral dev container — never a shared one):
#   apt-get update -q && DEBIAN_FRONTEND=noninteractive apt-get install -y -q mysql-server-8.0
#   service mysql start
#
# ONE PHP PROCESS PER WORKTREE WHILE THIS RUNS -- measured 2026-11-29, and the mistake was the
# integrator's own. CLAUDE.md states the rule for `php artisan test`; it applies to THIS RUNNER
# too, and that was not written down anywhere. These scripts boot the application out of the
# worktree they live in, so they share its `storage/framework/cache/`. Running the Feature suite in
# the same worktree while this was in the background killed
# verify-theme-publish-concurrency-on-mysql mid-run: its racing child called
# `ThemeCustomize->flushCache()` -> `FileStore->flush()` -> `deleteDirectory(.../cache/data/dd)`
# and got "Failed to open directory", because the other process's flush had already removed it.
#
# IT REPORTED AS A FAILED CONCURRENCY TEST, WHICH IS THE WORST POSSIBLE DISGUISE -- a flaky race
# harness is exactly where a real race would hide, and the same script had PASSED in the previous
# run an hour earlier. Re-run alone: 21 checks, 0 failed. So read an abort in
# `FilesystemIterator`/`deleteDirectory` as this collision, not as a finding, and re-run the script
# on its own before recording anything about it.
#
# SAFETY. Every script creates and drops its own database and refuses a database name that does
# not contain 'verify' (or 'sec13'). NEVER point this at the development or production server.
# Exit code 0 means every script reported every assertion held.
set -uo pipefail

cd "$(dirname "$0")/../../../.." || exit 2

# `${MYSQL_SOCK-default}`, NOT `${MYSQL_SOCK:-default}`, AND THE COLON WAS THE WHOLE BUG.
#
# This file already implements a complete TCP mode: `CLI_CONN` below branches on `-n "${SOCK}"` and
# falls back to `--host`/`--port`, and every env-reading harness takes `*_MYSQL_HOST`/`*_MYSQL_PORT`
# as an alternative to its socket. None of it was reachable. With `:-`, the default is substituted
# for an UNSET *or EMPTY* value, so `MYSQL_SOCK= run-mysql-verifications.sh` -- the only way to ask
# for TCP -- still produced `/var/run/mysqld/mysqld.sock`, every harness tried a socket that does
# not exist on a runner, and the host branch could never be taken. With `-`, an explicitly empty
# value is respected and an unset one still gets the default, so nothing that worked before changes.
#
# THIS IS WHAT KEPT THE ROSTER OUT OF CI. A GitHub Actions service container is reachable only over
# TCP at 127.0.0.1:3306 with a password; there is no socket to share. Measured 2026-12-04 on
# 10.11.14-MariaDB: a password-authenticated TCP connection runs the harnesses correctly
# (verify-sec13-migration-on-mysql, 0 failures, over 127.0.0.1 with MYSQL_SOCK empty),
# the ZERO being the fact and the pass count deliberately not quoted here -- that harness went
# 31 -> 34 checks on 2026-12-05 when its rollback section was inverted, and a figure restated in a
# comment nothing asserts is the drift CLAUDE.md §3 records,
# so the server was never the obstacle -- one character was. See the `mysql-verifications` job in
# .github/workflows/ci.yml, which is the owner-authorised CI service (2026-12-04, P05-03/GAP-151).
#
# Locally, keep using the socket: MariaDB's root authenticates by unix socket here, so a TCP
# connection as root answers "Access denied for user 'root'@'localhost'" and reads like a
# permissions failure rather than an auth-method one. CLAUDE.md records that trap.
SOCK="${MYSQL_SOCK-/var/run/mysqld/mysqld.sock}"
HOST="${MYSQL_HOST:-127.0.0.1}"
PORT="${MYSQL_PORT_NUM:-3306}"
USER_NAME="${MYSQL_USER_NAME:-root}"
PASS="${MYSQL_PASS:-}"

echo "MySQL verification runner"

# ===========================================================================================
# RESTORED AT INTEGRATION, 2026-12-01. These two entries were lost when the integrator resolved a
# conflict in this file with `--theirs` -- the money lane had rewritten the duplicate-invocation
# note above, the premium lane had added these two harnesses, and taking one side dropped the
# other. `MysqlVerificationRosterIsCompleteTest` named both on the next run, which is the whole
# argument for its existence: a script nobody runs is not evidence, and a resolution that silently
# un-invokes one is indistinguishable from never having added it.



# P05-GATE-01 / GAP-173 -- "the reconciler's strict-mode fault and a MySQL harness for it".
#
# The row carries an adversarial review's claim that `SettlementEntitlementReconciliation`'s third
# leg "got a SQL error on an empty database" under ONLY_FULL_GROUP_BY, and that the CLI wrapper
# "escapes it only by turning strict mode off". Nothing in this repository could test that: the legs
# are raw SQL with GROUP BY and HAVING over COUNT(DISTINCT), and ONLY_FULL_GROUP_BY does not exist
# in SQLite. This script puts every leg to the server under that mode, with a negative control that
# proves it can SEE the fault class, and one seeded divergence per leg so a statement that parses
# and reports nothing cannot pass.
#
# THE CLAIM WAS TRUE. Leg 3 raised SQLSTATE 1463 "Non-grouping field 'currency_code' is used in
# HAVING clause" on an EMPTY database -- `currency_code` sits on all three tables in that leg's
# FROM and MariaDB resolves a HAVING field by its BARE name, so a qualified ambiguous name matches
# nothing in the grouping list. The limb now names the SELECT aliases, which is exact. And the
# row's second clause was right too: this reconciler's only real-server tool ships
# `strict => false`, so the mode was off there, and SQLite has none -- both instruments were blind,
# which is why a review's finding of 2026-11-22 was still unverified nine days later. This run is
# now the instrument that is not.


# P05-23 / GAP-171 point 6 -- the THREE remaining real-MySQL measurements that row names.
#
# Of its five, two were already covered and the row did not say so (the analytics breakdowns by
# verify-analytics-breakdowns-on-mysql, the loyalty path by
# verify-loyalty-redemption-currency-on-mysql). This is the other three. Note that
# verify-metric-layer-on-mysql covers fourteen metric classes and NONE of these -- it does cover
# `CouponRedemption`, a DIFFERENT class from `CouponRedemptionCoverage`, which is how "the metric
# layer is covered on MySQL" stayed true in general and false about the two classes a reader would
# most want it to mean.
#
# WHAT IT IS REALLY FOR IS `NudgeLedger::isUniqueViolation()`. That method decides whether a failed
# insert means "already reserved" (harmless) or "the ledger is broken" (rethrow), and it keys on
# MySQL driver code 1062 -- a value read out of documentation and committed, because the suite runs
# on SQLite and takes a different branch. If MariaDB answered any other code, an ordinary
# double-click would 500 in production and nowhere else. Measured: it does answer 1062, a broken
# write answers 1364 (not the 1048 the method's own comment names, so that list is incomplete
# rather than wrong), and the shipped predicate accepts the first and rethrows the second. Section
# E forks eight children through a filesystem barrier and gets allowed=1 / duplicates=7 / one row,
# which SQLite cannot show at all.
#
# It needs `pcntl` for section E and REFUSES rather than passing without it: a sequential loop
# proves nothing when the unique index IS the lock, because one connection never contends with
# itself.


# GAP-1142 / GAP-962 -- WHAT AN `integer` REFERRAL BALANCE DOES TO THE `J310` SHORTFALL LEDGER.
#
# `customers.commission_amount` is `$table->integer(...)` in both the vendored migration and the
# host one that deliberately matches it, so MySQL cannot hold cents. `ReferralRewards::reverse()`
# recomputes the granted amount at FULL precision from `affiliate_transactions.final_price`, a real
# decimal column, and clamps the recovery against the stored balance -- so a commission of 12.35
# writes a `referral.commission.shortfall` row for an order that was in substance FULLY recovered.
# That action is, by its own constant's docblock, the sole evidence behind the owner question
# `J310`, so the column type salts the one ledger a monetary decision is to be taken on.
#
# SQLITE CANNOT SHOW ANY OF IT: its type affinity stores 12.35 in an INTEGER column unchanged, so
# the suite is blind in BOTH directions and a test there could not fail. This script measures what
# the engine really does with the fractional increment rather than predicting it, asserts the false
# shortfall row AND the whole-unit control on the same server, and prints the SQLite answer beside
# them so the blindness is visible rather than argued.
#
# It asserts the DEFECT and exits 0 while it is present: widening the column would give the host
# and the vendored module different ideas of the same column, which is `GAP-962`'s owner decision
# and not a lane's. What it catches is the opposite drift -- a whole-unit commission starting to
# record a shortfall, or a fractional one stopping.

echo "========================="
echo "socket : ${SOCK}"
echo "host   : ${HOST}:${PORT}"
echo "user   : ${USER_NAME}"
echo

declare -a FAILED=()
declare -a PASSED=()
declare -a INVOKED=()
declare -a SKIPPED=()

# A SCRIPT THAT STOPS WITHOUT A RENDERER STILL READ AS PASS, AND THIS CLOSES THAT.
# =================================================================================================
# Criterion 3 below catches a RENDERED uncaught throwable. It cannot catch a script that stops some
# other way -- an explicit `exit`, a `die()`, a fatal before `bootstrap()` installs the handler.
# This runner's own comment, and MysqlRosterThrowableDetectionTest's docblock, both said the
# structural answer was unavailable "because the roster's scripts do not share one output format".
#
# THE PREMISE IS TRUE AND THE CONCLUSION WAS TOO STRONG, measured 2026-12-17. Censused over source
# with comments stripped: 78 harnesses print `N checks, M failures`, 38 use other wording, 4 print
# an ALL-PASS banner, 13 print nothing. They do not share a format. But the question a runner needs
# answered is not "do they share one" -- it is "did THIS harness print ITS OWN ending", which is a
# per-harness question and needs no agreement between them:
#
#     a harness whose source declares a `$checks` counter must print that counter.
#
# Validated against the 131 per-harness logs of a full all-PASS run: 108 harnesses declare the
# counter and 108 of their logs carry one of the markers below -- ZERO false failures. And the
# detection is real: truncate those 108 logs and the criterion catches it 108/108 at 25% and at 50%
# of the log, 104/108 at 75%, 95/108 at 90%. The GAP-1439 crash died at about 46% of its log.
#
# WHY A PATTERN THIS WIDE IS SAFE, measured rather than assumed: `[0-9]+ checks?` could be satisfied
# by a harness ANNOUNCING its count before doing the work, which would make the criterion vacuous.
# ZERO of the 131 logs match anywhere in their first third.
#
# AND WHY THIS CAN BE ADDED WHERE THE `[FAIL]` GREP COULD NOT BE WIDENED (see the comment at
# verify-loyalty-redemption-currency): that one is a FAILURE pattern, so widening it risks failing a
# passing script for a word in its prose. This is a POSITIVE marker -- prose can only satisfy it
# falsely, which is a false PASS, the state the runner is already in. It can never fail a passing
# harness. A strengthening of a weak point, not a proof of completion.
#
# THREE OF THESE FOUR SHAPES WERE FOUND BY RUNNING THE FIRST DRAFT AGAINST ALL 108 LOGS, not by
# reading the sources -- this project's standing lesson about enumerating shapes, once more.
#
# THE SHARED TERMINATOR THIS COMMENT ASKED FOR IS NOW REAL, which is why the list stopped growing.
# As of 2026-12-17 every harness the roster drives prints an ending one of these four matches
# (case-insensitively, see criterion 4), so a FIFTH pattern is almost certainly the wrong answer to
# an unmatched harness: give that harness the canonical `N checks, M failure(s)` line instead. The
# four stay because 116 harnesses already print these shapes and rewriting their output would throw
# away evidence wording for no gain.
declare -a COMPLETION_MARKERS=(
  '[0-9]+[[:space:]]+checks?\b'                 # 13 checks, 0 failures / 24 checks about the INSTRUMENT, 0 failed
  'checks?[[:space:]]*:[[:space:]]*[0-9]+'      # checks: 12   failures: 0 / checks  : 12
  'PASS[[:space:]]+[0-9]+/[0-9]+'               # verify-cost-price-migration-on-mysql: PASS 13/13
  'ALL[[:space:]]+CHECKS[[:space:]]+PASSED'     # verify-support-access-grants-on-mysql
)

# Harnesses that legitimately print no completion line. ONE ENTRY, BY MEASUREMENT: every other
# harness the roster drives prints an ending the patterns above recognise, which is why criterion 4
# below no longer has to detect whether a harness is capable of one.
#
# An entry here is a claim that the harness has nothing to count, not that nobody got round to it,
# and the only one that holds is a harness that makes no assertion at all. Do NOT park a harness
# here because its wording is unmatched -- add the shape above, or give the harness the canonical
# line. Twelve were given one on 2026-12-17 rather than exempted.
declare -a PRINTS_NO_SUMMARY=(
  # Asserts NOTHING. It prints a FINDING narrative about what `customer_id = ''` does to guest
  # baskets on non-strict MySQL and exits 0 unconditionally -- there is no accumulator, no check
  # helper and no pass/fail notion in it, so "how many checks" has no answer to print. Verified by
  # reading the source, not inferred from its silence.
  verify-guest-cart-clear-coercion-on-mysql
)

COMPLETION_RE="$(IFS='|'; echo "${COMPLETION_MARKERS[*]}")"

# Does this harness count its own checks? Read through `token_get_all` rather than by grepping raw
# PHP -- this repository's rule, and here it is load-bearing: a comment mentioning `$checks` would
# otherwise make a harness that counts nothing subject to the rule and fail it on a clean run.
summary_exempt() {
  local want="$1" e
  for e in "${PRINTS_NO_SUMMARY[@]}"; do [ "${e}" = "${want}" ] && return 0; done
  return 1
}

# THE EXIT CODE ALONE IS NOT ENOUGH, and this runner reported nine passes while one of the scripts
# was dying halfway through. Found by reading the log of a script this runner had just called
# "PASS": it had crashed at STEP 4 on an undefined variable, printed a rendered ErrorException, and
# exited 0.
#
# WHY IT EXITS 0. Every one of these scripts calls `$kernel->bootstrap()`, which installs Laravel's
# `HandleExceptions` bootstrapper and with it a `set_exception_handler`. An uncaught throwable is
# then RENDERED by that handler rather than killing the process with PHP's usual status 255 -- so
# the script ends normally, with status 0, having skipped every assertion after the crash. A script
# that stops at step 2 of 6 and says nothing is worse than no script: it reports the absence of
# evidence as evidence.
#
# So a script passes only when ALL THREE hold:
#   1. it exits 0;
#   2. its log contains no `[FAIL]` assertion line;
#   3. its log shows no rendered uncaught throwable.
#
# This lives in the runner rather than in the twelve scripts because the runner is the authority --
# one place, and it covers scripts not yet written.
run_one() {
  local label="$1"; shift
  local log="/tmp/mysqlverify-${label}.log"
  echo "---------------------------------------------------------------------------"
  echo ">>> ${label}"
  INVOKED+=("${label}")

  # Env assignments first, then `--`, then the script's own CLI arguments. About a third of these
  # scripts take `--socket=` / `--user=` / `--pass=` flags and read NO environment at all, so
  # before this they could not be placed on the roster without being handed a connection they
  # would silently ignore -- part of why fourteen of them sat off it.
  local envs=() args=()
  while [ "$#" -gt 0 ]; do
    if [ "$1" = "--" ]; then shift; args=("$@"); break; fi
    envs+=("$1"); shift
  done

  local status=0
  env "${envs[@]}" php "tests/Support/Security/bin/${label}.php" "${args[@]}" >"${log}" 2>&1 || status=$?

  # A SCRIPT THAT MEASURED NOTHING MUST NOT READ AS EVIDENCE. Several of these print their own
  # "SKIP" / "PRECONDITION NOT MET" banner and then exit 0 -- correct of them, and this roster
  # counted it as PASS. Measured: verify-reserved-role-name-collation-on-mysql reported PASS while
  # printing "SKIP: no MySQL reachable at 127.0.0.1 -- Access denied", i.e. asserting nothing at
  # all. A skip is now its own verdict, counted apart from the passes.
  #
  # TWO CONDITIONS, NOT ONE, AND THE SECOND WAS ADDED AFTER THE FIRST DRAFT GOT IT WRONG. Matching
  # the banner alone marked verify-empty-variant-name-wipe-on-mysql (13 checks, 0 failures) and
  # verify-setting-name-writer-on-mysql ("every check held") as having measured nothing, because
  # somewhere in their output sits the PROSE "skipped because its covered set was empty (C)" --
  # a sentence ABOUT a sub-case, not a verdict on the run. That is the census trap CLAUDE.md
  # records in three other syntaxes, reproduced here in a fourth: a scan satisfied or broken by
  # prose about the thing it measures. So a run counts as a skip only if it ALSO recorded no
  # check at all, and the banner must start the line rather than sit inside a sentence.
  if [ "${status}" -eq 0 ] \
     && grep -qE '^(SKIP|SKIPPED)\b|PRECONDITION (NOT MET|FAILED)' "${log}" \
     && ! grep -qiE '^[[:space:]]*(ok\b|\[ *OK *\]|\[PASS\]|PASS\b)|checks?[^0-9]{0,12}[1-9]' "${log}"; then
    echo "    SKIPPED  -- the script declined to measure (see ${log})"
    grep -iE '^[[:space:]]*(SKIP|SKIPPED|PRECONDITION (NOT MET|FAILED))' "${log}" | head -2 | sed 's/^/    /'
    SKIPPED+=("${label}")
    echo
    return 0
  fi

  local reason=""
  if [ "${status}" -ne 0 ]; then
    reason="exit status ${status}"
  elif grep -qE '^[[:space:]]*\[FAIL\]' "${log}"; then
    reason="an assertion reported [FAIL]"
  elif grep -qE '^[[:space:]]*[A-Za-z_\\][A-Za-z0-9_\\]*(Exception|Error)[[:space:]]*$' "${log}" \
       || grep -qE '^In [^[:space:]].* line [0-9]+:$' "${log}"; then
    # The rendered-exception banner Laravel's handler prints -- in EITHER of the two shapes a
    # renderer in this repository produces. Which one you get is a property of the MACHINE, not
    # of the failure, and that is the whole reason the second line exists.
    #
    # THE FIRST SHAPE IS COLLISION'S: the class name alone on its own line. The second is
    # SYMFONY'S `Application::renderThrowable()`: `In <file> line <n>:` above a padded message
    # box, which contains NO bare class-name line anywhere. Laravel falls back to Symfony's
    # renderer when Collision is absent, and `nunomaduro/collision` is `require-dev` -- so a
    # developer machine with dev dependencies renders the first shape and a CI job without them
    # renders the second.
    #
    # MEASURED 2026-12-17 (`GAP-1439`), AND THE MEASUREMENT IS THE SAME CRASH READ TWO WAYS ON ONE
    # COMMIT.
    # verify-dashboard-top-sales-scope-on-mysql died on `Unknown column 'orders.delivered_status'`
    # at check 6 of 13. Locally, with Collision: 1 match on the first pattern -> FAIL, correctly.
    # In CI, through Symfony: 0 matches -> this roster printed `PASS`, certifying 5 of 13 checks
    # with no summary line in the log at all. Both renders were then reproduced through the real
    # renderers and probed: Collision 1/0 on the two patterns, Symfony 0/2. The patterns are
    # complementary, not redundant -- neither shape matches the other's pattern.
    #
    # FALSE POSITIVES CHECKED THE WAY THE FIRST PATTERN WAS, against the committed reference
    # logs rather than by reasoning: 0 matches for the new pattern in each of
    # mysql-roster-2026-12-01.log, MYSQL-ROSTER-2026-12-04-run5.log and REFPREC-MYSQL-2026-12-05.log.
    # `^In ` is anchored at column 0 with no leading whitespace because Symfony prints it there
    # and every harness's own prose is indented.
    #
    # tests/Unit/Ci/MysqlRosterThrowableDetectionTest asserts this in both directions by
    # rendering a throwable through each renderer actually installed and running THESE patterns,
    # read out of this file, against the output -- so a third renderer, or an edit that drops a
    # pattern, goes red here instead of printing PASS for a dead script.
    #
    # THIS USED TO BE A LIST OF CLASS NAMES AND THE LIST WAS SHORT BY THE ONE THAT MATTERED.
    # It named ErrorException|Error|Exception|TypeError|ValueError|ParseError|ArgumentCountError|
    # RuntimeException|PDOException -- all UNQUALIFIED -- so when three money-path harnesses began
    # dying on `Illuminate\Database\QueryException`, the banner did not match, the scripts exited 0,
    # and this roster printed PASS for runs that had stopped: 2 of 13 checks in
    # verify-coupon-allocation-on-mysql and about 10 of 19 in verify-tax-band-totals-on-mysql, each
    # with NO checks summary in the log at all (measured 2026-12-04; cause and fix in those two
    # scripts' own Cache::forgetDriver notes). That is the dangerous-spellings trap CLAUDE.md
    # records: a deny-list is always missing the spelling nobody thought of, and here the missing
    # spelling was simply "namespaced".
    #
    # Inverted to recognise the SHAPE instead: a line holding nothing but a PHP class name whose
    # last segment ends in Exception or Error, which is exactly what the renderer prints and what
    # no script's own prose produces. Measured both ways before being committed: 0 matches across
    # the whole of the committed all-PASS mysql-roster-2026-12-01.log, 1 match in the crashed log,
    # 0 in all three repaired logs.
    #
    # THE RESIDUAL THIS COMMENT USED TO DECLARE IS NOW CLOSED FOR MOST OF THE ROSTER -- see
    # criterion 4 below. It read: "a script that stops WITHOUT the renderer -- an explicit exit, or
    # a fatal before the handler is installed -- still reads as PASS. Requiring a 'N checks, M
    # failures' summary would catch that, and cannot be done here because the roster's scripts do
    # not share one output format." The PREMISE was true and the CONCLUSION too strong: the
    # question is not whether they share a format, it is whether THIS harness printed ITS OWN
    # ending, which needs no agreement between them. Measured both ways 2026-12-17 on the first
    # harness of this roster, with an explicit `exit(0)` inserted after its second check: the
    # runner as it stood printed PASS, and with criterion 4 it prints
    # "the script counts its own checks and printed no count".
    #
    # THAT RESIDUAL IS NOW CLOSED TOO (2026-12-17, `GAP-1442`), AND IT CLOSED BY TAKING ITS OWN
    # ADVICE RATHER THAN BY WIDENING ANYTHING. It read: "the 23 harnesses that keep no check
    # counter are outside criterion 4, so an early exit in one of those still reads as PASS. The
    # answer for them is a counter, not a wider pattern." Both halves were worth re-measuring and
    # one was wrong. Of those 23, TWELVE already printed an ending and were exempt only because
    # the gate looked for a variable spelled `$checks` -- so the count of genuinely silent
    # harnesses was ELEVEN, not 23. Each of the twelve got the canonical line using the
    # accumulator it already had, two more needed only case-insensitivity, and the one that
    # asserts nothing at all is named in PRINTS_NO_SUMMARY with that reason. Criterion 4 below is
    # now unconditional and covers every harness the roster drives.
    reason="an uncaught throwable was rendered (the script exited 0 without finishing)"
  elif ! summary_exempt "${label}" \
       && ! grep -qiE "${COMPLETION_RE}" "${log}"; then
    # LAST in the chain deliberately: a crash should be reported as a crash. This arm is only
    # reached when nothing else explains a log that has no ending in it.
    #
    # UNCONDITIONAL SINCE 2026-12-17 (`GAP-1442`), AND THE THING IT STOPPED DOING IS THE POINT.
    # It used to be gated on `counts_its_own_checks "${label}"`, a `token_get_all` probe for a
    # variable literally named `$checks` -- which is THIS PROJECT'S DANGEROUS-NAMES HAZARD INSIDE
    # THE FIX FOR IT. Measured against the 131 logs of an all-PASS run: 116 carried a recognised
    # ending while only 108 declared that variable, so EIGHT harnesses were reporting completion
    # and exempt from the rule anyway -- `verify-price002-migration-on-mysql` prints
    # "{$pass} checks passed, {$fail} failed" and counts with `$pass`/`$fail`. A name list is
    # always short by the name nobody thought of, and here the names were `$pass`, `$fail`,
    # `$failures`, `$fail_count`.
    #
    # The gate is gone because the premise it rested on is gone: every harness the roster drives
    # now prints a recognised ending, so capability no longer needs detecting. Twelve were given
    # one in the same change, each using the accumulator it already had, and two more needed only
    # the `-i` above (`RESULT: all checks passed`, lower case, which the `ALL CHECKS PASSED`
    # pattern could not match). Case-insensitivity is safe for the same reason the markers are:
    # they are POSITIVE markers, so a looser match can only cause a false PASS, never a false
    # failure -- the opposite of the `[FAIL]` grep, which cannot be widened at all.
    #
    # `PRINTS_NO_SUMMARY` is now the ONLY escape, which is the whole gain: an exemption is a line
    # someone wrote with a reason, not an accident of how a variable was spelled.
    reason="the script printed no completion line (it stopped before finishing; print a \"N checks, M failure(s)\" line, or name it in PRINTS_NO_SUMMARY with a reason)"
  fi

  if [ -z "${reason}" ]; then
    echo "    PASS  (see ${log})"
    tail -3 "${log}" | sed 's/^/    /'
    PASSED+=("${label}")
  else
    echo "    FAIL  -- ${reason}  (see ${log})"
    tail -12 "${log}" | sed 's/^/    /'
    FAILED+=("${label}")
  fi
  echo
}

# ------------------------------------------------------------------------------------------
# MOVED HERE 2026-12-04 (`GAP-1410`). These three sat ABOVE the definition of `run_one`, so bash
# answered `run_one: command not found` three times and the three harnesses never ran. The runner
# own INCOMPLETE ROSTER check is what caught it -- it tracks what was actually invoked rather than
# what the file appears to call, which is the only reason this was visible at all: grepping this
# file for `run_one <label>` finds all three and reports nothing wrong. A call placed before the
# function that serves it is not a registration, and "a script nobody runs is not evidence".
# ------------------------------------------------------------------------------------------
run_one verify-settlement-reconciliation-strict-mode-on-mysql \
  "SETTLESTRICT_MYSQL_SOCKET=${SOCK}" "SETTLESTRICT_MYSQL_HOST=${HOST}" "SETTLESTRICT_MYSQL_PORT=${PORT}" \
  "SETTLESTRICT_MYSQL_DATABASE=settle_strict_verify" \
  "SETTLESTRICT_MYSQL_USERNAME=${USER_NAME}" "SETTLESTRICT_MYSQL_PASSWORD=${PASS}"
run_one verify-p0523-residual-metrics-on-mysql \
  "P0523_MYSQL_SOCKET=${SOCK}" "P0523_MYSQL_HOST=${HOST}" "P0523_MYSQL_PORT=${PORT}" \
  "P0523_MYSQL_DATABASE=p0523_residual_verify" \
  "P0523_MYSQL_USERNAME=${USER_NAME}" "P0523_MYSQL_PASSWORD=${PASS}"
# `D-N35` / `P05-10`, 2026-12-13. The settlement FACADE (five metrics in one request, one shared
# `LedgerCoverage` read) and `CouponRedemption::byCoupon()` -- the second GROUPING of the coupon
# figure. The five CLASSES and `CouponRedemption::for()` are already covered above; a facade's
# composition and a grouped read are different statements, and `P05-GATE-01` is the measured case of
# a grouped leg that is legal on SQLite and illegal on MariaDB.
run_one verify-dn35-settlement-and-coupon-rows-on-mysql \
  "DN35_MYSQL_SOCKET=${SOCK}" "DN35_MYSQL_HOST=${HOST}" "DN35_MYSQL_PORT=${PORT}" \
  "DN35_MYSQL_DATABASE=dn35_settlement_verify" \
  "DN35_MYSQL_USERNAME=${USER_NAME}" "DN35_MYSQL_PASSWORD=${PASS}"
run_one verify-referral-integer-balance-on-mysql \
  "REFERRAL_MYSQL_SOCKET=${SOCK}" "REFERRAL_MYSQL_HOST=${HOST}" "REFERRAL_MYSQL_PORT=${PORT}" \
  "REFERRAL_MYSQL_DATABASE=referral_verify" \
  "REFERRAL_MYSQL_USERNAME=${USER_NAME}" "REFERRAL_MYSQL_PASSWORD=${PASS}"

# `GAP-460`. THE CALL FOR THIS ONE USED TO SIT AT THE VERY BOTTOM OF THIS FILE, BELOW EVERY
# `exit` PATH -- so on any failing run it never executed, and on a clean run it executed AFTER
# the summary had already been printed, which means its result could never change the roster's
# verdict and a failure in it would have been invisible. The runner's own INCOMPLETE ROSTER check
# reported it as never invoked, and that check was right: it tracks what was actually invoked
# rather than what the file appears to say. `GAP-1410` first recorded this as "no call at all",
# which was wrong -- there WAS a call, in a position where it could not count. Moved here, where
# it is counted, and the duplicate deleted; `MysqlVerificationRosterIsCompleteTest` is what
# caught the duplicate.
# GAP-460 / J121. Does the SEEDED platform operator hold `Edit User`? The reported finding was that
# `StorePolicy::administerIdentity()`'s permission-first limb locks the operator out of the
# store-identity door, and the supporting claim was that `PermissionTableSeeder` attaches no
# permission to the `super admin` role. REFUTED HERE, by execution: that seeder calls
# `Utility::addNewData()`, which grants the role 29 names including `Edit User`, and the same call
# runs on every successful login. The suite CANNOT ask this question -- it runs under
# `RefreshDatabase` with the seeders off and its operator fixture has no role at all -- which is why
# a script is the only instrument for it. It also measures the one state in which the operator IS
# refused (no `super admin` role row: the grant's null guard makes it a silent no-op) and the FOUR
# policy abilities whose `isPlatformAdmin()` limb is dead code because the permission they ask for
# first is never granted, with `RolePolicy::create()` as the opposite-order control.
run_one verify-operator-edit-user-grant-on-mysql \
  "GAP460_MYSQL_SOCKET=${SOCK}" "GAP460_MYSQL_HOST=${HOST}" "GAP460_MYSQL_PORT=${PORT}" \
  "GAP460_MYSQL_DATABASE=gap460_verify" \
  "GAP460_MYSQL_USERNAME=${USER_NAME}" "GAP460_MYSQL_PASSWORD=${PASS}"

run_one verify-sec13-migration-on-mysql \
  "SEC13_MYSQL_SOCKET=${SOCK}" "SEC13_MYSQL_HOST=${HOST}" "SEC13_MYSQL_PORT=${PORT}" \
  "SEC13_MYSQL_DATABASE=sec13_verify" "SEC13_MYSQL_USERNAME=${USER_NAME}" "SEC13_MYSQL_PASSWORD=${PASS}"

# D-32 -- SEC13's sibling on the Stripe API WRITER. `Api\DashboardController::StripePayment()`
# persists with `insert ... ON DUPLICATE KEY UPDATE` (MySQL-only), so the SQLite suite throws after
# the gate and cannot exercise preserve-on-empty; this drives the real route through the real
# middleware against a real server. Self-contained: creates and drops its own `d32_verify` database.
run_one verify-d32-stripe-writer-on-mysql \
  "D32_MYSQL_SOCKET=${SOCK}" "D32_MYSQL_HOST=${HOST}" "D32_MYSQL_PORT=${PORT}" \
  "D32_MYSQL_DATABASE=d32_verify" "D32_MYSQL_USERNAME=${USER_NAME}" "D32_MYSQL_PASSWORD=${PASS}"

# J74 / INV-004 -- SEC13's sibling, and the one place in this roster where a PREPARED migration is
# actually EXECUTED. The suite cannot run it: TestDatabaseGuard aborts any PHPUnit run whose
# connection is not sqlite, and SQLite is the engine that cannot answer the question, because its
# string comparison is byte-exact while MySQL's is collation-dependent. The draft's whole safety
# case is that the reader and the migration pick out the SAME set of rows; those two predicates are
# written in different languages and disagree about leading whitespace and about case. This drives
# every stored shape through both, before and after a real up(), and reports each disagreement.
# It does NOT move the draft into database/migrations/ -- it requires it by path, and re-asserts
# the undiscoverability afterwards, so a run cannot leave it one `artisan migrate` from a database.
run_one verify-j74-legacy-backorder-backfill-on-mysql \
  "J74_MYSQL_SOCKET=${SOCK}" "J74_MYSQL_HOST=${HOST}" "J74_MYSQL_PORT=${PORT}" \
  "J74_MYSQL_DATABASE=j74_verify" "J74_MYSQL_USERNAME=${USER_NAME}" "J74_MYSQL_PASSWORD=${PASS}"

# GAP-962 -- referral money in `integer` columns. A sibling of SEC13 in the exact sense that
# matters: both are findings SQLite's type affinity makes structurally invisible, and SEC13 is the
# one that proves the class is real. This one measures the consequence rather than asserting it --
# 2.50 -> 3, 0.01 -> 0, and a merchant's 2.5% rate stored as 3% -- and §D writes the same value to
# BOTH engines in one run so the suite's blindness is evidence. It changes nothing.
run_one verify-referral-money-integer-columns-on-mysql \
  "REFMONEY_MYSQL_SOCKET=${SOCK}" "REFMONEY_MYSQL_HOST=${HOST}" "REFMONEY_MYSQL_PORT=${PORT}" \
  "REFMONEY_MYSQL_DATABASE=referral_money_verify" "REFMONEY_MYSQL_USERNAME=${USER_NAME}" "REFMONEY_MYSQL_PASSWORD=${PASS}"

# GAP-962 -- THE REMEDIATION THE TWO SCRIPTS ABOVE MEASURED THE NEED FOR. Owner-authorised
# 2026-12-04. This one RUNS the prepared migration
# (`2026_12_04_000100_widen_referral_money_columns_to_decimal.php`) on a throwaway database and then
# drives the real `ReferralRewards` grant and reversal across it, so the verdict is about the money
# and not only about a column type: a fractional commission is recovered in full, the referrer keeps
# nothing, and no false `referral.commission.shortfall` row is written (which closes GAP-1142).
# It also drives the historical-evidence GUARD in BOTH directions -- a planted out-of-range rate
# makes the migration throw and change nothing, and the same migration then proceeds once the row is
# gone -- because a guard that only ever refuses is indistinguishable from a broken migration.
# §8 runs the VENDORED module's own arithmetic on what PDO really hands it (a MySQL decimal arrives
# as a STRING), which is the compatibility half of the authorisation. No production change.
run_one verify-referral-decimal-precision-on-mysql \
  "REFPREC_MYSQL_SOCKET=${SOCK}" "REFPREC_MYSQL_HOST=${HOST}" "REFPREC_MYSQL_PORT=${PORT}" \
  "REFPREC_MYSQL_DATABASE=referral_precision_verify" \
  "REFPREC_MYSQL_USERNAME=${USER_NAME}" "REFPREC_MYSQL_PASSWORD=${PASS}"

# J8 / GAP-288 -- carts.product_name_snapshot's emitted structure, and the first execution of its
# GATE F guard against an engine that can hold an incompatible column. SQLite reports any string
# column as varchar with no enforced length or nullability, so `varchar(191) NULL` and
# `text NOT NULL` are indistinguishable there. This runs the FULL migration set, so it is slower
# than its neighbours.
run_one verify-cart-name-snapshot-migration-on-mysql \
  "CARTNAME_MYSQL_SOCKET=${SOCK}" "CARTNAME_MYSQL_HOST=${HOST}" "CARTNAME_MYSQL_PORT=${PORT}" \
  "CARTNAME_MYSQL_DATABASE=cart_name_snapshot_verify" "CARTNAME_MYSQL_USERNAME=${USER_NAME}" "CARTNAME_MYSQL_PASSWORD=${PASS}"

run_one verify-product-ownership-on-mysql \
  "PRODOWN_MYSQL_SOCKET=${SOCK}" "PRODOWN_MYSQL_HOST=${HOST}" "PRODOWN_MYSQL_PORT=${PORT}" \
  "PRODOWN_MYSQL_DATABASE=prodown_verify" "PRODOWN_MYSQL_USERNAME=${USER_NAME}" "PRODOWN_MYSQL_PASSWORD=${PASS}"

# F58. `products.cost_price` was a GATE F column with no migration, so product CREATE was
# impossible on any database built from this repository. The migration is reconciled against
# production's own decimal(15,2) NOT NULL DEFAULT 0.00 and is a no-op where the column exists.
# SQLite reports any decimal as `numeric` and stops enforcing scale and NOT NULL, so the type,
# the scale, the INSERT-time NULL refusal and the production-shaped no-op can only be
# established here.
run_one verify-cost-price-migration-on-mysql \
  "COSTPRICE_MYSQL_SOCKET=${SOCK}" "COSTPRICE_MYSQL_HOST=${HOST}" "COSTPRICE_MYSQL_PORT=${PORT}" \
  "COSTPRICE_MYSQL_DATABASE=costprice_verify" "COSTPRICE_MYSQL_USERNAME=${USER_NAME}" "COSTPRICE_MYSQL_PASSWORD=${PASS}"

# PRICE-002 / GAP-186. The `price_lists` migration and reader, on a real engine: SQLite's affinity
# makes the `decimal(14,4)` unit-price column a suggestion (how P01-SEC-13 survived), so the real
# type, scale and the tenant/customer-group row resolution can only be established here. The script
# creates its own throwaway `price002_verify` database and drops it; it refuses a name that does not
# say throwaway. Measured on this container's MariaDB: 9 checks, 0 failed.
run_one verify-price002-migration-on-mysql \
  "PRICE002_MYSQL_SOCKET=${SOCK}" "PRICE002_MYSQL_HOST=${HOST}" "PRICE002_MYSQL_PORT=${PORT}" \
  "PRICE002_MYSQL_DATABASE=price002_verify" "PRICE002_MYSQL_USERNAME=${USER_NAME}" "PRICE002_MYSQL_PASSWORD=${PASS}"

# PRICE-002's FOURTH AXIS -- markets (2026-12-15). The sibling above covers the `price_lists` table;
# this one covers `store_markets`, the nullable `price_lists.market_id` and the resolution ladder.
# What only a real engine can answer here: whether the per-store handle UNIQUE key is actually
# enforced past the PHP pre-check (SQLite would accept a composite index of the same shape but the
# refusal message, the duplicate-entry error, is the control), and whether the summed-specificity
# resolution picks the same row the Feature suite picks on SQLite. It shares the `PRICE002_MYSQL_*`
# prefix with the sibling and is handed a DIFFERENT throwaway database on purpose, so the two cannot
# tread on each other when the roster runs them back to back. Measured on this container's MariaDB
# 10.11.14: 37 checks, 0 failed.
run_one verify-price002-markets-on-mysql \
  "PRICE002_MYSQL_SOCKET=${SOCK}" "PRICE002_MYSQL_HOST=${HOST}" "PRICE002_MYSQL_PORT=${PORT}" \
  "PRICE002_MYSQL_DATABASE=price002_markets_verify" "PRICE002_MYSQL_USERNAME=${USER_NAME}" "PRICE002_MYSQL_PASSWORD=${PASS}"

run_one verify-coupon-code-matching-on-mysql \
  "COUPON_MYSQL_SOCKET=${SOCK}" "COUPON_MYSQL_HOST=${HOST}" "COUPON_MYSQL_PORT=${PORT}" \
  "COUPON_MYSQL_DATABASE=coupon_verify" "COUPON_MYSQL_USERNAME=${USER_NAME}" "COUPON_MYSQL_PASSWORD=${PASS}"

# F154/F153 -- the order export's heading-to-value alignment, and the one coercion that made the
# first draft of that script report a FAIL for a fixture of my own making. Added 2026-10-28 under
# the directive's "export column order" clause for MySQL evidence.
run_one verify-order-export-column-order-on-mysql \
  "EXPORTORDER_MYSQL_SOCKET=${SOCK}" "EXPORTORDER_MYSQL_HOST=${HOST}" "EXPORTORDER_MYSQL_PORT=${PORT}" \
  "EXPORTORDER_MYSQL_DATABASE=exportorder_verify" "EXPORTORDER_MYSQL_USERNAME=${USER_NAME}" "EXPORTORDER_MYSQL_PASSWORD=${PASS}"

run_one verify-cart-quantity-guard-on-mysql \
  "MYSQL_SOCKET=${SOCK}" "MYSQL_HOST=${HOST}" "MYSQL_PORT=${PORT}" \
  "MYSQL_USER=${USER_NAME}" "MYSQL_PASSWORD=${PASS}"

# P4-F074 -- which tax band `ORDER BY priority ASC` actually CHARGES. `tax_methods.priority` is a
# VARCHAR, and `Tax::tax_methods()` returns every row at the first row's priority, so the sort does
# not reorder bands, it selects one and excludes the rest. NOT a convenience: it is a money
# column's ordering, and the suite-level reading of it was WRONG the first time -- bands 1, 2 and 10
# AGREE under both orderings (`'1' < '10' < '2'`), so a fixture built that way pins nothing. The
# discriminating pairs are 2/10, 9/10 and 2/100, and this script measures all of them plus what a
# numeric cast would charge instead. Measured on this container's MariaDB: 14 checks, 0 failed.
run_one verify-tax-band-priority-ordering-on-mysql \
  "TAXPRIORITY_MYSQL_SOCKET=${SOCK}" "TAXPRIORITY_MYSQL_HOST=${HOST}" "TAXPRIORITY_MYSQL_PORT=${PORT}" \
  "TAXPRIORITY_MYSQL_DATABASE=taxpriority_verify" "TAXPRIORITY_MYSQL_USERNAME=${USER_NAME}" "TAXPRIORITY_MYSQL_PASSWORD=${PASS}"

run_one verify-category-product-cascade-on-mysql \
  "CASCADE_MYSQL_SOCKET=${SOCK}" "CASCADE_MYSQL_HOST=${HOST}" "CASCADE_MYSQL_PORT=${PORT}" \
  "CASCADE_MYSQL_DATABASE=cascade_verify" "CASCADE_MYSQL_USERNAME=${USER_NAME}" "CASCADE_MYSQL_PASSWORD=${PASS}"

# P1-INV-14 / S39-5. MySQL coerces a non-numeric string in an `id` comparison -- `WHERE id =
# '5abc'` returns row 5 -- while SQLite's INTEGER affinity does not convert and returns nothing.
# ModuleOrderMutationGuard's resolveId() originally fell through to the route parameter on such a
# value, so it authorised the caller's own order while the handler mutated another store's. The
# Feature suite could not see it in either direction, which is why this is here.
run_one verify-module-order-mutation-id-coercion-on-mysql \
  "MYSQL_SOCK=${SOCK}" "MYSQL_HOST=${HOST}" "MYSQL_PORT_NUM=${PORT}" \
  "MYSQL_DATABASE=p1inv14_verify" "MYSQL_USER_NAME=${USER_NAME}" "MYSQL_PASS=${PASS}"

# P1-INV-17 / S39-7. AuctionProductController::update writes NULL into products.trending and
# products.track_stock from unposted request fields. SQLite REFUSES the statement; production
# MySQL (strict => false) COERCES and the cross-tenant product rename LANDS. Same direction and
# same class as P1-INV-01 below: production is more exposed than the test database.
run_one verify-module-resource-ownership-on-mysql \
  "MYSQL_SOCK=${SOCK}" "MYSQL_HOST=${HOST}" "MYSQL_PORT_NUM=${PORT}" \
  "MYSQL_DATABASE=p1inv17_verify" "MYSQL_USER_NAME=${USER_NAME}" "MYSQL_PASS=${PASS}"

# P1-INV-18. MySQL's default collation is case- AND accent-insensitive (utf8mb4_0900_ai_ci here;
# config/database.php defaults DB_COLLATION to utf8mb4_unicode_ci, also _ci), while SQLite's
# default TEXT collation is BINARY. So `whereIn('lottery_code', ['ABC-1'])` matches a victim's
# 'abc-1' on MySQL and not on SQLite -- which made a guard that verified the requested VALUE
# bypassable while the handler matched a wider row set. The suite cannot see this in either
# direction.
run_one verify-lottery-code-collation-on-mysql \
  "MYSQL_SOCK=${SOCK}" "MYSQL_HOST=${HOST}" "MYSQL_PORT_NUM=${PORT}" \
  "MYSQL_DATABASE=p1inv18_verify" "MYSQL_USER_NAME=${USER_NAME}" "MYSQL_PASS=${PASS}"

# P1-INV-20 / #67 item 2. The refund guard's SECOND limb is a single-value comparison, and under
# the same _ci collation it is LOOSER than it reads: `where('lottery_code', 'abc-1')` also matches
# the caller's own 'ABC-1', so limb 2 reports the request as owned while the handler's unscoped
# ->first() destroys a FOREIGN row with the lower primary key. What this measures is not that
# limb 2 is tight -- it is not -- but that limb 1 has already refused every request where that
# looseness could matter, AND that a legitimate same-store refund still passes both limbs.
run_one verify-lottery-refund-collation-on-mysql \
  "MYSQL_SOCK=${SOCK}" "MYSQL_HOST=${HOST}" "MYSQL_PORT_NUM=${PORT}" \
  "MYSQL_DATABASE=p1inv20_verify" "MYSQL_USER_NAME=${USER_NAME}" "MYSQL_PASS=${PASS}"

# RESERVED ROLE NAMES. `roles.name` carries a UNIQUE index, and a unique index is enforced in its
# OWN collation -- so under `utf8mb4_0900_ai_ci` a tenant role named 'Super admin' is a duplicate-key
# violation against the platform's own 'super admin', while SQLite's BINARY index ACCEPTS it. This is
# the engine hiding the truth in the SAFE direction, which is the more dangerous way round: an
# investigation run only on the test engine over-states what an attacker can do, and three
# independent agents duly reported `Role::where('name','LIKE','super admin')->first()` as ambiguous
# when on MySQL exactly one row can ever match it. This script measures both engines side by side.
run_one verify-reserved-role-name-collation-on-mysql \
  "MYSQL_SOCK=${SOCK}" "MYSQL_HOST=${HOST}" "MYSQL_PORT_NUM=${PORT}" \
  "MYSQL_DATABASE=reserved_role_name_verify" "MYSQL_USER_NAME=${USER_NAME}" "MYSQL_PASS=${PASS}"

# P1-ORD-07 / P1-ORD-08 (review rounds 2-3). (A) the refund request's FOR UPDATE freshness re-read: SQLite
# emits no lock, so the PHPUnit test pins only the comparison; this executes the blocking and the
# locking-read-vs-snapshot semantics on InnoDB. (B) the order-track limiter's keys: stores.slug and
# orders.product_order_id compare case- AND accent-insensitively on MySQL, so a key built from the raw
# string gives an attacker a fresh bucket per spelling of one row.
run_one verify-refund-freshness-lock-and-limiter-keys-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=fresh_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# P01-E3 / P1-INV-05 / GAP-016 -- the LAST-UNIT OVERSELL, which §E row E3 names the engine for:
# shown by "P1-INV-05, **on MySQL** (SQLite cannot show it)". It is the only script on this roster
# that FORKS. The others open two named connections in one process, which is the right instrument
# for stepping through a check-then-act window and the wrong one here: ten "concurrent" checkouts
# issued sequentially from one process are ten statements in a row, so a row lock taken and
# released between them is never contended and "the lock works" is asserted rather than measured.
# Ten children, each its own PDO connection, all parked on a file barrier and released together --
# measured at 0.5ms spread, and the script FAILS if that spread says they were not simultaneous.
# Its §B races the read-subtract-write the service replaced and requires it to OVERSELL, so a pass
# in §C cannot be the instrument being blind. Needs the pcntl extension and exits 2 without it.
run_one verify-last-unit-oversell-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=last_unit_oversell_verify" \
  "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# P1-SEC-23. whatsapp() queued a guest's basket clear as `customer_id = ''`; guest rows carry customer_id 0 and
# are told apart only by cookie_session_id. SQLite reads `'' = 0` as false (nothing cleared), MySQL in
# production's non-strict mode reads it as TRUE (every guest's row for the product deleted), and strict mode
# raises 1292. The script runs the exact statement shape in both modes.
run_one verify-guest-cart-clear-coercion-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=cartclear_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# P1-SEC-18 (second review). updateStoreOwnerInfo proved ownership with `Store::where('id', $request->store_id)` and then built
# `public_path('uploads/' . $storeId)` from the RAW string. MySQL coerces '5/../../x' to 5 and matches; SQLite does not.
run_one verify-store-id-coercion-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=storeid_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# P1-SEC-27 (review). The settings writers do `updateOrCreate(['name' => $postedName, ...])` for every posted name; under the project's
# utf8mb4_unicode_ci connection collation `Domains`, `DOMAINS`, `domains ` and `dómains` are the stored `domains` row and the write
# REWRITES it, name included. SQLite compares bytes and matches none of them.
run_one verify-settings-name-collation-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=settingname_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# P1-SEC-29 (review). The host-claim hook (App\Services\HostClaims, the Setting model's `saving` event) decided WHICH setting a write was
# by comparing the name and the flag value in PHP, while the lookups compare them in SQL under utf8mb4_unicode_ci: `dómains` IS the stored
# `domains` row, `enablé_domain` IS the flag and `ón` IS 'on', so an owner could rewrite the real rows past the hook. RED on the first fix,
# GREEN now; it also measures which bytes the collation folds (printable ASCII: none beyond case) so the PHP fast path stays sound.
run_one verify-host-claims-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=hostclaims_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# GAP-287 / J24. Whether `MetricCaveat::FLOAT_PRECISION`'s stated basis holds: the docblock said the
# figure comes off `orders.final_price`, "which is FLOAT -- about seven significant digits". Laravel's
# `$table->float()` emits a MySQL **double**, so the premise is wrong, and this measures it on a real
# engine rather than reasoning from the migration's wording -- the exact mistake CLAUDE.md records a
# caveat being attached and withdrawn on once already (`plan_orders.price`, GAP-192). It builds the
# columns through the framework's own schema builder, reads `information_schema` back, round-trips
# five money values, and runs a 10,000-row accumulation against an exact DECIMAL(15,2) ledger.
# ADDED AT THE 2026-11-26 INTEGRATION because the roster REFUSED the checkpoint over it: the script
# arrived with the analytics branch and nothing invoked it, and this runner's own words are "a script
# nobody runs is not evidence". The caveat is NOT withdrawn on the strength of it -- production's
# column type is unknown and the sentence is merchant-facing -- but the measurement is now repeatable.
run_one verify-money-column-precision-on-mysql \
  "MONEYPREC_MYSQL_SOCKET=${SOCK}" "MONEYPREC_MYSQL_HOST=${HOST}" "MONEYPREC_MYSQL_PORT=${PORT}" \
  "MONEYPREC_MYSQL_DATABASE=moneyprec_verify" "MONEYPREC_MYSQL_USER=${USER_NAME}" "MONEYPREC_MYSQL_PASSWORD=${PASS}"

# P1-SEC-78 (and the review of its first form). The write-side rule for the sign-in image rows (StoredPathPolicy::setting) decided "is this such a row" in PHP,
# on the name as posted; the vendored lookups compare under the COLUMN's collation and the column keeps a name cut to ITS width. The script asks the engine which of
# ~200,000 candidate names a lookup would find once stored, and whether the hook refuses a poisoned value under each. It is run under three (column, connection) collation
# pairs, because the first form asked under the connection's and was red when they differed; the UCA 14 pair (utf8mb4_uca1400_ai_ci, MariaDB >= 10.10) is run by hand.
for pair in "utf8mb4_unicode_ci utf8mb4_unicode_ci" "utf8mb4_general_ci utf8mb4_unicode_ci" "utf8mb4_unicode_ci utf8mb4_general_ci"; do
  set -- ${pair}
  run_one verify-setting-name-writer-on-mysql \
    "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
    "FRESH_MYSQL_DATABASE=signinname_writer_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}" \
    "FRESH_COLUMN_COLLATION=${1}" "FRESH_CONNECTION_COLLATION=${2}"
done

# P1-INV-05 / ACCEPTANCE CRITERION E3, which names the engine in its own text: "Concurrent checkout of the last unit cannot oversell --
# on MySQL (SQLite cannot show it)". Until this script there was no MySQL evidence for E3 and none of the other scripts covered stock.
# tests/Feature/Commerce/OrderStockConcurrencyTest.php proves the decrement is not a read-modify-write, by giving ten callers the stale
# read before any writes -- but SQLite serialises writers at the database level, so the interleaving there is modelled in PHP. This
# observes the row lock itself: A holds an uncommitted decrement of the last unit and B's identical statement BLOCKS (error 1205) instead
# of deciding on its stale read, then after A commits B's `product_stock >= qty` is re-evaluated against the committed 0 and refused. It
# also carries its own removal check -- the read-modify-write form the service replaced DOES oversell on this same engine -- and a
# backorder case, so a too-tight implementation that refused everyone could not pass.
run_one verify-stock-oversell-concurrency-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=oversell_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# The domain-identity audit (docs/development/phase-1/P01-DOMAIN-IDENTITY-AUDIT.md). Two of that audit's claims are engine-dependent and
# the Feature suite runs on SQLite, so the suite is the wrong instrument for both. This script settled one of them AGAINST the audit's
# first draft -- it claimed a null slug is stored and that getStore() then fails open through whereNull, citing production's
# strict => false; MySQL refuses the row under strict AND non-strict, so the real consequence is a 500 on store creation with no
# cross-tenant reading, and the audit was corrected. It also found a collision class the audit did not have: under utf8mb4_unicode_ci
# the lookup folds case, accents and trailing space, so 'Damascus' IS the stored 'damascus' and the de-duplication's own LIKE cannot
# hand out a case variant as free. Carries a removal check -- the proposed UNIQUE index is what refuses all three -- so the control is
# shown to be the cause and not merely correlated.
run_one verify-store-slug-identity-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=slug_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# P1-PAY-02. The gateway-return claim's whole value is that exactly ONE of two overlapping returns can take a key, and the suite cannot
# show that: phpunit.xml sets CACHE_STORE=array, ArrayStore has no add() of its own, so Cache::add() there is the Repository
# get-then-put fallback -- correct, but not atomic -- and PHPUnit is single-threaded besides. Production is CACHE_STORE=database, where
# DatabaseStore::add() ends in insertOrIgnore against cache.key, the PRIMARY KEY. This script drives two connections through the real
# interleave: A holds an uncommitted claim and B must BLOCK on the row lock rather than decide on its stale read. Section E states, as a
# measurement rather than as prose, exactly what the SQLite suite is and is not evidence for.
run_one verify-gateway-return-claim-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=claim_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

run_one verify-ord15-billing-geography-on-mysql \
  "ORD15_MYSQL_SOCKET=${SOCK}" "ORD15_MYSQL_HOST=${HOST}" "ORD15_MYSQL_PORT=${PORT}" \
  "ORD15_MYSQL_DATABASE=ord15_verify" "ORD15_MYSQL_USERNAME=${USER_NAME}" "ORD15_MYSQL_PASSWORD=${PASS}"

# P1-ORD-02 criterion 2. The pending-balance lookup: MySQL coerces '5abc' to row 5 in the `id`
# comparison, and -- because the module declares `customer_id` as VARCHAR while inserting an
# integer -- a SQL-side ownership predicate admits '7abc', ' 7' and '07' as customer 7. Both are
# invisible on SQLite, which is why one mutant in the removal run survives there.
run_one verify-pending-partial-payment-lookup-on-mysql \
  "MYSQL_SOCK=${SOCK}" "MYSQL_HOST=${HOST}" "MYSQL_PORT_NUM=${PORT}" \
  "MYSQL_DATABASE=p1ord02_pending_verify" "MYSQL_USER_NAME=${USER_NAME}" "MYSQL_PASS=${PASS}"

# P1-INV-24 / OWNER DECISION 3. The category cascade that destroys ProductReview rows, and the
# SET NULL migration that stops it. Entirely a foreign-key DELETE rule, so SQLite -- which does not
# enforce foreign keys unless asked and cannot ALTER a constraint at all -- can say nothing about it.
run_one verify-product-review-category-set-null-on-mysql \
  "MYSQL_SOCK=${SOCK}" "MYSQL_HOST=${HOST}" "MYSQL_PORT_NUM=${PORT}" \
  "MYSQL_DATABASE=p1inv24_verify" "MYSQL_USER_NAME=${USER_NAME}" "MYSQL_PASS=${PASS}"

# ---------------------------------------------------------------------------------------------
# THE FOUR SCRIPTS THAT WERE OFF THIS ROSTER, and why that mattered.
#
# A script nobody runs is documentation, not evidence. The F194 and F197 slices each wrote one and
# ran it by hand; the ledger audit of 2026-10-29 counted one as "off-roster" without naming the
# rest. These use the FRESH_MYSQL_* prefix rather than MYSQL_*, which is also why a reader
# scanning this file for them found nothing.
#
# Still deliberately absent: verify-gate-f-schema-on-mysql (it reads a production dump that is not
# in the repository), and the scripts that need no server at all --
# verify-menu-render-parity, verify-remote-fetch-pin-with-curl, verify-sec06-shopify-redirect,
# verify-backuprestore-module-gating, verify-module-order-mutation-route-cache,
# verify-order-document-route-cache, verify-order-chart-operator-branch.
# ---------------------------------------------------------------------------------------------

run_one verify-model-cache-isolation-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=modelcache_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

run_one verify-model-cache-flush-scope-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=flushscope_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# F205 -- the consent token's bindings AND the check-then-delete race, driven on two real
# connections. The suite runs on SQLite, where lockForUpdate() compiles to nothing, so the
# concurrency half of the owner's condition can only be asked here.
run_one verify-variant-removal-consent-on-mysql \
  "CONSENT_MYSQL_SOCKET=${SOCK}" "CONSENT_MYSQL_HOST=${HOST}" "CONSENT_MYSQL_PORT=${PORT}" \
  "CONSENT_MYSQL_DATABASE=consent_verify" "CONSENT_MYSQL_USERNAME=${USER_NAME}" "CONSENT_MYSQL_PASSWORD=${PASS}"

run_one verify-login-and-settings-cache-paths-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=logincache_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# F211 -- the CONSEQUENCE of F194, which the flush-scope script above stops short of asking. That
# one proves the payment keys are erased by an ordinary model save. This one proves what "erased"
# means to the control that wrote them: `claimGatewayReturn()` takes its claim with `Cache::add()`
# and reads false as "already claimed", so a missing key is an UN-TAKEN claim and the replayed
# gateway return is welcomed rather than merely unguarded. Drives the full chain: claim taken,
# replay refused, one Setting::updateOrCreate(), claim gone, SAME replay now permitted.
# F194/F211 ACTIVATION -- the owner's 2026-10-30 decision. Runs the F211 chain TWICE in one
# process: isolation OFF (the defect must reproduce, or the "after" proves nothing) and isolation ON
# (the claim must survive the identical Cachable save). Plus D-28a's no-stale-read condition and the
# boundary that activation does NOT make `cache:clear` safe, so it does not subsume F215.
run_one verify-replay-claim-with-model-cache-isolation-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=claimisolation_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

run_one verify-replay-claim-survives-a-model-save-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=replayclaim_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# F216 / D-29.3 -- one capture is one row under REAL concurrency. The sequential contract is
# proven in GatewayReferenceIdempotencyTest; uniqueness under two simultaneous inserts is an
# ENGINE property, so only two real connections can measure it. Also drives failure before commit
# (a rollback must not strand the capture) and after commit (a committed claim must block it).
run_one verify-gateway-reference-idempotency-on-mysql \
  "OGR_MYSQL_SOCKET=${SOCK}" "OGR_MYSQL_HOST=${HOST}" "OGR_MYSQL_PORT=${PORT}" \
  "OGR_MYSQL_DATABASE=ogr_verify" "OGR_MYSQL_USERNAME=${USER_NAME}" "OGR_MYSQL_PASSWORD=${PASS}"

# F9 of the same review, and the ONLY instrument for it. `order_gateway_references.reference` is
# `varchar(191)` and its value comes from the REQUEST (`cpm_trans_id`, `payload.token`, `tap_id`).
# SQLite's type affinity makes `varchar(191)` advisory, so NEITHER failure mode is reproducible in
# the suite -- which is the shape that let `P01-SEC-13` survive. On `mysql` (`strict => false`) an
# over-length value is TRUNCATED and two distinct references sharing 191 characters collide on the
# unique index, refusing a legitimate payment; on `mariadb` (`strict => true`, and PRODUCTION is
# MariaDB) the insert RAISES with a SQLSTATE that is not 23000, so `GatewayReference::claimState()`
# classifies it `CLAIM_UNPROTECTED_STORE_FAULT` and FAILS OPEN -- a shopper could switch the durable
# claim off for their own return by sending a long reference. It also proves the application bound
# survives a real column.
#
# ADDED 2026-12-01 BECAUSE THE MERGE REVEALED IT WAS MISSING, and the two halves came from different
# lanes: this harness arrived with the money lane's durable-claim work and
# `MysqlVerificationRosterIsCompleteTest` arrived separately, so neither lane's own gate could see
# it. The roster test named it on the first Unit run after the merge -- which is the roster working,
# not failing. Its sibling two blocks up was already invoked; this one was the gap. A separate
# database name so the two cannot collide when both run.
#
# AND IT WAS REGISTERED TWICE, BY TWO LANES, WITH BYTE-IDENTICAL ARGUMENTS -- removed 2026-12-01 by
# the analytics lane, which found `MysqlVerificationRosterIsCompleteTest::
# test_no_harness_is_invoked_more_than_once` RED on the integrated tree. That test's own message
# predicts this exact cause ("almost always a clean merge of two lanes' identical insertions") and
# says to keep ONE call next to the sibling it belongs with and fold both provenance notes into it,
# which is what this paragraph is. The duplicate is invisible to every other check, because the
# completeness ratchets ask SET MEMBERSHIP and a second identical call satisfies them; and the two
# calls named the SAME throwaway database (`ogr_length_verify`), so a run would have created,
# measured and dropped it twice with the second pass measuring whatever the first left.
#
# THE SECOND LANE'S REASON IS KEPT RATHER THAN DELETED, because it is the better record of WHY the
# entry exists at all: the harness arrived on `wk/stage` in `5f3d61b47`, whose own subject says the
# money lane hit a five-hour account limit mid-task -- the script landed and its roster entry did
# not, so the roster test was red on the dev tip `ecc2e8498` and every lane tripped on it. Both
# lanes then fixed the same red independently. The `OGR_` prefix was read off the script's own
# `getenv()` calls by both, which is why the two insertions are identical. What it measures is its
# own docblock's claim and nothing more: `F9` of the third independent financial review -- what a
# real engine does with an over-length gateway reference, which SQLite cannot show because
# `varchar(191)` is advisory there.
run_one verify-gateway-reference-length-on-mysql \
  "OGR_MYSQL_SOCKET=${SOCK}" "OGR_MYSQL_HOST=${HOST}" "OGR_MYSQL_PORT=${PORT}" \
  "OGR_MYSQL_DATABASE=ogr_length_verify" "OGR_MYSQL_USERNAME=${USER_NAME}" "OGR_MYSQL_PASSWORD=${PASS}"

# F207 / D-29.2's "test concurrency, failure and retry" condition, which an adversarial sweep found
# ARGUED RATHER THAN DRIVEN -- the row read VERIFIED while the script it pointed at contained zero
# occurrences of concurrency, race, lock or a second connection. SQLite cannot answer it:
# lockForUpdate() compiles to nothing and the in-memory database is one connection, so a race is
# unobservable. Also records the transaction-wrapped deadlock as a hazard rather than discarding it.
run_one verify-cart-reconciliation-concurrency-on-mysql \
  "CARTREC_MYSQL_SOCKET=${SOCK}" "CARTREC_MYSQL_HOST=${HOST}" "CARTREC_MYSQL_PORT=${PORT}" \
  "CARTREC_MYSQL_DATABASE=cartrec_verify" "CARTREC_MYSQL_USERNAME=${USER_NAME}" "CARTREC_MYSQL_PASSWORD=${PASS}"

run_one verify-empty-variant-name-wipe-on-mysql \
  "F199_MYSQL_SOCKET=${SOCK}" "F199_MYSQL_HOST=${HOST}" "F199_MYSQL_PORT=${PORT}" \
  "F199_MYSQL_DATABASE=f199_verify" "F199_MYSQL_USERNAME=${USER_NAME}" "F199_MYSQL_PASSWORD=${PASS}"

# F234. The ONE question in this roster that the Feature suite cannot answer at all rather than
# merely answer badly: the plan initiators look their coupon up with `whereRaw('BINARY `code` = ?')`,
# which is MySQL-only. On SQLite that is a SYNTAX ERROR, so the request dies before it reaches the
# coupon block, and a Feature test asserting "no usage was persisted" passes for a reason with
# nothing to do with the defect. Two such tests were written, both passed, and both were deleted
# once driven. 43 files under app/Http/Controllers/ use that form.
run_one verify-plan-coupon-refusal-ordering-on-mysql \
  "F234_MYSQL_SOCKET=${SOCK}" "F234_MYSQL_HOST=${HOST}" "F234_MYSQL_PORT=${PORT}" \
  "F234_MYSQL_DATABASE=f234_verify" "F234_MYSQL_USERNAME=${USER_NAME}" "F234_MYSQL_PASSWORD=${PASS}"

# F229 / D-31. THREE properties here cannot be observed on SQLite at all, which is why the owner's
# instruction asks for real MariaDB concurrency evidence rather than a SQLite claim standing in for
# one: (1) two callbacks racing for one intent -- SQLite :memory: is one connection in one process,
# so there is no second writer to lose; (2) DECIMAL(16,4), which MySQL enforces and SQLite ignores
# by type affinity (449.10 reads back as '449.1' there and '449.1000' here -- the same affinity
# difference that let P01-SEC-13 survive a green suite); (3) the UNIQUE constraint on `reference`.
run_one verify-plan-purchase-intent-on-mysql \
  "F229_MYSQL_SOCKET=${SOCK}" "F229_MYSQL_HOST=${HOST}" "F229_MYSQL_PORT=${PORT}" \
  "F229_MYSQL_DATABASE=f229_verify" "F229_MYSQL_USERNAME=${USER_NAME}" "F229_MYSQL_PASSWORD=${PASS}"

# #204. The plan-payment settlement, driven through the REAL service against a database built by
# the project's own migrations. It exists because the independent financial review found a defect
# here that no SQLite test can see: under REPEATABLE READ the loser of a real race read its own
# transaction snapshot, the intent still looked `pending`, and a lost race was reported AND AUDITED
# as a mismatching AMOUNT -- a false record, and an exit 1. `lockForUpdate()` is what makes that
# re-read current, and on SQLite it compiles to nothing, so the suite passes with the fix and
# without it. The script also caught a defect in the fix for another finding on its first run.
run_one verify-plan-payment-reconciliation-on-mysql \
  "PPR_MYSQL_SOCKET=${SOCK}" "PPR_MYSQL_HOST=${HOST}" "PPR_MYSQL_PORT=${PORT}" \
  "PPR_MYSQL_DATABASE=ppr_verify" "PPR_MYSQL_USERNAME=${USER_NAME}" "PPR_MYSQL_PASSWORD=${PASS}"

# #204. The disabled-application payment boundary. The owner's rule has the word IDEMPOTENT in it,
# and what makes a payment return idempotent is ONE conditional UPDATE from `initiated` -- which
# only means something where two writers can really contend. SQLite :memory: is one connection in
# one process, so the suite can show the claim holds sequentially and cannot show it holds under a
# race. THIS SCRIPT ALSO FOUND A REAL DEFECT AND CHANGED THE CODE: under `utf8mb4_general_ci` -- the
# collation the server actually reports -- the completion claim matched a reference differing only in
# letter case, the P1-INV-18 shape again. `ModulePaymentLedger::isWellFormedReference()` and the
# column's own collation now close it, and the script asserts the engine-independent half.
run_one verify-module-payment-boundary-on-mysql \
  "MPB_MYSQL_SOCKET=${SOCK}" "MPB_MYSQL_HOST=${HOST}" "MPB_MYSQL_PORT=${PORT}" \
  "MPB_MYSQL_DATABASE=mpb_verify" "MPB_MYSQL_USERNAME=${USER_NAME}" "MPB_MYSQL_PASSWORD=${PASS}"

# E13-F. Two concurrent replacement attempts on one order, which the handoff listed as NOT RUN and
# which the Feature suite cannot run: SQLite has no row locks worth the name and one PHP process
# cannot hold two statements in flight. The property under test is narrow and load-bearing --
# `orders.replaced_order_id` is INDEXED and NOT UNIQUE (the migration explains why a real FK and a
# UNIQUE index were both declined), so the database will NOT refuse a duplicate and
# `OrderReplacement`'s in-transaction `exists()` check is the only control. The script asserts the
# non-uniqueness first, because if that index were unique every other check would pass on the
# strength of a constraint production does not have.
run_one verify-order-replacement-concurrency-on-mysql \
  "E13F_MYSQL_SOCKET=${SOCK}" "E13F_MYSQL_HOST=${HOST}" "E13F_MYSQL_PORT=${PORT}" \
  "E13F_MYSQL_DATABASE=e13f_verify" "E13F_MYSQL_USERNAME=${USER_NAME}" "E13F_MYSQL_PASSWORD=${PASS}"

# P5-2 -- the Phase 05 metric layer. Ten money query objects whose tenant predicates, DECIMAL
# precision and GROUP BY shape only mean anything on the production driver. It forces
# ONLY_FULL_GROUP_BY on, which this container's server does NOT enable by default, because testing
# under the stricter mode is the only direction safe to be wrong in. It also drives a genuinely
# NULL `orders.currency_code` row -- the shape `2026_10_12_000102` deliberately left unbackfilled --
# and proves `total()` really throws before the fold, which is the HTTP 500 that P5-3a prevents.
# (The duplicate `run_one verify-metric-layer-on-mysql` that stood here until 2026-11-25 has been
# removed. It ran the same script a second time without `FRESH_MYSQL_DATABASE`, so the two
# invocations differed only in which database they created and dropped; the surviving registration
# further down names `metriclayer_verify` explicitly and is the one kept. Found by the Phase 05
# workstream, which also showed the later block's comment was wrong about this -- see there.)

# P5-3b -- the merchant sales report's month window. THIS ONE IS NOT A CONVENIENCE: ReportController
# calls MONTH() 36 times and YEAR() 9 times inside selectRaw and SQLite has neither, so every
# handler in that file answers HTTP 500 under the Feature suite and CANNOT be covered by it. This
# script is the only executable evidence those surfaces have. It measures the figure a merchant is
# shown for "last month" and keeps negative controls for an out-of-period order and another
# tenant's order, so a widened bound cannot pass it.
run_one verify-report-window-boundary-on-mysql \
  "SESSION_DRIVER=array" \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# P5-3f -- the four "Top 5" charts. Also NOT a convenience: the category and brand queries use
# SUBSTRING_INDEX and the rest of ReportController uses MONTH()/YEAR(), none of which SQLite has,
# so top_product() cannot run under the Feature suite either. The script seeds SEVEN items so a
# correct top five must exclude two, and spells one payment method four ways so a case-sensitive
# grouping shows up as four bars competing for five slots.
run_one verify-top-five-reports-on-mysql \
  "SESSION_DRIVER=array" \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# D8-1 independent review, F1 and F2 -- the consent ledger under concurrency. SQLite compiles lockForUpdate() to
# nothing and :memory: is one connection, so neither race is observable in the suite. This uses several REAL PROCESSES
# on a real server running the REAL ledger, and forces the interleaving with a query listener. Before the fix: log
# `1:granted 2:granted 3:withdrawn` with the projection `granted` (a withdrawal lost in the table the send gate reads), and
# a `1213 Deadlock found` that rolled back a first-ever event. After: both hold; with the deadlock retry removed, S2 fails.
run_one verify-consent-ledger-concurrency-on-mysql \
  "CONSENT_MYSQL_SOCKET=${SOCK}" "CONSENT_MYSQL_HOST=${HOST}" "CONSENT_MYSQL_PORT=${PORT}" \
  "CONSENT_MYSQL_USERNAME=${USER_NAME}" "CONSENT_MYSQL_PASSWORD=${PASS}"

# GAP-222 -- the wallet currency presentation. The one question SQLite cannot answer about it:
# `store_wallets.currency_code` is a VARCHAR, and MySQL's default collation is case-INSENSITIVE and
# PAD SPACE while SQLite's is BINARY. So 'SYP', 'syp' and 'SYP  ' are ONE `GROUP BY` bucket here and
# THREE in the suite -- and the bucket COUNT is what decides whether the tile shows a total or
# refuses one and lists the amounts. MEASURED: one bucket summing 60.00 on this engine. The
# `strtoupper(trim())` in MoneyText::buckets() is what makes the two engines agree, and it runs AFTER
# the engine has grouped. Also covers the DECIMAL(15,2) SUM() coming back as a STRING (a missed cast
# is invisible under SQLite), the zero-bucket flag both callers depend on, and MySQL coercing
# `store_id = '7abc'` to 7 where SQLite matches nothing.
run_one verify-gap222-wallet-currency-on-mysql \
  "GAP222_MYSQL_SOCKET=${SOCK}" "GAP222_MYSQL_HOST=${HOST}" "GAP222_MYSQL_PORT=${PORT}" \
  "GAP222_MYSQL_USERNAME=${USER_NAME}" "GAP222_MYSQL_PASSWORD=${PASS}"

# GAP-257 -- the P4-F124 settled-order guard's TERMINAL STATE, on the engine that ships. The guard
# that stops a late `Paid` crediting a reversed order is a STRICT string comparison against
# `store_order_financials.payment_status`, which is an ENUM in the migration and has no type at all
# on SQLite -- so `CancellationLedgerSemanticsTest`'s own premise case for it is close to vacuous:
# TEXT affinity accepts any string. Three MySQL-only questions, all MEASURED here and all in the
# safe direction on this server: both terminal members round-trip byte-for-byte; an out-of-enum
# write ERRORS under STRICT_TRANS_TABLES rather than storing '' (which the guard would read as
# NON-TERMINAL, disarming it); and 'CANCELLED' is normalised to the declared member while a padded
# ' refunded ' is REFUSED outright -- I assumed it would normalise and MariaDB 1265 corrected that.
# The non-strict arms are written to FAIL rather than pass, so running this on a non-strict server
# produces the finding. It also pins DECIMAL(15,2) on `customer_total`, the column whose value the
# wallet is credited, so the 100.00 figures in the register are not a SQLite artefact.
# WHAT IT DOES NOT SAY: anything about production's own column -- the migrations are not the schema,
# and only `SHOW CREATE TABLE store_order_financials` there closes that. The script prints that
# query for whoever can run it.
run_one verify-settled-order-guard-enum-on-mysql \
  "GAP257_MYSQL_SOCKET=${SOCK}" "GAP257_MYSQL_HOST=${HOST}" "GAP257_MYSQL_PORT=${PORT}" \
  "GAP257_MYSQL_USERNAME=${USER_NAME}" "GAP257_MYSQL_PASSWORD=${PASS}"

# GAP-223(a) -- the last-month window, selecting real rows on an overflow day. Two reasons it cannot
# be a test: the bug needs a particular day (33 in every five years, and Carbon::setTestNow() does
# not move date()/strtotime()), and ReportController's chart handlers use MONTH(/YEAR( in selectRaw,
# which sqlite does not implement, so a Feature test against them answers 500. MEASURED: on
# 31 March 2026 the old `-1 month` bounds select MARCH's 3,000.00 across 2 orders under a card
# labelled "February 2026", while February's 700.00 across 3 orders is absent entirely. The fixed
# bounds select February, carry a day count of 28 that matches the chart axis, keep both ends
# inclusive, and are byte-identical to the old ones on every NON-overflow day -- which is what keeps
# the change bounded. CalendarPeriodTest covers the derivation on all 1,827 days; this covers the rows.
run_one verify-gap223-lastmonth-window-on-mysql \
  "GAP223_MYSQL_SOCKET=${SOCK}" "GAP223_MYSQL_HOST=${HOST}" "GAP223_MYSQL_PORT=${PORT}" \
  "GAP223_MYSQL_USERNAME=${USER_NAME}" "GAP223_MYSQL_PASSWORD=${PASS}"

# ANA-009. The alert's dedup key against the column types it lands in: a string in an
# `unsignedBigInteger` is stored verbatim by SQLite, coerced to 0 by a non-strict MySQL and refused
# with 1366 by a strict one. The script proves the OLD shape fails both ways and the shipped one
# round-trips, which is the only engine that can answer it.
run_one verify-ana009-alert-key-on-mysql \
  "ANA009_MYSQL_SOCKET=${SOCK}" "ANA009_MYSQL_HOST=${HOST}" "ANA009_MYSQL_PORT=${PORT}" \
  "ANA009_MYSQL_USERNAME=${USER_NAME}" "ANA009_MYSQL_PASSWORD=${PASS}"

# P5-2. THE WHOLE METRIC LAYER.
#
# THIS COMMENT USED TO SAY "it was NOT registered here until 2026-11-24 -- so a green run of this
# runner never covered Phase 05's financial evidence at all", AND THAT WAS FALSE: a second
# registration of this same script already stood earlier in this file, so the runner did cover it.
# The duplicate has been removed (see the note above where it was) and this claim corrected, both
# on 2026-11-25. Recorded rather than deleted because a runner that silently ran one script twice
# is the kind of thing a reader needs to be told once. Every metric aggregates with a
# GROUP BY over a currency column written through selectRaw, which ONLY_FULL_GROUP_BY can reject and
# SQLite cannot; and the net-receipts agreement in its §6 is between two DECIMAL(15,2) computations
# that SQLite turns into floats, so on SQLite they agree for the wrong reason. 65 checks.
run_one verify-metric-layer-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=metriclayer_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# P5-R12 / ANA-RED. The loyalty figure ACROSS CURRENCIES, which the script above cannot answer
# because every order in its fixture is USD or NULL -- it has no two-currency case anywhere. The one
# that matters: a merchant whose redemptions span currencies must get two separate buckets and a
# REFUSAL from total(), not 15 USD added to 2000 SYP under one symbol. Also that `usd` and `USD` fold
# into one bucket under the server's collation and not into a false "mixed currency", which PHP's own
# comparison would get wrong. 12 checks.
#
# BOTH SCRIPTS ARE CAUGHT BY CRITERION 1 ONLY, and that was measured rather than assumed: they print
# `  FAIL  <what>` where run_one's criterion 2 greps for `[FAIL]`, so that grep finds nothing in
# their logs. A deliberately broken assertion was driven through one of them -- exit status 1, zero
# `[FAIL]` matches -- so the exit code is the live detector here. The grep was NOT broadened to
# `^\s*FAIL\s`: forty-three existing scripts write to these logs and none of their passing output
# has been read, so a wider pattern could fail a passing script for a word in its prose.
run_one verify-loyalty-redemption-currency-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=loyaltyredemption_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# ANA-005 -- "Payments received" on the sales report. REGISTERED 2026-11-25, and `GAP-171` named its
# absence by name: "57 MySQL harnesses exist, the runner registers 42, the ANA-005 one is among the
# fifteen it does not, and CI runs none." The script itself has existed and passed since the slice
# shipped; nothing but this line was missing, so a green run of this runner never covered it. 22
# checks: the clamp to the ledger's verified coverage, the refusal for a window that ends before the
# records begin, and a second tenant's decoy ledger.
#
# `SESSION_DRIVER=array` IS LOAD-BEARING HERE, and this is why the registration is not a one-word
# change. The script signs a principal in to drive the report handler; `config/session.php` defaults
# to the `database` driver, and in an environment with no `.env` that driver resolves against the
# DEFAULT connection -- still sqlite at the moment `Auth::login()` migrates the session -- so the
# run dies with "Database file at path [database/database.sqlite] does not exist" after two of its
# twenty-two checks. MEASURED both ways on MariaDB 10.11: without the override, 2 checks / 1 failed;
# with it, 22 / 0.
run_one verify-ana005-sales-collection-on-mysql \
  "SESSION_DRIVER=array" \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=ana005_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# P05-02 (1) -- the SAME two chart handlers, for the clause ANA-005's script does not touch: they
# hold EVERY remaining `+= (float)` money accumulation in `ReportController` (32 of them, measured
# by the script itself with comments stripped and bodies brace-matched), and the requirement says
# "no controller computes money inline". A re-point to the metric layer would change the currency
# handling and the caveats and must change no NUMBER, so this records the baseline the re-point has
# to reproduce: each handler's six summary figures against an independent recomputation AND against
# the per-day series in its own response, over all four `chart_data` branches, with `last-month` as
# the control that reads a window holding none of the fixture.
#
# IT ALSO PUTS A NUMBER ON THE INCLUSION QUESTION rather than describing it. On its fixture the
# money figures exceed the ledger's collected figure by 500.00 of 1,100.00 -- an unpaid and a
# cancelled order, which no predicate in these handlers excludes. Which figure a report SHOULD show
# is owner decision D1/D2; the script decides nothing and says so.
#
# `SESSION_DRIVER=array` is load-bearing for the same reason as the script above: these handlers
# write their series into the session for the export to replay.
run_one verify-p0502-inline-chart-money-on-mysql \
  "SESSION_DRIVER=array" \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=p0502_chartmoney_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# GAP-154 / GAP-171 -- the merchant analytics screen's three grouped reads, which `GAP-154` asks for
# as "a MySQL harness for the screen's GROUP BY reads" and `GAP-171` lists among five items with no
# MySQL evidence at all. It forces `ONLY_FULL_GROUP_BY` on, which this container's server does not
# enable by default, because a query that passes under the stricter mode cannot be broken by a
# stricter server.
#
# IT FOUND A LIVE DEFECT ON ITS FIRST RUN, which is the reason to run it rather than to trust the
# suite: `GROUP BY order_source` is case-INSENSITIVE on this engine, so three orders spelled
# `POS`, `pos`, `pos` are ONE group represented by whichever row the engine reached first -- and
# `Order::orderSourceLabel()` is a `match` on lower-case constants, so the whole group was shown to
# the merchant as "POS (not a source this version knows)" with a correct count. SQLite's BINARY
# collation makes that two groups and hides it. 12 checks; with the fold reverted, 2 of them fail.
#
# Like the two scripts above it prints `  FAIL  <what>`, which `run_one`'s `[FAIL]` grep does not
# match, so the EXIT CODE is the live detector -- measured: the reverted fold exits 1.
run_one verify-analytics-breakdowns-on-mysql \
  "SESSION_DRIVER=array" \
  "BREAKDOWN_MYSQL_SOCKET=${SOCK}" "BREAKDOWN_MYSQL_HOST=${HOST}" "BREAKDOWN_MYSQL_PORT=${PORT}" \
  "BREAKDOWN_MYSQL_DATABASE=breakdowns_verify" "BREAKDOWN_MYSQL_USERNAME=${USER_NAME}" "BREAKDOWN_MYSQL_PASSWORD=${PASS}"

# GAP-192 / SAAS-007 -- the PLATFORM's own revenue (what merchants pay Store Syria), which was the
# one financial surface in this repository with no MySQL harness beside it. An independent financial
# review said so; this is that evidence. Its receipts half groups `plan_orders` in the database on
# `payment_status`, `price_currency` and `is_refund`, and all three behave differently on the two
# engines.
#
# IT REFUTED ITS OWN AUTHOR'S FINDING ON THE FIRST RUN, which is the reason to run it rather than to
# reason about it: `plan_orders.price` is declared `$table->float('price')`, so a money figure summed
# off it looked like GAP-217's float-precision basis, and `MetricCaveat::FLOAT_PRECISION` had already
# been attached to the figure. Laravel 11's `float()` emits a MySQL **`double`** -- `2500000.49` at
# SYP scale stores and reads back exactly, while a hand-written `float` column on the same server
# loses the minor units. The caveat came back out. Check [6] carries both halves so the next reader
# does not repeat it.
#
# It also measures, side by side on the same rows in one run, that MySQL folds `Succeeded` and
# `succeeded` into ONE group where SQLite returns TWO -- the claim `planOrderGroups()`'s docblock
# makes in prose and nothing executed.
#
# Like its neighbours it prints `  FAIL  <what>`, which `run_one`'s `[FAIL]` grep does not match, so
# the EXIT CODE is the live detector.
run_one verify-saas-revenue-on-mysql \
  "SESSION_DRIVER=array" \
  "SAASREV_MYSQL_SOCKET=${SOCK}" "SAASREV_MYSQL_HOST=${HOST}" "SAASREV_MYSQL_PORT=${PORT}" \
  "SAASREV_MYSQL_DATABASE=saasrev_verify" "SAASREV_MYSQL_USERNAME=${USER_NAME}" "SAASREV_MYSQL_PASSWORD=${PASS}"

# ITS SIBLING, ON THE OTHER HALF OF THE SAME PRODUCER -- GAP-192 / SAAS-007, added 2026-11-30.
# `verify-saas-revenue-on-mysql` builds `plan_orders` and measures the RECEIPTS query; the query
# that decides WHICH SUBSCRIPTIONS ARE MRR was never run on MySQL at all. Three things about it
# are engine-specific and the suite's SQLite cannot see any of them: it groups by `case`-expression
# SELECT ALIASES (the class docblock claims all three engines accept that and only the OTHER
# query's aliased GROUP BY had been measured); both expiry comparisons are STRING comparisons on a
# VARCHAR, so MySQL's collation and PAD SPACE apply where SQLite's bytewise compare does not; and
# `users.plan_id` comes out of `create_users_table`'s `else` branch as a VARCHAR -- `plans` does not
# exist yet when it runs -- so the producer's left join is VARCHAR-to-BIGINT, which is what
# separates a counted subscription from the `plan_missing` bucket.
#
# It classifies eleven rows, one per limb plus BOTH SIDES of the owner's grace boundary (`J27`, 14
# days), on MySQL and SQLite in one run, and requires the two engines to answer identically. 17
# checks, 0 failures on 10.11.14-MariaDB.
run_one verify-saas-subscription-buckets-on-mysql \
  "SESSION_DRIVER=array" \
  "SAASREV_MYSQL_SOCKET=${SOCK}" "SAASREV_MYSQL_HOST=${HOST}" "SAASREV_MYSQL_PORT=${PORT}" \
  "SAASREV_MYSQL_DATABASE=saasbuckets_verify" "SAASREV_MYSQL_USERNAME=${USER_NAME}" "SAASREV_MYSQL_PASSWORD=${PASS}"

# GAP-150 / `P05-02` -- the store's inventory valuation, moved out of `StoreFinanceController::index()`
# into the metric layer. Its precision disclosure is a CLAIM ABOUT COLUMN TYPES, and those differ by
# engine: `products.cost_price` is `decimal(15,2)` (exact, no caveat) while `products.price`,
# `sale_price` and `product_variants.price` are all `double` (caveat). The tables here are built from
# the MEASURED production types rather than from the migration text -- which matters because
# Laravel's `float()` emits a MySQL `double`, and reading the migration instead of the server
# attached a precision caveat elsewhere in this repository that had to be withdrawn the same day.
#
# It also drives the two cases most likely to diverge by engine: the operator's TWO-STORE scope with
# a variant row of store B hanging off store A's product, which must be excluded; and cost 0.10
# against retail 0.30, where the profit must be 0.20 and not 0.19999999999999998.
run_one verify-store-inventory-valuation-on-mysql \
  "SESSION_DRIVER=array" \
  "INVMETRIC_MYSQL_SOCKET=${SOCK}" "INVMETRIC_MYSQL_HOST=${HOST}" "INVMETRIC_MYSQL_PORT=${PORT}" \
  "INVMETRIC_MYSQL_DATABASE=inv_metric_verify" "INVMETRIC_MYSQL_USERNAME=${USER_NAME}" "INVMETRIC_MYSQL_PASSWORD=${PASS}"

# ===========================================================================================
# THE FOURTEEN THAT WERE OFF THIS ROSTER UNTIL 2026-11-26, and the two that still are.
#
# Measured: 64 `*-on-mysql.php` scripts exist under this directory and this roster invoked 52.
# The twelve-plus-two difference was not a decision -- every one of them was written, committed
# and then never run by the only thing that runs them. The roster reported
# "every MySQL verification script reported all assertions held", which was true of the roster
# and false of the directory. The completeness check at the bottom of this file now makes that
# divergence fail instead of read as success.
#
# Most of these take CLI FLAGS rather than environment variables, which is why they could not
# simply be appended before `run_one` learned to pass script arguments after `--`.
#
# ONE OF THEM WAS ALSO MEASURING THE WRONG MIGRATION. verify-theme-order-theme-id-migration
# rolled back with `migrate:rollback --step=1`, i.e. "the most recent migration" -- correct only
# while 2026_11_15_000100 WAS the most recent. Ten migrations have landed since, so it reverted
# `add_acknowledgement_to_plan_purchase_intents_table` instead and reported 3 FAILs that read as
# "this migration's down() leaves its column behind". It does not: by path, 20 checks, 0 failed,
# 0 inconclusive on 10.11.14-MariaDB.
if [ -n "${SOCK}" ]; then
  CLI_CONN=(--socket="${SOCK}" --user="${USER_NAME}" --pass="${PASS}")
else
  CLI_CONN=(--host="${HOST}" --port="${PORT}" --user="${USER_NAME}" --pass="${PASS}")
fi

# GAP-295 -- verify-theme-publish-concurrency-on-mysql WAS THE ONE FLAKY SCRIPT ON THIS ROSTER,
# and the finding was not a failing assertion but a VARYING one: the same tree and server reported
# "20 checks, 0 failed" and then "18 checks, 1 failed". MEASURED ROOT CAUSE: its racing child had to
# boot a Laravel application before parking, and the parent released the barrier after a FIXED
# usleep(400000). Boot-to-barrier measures 363-476ms on an IDLE machine -- 6 of 10 samples already
# over the 400ms budget -- and 1997-6592ms under the load of a roster run, 5x to 16x over. So under
# the very conditions this roster creates the child found `.go` already present, never parked, and
# the two publishes ran at whatever offset the scheduler produced. The dangerous outcome was the
# PASS: a late child is usually refused cleanly, so the assertions held while measuring something
# that was not a race.
#
# Now a two-phase handshake (the child writes `.racer-ready` BEFORE waiting; the parent blocks on
# it), an assertion that the child really was parked, every check unconditional, and the check COUNT
# declared and asserted so an aborted section is a named shortfall instead of a quieter pass.
# verify-ord008-migration-on-mysql joins this group on 2026-11-30 because it takes the SAME CLI
# flags (--socket/--host/--port/--user/--pass) and no environment at all. It answers the owner's
# five conditions for promoting 2026_11_29_000100_create_order_fulfilment_stages_table into the
# normal development and test sequence -- fresh installation, upgrade compatibility, rollback
# safety, existing order integrity, backward API compatibility -- and carries its own NEGATIVE
# CONTROL, which is why it belongs on a roster rather than in a report: it shows the PRE-PROMOTION
# revision of the same file accepting four corrupted tables and recording itself as Ran, so a
# future change that quietly removed the guard would make the control fail instead of the evidence
# silently becoming a tautology. It was run by hand first (53 checks, 0 failed on 10.11.14-MariaDB)
# and then wired here. PRODUCTION MIGRATION EXECUTION IS NOT AUTHORISED and the script performs
# none; every database it touches it created, and its names must contain 'verify'.
# FOUR LABELS LEFT THIS LIST ON 2026-12-04 BECAUSE THEY NEVER READ A CLI FLAG, AND THE SOCKET HID
# IT FOR AS LONG AS THE ROSTER HAD ONE.
#
# `verify-theme-cache-flush-after-commit`, `verify-pos-sale-claim-concurrency`,
# `verify-store-wallet-provisioning` and `verify-dashboard-top-sales-scope` read
# `FRESH_MYSQL_*` / `OGR_MYSQL_*` ENVIRONMENT variables and parse no `--host`, `--user` or `--pass`
# at all -- measured, 0 CLI-flag references each. Invoked here, every flag was discarded and each
# fell back to its own defaults: `root` with an EMPTY password. On a developer machine that is
# exactly what unix-socket authentication accepts, so all four PASSED and nothing said otherwise.
# Over TCP the same fallback is refused -- `Access denied for user 'root'@'localhost'` -- which is
# how it finally surfaced, on the first run against a server reached by host rather than by socket.
#
# This is GAP-1407's shape again: a harness whose caller passes arguments it does not read measures
# whatever its defaults happen to reach, and a PASS is the dangerous outcome. They now get the
# convention they actually read, below the loop.
for label in \
  verify-gate-f-migrations-on-mysql \
  verify-ord008-migration-on-mysql \
  verify-interrupted-theme-migration-on-mysql \
  verify-theme-order-theme-id-migration-on-mysql \
  verify-theme-publish-concurrency-on-mysql \
  verify-theme-version-concurrency-on-mysql \
  verify-theme-version-integrity-on-mysql \
  verify-inv002-stock-holds-on-mysql \
  verify-inv003-stock-corrections-on-mysql \
  verify-stock-hold-release-idempotence-on-mysql
do
  run_one "${label}" "SESSION_DRIVER=array" -- "${CLI_CONN[@]}"
done

# `verify-inv002-stock-holds-on-mysql` (added 2026-12-06 with `INV-002`) is in the loop above
# because it parses the same `--socket=`/`--user=`/`--pass=` flags. What it measures that no other
# harness does: TWO HOLDERS RACING THE LAST UNIT of a reservation ledger, with a real child process
# on its own connection. The suite cannot: `lockForUpdate()` compiles to NOTHING on SQLite and each
# `:memory:` connection is a separate database, so a race test there passes identically against an
# implementation with the lock removed. Its §G1 drives the unguarded read-then-write on the same
# engine and REQUIRES it to oversell, so a pass in §G2 cannot be the instrument being blind, and its
# §G3 is a positive control -- with two units both holders must succeed, or a too-tight version that
# refused every second holder would pass. It also re-measures `ProductStockHoldSchema::MEASURED`
# byte for byte and proves the migration's guard is not vacuous by dropping the unique key.

# `verify-stock-hold-release-idempotence-on-mysql` (added 2026-12-06 with `INV-002`'s WRITE door) is
# in the same loop for the same reason -- it parses the same `--socket=`/`--user=`/`--pass=` flags.
# What it measures that no other harness does: **ENDING a hold is idempotent under concurrency, and
# it is the first harness here whose subject takes NO LOCK AND NO TRANSACTION on purpose.** The
# decision is carried by one conditional `UPDATE ... WHERE released_at IS NULL`, so `affected rows`
# is the answer to "did THIS request end it". A reader meeting the absent lock will want to add one,
# and this script is what says why that would be a regression: it keeps the two broken shapes as
# PERMANENT CONTROLS -- a plain read deciding an unconditional write, and the coupon shape where a
# `FOR UPDATE` sits BELOW the plain read that already pinned the REPEATABLE READ snapshot.
#
# TWO THINGS IT CORRECTED IN ITSELF, both worth knowing before reading its numbers. It first
# asserted that the LOCKED control duplicates at least as much as the unlocked one, because the
# coupon cap measured exactly that (8 of a cap of 1, against 5) -- and the check FAILED twice
# against correct code, because here the decision rests on one row being NULL, which every stale
# reader sees alike, so which broken shape is numerically worse is luck. And it asserted brokenness
# from a SINGLE race, where a genuinely unsafe shape answered correctly on one run in five. Each
# shape is now raced five times with the two kinds of claim measured differently: CORRECTNESS
# UNIVERSALLY (the shipped shape must answer 1 on every attempt) and BROKENNESS EXISTENTIALLY (a
# control need duplicate once). It also MEASURES rather than repeats the "re-ordering the lock is
# not the correction" rule: `FOR UPDATE` before any plain read was sound on all attempts here, which
# narrows that rule to "not the correction when the caller already read first" -- true of the real
# coupon caller, and still not worth adopting for three statements and a transaction where one
# conditional UPDATE suffices.
#
# `verify-inv003-stock-corrections-on-mysql` (added 2026-12-06 with `INV-003`) is in the same loop
# for the same reason -- it parses the same flags. What it measures that no other harness does:
# **THE ABSOLUTE-CORRECTION RECORD'S NOTE COLUMN IS UTF-8 AND THE SUITE CANNOT SEE IT.** SQLite has
# no character set and no column length, so a note truncated by BYTES -- which cuts an Arabic letter
# in half -- stores cleanly there. On a real engine it does not, and WHICH FAILURE YOU GET DEPENDS
# ON ONE CONFIG FLAG: with strict mode `utf8mb4` refuses the whole insert and
# `StockCorrections::record()` swallows the refusal by design (it must never fail the product save
# it describes), so the merchant's history silently misses the edit; with this repository's own
# `'strict' => false` connection the insert is ACCEPTED and the note stored MANGLED -- 191 bytes,
# 96 characters, 95 of the merchant's 191 letters gone and nothing said. Its §F keeps the
# byte-truncating shape as a PERMANENT CONTROL, asserts the invariant that holds either way and
# PRINTS which outcome the connection gave -- the first draft required the refusal and FAILED
# against correct behaviour on the connection the product actually uses. It also measures what SQLite's type
# affinity hides (both quantity columns are SIGNED, because `products.product_stock` can go
# negative), re-measures `StockCorrectionSchema::MEASURED` byte for byte, proves the migration's
# guard is not vacuous by dropping `quantity_before`, and asks `information_schema` -- not the
# application -- whether any column exists that a future reader could `SUM()` into a balance.
#
# BOTH `INV-00x` HARNESSES HAD FOUR VACUOUS CHECKS BETWEEN THEM UNTIL THAT DAY, and the roster could
# not have seen it: `MeasuredTableGuard::differences()` was called with the measured DDL where the
# TABLE NAME goes, so `hasTable()` answered false, the guard returned "nothing to compare", and
# `[] === []` passed. Fixed in `INV-002`'s file, and both now assert that the guard's own note does
# NOT say the table was absent. A roster counts runs; only reading says whether a run measured.

# THE FOUR THAT TAKE ENVIRONMENT VARIABLES. `SESSION_DRIVER=array` is kept from their previous
# invocation; the database names are each harness's own default, written out so the roster says
# which database it creates rather than leaving it to a default a reader cannot see.
run_one verify-theme-cache-flush-after-commit-on-mysql "SESSION_DRIVER=array" \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=themecache_verify" \
  "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

run_one verify-pos-sale-claim-concurrency-on-mysql "SESSION_DRIVER=array" \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=pos_claim_verify" \
  "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

run_one verify-store-wallet-provisioning-on-mysql "SESSION_DRIVER=array" \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=store_wallet_verify" \
  "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

run_one verify-dashboard-top-sales-scope-on-mysql "SESSION_DRIVER=array" \
  "OGR_MYSQL_SOCKET=${SOCK}" "OGR_MYSQL_HOST=${HOST}" "OGR_MYSQL_PORT=${PORT}" \
  "OGR_MYSQL_DATABASE=ogr_verify" \
  "OGR_MYSQL_USERNAME=${USER_NAME}" "OGR_MYSQL_PASSWORD=${PASS}"

# Its own CEU_* convention, and it DOES speak unix socket.
run_one verify-customer-email-uniqueness-on-mysql \
  "CEU_MYSQL_SOCKET=${SOCK}" "CEU_MYSQL_HOST=${HOST}" "CEU_MYSQL_PORT=${PORT}" \
  "CEU_MYSQL_USERNAME=${USER_NAME}" "CEU_MYSQL_PASSWORD=${PASS}"

# THESE TWO ARE TCP-ONLY AND WILL REPORT **SKIPPED**, NOT PASSED, AGAINST A DEFAULT MariaDB.
# Neither accepts a socket, and MariaDB's root authenticates through `unix_socket`, which PDO
# cannot use over TCP -- verify-dashboard-rankings' own docblock says so and asks for a dedicated
# account. To make them measure something, create one on the throwaway server and point them at it:
#
#   mysql -u root -e "CREATE USER 'ssprobe'@'127.0.0.1' IDENTIFIED BY 'ssprobe'; \
#                     GRANT ALL PRIVILEGES ON *.* TO 'ssprobe'@'127.0.0.1'; FLUSH PRIVILEGES;"
#   SS_PROBE_USER=ssprobe SS_PROBE_PASS=ssprobe MYSQL_USER_NAME=ssprobe MYSQL_PASS=ssprobe \
#     tests/Support/Security/bin/run-mysql-verifications.sh
#
# Verified that way on 10.11.14-MariaDB: rankings 13 checks 0 failed; reserved-role-name all
# checks passed. Left as a documented SKIP by default rather than creating an account as a side
# effect of running the suite.
#
# CORRECTED 2026-12-04 (`GAP-1407`). "Neither accepts a socket" WAS true and is not any more:
# verify-dashboard-rankings reads `SS_PROBE_SOCKET` (or `DB_SOCKET`) and defaults the account to
# root with an empty password when one is given -- its own header says "with SS_PROBE_SOCKET it
# measures". The HARNESS was repaired and this call site was not, so the runner kept forcing a TCP
# `ssprobe` account that nothing creates and the harness printed PRECONDITION NOT MET against a
# running server. A repaired instrument whose only caller still passes the broken arguments
# measures exactly as much as a broken one.
ss_probe_envs=( "SS_PROBE_SOCKET=${SOCK}" )
if [[ -n "${SS_PROBE_USER:-}" ]]; then ss_probe_envs+=( "SS_PROBE_USER=${SS_PROBE_USER}" ); fi
if [[ -n "${SS_PROBE_PASS:-}" ]]; then ss_probe_envs+=( "SS_PROBE_PASS=${SS_PROBE_PASS}" ); fi
run_one verify-dashboard-rankings-on-mysql "${ss_probe_envs[@]}"

# NOTE: verify-reserved-role-name-collation-on-mysql is NOT added here -- it was already on the
# roster further up, and adding it again ran it twice and listed it twice in the summary. Its
# collation fix (it asked for MySQL 8's `utf8mb4_0900_ai_ci`, which MariaDB does not implement,
# instead of the `utf8mb4_unicode_ci` this application actually configures) is in the script.
# To make it MEASURE rather than skip on MariaDB, give the run the probe account described above.

# ===========================================================================================
# GAP-121 / P04-EV-01 -- the four money paths. The row: "Coupon allocation, tax banding, refund
# totals and the new transaction boundary have no MySQL verification; production is MySQL with
# CACHE_STORE=database." These four close that, one script per path. Each states in its own header
# what about its path is GENUINELY engine-specific and what is not, because padding a harness with
# properties that do not depend on the engine is how a directory of evidence stops being evidence.
#
# Two of them MEASURE AND DO NOT FIX, deliberately. The tax band is an open owner decision -- the
# double-applied band charges 267.00 where 245.00 is correct, pinned by
# Gap143ShippingTaxOrderTotalsTest so a fix cannot pass unnoticed -- and CLAUDE.md §2 reserves
# "material changes to prices/payments" to the owner. verify-tax-band-totals also REPORTS a second,
# separate finding it did not fix: tax_methods.priority is a VARCHAR, so the server's ORDER BY is
# lexicographic and "10" precedes "9". verify-refund-total-coercion likewise reports that a NULL
# orders.final_price gives a ZERO refund ceiling.
run_one verify-coupon-allocation-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=coupon_allocation_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

run_one verify-tax-band-totals-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=tax_band_totals_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

run_one verify-refund-total-coercion-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=refund_total_coercion_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# Two NAMED CONNECTIONS, so there is a real second server session to observe the boundary from --
# the thing phpunit.xml's SQLite :memory: cannot provide at all, and the reason the suite's own
# OrderWriteTransactionTest docblock calls its assertions structural.
run_one verify-order-write-transaction-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=order_write_transaction_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# GAP-294 -- WHAT A NULL `orders.final_price` MEANS. A null gives a ZERO refund ceiling, so every
# refund on that order is refused 422 (measured by verify-refund-total-coercion). This script
# MEASURES AND RECOMMENDS; it applies no migration, because the proposed `NOT NULL DEFAULT 0` is not
# schema-only -- it REWRITES existing NULLs to 0, irreversibly, and a NULL total ("unknown") is a
# different claim from a 0.00 total ("nothing to pay"). It also establishes that the state is NOT
# reachable through the application: no first-party line assigns a null to the attribute, and the
# one function every order write passes its total through cannot return null. The deciding figure --
# how many production rows carry a NULL -- is NOT measurable in this tree (incident #120 forbids a
# dump here), so the script prints the query for an operator instead.
run_one verify-null-final-price-ceiling-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=null_final_price_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# ===========================================================================
# THE FIVE THIS ROSTER NEVER INVOKED -- added 2026-11-29, and its own closing
# ratchet is what found them: "A script nobody runs is not evidence."
#
# All five were run by hand first and all five PASS on MariaDB 10.11.14, so
# none is being wired blind: product-name-fold 16 checks, warehouse-allocation
# 18, plan-order-id-uniqueness 5, support-access-grants 31, ops-measurements 24
# -- 94 checks, 0 failures.
#
# EACH NEEDED SOMETHING DIFFERENT, WHICH IS PRESUMABLY WHY THEY WERE LEFT OFF:
# three use their own env prefix, and ops-measurements reads NO environment at
# all and takes `--socket=`/`--user=`/`--pass=` flags -- which is exactly the
# case run_one's `--` separator exists for.
# ===========================================================================

run_one verify-product-name-fold-on-mysql \
  "FOLD_MYSQL_SOCKET=${SOCK}" "FOLD_MYSQL_HOST=${HOST}" "FOLD_MYSQL_PORT=${PORT}" \
  "FOLD_MYSQL_DATABASE=product_name_fold_verify" "FOLD_MYSQL_USERNAME=${USER_NAME}" "FOLD_MYSQL_PASSWORD=${PASS}"

run_one verify-warehouse-allocation-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=warehouse_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

run_one verify-plan-order-id-uniqueness-on-mysql \
  "PLANID_MYSQL_SOCKET=${SOCK}" "PLANID_MYSQL_HOST=${HOST}" "PLANID_MYSQL_PORT=${PORT}" \
  "PLANID_MYSQL_DATABASE=planid_verify" "PLANID_MYSQL_USERNAME=${USER_NAME}" "PLANID_MYSQL_PASSWORD=${PASS}"

run_one verify-support-access-grants-on-mysql \
  "SUPPORTACCESS_MYSQL_SOCKET=${SOCK}" "SUPPORTACCESS_MYSQL_HOST=${HOST}" "SUPPORTACCESS_MYSQL_PORT=${PORT}" \
  "SUPPORTACCESS_MYSQL_DATABASE=support_access_verify" "SUPPORTACCESS_MYSQL_USERNAME=${USER_NAME}" "SUPPORTACCESS_MYSQL_PASSWORD=${PASS}"

# NO ENVIRONMENT AT ALL -- flags only, after the `--`.
run_one verify-ops-measurements-on-mysql \
  -- "--socket=${SOCK}" "--host=${HOST}" "--port=${PORT}" "--user=${USER_NAME}" "--pass=${PASS}"
# J39 / RET-005 -- THE REFUND ENTITLEMENT CEILING. The owner's ruling of 2026-11-29 ("goods plus
# shipping") caps a refund at the returned lines' own `refunded_value` counters plus
# `orders.delivery_price` when the whole order comes back. Every input comes OUT OF A COLUMN, and
# three of those columns behave differently here than under SQLite: `delivery_price` is a
# `float()`, i.e. a MySQL DOUBLE (§C sums a JSON-decoded goods figure with it and requires exact
# cents, 2500000.49 + 0.07 included); `strict => false` coerces a non-numeric string into it where
# SQLite stores the text (§E); and `orders.product_json` is `text()`, 65,535 bytes, which this
# engine TRUNCATES silently -- so past roughly 792 lines the json stops decoding and the ceiling
# reverts to the ORDER TOTAL (§F). That last one is the finding, and it is REPORTED: the fallback is
# the deliberate null-permissive branch, and narrowing it would make every legacy refund unpayable.
run_one verify-refund-entitlement-cap-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=refund_entitlement_cap_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# GAP-1112 / GAP-1009 -- THE PER-STORE REFUND SETTING, AND THE RECONCILIATION STATEMENT RECORDED FOR
# THE OWNER. `order_refund_settings` was written per (store_id, user_id, name) and read per
# (store_id, name) at MAX(id), so two staff of one store produced two rows per name and whoever
# saved the tab FIRST owned the store's policy -- including `require_inspection`, which withholds
# inventory. The writer is fixed; the rows it already left behind are NOT deleted by any migration,
# because that is a destructive operation on live data and the owner's.
#
# THREE OF THIS SCRIPT'S FOUR QUESTIONS CANNOT BE ASKED ON SQLITE: which row an UNORDERED read
# returns (GAP-1102 recorded that as "engine-dependent" from a SQLite measurement), whether the
# owner's multi-table `DELETE ... JOIN` is correct (SQLite has no such statement), and whether it
# changes any reader's answer. It also keeps the BROKEN variant as a permanent control -- the same
# discipline as verify-coupon-redemption-cap-on-mysql -- because dropping the statement's NULL arm
# leaves every store-less duplicate behind while reporting success.
run_one verify-per-store-refund-setting-on-mysql \
  "GAP1112_MYSQL_SOCKET=${SOCK}" "GAP1112_MYSQL_HOST=${HOST}" "GAP1112_MYSQL_PORT=${PORT}" \
  "GAP1112_MYSQL_DATABASE=gap1112_per_store_refund_verify" "GAP1112_MYSQL_USERNAME=${USER_NAME}" "GAP1112_MYSQL_PASSWORD=${PASS}"

# J20 / GAP-257 -- THE SETTLED-ORDER CREDIT RULE AND ITS FIGURE. The owner's ruling of 2026-11-29
# ("terminal for credit, pay what it is now worth") refuses a wallet credit for a cancelled or
# returned order and changes WHICH COLUMN TYPE the credit comes from: `customer_total` is
# `decimal(15,2)` and `orders.final_price` is a `float()`, i.e. a DOUBLE -- so a figure that could
# never carry a sub-cent now can, while `paid_amount`, `available_balance` and the ledger's `amount`
# are all `decimal(15,2)`. §D drives a 60.005 credit through all three and requires them to AGREE,
# which is what decided that no rounding is needed at the source; SQLite stores 60.005 verbatim in
# every one of them and cannot ask the question. §C measures the `cascadeOnDelete()` that refuted a
# Feature test's first premise -- a financial row cannot outlive its order -- and §E measures
# `strict => false` coercing '90abc' into `return_price`, which decides whether the widened
# predicate reads it as a return.
run_one verify-settled-order-credit-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=settled_order_credit_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# J57 -- THE COD COLLECTION EVENT'S TWO ENGINE-ONLY BOUNDS. `collected_at` is a `timestamp`
# (1970..2038) and `evidence` is a `text` (65,535 BYTES), and the service's checks bounded the
# FORMAT of the first and the CHARACTER count of the second. Both gaps are invisible to the suite:
# SQLite stores `1900-01-01` in a timestamp column and 80,000 bytes in a text one without
# complaint. This measures what production's `strict => false` connection really does with each
# (coercion to a zero date; silent truncation), measures the SAME inserts raising 1292 on a strict
# connection so the difference is attributable to the setting, and then measures that the new rule
# refuses both ends while still accepting every representable value -- the inert direction, which
# would look exactly like the gate working. The table is built by the GATE F draft's own up() inside
# a throwaway database, so nothing is promoted.
run_one verify-cod-collected-at-range-on-mysql \
  "CODAT_MYSQL_SOCKET=${SOCK}" "CODAT_MYSQL_HOST=${HOST}" "CODAT_MYSQL_PORT=${PORT}" \
  "CODAT_MYSQL_DATABASE=codat_verify" "CODAT_MYSQL_USERNAME=${USER_NAME}" "CODAT_MYSQL_PASSWORD=${PASS}"

# P04-COD-01 -- THE COD COLLECTION-EVENT MIGRATION ITSELF, ADDED 2026-12-04 IN THE COMMIT THAT
# PROMOTED IT. The owner authorised *"development and test preparation of the COD collection-evidence
# table and surface ... No production execution is authorized"*, so this is the test preparation: it
# runs the migration's own up() inside a throwaway database and measures five properties the suite
# cannot see on SQLite.
#
# WHY EACH ONE NEEDS A REAL ENGINE, briefly, because a roster entry that does not say this invites
# somebody to "simplify" it into a Feature test:
#
#   * the live `SHOW CREATE TABLE` must be BYTE-IDENTICAL to `CodCollectionEventSchema::MEASURED`.
#     That constant is the authority the migration's own guard compares against, so if it were a
#     transcription of the migration rather than a measurement of a server, every other check would
#     be comparing the migration with itself.
#   * `collected_at` must carry no `ON UPDATE`. It is the first `timestamp NOT NULL` column with no
#     explicit default, and a server with `explicit_defaults_for_timestamp` OFF promotes exactly
#     that column to `DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP` -- so any later UPDATE
#     of the row would rewrite the time the cash changed hands, in the one field reconciliation keys
#     on, with no error anywhere. The script then INTRODUCES that clause and requires the guard to
#     catch it, so the agreement above cannot be vacuous.
#   * the unique key on `order_id` must refuse a second event AT THE ENGINE, on the non-strict
#     connection too -- *"prevent replay, duplicate collection"* -- and must be on `order_id` ALONE,
#     because a key on `(store_id, order_id)` would admit a second store's event against the same
#     order and both readers key on the pair.
#   * `down()` must leave the table and its rows. Dropping it would destroy cash-collection evidence
#     AND re-close the settlement gate in one statement.
#   * section [8] IS THE ONE THAT CORRECTED ITS OWN AUTHOR. It was written expecting production's
#     `strict => false` connection to coerce a NULL into the NOT NULL attribution columns; measured,
#     a SINGLE-row insert naming NULL is REFUSED (1048) while OMITTING the columns, a MULTI-row
#     insert and `INSERT ... SELECT` are all accepted and coerced. The three that get through are
#     the bulk shapes -- what a COD-statement importer would write -- which is why the service-level
#     recorder rule is the load-bearing control and not the column.
#
# RUN BY HAND FIRST, not wired blind: 41 checks, 0 failed on 10.11.14-MariaDB.
run_one verify-cod-collection-events-migration-on-mysql \
  "CODEV_MYSQL_SOCKET=${SOCK}" "CODEV_MYSQL_HOST=${HOST}" "CODEV_MYSQL_PORT=${PORT}" \
  "CODEV_MYSQL_DATABASE=codev_verify" "CODEV_MYSQL_USERNAME=${USER_NAME}" "CODEV_MYSQL_PASSWORD=${PASS}"

# GAP-367 -- THE SESSIONS TABLE THE SHIPPED DEFAULTS ALREADY POINTED AT, ADDED 2026-12-17. Sibling of
# the COD script above and the same argument for being a script, plus one of its own: three of its six
# sections are INVISIBLE to the suite because SQLite has type affinity, so `MeasuredTableGuard`
# compares no types there -- and the whole hazard this table carries is a TYPE. A `text` rather than
# `longtext` `payload` truncates a session at 64 KiB with no exception raised on the non-strict
# connection `config/database.php` ships, so the person is signed out at an unpredictable moment with
# nothing in any log naming a column. This script DRIVES that (65,535 of 70,000 bytes back, no
# throw) rather than asserting it in a docblock, refuses both likely hand-made shapes by name, and
# round-trips a real session through Laravel's own `DatabaseSessionHandler` on the engine.
#
# It changes no default and reads no deployment configuration: which driver the live site runs is the
# operator's question and stays open in `GAP-367`.
run_one verify-gap367-sessions-table-on-mysql \
  "SESSTBL_MYSQL_SOCKET=${SOCK}" "SESSTBL_MYSQL_HOST=${HOST}" "SESSTBL_MYSQL_PORT=${PORT}" \
  "SESSTBL_MYSQL_DATABASE=sesstbl_verify" "SESSTBL_MYSQL_USERNAME=${USER_NAME}" "SESSTBL_MYSQL_PASSWORD=${PASS}"

# J330 -- THE EXCHANGE-DIFFERENCE PAYMENT-REQUEST TABLE, ADDED 2026-12-05. SIBLING OF THE COD
# SCRIPT ABOVE, AND THE SAME ARGUMENT FOR BEING A SCRIPT: the suite never runs this migration
# against a server whose table already exists, and SQLite cannot observe a type at all.
#
# Four of its claims are the reason it is not a Feature test:
#
#   * the live `SHOW CREATE TABLE` must be BYTE-IDENTICAL to `ExchangePaymentRequestSchema::
#     MEASURED`. THAT CONSTANT DID NOT EXIST WHEN THE GUARD WAS FIRST WRITTEN: the guard shipped
#     comparing column names only, on the belief that the container had no MySQL server. It had one,
#     running on this socket the whole time -- the premise CLAUDE.md records as having been "wrong in
#     both directions". This script is how the measurement was taken, and it is what keeps the
#     constant a measurement rather than a transcription of the migration.
#   * NO timestamp may carry an `ON UPDATE`. A request row is UPDATED three times over its life
#     (asked, accepted, settled), so a promoted `requested_at` would be rewritten by the acceptance
#     and the record of WHEN the customer was asked to pay would be gone, with no error anywhere.
#     All six are `->nullable()` for exactly that reason -- the defence `cod_collection_events.
#     collected_at` could not use. The server here has `explicit_defaults_for_timestamp` ON, so
#     agreement alone would be weak evidence: section [3] INTRODUCES the promotion with an ALTER and
#     requires the guard to catch it AND name the column, and drops a unique key to the same end.
#   * both UNIQUE keys must refuse AT THE ENGINE, on the non-strict production connection:
#     `blocking_exchange_id` so one exchange difference cannot be collected twice (driven in all
#     three directions -- a second live request refused, a DECLINED one releasing the exchange
#     because NULLs are distinct, and the re-quote then blocking a third), and `provider_reference`
#     PLATFORM-WIDE so store B cannot present store A's capture as payment for B's own exchange.
#     A key on `(store_id, provider_reference)` would have ADMITTED that row -- the same reasoning
#     the COD script records for its key on `order_id` alone -- with a positive control proving the
#     refusal is about the shared reference and not about the store.
#   * `down()` must leave the table and its rows, and section [9] must find the rail INERT with the
#     table absent while `replacementMayBeReleased()` still answers YES. Production execution of
#     this migration is NOT authorised, so that is the state every live environment is in, and a
#     fail-closed answer there would hold every exchange replacement on the platform -- the GAP-1409
#     shape, a lockout introduced by a feature nobody turned on.
#
# RUN BY HAND FIRST, not wired blind: 42 checks, 0 failed on 10.11.14-MariaDB.
run_one verify-exchange-payment-requests-migration-on-mysql \
  "EPRV_MYSQL_SOCKET=${SOCK}" "EPRV_MYSQL_HOST=${HOST}" "EPRV_MYSQL_PORT=${PORT}" \
  "EPRV_MYSQL_DATABASE=eprv_verify" "EPRV_MYSQL_USERNAME=${USER_NAME}" "EPRV_MYSQL_PASSWORD=${PASS}"

# J17 -- ADDED 2026-11-30 BY THE ORD-008 WORKSTREAM, AND IT IS NOT ORD-008's SCRIPT. The closing
# ratchet below reported it as the ONLY unaccounted script on the branch, which made the runner exit
# 1 and would have made every other result on it ambiguous. Measured against this branch's own base
# commit: `verify-j17-sale-price-base-on-mysql.php` arrived with `e92d864b5` and the roster was never
# updated, so the gap is PRE-EXISTING and nothing to do with ORD-008. It went unnoticed because the
# four blocking CI gates are Unit, Contract, Feature and the known-outcome gate -- THIS RUNNER IS
# NOT ONE OF THEM, so "all four gates pass on the integrated tree" is true and silent about it.
#
# RUN BY HAND FIRST, not wired blind: 25 checks, 0 failed on 10.11.14-MariaDB ("J17's guard holds on
# this engine"). It reads the `FRESH_MYSQL_*` convention its neighbours use and takes no flags.
run_one verify-j17-sale-price-base-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=j17_sale_price_base_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# P05-19 -- THE STORE-ANALYTICS SCREEN'S SIX VISIT READS, ADDED 2026-11-30.
#
# WHY IT IS A SCRIPT AND NOT A TEST, and it is not the usual reason. `/themean-alytic` is the OTHER
# member of `KnownUnrenderableRoutesTest`'s "ENVIRONMENT, NOT DEFECTS" pair: its page-URL filter ends
# in an `orWhere` on the `regexp` OPERATOR, which SQLite does not implement. That statement is the
# FIRST of the handler's six reads, so under the suite it throws before the device, browser and
# platform reads ever run -- `ThemeAnalyticVisitPredicateTest` reaches the first read's bindings
# (via `DB::beforeExecuting`, which fires before the refusal) and the chart's two by a direct call,
# and the three it cannot reach are measured here with the screen actually rendering.
#
# WHAT IT MEASURED. Pre-repair, on 10.11.14-MariaDB: 31 checks, 10 failed -- `4 of 34` statements
# compiled to `store_id IS NULL` (exactly the four reads in `index()`), the merchant's own four
# dimensions were ABSENT from their page and the platform's four UNATTRIBUTED ones were present.
# Post-repair: 31 checks, 0 failed. `shetabit_visits.store_id` is nullable and the application
# writes null rows (`AppServiceProvider`'s `Visit::creating` hook -> `SanitisedVisitor`), which is
# why the empty-column predicate selected rows rather than none.
#
# IT SETS TWO THINGS FOR ITSELF, both recorded in its own docblock because each one first arrived as
# a run that reported "all absences green" for a screen it had never rendered: `SESSION_DRIVER=array`
# (the ANA-005 reason) and a RANDOM per-run `APP_KEY` -- it drives the real route through the HTTP
# kernel, so the cookie and session middleware need an encrypter and a container with no `.env` has
# none. Its POSITIVE CONTROLS are what caught both.
run_one verify-theme-analytic-visit-predicate-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=theme_analytic_visit_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" "FRESH_MYSQL_PASSWORD=${PASS}"

# GAP-392, the retro-validation limb. The validator gates WRITES and never retro-validates, so
# J43's `T` disposition is true of writes made since it landed and unmeasured on any upgraded
# database. This is the owner's REPORT-ONLY sweep: it judges stored rows with the live validator and
# WRITES NOTHING, enforced by a handle that whitelists read verbs and latches the MySQL session
# read-only. `theme_customizes.value` is LONGTEXT and the suite runs on SQLite, which is why the
# corpus read and the MySQL latch are established here rather than in the Unit suite.
#
# RETRO_MYSQL_DATABASE IS DELIBERATELY NOT PASSED. Unset, the script builds, seeds, sweeps and drops
# its OWN throwaway database, which is the only corpus this container may hold -- incident #120 is an
# exposed database dump and no production restore belongs here. Given a name, it reads that database
# as it stands and seeds nothing; the name must contain `verify` or it aborts before connecting, so
# it cannot be pointed at a live database.
run_one report-theme-setting-retro-validation-on-mysql \
  "RETRO_MYSQL_SOCKET=${SOCK}" "RETRO_MYSQL_HOST=${HOST}" "RETRO_MYSQL_PORT=${PORT}" \
  "RETRO_MYSQL_USERNAME=${USER_NAME}" "RETRO_MYSQL_PASSWORD=${PASS}"

# SAAS-003 / SAAS-006 / EX-011. Both rows were held at `IMPLEMENTED - VERIFICATION INCOMPLETE` for
# one stated reason: the execution proof that `User::assignPlan()` deletes nothing ran on SQLite,
# "and a deletion that a MySQL foreign key would cascade is exactly the class of defect SQLite's
# looser enforcement hides". This drives the downgrade on a real engine and asks that question.
#
# ITS SIXTH SECTION IS WHY IT IS NOT A DUPLICATE OF THE SUITE. The first five checks would read
# identically on SQLite, so the script also DELETES a store and the merchant inside a rolled-back
# transaction and counts the children: measured on MariaDB 10.11, `store_wallets` and
# `currency_rates` go 1 -> 0 and deleting the owner takes all three stores with it. That is what
# makes "no row was removed" a statement about an engine that punishes deletion.
#
# It also produced a NARROWING worth keeping: `products`, `orders`, `customers` and
# `support_tickets` carry NO constraint into `stores` on this schema, so for the merchant's own
# content the SQLite proof and this one agree. The cascade risk is real for the platform-level
# child tables and for `stores` itself, which cascades off `users`.
run_one verify-subscription-downgrade-on-mysql \
  "SUBDOWN_MYSQL_SOCKET=${SOCK}" "SUBDOWN_MYSQL_HOST=${HOST}" "SUBDOWN_MYSQL_PORT=${PORT}" \
  "SUBDOWN_MYSQL_DATABASE=subdown_verify" "SUBDOWN_MYSQL_USERNAME=${USER_NAME}" "SUBDOWN_MYSQL_PASSWORD=${PASS}"

# P05-17. THE ONE ROW IN THIS DOCUMENT CLASSIFIED AS A DEPENDENCY RATHER THAN A DECISION.
#
# `reports-chart`, `order-reports-chart` and `order-reports-chart-data` answered HTTP 500 in all
# four combinations during Phase 2.5 and were recorded BLOCKED, because `ReportController` builds
# raw SQL with `MONTH()`/`YEAR()` which SQLite does not implement. Counted per handler rather than
# taken from CLAUDE.md's sentence -- which the same file records as once having been too strong --
# they hold 21, 6 and 16 MySQL-only constructs, so all three are genuinely suite-unreachable.
#
# THE NEGATIVE CONTROL IS THE RESULT. This script drives each handler on MySQL *and* on SQLite
# `:memory:` with the same schema, and the comparison is what proves the DIALECT is the blocker:
# measured 2026-12-01, all three return rendered chart HTML on MySQL and all three raise
# `no such function: MONTH` on SQLite. A MySQL pass on its own would have proved only that they
# work somewhere.
#
# It seeds its own minimum fixture -- a type-`admin` merchant with `current_store`, one store, and
# orders and customers spread across six months so the `MONTH()` grouping has more than one bucket
# -- because `database/seed-p2dev.php` REFUSES MySQL by design: `DevFixtureDatabaseGuard` rule 2
# requires a known sqlite fixture filename, and that guard was written after the dev fixture was
# once emptied. Widening it was not done. Nothing here writes to `uploads/`.
run_one verify-report-chart-bodies-on-mysql \
  "P0517_MYSQL_SOCKET=${SOCK}" "P0517_MYSQL_HOST=${HOST}" "P0517_MYSQL_PORT=${PORT}" \
  "P0517_MYSQL_DATABASE=report_charts_verify" "P0517_MYSQL_USERNAME=${USER_NAME}" "P0517_MYSQL_PASSWORD=${PASS}"

# ---------------------------------------------------------------------------------------------
# verify-report-chart-dialect-equivalence-on-mysql
#
# `P05-05` / `P05-02` / `GAP-221`. The SIBLING of the script above, and it asks the harder question.
# That one asks whether the three chart bodies RENDER; a render is not a figure, because a handler
# whose month grouping collapsed to one bucket renders perfectly and answers 200.
#
# This one drives all three handlers through every arm of their own period vocabulary -- the default,
# `this-month`, `last-month`, `seven-day`, `year` and a custom `Date` range, 18 (handler, arm) pairs
# -- and asserts that MySQL and SQLite return the SAME figures for each. It is what made the removal
# of the 43 `MONTH()`/`YEAR()` projections safe: run with `--baseline` before the rewrite and
# `--compare` after, the 18 figures were identical on MariaDB, and in this default mode the two
# engines agree. It fails if a MySQL-only construct is reintroduced, because SQLite would raise.
#
# Its fixture carries one order a month at 23:45 ON PURPOSE: `DATE(order_date)` truncates the time
# and a PHP read does not, so a fixture at midnight cannot tell the two apart.
run_one verify-report-chart-dialect-equivalence-on-mysql \
  "SEC13_MYSQL_SOCKET=${SOCK}" "SEC13_MYSQL_HOST=${HOST}" "SEC13_MYSQL_PORT=${PORT}" \
  "SEC13_MYSQL_DATABASE=report_dialect_verify" "SEC13_MYSQL_USERNAME=${USER_NAME}" "SEC13_MYSQL_PASSWORD=${PASS}"

# ---------------------------------------------------------------------------------------------
# verify-nudge-ledger-duplicate-and-race-on-mysql
#
# `P05-23` / `GAP-219`. The first of the five items `P05-23` lists as having no real-MySQL evidence,
# and it is first because the MySQL half of the code is UNREACHABLE by the suite:
# `NudgeLedger::isUniqueViolation()` decides whether a failed insert is the expected duplicate or a
# genuinely broken write from three disjuncts, and only the SQLite one can ever fire under PHPUnit.
# So `NudgeLedgerTest` passing proves the limb works on an engine this product does not run on.
#
# Five things here cannot be asked on SQLite at all: that MariaDB answers driver code 1062 for THIS
# composite index; that a NOT NULL violation answers 1048 while sharing SQLSTATE 23000, which is why
# the narrowing from 23000 to 1062 keeps a broken write from being reported as "already sent"; that
# eight CONTENDING processes produce exactly one winner; that the same eight with the index DROPPED
# produce eight winners and eight rows, which is what makes the first result mean something; and that
# the composite key keeps one merchant's nudge from suppressing another's.
#
# IT FORKS. The children are released by a readiness handshake rather than a fixed deadline -- a
# fixed one let the slowest children enter one at a time and every race check passed on a run where
# nothing raced -- and contention is measured as the number inside `reserve()` at one instant.
# Needs `pcntl`/`proc_open`; without them the race section FAILS rather than being skipped.
run_one verify-nudge-ledger-duplicate-and-race-on-mysql \
  "SEC13_MYSQL_SOCKET=${SOCK}" "SEC13_MYSQL_HOST=${HOST}" "SEC13_MYSQL_PORT=${PORT}" \
  "SEC13_MYSQL_DATABASE=nudge_ledger_verify" "SEC13_MYSQL_USERNAME=${USER_NAME}" "SEC13_MYSQL_PASSWORD=${PASS}"

# ---------------------------------------------------------------------------------------------
# verify-coupon-redemption-coverage-on-mysql
#
# `P05-23` / `P5-5`. The second of the five items `P05-23` lists as having no real-MySQL evidence,
# and it FOUND A LIVE DEFECT rather than confirming one.
#
# `config/database.php` ships the `mysql` connection with `strict => false`, whose sql_mode is
# `NO_ENGINE_SUBSTITUTION` (measured here, not assumed -- an earlier draft of this script asserted an
# EMPTY mode and was wrong), so MariaDB ACCEPTS `0000-00-00 00:00:00` into `orders.order_date`.
# `MAX()` returns it, `CarbonImmutable::parse()` does NOT throw on it -- it yields `-0001-11-30` --
# and `CouponRedemptionCoverage::completeFrom()` therefore answered 1 December in the year 2 BC with
# `hasNothingComplete()` ALSO false. A store with an unrecorded coupon redemption was told its
# record was sound from before any order existed: a confidently wrong figure, not a missing one.
# Fixed by `CouponRedemptionCoverage::boundaryAfter()`, which extends the class's existing "no usable
# date" decision to MySQL's spelling of it; a `strict => true` connection refuses the value on insert
# and is measured beside it, so the finding is bounded rather than stated as a worst case.
#
# It also executes the one tenancy claim the class makes and cannot defend with a predicate --
# `order_coupon_details` has no `store_id`, so only the join through `orders` keeps another store's
# detail row out of this store's coverage.
run_one verify-coupon-redemption-coverage-on-mysql \
  "SEC13_MYSQL_SOCKET=${SOCK}" "SEC13_MYSQL_HOST=${HOST}" "SEC13_MYSQL_PORT=${PORT}" \
  "SEC13_MYSQL_DATABASE=coupon_coverage_verify" "SEC13_MYSQL_USERNAME=${USER_NAME}" "SEC13_MYSQL_PASSWORD=${PASS}"


# ===========================================================================================
# THE GATEWAY REFERENCE COLUMN, AND WHY A LENGTH NEEDS A REAL SERVER AT ALL
#
# The durable gateway reference is the thing that stops a replayed gateway return writing a
# second order, so a reference the column cannot hold is not a cosmetic truncation -- it is a
# claim that silently stops being unique. SQLite has no length limit to exceed, which is the
# whole reason this cannot be a Feature test: on SQLite the over-long value round-trips and the
# test passes while MySQL would have truncated or refused it.
#
# BOTH MODES, because the repository ships both and they fail differently: non-strict MySQL
# TRUNCATES with a warning (the dangerous one -- two different references become the same
# stored value), strict REFUSES with an error. The script drives each.
#
# ITS `run_one` LIVED HERE TOO UNTIL 2026-12-01 AND THE MERGE MADE THAT A DUPLICATE, NOT A
# CONFLICT. Two lanes added the IDENTICAL invocation -- same stem, same throwaway database name --
# at two different places in this file, so git merged both cleanly and the harness was invoked
# TWICE. Nothing said so: `MysqlVerificationRosterIsCompleteTest` asked set membership ("is every
# harness invoked or exempt"), which a second copy satisfies rather than violates. The call is now
# in ONE place, near the sibling it belongs with, and the gate has gained
# `test_no_harness_is_invoked_more_than_once` so the next identical merge reddens instead of
# doubling a run. See the invocation above, around the OGR block.

# GAP-440. THE PREMISE OF A REFUTATION, WHICH IS WHY IT HAS TO RUN ON A REAL ENGINE.
#
# `PlanReturnReplayCensusTest` puts `PowertranzPaymentController::planGetPowertranzStatus` OUTSIDE
# the replayable plan-return family, and the whole reason is that it stores the provider's own
# `OrderIdentifier` in `plan_orders.order_id`, which is UNIQUE -- so a replay collides on the key.
# A refuted money finding is exactly the kind of claim that must not rest on reading a migration:
# CLAUDE.md's rule is that the migrations are not the schema, and this project has already attached
# and withdrawn a caveat over inferring a column's type from `$table->float()`'s wording.
#
# It measures the index from `SHOW INDEX`, the duplicate refusal (1062) in BOTH strict and
# non-strict sessions so the refusal is the index rather than the session's sql_mode, that the key
# folds case under utf8mb4_unicode_ci -- the one result that could have gone the other way, since a
# case-sensitive collation would let a replay evade the index by changing a letter -- and, as the
# control, that two DIFFERENT identifiers both land. Its last section inserts the kind of value each
# of GAP-440's five rails really writes, twice, and measures that both rows land: the engine does
# NOT save them, which is the finding rather than the refutation.
#
# Two things SQLite had hidden surfaced in writing it, both as red runs: `plan_orders.user_id` is a
# real foreign key (errno 150, then 1452), and `txn_id` has no default (1364).
#
# IT IS NOT THE SAME HARNESS AS `verify-plan-order-id-uniqueness-on-mysql` TWO HUNDRED LINES UP, and
# this slice very nearly made it so: that file already existed, wired here on 2026-11-29 for GAP-231
# with 5 checks, and this one was initially written straight over it under that name. The brand-new
# duplicate-invocation gate caught it on its FIRST run, by reporting this stem twice. Both are kept
# -- GAP-231 asks "is the column unique" so a join may be used instead of EXISTS; this asks whether
# the index really refuses a replayed plan return, in both sql_modes, with case folding, and with
# the five minted-id rails as a control.
# GAP-440, the Tap half. THE ONE PLACE SQLITE MADE A DEFECT LOOK SMALLER, so the measurement has to
# happen on the engine production runs.
#
# `TapPaymnetController::planGetTapStatus()` skipped its whole verification when the return carried
# no `tap_id`, falling through to `new PlanOrder` and `assignPlan()`. The Feature test drives the
# ROW. It cannot drive the ENTITLEMENT, because on SQLite the handler throws first: the coupon
# lookup is `whereRaw('BINARY `code` = ?')`, `BINARY` is MySQL syntax, and the throw lands in the
# method's own catch before `assignPlan()`. On MySQL that predicate is valid and nothing interrupts
# the handler, so the plan IS granted -- which is what this script settles by execution, with the
# SQLite failure reproduced in the same process as the comparison.
#
# `BINARY `code`` appears 61 times across `app/`; on the Tap plan path it is not behind an
# `if ($coupon)` guard, so it runs on every arrival. This script measures the dialect fact the
# finding turns on and names the population rather than surveying it.
run_one verify-tap-plan-free-activation-on-mysql \
  "TAPFREE_MYSQL_SOCKET=${SOCK}" "TAPFREE_MYSQL_HOST=${HOST}" "TAPFREE_MYSQL_PORT=${PORT}" \
  "TAPFREE_MYSQL_DATABASE=tapfree_verify" "TAPFREE_MYSQL_USERNAME=${USER_NAME}" \
  "TAPFREE_MYSQL_PASSWORD=${PASS}"

run_one verify-plan-return-replay-key-on-mysql \
  "REPLAYKEY_MYSQL_SOCKET=${SOCK}" "REPLAYKEY_MYSQL_HOST=${HOST}" "REPLAYKEY_MYSQL_PORT=${PORT}" \
  "REPLAYKEY_MYSQL_DATABASE=replaykey_verify" "REPLAYKEY_MYSQL_USERNAME=${USER_NAME}" \
  "REPLAYKEY_MYSQL_PASSWORD=${PASS}"

# `SUPPORT-001`'s prepared unique index on `support_tickets.ticket_id`.
#
# TWO OF ITS ASSERTIONS CANNOT BE MADE ANYWHERE ELSE. The case for a GLOBAL index rather than
# `(store_id, ticket_id)` rests on MySQL treating NULLs as DISTINCT in a unique index -- the column
# is nullable and null-store rows demonstrably exist -- and the script measures the composite's
# behaviour on those rows directly rather than arguing it. It also measures that the migration's own
# guard fires BEFORE the DDL, keyed on the exception TYPE: with the guard deleted, MySQL's own
# `Duplicate entry '…' for key` quotes the same reference the guard names, so a message assertion
# could not tell the two apart and this harness reported 28 PASS / 0 failures until it was fixed.
#
# It reads the `SEC13_MYSQL_*` prefix as a fallback, so the roster's own exports reach it even
# though its primary prefix is its own -- the fault four roster harnesses had was insisting on
# details the runner never passed.
run_one verify-support001-ticket-reference-index-on-mysql \
  "SUPPORT001_MYSQL_SOCKET=${SOCK}" "SUPPORT001_MYSQL_HOST=${HOST}" "SUPPORT001_MYSQL_PORT=${PORT}" \
  "SUPPORT001_MYSQL_DATABASE=support001_verify" "SUPPORT001_MYSQL_USERNAME=${USER_NAME}" \
  "SUPPORT001_MYSQL_PASSWORD=${PASS}"

# `SUPPORT-001` gap (a) -- TICKET ASSIGNMENT AND THE RESPONSE SLA, the new `support_ticket_assignments`
# table. Four things SQLite cannot answer and this script does, on the engine production runs:
# whether `support_ticket_assignments_ticket_unique` is really a UNIQUE key (two requests can both
# read "no row" and both insert, so the key and not the service is the guarantee); whether
# `response_due_at` escaped the `explicit_defaults_for_timestamp` promotion to
# `ON UPDATE CURRENT_TIMESTAMP`, which would let an unrelated UPDATE silently move an SLA deadline
# (measured by UPDATEing a neighbouring column and comparing the stored value byte for byte);
# whether `assigned_to` is really UNSIGNED, which SQLite accepts a negative integer in; and whether
# the verbatim `SHOW CREATE TABLE` in `SupportTicketAssignmentSchema::MEASURED` still matches the
# migration field for field.
#
# SECTION [7] BREAKS THE TABLE ON PURPOSE -- it drops the unique key and requires both the guard and
# the MIGRATION to refuse, naming the key. That is the blind-early-return trap: `hasTable()` is true,
# so a bare guard records the migration as Ran against a table where one ticket can hold two owners.
# A harness that cannot fail proves nothing, which is what four roster harnesses were found doing.
#
# Section [9] drives `SupportTicketAssignments` end to end on the real engine, including the one
# claim no schema can carry: a SHOPPER's reply (`sender = 'user'`) does not satisfy the merchant's
# response SLA, while a merchant's (`sender = <users.id>`) does.
run_one verify-support001-assignment-sla-on-mysql \
  "SUPPORT001_MYSQL_SOCKET=${SOCK}" "SUPPORT001_MYSQL_HOST=${HOST}" "SUPPORT001_MYSQL_PORT=${PORT}" \
  "SUPPORT001_MYSQL_DATABASE=support001_assign_verify" "SUPPORT001_MYSQL_USERNAME=${USER_NAME}" \
  "SUPPORT001_MYSQL_PASSWORD=${PASS}"

# `INV-003` -- THE WAREHOUSE TRANSFER, WHICH SQLITE CANNOT MEASURE AT ALL.
#
# Laravel's SQLite grammar compiles `lockForUpdate()` to NOTHING and SQLite serialises writers, so
# the suite can prove the arithmetic and not one of this script's claims. What it measures on a
# real engine: two transfers out of the same explicit warehouse (the second blocks, then affects
# ZERO rows once the first commits), two out of the DEFAULT (the second blocks on the product row
# and then refuses, because the default's holding is derived), two onto the same EMPTY destination
# (both moves survive -- without the lock the second `upsert`'s ON DUPLICATE KEY UPDATE would
# discard the first), the unsigned column under `strict => false`, and the unique index.
#
# Section E is REPORTED AND CANNOT FAIL THE RUN, deliberately: it measures the stated BOUND of the
# transfer's lock -- `allocate()`'s read-then-write is NOT serialised against a transfer, and the
# explicit sum reached 150 against a total of 100 on a real engine. That is a pre-existing
# `allocate()` defect, named rather than silently absorbed.
run_one verify-warehouse-transfer-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=warehouse_transfer_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" \
  "FRESH_MYSQL_PASSWORD=${PASS}"

# -------------------------------------------------------------------------------------------
# PRD-003 / PRD-006 -- the product-collection and per-product-customisation migrations.
#
# WHAT ONLY A REAL ENGINE CAN SAY HERE, and it is the whole reason this harness exists rather
# than a Feature test: SQLite's type affinity accepts everything the guards declare and reports
# a different structure back. This one compares the migrated DDL with
# `ProductCollectionSchema`/`ProductCustomisationSchema` column for column, so a `decimal(15,2)`
# that MySQL would widen, an `unsignedBigInteger` that arrives signed, or a JSON column that
# arrives as TEXT is a failure rather than an affinity. It also proves the three things SQLite
# cannot: that the composite unique keys refuse a duplicate INCLUDING the `NULL != NULL` case on
# `(cart_id, customisation_id)`, that Arabic survives the `utf8mb4` round trip in a JSON option
# list, and that `LIKE ... ESCAPE '!'` matches a literal `%` in a merchant's rule value -- the
# escape character is `!` because `ESCAPE '\'` is an unterminated string on MySQL and `ESCAPE
# '\\'` is refused by SQLite, so one clause has to be correct on both.
#
# AND IT ASSERTS EVERY `down()` IS A NO-OP THAT LEAVES ALL ROWS, which is the rule GATE F wrote
# in blood: two drafts dropped a column BECAUSE it existed and a rollback destroyed 45 real
# `cost_price` values.
run_one verify-prd-catalogue-migrations-on-mysql \
  "PRDCAT_MYSQL_SOCKET=${SOCK}" "PRDCAT_MYSQL_HOST=${HOST}" "PRDCAT_MYSQL_PORT=${PORT}" \
  "PRDCAT_MYSQL_DATABASE=prdcat_verify" "PRDCAT_MYSQL_USERNAME=${USER_NAME}" \
  "PRDCAT_MYSQL_PASSWORD=${PASS}"


# -------------------------------------------------------------------------------------------
# PRICE-003 / PRD-004 -- what a per-product customisation COSTS, and what it cost.
#
# WHAT ONLY A REAL ENGINE CAN SAY. Two things, and both are load-bearing on a money path:
#
#   1. `decimal(15,2)` IS NOT `double`, and SQLite cannot show the difference. It stores `'5.555'`
#      in a column declared decimal as the REAL 5.555 and hands it back unrounded, so no Feature
#      test can see the engine's own rounding, its ceiling, or whether a money string survives a
#      round trip byte-for-byte. `products.price` IS a `$table->float()` -- a MySQL `double` -- and
#      these two columns deliberately are not. The harness writes 0.01, 1234.56 and the largest
#      amount the column accepts, reads each back, and asserts the string is unchanged; it also
#      asserts that one cent past the ceiling is an ERROR in strict mode rather than a silent clamp,
#      which is why `CustomisationSurcharge::cleanAmount()` refuses such a value itself.
#   2. THE SCHEMA GUARD'S SECOND ACCEPTED SHAPE. `ProductCustomisationSchema` accepts the structure
#      with the surcharge AND the structure before it, because the create migration re-asserts above
#      its own `hasTable()` early return. The harness builds the tables, DROPS both columns, and
#      asserts the guard still passes -- the pre-surcharge arm compared against a real table rather
#      than a template compared with itself -- then adds a THIRD price column and asserts it is
#      refused BY NAME. An "accepts two shapes" guard that accepts anything is no guard.
#
# It shares nothing with the PRDCAT harness above: that one asserts the two tables' structure, this
# one the column's arithmetic. Its own throwaway database, created and dropped; it refuses a name
# that does not say so.
run_one verify-price003-surcharge-on-mysql \
  "PRICE003_MYSQL_SOCKET=${SOCK}" "PRICE003_MYSQL_HOST=${HOST}" "PRICE003_MYSQL_PORT=${PORT}" \
  "PRICE003_MYSQL_DATABASE=price003_surcharge_verify" "PRICE003_MYSQL_USERNAME=${USER_NAME}" \
  "PRICE003_MYSQL_PASSWORD=${PASS}"


# -------------------------------------------------------------------------------------------
# PRD-005 -- the complementary-products migration ("منتجات مكملة").
#
# WHAT ONLY A REAL ENGINE CAN SAY HERE. `RepositoryTableSchema::compareWhatThisDriverCanAnswer()`
# is explicit that on SQLite the comparison falls back to column names, nullability, the primary
# key and the index set, so the FULL byte comparison between `ProductComplementSchema`'s heredoc
# and what MySQL really builds runs nowhere else. CLAUDE.md §1 records the general hazard with a
# measurement: `$table->float()` emits a MySQL `double`, and a money caveat was attached and then
# withdrawn on exactly that. A predicted DDL is a guess until this has run.
#
# AND IT DRIVES THE ONE CLAIM THAT LETS THIS REQUIREMENT BE BUILT WITHOUT AN OWNER DECISION: that
# the table carries no price and no quantity. `PRD-005` is three nouns -- fixed bundles, FLEXIBLE
# bundles and complementary products -- and only the third is unowned; bundle pricing is
# `PRICE-003` and reserved. So the harness ADDS a `price` column and asserts the guard refuses the
# table and names it, rather than leaving "there is no price column" as a sentence in a docblock
# that a later migration could quietly falsify.
#
# It also proves the pair unique key refuses a duplicate with the engine's own 1062 while leaving
# the MIRROR pair storable (A-suggests-B and B-suggests-A are different facts a merchant states
# separately), and that `down()` is a no-op that leaves every row -- these rows are a merchant's
# own statement about their catalogue and exist in no other table, so nothing reconstructs them.
run_one verify-prd005-complements-migration-on-mysql \
  "PRD005_MYSQL_SOCKET=${SOCK}" "PRD005_MYSQL_HOST=${HOST}" "PRD005_MYSQL_PORT=${PORT}" \
  "PRD005_MYSQL_DATABASE=prd005_verify" "PRD005_MYSQL_USERNAME=${USER_NAME}" \
  "PRD005_MYSQL_PASSWORD=${PASS}"

# INV-008 -- THE SHIPMENT MIGRATIONS AND THE OVER-SHIP BOUND. Owner decision of 2026-12-05:
# "Authorize the necessary development/test migrations ... No production migration authorized."
# The script creates and drops its own throwaway database and promotes nothing.
#
# TWO THINGS HERE ARE INVISIBLE TO THE SUITE, and the second is the reason this script exists:
#
#   * `order_shipment_lines.quantity` IS UNSIGNED. SQLite accepts a negative integer in it, and a
#     negative quantity is the single shape that would ADD headroom to the over-ship bound --
#     SUM(quantity) falls, so units already gone are offered for shipping again. Measured on the
#     STRICT and on the production-shaped NON-STRICT connection, because config/database.php ships
#     `strict => false` and coerces where strict refuses (it coerces -1 to 0, which adds nothing).
#   * THE OVER-SHIP BOUND UNDER A REAL RACE. `OrderShipments::record()` holds `lockForUpdate()` on
#     the ORDER row, and on SQLite that compiles to NOTHING while each `:memory:` connection is a
#     different database -- so a race test in the suite would prove nothing and would be exactly the
#     "passes for the wrong reason" failure this project keeps hitting. Here the parent records 3 of
#     3 units inside an UNCOMMITTED transaction and a SECOND PHP PROCESS asks for 3 more: it blocks
#     on the lock, the parent commits, and the child re-reads inside its own lock and answers
#     REFUSED_EXCEEDS_REMAINING. With a positive control, a partial case (a child asking for the one
#     unit that really is left is ACCEPTED) and the invariant read back from the table each time.
#
# AND THE CHILD NAMES ITS OWN REFERENCE ON PURPOSE. With `lockForUpdate()` mutated away, a child
# using a GENERATED reference counted the parent's parcels from a snapshot without the parent's
# uncommitted row, produced the same `SH-<order>-1`, and was refused by the unique key on
# `(store_id, reference)` -- the run then showed the invariant holding for the WRONG REASON. With a
# distinct reference the same mutation records 6 units against a 3-unit order and the script fails,
# which is what makes section [9] a measurement of the lock rather than of the unique key (that is
# section [7]).
#
# RUN BY HAND FIRST, not wired blind: 55 checks, 0 failed on 10.11.14-MariaDB; and 2 failed with the
# row lock mutated away, naming "recorded 6" against a 3-unit order.
run_one verify-inv008-shipment-migrations-on-mysql \
  "INV008_MYSQL_SOCKET=${SOCK}" "INV008_MYSQL_HOST=${HOST}" "INV008_MYSQL_PORT=${PORT}" \
  "INV008_MYSQL_DATABASE=inv008_verify" "INV008_MYSQL_USERNAME=${USER_NAME}" \
  "INV008_MYSQL_PASSWORD=${PASS}"


# -------------------------------------------------------------------------------------------
# P04-RET-02 -- the return window (owner Decision 10): the boundary arithmetic, on the engine
# that actually stores the delivery stamp.
#
# WHAT ONLY A REAL ENGINE CAN SAY HERE. `orders.delivery_date` is a `date` column and ALL FOUR
# writers assign `now()` -- a Carbon carrying a time -- into it. MySQL TRUNCATES that to the day;
# SQLite keeps `2026-03-10 14:32:07` verbatim. So the same order is a different value in the two
# engines, and every day-count taken from it is arithmetic on a value the Feature suite has never
# seen. That divergence is not hypothetical here: it is the same one commit `14f514dcf` fixed for
# `return_date`. Section [2] measures the truncation and keeps a `datetime` column beside it as a
# NEGATIVE CONTROL, so a server that did not truncate could not be read as a pass.
#
# AND IT DRIVES THE CLAUSES OF THE DECISION ITSELF against that stored value: that 14 days from a
# 2026-03-10 delivery closes on 2026-03-24 with the closing day INSIDE the window; that the
# truncated and the full-timestamp spellings answer the SAME closing date, so a late-evening
# delivery does not lose a day; that a merchant shortening the setting afterwards cannot move an
# existing order's entitlement; that the three statutory reasons are permitted after the window
# closed while a discretionary one is refused, which is what makes those checks non-vacuous; and
# that NO DATE -- NULL, or MySQL's `0000-00-00`, which SQLite cannot store at all -- is read as
# "delivery date not recorded" and never enforced. That last one is the engine-only case: the
# zero date is a real value in this schema's history and is unrepresentable in the test suite.
#
# Every date in it is anchored explicitly at 2026-03-10/2026-03-24 under `Carbon::setTestNow()`,
# never relative to today -- `verify-ana005` ran on the 1st of a month and reported 4 failures
# against correct behaviour because both its anchors had left the window.
run_one verify-return-window-boundary-on-mysql \
  "RETWIN_MYSQL_SOCKET=${SOCK}" "RETWIN_MYSQL_HOST=${HOST}" "RETWIN_MYSQL_PORT=${PORT}" \
  "RETWIN_MYSQL_DATABASE=retwin_verify" "RETWIN_MYSQL_USERNAME=${USER_NAME}" \
  "RETWIN_MYSQL_PASSWORD=${PASS}"

# INTEGRATION 2026-12-06 (lane p-d-money): UNION of both lanes' new harnesses. The integration
# branch added CHAN-004 / coupon-cap / web-otp / null-store-order below; the money lane added the
# two GAP-446 plan harnesses after them. Both sets of run_one invocations are kept, because
# MysqlVerificationRosterIsCompleteTest requires every script on disk to be invoked or named -- the
# exact failure mode the "RESTORED AT INTEGRATION" note above records from a --theirs resolution.
# CHAN-004. Two claims the SQLite suite is structurally unable to decide: that MySQL allows many
# NULLs in a unique index (the migration header's whole reason for `external_line_ref` being
# NOT NULL), and that the external-order import's idempotence is the INDEX plus a `FOR UPDATE`
# re-check rather than luck -- `FOR UPDATE` is a no-op on SQLite, so no `:memory:` test can reach
# the losing branch. It spawns eight real processes with a readiness handshake and carries its own
# positive control: the same race against a twin table with NO unique index, which must produce
# many winners or section [7] proves nothing. Its first run found a live reporting defect: the
# safety property held (one order, stock once) while all eight children reported `imported`, so two
# concurrent fetches told the merchant two orders had been imported when one had.
#
# It leaves its own database name unset so each run gets a fresh `chan004_verify_<random>`: two of
# these processes are the parent and its children, and a fixed name would make two concurrent
# ROSTER runs share one schema.
run_one verify-chan004-import-idempotence-on-mysql \
  "CHAN004_MYSQL_SOCKET=${SOCK}" "CHAN004_MYSQL_HOST=${HOST}" "CHAN004_MYSQL_PORT=${PORT}" \
  "CHAN004_MYSQL_USERNAME=${USER_NAME}" "CHAN004_MYSQL_PASSWORD=${PASS}"

# ---------------------------------------------------------------------------------------------
# `P04-P2-02` -- THE COUPON CAP IS A READ-THEN-INSERT, and the engine is the only instrument.
#
# `coupons.coupon_limit` is compared with a COUNT on `user_coupons` by `apply_coupon()`; the row
# that makes the count true is INSERTed later by `CouponRedemptionRecorder`. Neither
# `user_coupons` nor `order_coupon_details` carries a unique index, so nothing but a lock can
# decide it -- and SQLite is a single writer where `lockForUpdate()` compiles to nothing, so the
# suite cannot see it in either direction.
#
# It spawns children, so its database name is left unset and each run gets a fresh
# `couponcap_verify_<random>`; a fixed name would make two concurrent roster runs share a schema.
#
# THREE ARMS PER RACE, and the middle one is the reason this is on the roster rather than being a
# one-off measurement: unguarded (overspends), LOCK WITH PLAIN READS (overspends too, because a
# consistent read under REPEATABLE READ answers the pre-lock snapshot), and the real guard. The
# middle arm is what stops somebody removing `lockForUpdate()` from a COUNT as redundant beside an
# explicit row lock.
# ---------------------------------------------------------------------------------------------
run_one verify-coupon-redemption-cap-on-mysql \
  "COUPONCAP_MYSQL_SOCKET=${SOCK}" "COUPONCAP_MYSQL_HOST=${HOST}" "COUPONCAP_MYSQL_PORT=${PORT}" \
  "COUPONCAP_MYSQL_USERNAME=${USER_NAME}" "COUPONCAP_MYSQL_PASSWORD=${PASS}"

# ---------------------------------------------------------------------------------------------
# verify-tap-plan-activation-claim-on-mysql
#
# `GAP-326` -- the SaaS-plan twin of the entry above, and the half of that row no test can measure.
# The row's claim is that one captured Tap charge can activate unlimited plans. The SEQUENTIAL half
# is closed and heavily driven on SQLite (`PlanActivationReplayGuardTest`, `TapPlanChargeBindingTest`,
# `TapPlanReturnWithNoChargeIdTest`); the CONCURRENT half cannot be driven there at all, because
# SQLite is a single writer and `lockForUpdate()` compiles to nothing on it -- section [2] of the
# script re-measures both off one builder rather than quoting CLAUDE.md for them.
#
# SEVEN ARMS, and the two that must KEEP over-writing are the reason it is on the roster:
# `lookup_only` (the `plan_orders` replay lookup alone -- between 3 and all 8 plan orders of a
# logical 1 across runs of one commit, so the harness asserts an inequality and no count is the
# expected one) and `read_then_lock` (a plain read, THEN a row lock, then the same plain lookup --
# every arrival admitted, the same count the unguarded arm writes, so the lock buys nothing).
# `intent_only` is the one-variable complement that
# ATTRIBUTES the outcome: the intent's conditional `UPDATE ... WHERE status = 'pending'` alone
# writes exactly one with no lookup in front of it.
#
# `lock_first` is REPORTED AND NOT ASSERTED. It writes one, and it does so by an ordering accident
# that `read_then_lock` refutes -- a locking read creates no REPEATABLE READ view, so the plain
# lookup after it sees fresh data, and one earlier plain read anywhere in the transaction re-breaks
# it. Nobody reading a handler can see which of the two a call site is, which is exactly why the
# control a money path rests on must be the conditional UPDATE.
#
# It spawns children, so its database name is left unset and each run gets a fresh
# `tapclaim_verify_<random>`; a fixed name would make two concurrent roster runs share a schema.
# ---------------------------------------------------------------------------------------------
run_one verify-tap-plan-activation-claim-on-mysql \
  "TAPCLAIM_MYSQL_SOCKET=${SOCK}" "TAPCLAIM_MYSQL_HOST=${HOST}" "TAPCLAIM_MYSQL_PORT=${PORT}" \
  "TAPCLAIM_MYSQL_USERNAME=${USER_NAME}" "TAPCLAIM_MYSQL_PASSWORD=${PASS}"
# -------------------------------------------------------------------------------------------
# verify-gateway-reference-uniqueness-on-mysql
#
# `P04-P6-05` residual (a). The iyzico refund rail ships with NO provider-side replay key, so
# duplicate refund suppression rests entirely on `order_gateway_references`' unique
# (store_id, gateway, reference) -- the table the refund executor records a settled refund's
# provider reference in. Authorize.Net carries the same residual. `GatewayReference`'s docblock
# asserts "IDEMPOTENCY IS THE DATABASE'S JOB"; this is the instrument that decides whether that is
# true, with 8 concurrent connections against a real engine.
#
# It is NOT the `lockForUpdate()` blind spot -- SQLite enforces UNIQUE, so a SEQUENTIAL duplicate is
# already refused in the Feature suite. What SQLite cannot produce is two writers at one instant,
# which is the only shape that tells an engine-enforced key apart from a read-then-insert that
# merely looks like one.
#
# THE CONTROL IS THE REASON TO READ THE OUTPUT. Arm C runs the read-then-insert shape the service
# deliberately refuses, against an UNINDEXED twin of the same table: measured 8 duplicate rows of a
# logical 1. Arm D runs the identical shape WITH the index and gets exactly one row with every
# loser refused by the key. One variable differs, so the index is the measured cause. If arm C ever
# stops over-writing, the race is not being produced and arms A, B and D prove nothing -- the script
# says so in those words and fails.
#
# Two of this script's own first-run failures were in the INSTRUMENT, both kept as comments in it: a
# loser-vocabulary assertion that is timing-dependent (measured 7-of-7 refused by their own read on
# one run and 7-of-7 refused by the key on another), and a needle spanning a wrapped docblock line.
run_one verify-gateway-reference-uniqueness-on-mysql \
  "OGRUNIQ_MYSQL_SOCKET=${SOCK}" "OGRUNIQ_MYSQL_HOST=${HOST}" "OGRUNIQ_MYSQL_PORT=${PORT}" \
  "OGRUNIQ_MYSQL_USERNAME=${USER_NAME}" "OGRUNIQ_MYSQL_PASSWORD=${PASS}"
# -------------------------------------------------------------------------------------------
# verify-web-otp-credential-on-mysql
#
# `P1-MIG-02` / `P01-SEC-13`. The storefront password reset used to write a 60-character bcrypt
# hash into `customers.password_otp`, which is `int(11)` and which no migration alters -- so on
# MySQL the write RAISED under STRICT_TRANS_TABLES and was silently coerced to `0` without it, and
# the secure web reset was broken for every customer, 100% of the time. SQLite's type affinity
# stores the string as text, which is the only reason nine thousand tests never said so.
#
# IT SETS BOTH sql_modes ITSELF ON TWO SEPARATE CONNECTIONS rather than inheriting the server's,
# because a harness that merely connects measures whichever mode the build happened to default to
# -- the decay this directory has already seen. It prints both modes, so the report says which
# mode each half was measured under, and it checks the strict/loose premises before using them.
#
# It also measures something the finding UNDERSTATED: `Hash::check('123456', '0')` does not return
# false, it THROWS (`BcryptHasher::check()` with `verifyAlgorithm` on), so the old verify step
# answered an unhandled 500 rather than "incorrect code". Still a refusal, so the defect was
# availability and never a bypass -- but not the clean failure the record implied.
run_one verify-web-otp-credential-on-mysql \
  "MIG02_MYSQL_SOCKET=${SOCK}" "MIG02_MYSQL_HOST=${HOST}" "MIG02_MYSQL_PORT=${PORT}" \
  "MIG02_MYSQL_DATABASE=mig02_verify" "MIG02_MYSQL_USERNAME=${USER_NAME}" \
  "MIG02_MYSQL_PASSWORD=${PASS}"

# -------------------------------------------------------------------------------------------
# verify-null-store-order-report-on-mysql
#
# `P1-PLT-02`. The row's outstanding criterion is "Existing NULL-store rows are COUNTED and
# reported (not modified)", and the run that satisfies it is an OPERATOR'S, against production,
# which is MySQL. `NullStoreOrderReportScriptTest` proves the counting logic and the read-only
# behaviour on SQLite; this proves the SQL is accepted by a real engine -- the script issues a
# GROUP BY with a count(*) projection and two aggregates over a nullable column, and `P05-GATE-01`
# in this same phase is a measured case of exactly that shape dying on MariaDB (SQLSTATE 1463)
# while passing on SQLite every time.
#
# It builds the table from the product's own create_orders_table migration, runs the report twice
# -- once under a sql_mode containing ONLY_FULL_GROUP_BY and once under a deliberately empty one --
# and hashes every row and the DDL before and after, so a repair shows up as loudly as a deletion.
#
# It also keeps one finding visible: this application's `mysql` connection ships 'strict' => false,
# which Laravel implements as `set session sql_mode='NO_ENGINE_SUBSTITUTION'` -- it REMOVES whatever
# the server had. So an operator running the report through DB_CONNECTION=mysql measures under a
# weakened mode however the server is configured; DB_CONNECTION=mariadb ships 'strict' => true.
run_one verify-null-store-order-report-on-mysql \
  "PLT02_MYSQL_SOCKET=${SOCK}" "PLT02_MYSQL_HOST=${HOST}" "PLT02_MYSQL_PORT=${PORT}" \
  "PLT02_MYSQL_DATABASE=plt02_verify" "PLT02_MYSQL_USERNAME=${USER_NAME}" \
  "PLT02_MYSQL_PASSWORD=${PASS}"

# GAP-446 (d2). THE ONLY HARNESS HERE WHOSE SUBJECT IS A STATEMENT THREE ENGINES ANSWER THREE
# DIFFERENT WAYS, and the production answer is the one no test in this repository can reach.
# `plan_orders.txn_id` is NOT NULL with no default and two handlers never set it. On the suite's
# SQLite that is a hard "NOT NULL constraint failed"; on the `mariadb` connection ('strict' => true)
# it is 1364, refused; on the `mysql` connection production runs ('strict' => false) it is ACCEPTED
# and stored as '' -- a schema constraint turned by the connection's own sql_mode into a silent
# substitution, on the one value needed to reconcile a captured subscription payment with the
# provider. The engine raises session warning 1364 and nothing in this application reads it.
run_one verify-plan-order-txn-id-strict-mode-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=txn_id_strict_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" \
  "FRESH_MYSQL_PASSWORD=${PASS}"

# P1-SEC-99 (writer limb). THE SAME DISEASE AS THE ENTRY ABOVE, ON THE STOREFRONT'S PUBLIC IDENTITY.
# `stores.slug` is NOT NULL with no default, and the vendored Marketing card save assigned
# `$request->slug` unconditionally once its uniqueness count passed -- so a request carrying no
# `slug` key reached the write. On the suite's SQLite that is a hard NOT NULL failure, which is all a
# Feature test can ever see; on the `mysql` connection production runs ('strict' => false, i.e. the
# session mode `NO_ENGINE_SUBSTITUTION`) the UPDATE is ACCEPTED and the column stored as '' with
# warning 1048 -- the store's own address, blanked. This harness measures which, with strict mode
# refusing the identical statement as its control, and it carries the asymmetry that refuted its own
# first draft: a SINGLE-ROW INSERT of the same NULL raises even in non-strict mode while a MULTI-ROW
# insert coerces, so the four CREATE writers of the column cannot blank it this way and only a rename
# door could. It creates and drops its own throwaway database, and exits 2 -- a FAILURE, not a skip --
# when it cannot connect, because a harness whose whole subject is the real engine must not read as
# evidence when it reached none.
run_one verify-store-slug-nullability-on-mysql \
  "SLUGPROBE_MYSQL_SOCKET=${SOCK}" "SLUGPROBE_MYSQL_HOST=${HOST}" "SLUGPROBE_MYSQL_PORT=${PORT}" \
  "SLUGPROBE_MYSQL_USER=${USER_NAME}" "SLUGPROBE_MYSQL_PASSWORD=${PASS}"

# GAP-446 residual / GAP-448. EIGHT SIMULTANEOUS BUYERS OF A COUPON CAPPED AT ONE, in seven
# disciplines, five of them wrong and all five kept as controls -- including the two a careful
# reader arrives at ON PURPOSE: a parent-row lock followed by a plain count (7-8 grants of 1,
# because an earlier consistent read pins the snapshot) and a gap-locking count with no parent lock
# (the right figure while losing seven of eight requests to a deadlock). `lockForUpdate()` compiles
# to NOTHING on SQLite, so no test in this repository can tell any of them apart. This harness is
# also what found GAP-448: its real-method leg kept deadlocking like the unprotected shape because a
# `Cachable` model's lock is served from the cache and never sent.
run_one verify-plan-coupon-redemption-cap-on-mysql \
  "FRESH_MYSQL_SOCKET=${SOCK}" "FRESH_MYSQL_HOST=${HOST}" "FRESH_MYSQL_PORT=${PORT}" \
  "FRESH_MYSQL_DATABASE=plan_coupon_cap_verify" "FRESH_MYSQL_USERNAME=${USER_NAME}" \
  "FRESH_MYSQL_PASSWORD=${PASS}"


# -------------------------------------------------------------------------------------------
# P03-MP-01 section 8 residual 5 -- the case-folding DUPLICATE STOREFRONT URL, and the canonical
# that collapses it.
#
# WHAT ONLY A REAL ENGINE CAN SAY HERE. Every storefront store resolver is
# `Store::where('slug', ...)`, which runs under the COLUMN'S COLLATION. On this server
# `utf8mb4_unicode_ci` folds case, so `/SEO-STORE-A/home` resolves the store stored as
# `seo-store-a` and the shop has two addresses; on SQLite the same URL is a 404, so the duplicate
# this residual is about DOES NOT EXIST in any Feature test and a test written there would assert
# that an unreachable address canonicalises correctly -- passing for the wrong reason, which is
# why the residual asked for an engine instead of a test.
#
# It measures the premise (the fold, the router's match, and the bound parameter carrying the
# visitor's own spelling), then that ALL FOUR published addresses collapse to the stored slug --
# `canonicalUrl()`, the `hreflang` set, the locale-bearing and paginated forms, and the `og:url`
# that `metaKeywordSetting()` really prints -- plus the control that the canonical is not constant.
#
# AND IT CARRIES THE MECHANISM CONTROL THAT EARNS IT: a row whose slug holds upper case, inserted
# at the row level because no writer of `stores.slug` can produce one, which is the only way to
# tell "the canonical is the STORED slug" from "the canonical is strtolower() of the request".
# Mutation-proved both ways -- removing the normalisation fails 10 of the 21 checks, replacing it
# with `strtolower()` of the requested slug fails exactly that one.
run_one verify-storefront-canonical-case-folding-on-mysql \
  "CANONICAL_MYSQL_SOCKET=${SOCK}" "CANONICAL_MYSQL_HOST=${HOST}" "CANONICAL_MYSQL_PORT=${PORT}" \
  "CANONICAL_MYSQL_DATABASE=canonical_case_verify" "CANONICAL_MYSQL_USERNAME=${USER_NAME}" \
  "CANONICAL_MYSQL_PASSWORD=${PASS}"

# GAP-527 -- the WhatsApp toggle's `notification_id` guard, and the row that said it could not be
# proved here.
#
# `GAP-526` gave `SettingController::whatsapp_notification()` a `ctype_digit()` guard, and `GAP-527`
# was raised in the same breath to record that the guard is a SURVIVING MUTANT: delete it and all 14
# cases of `WhatsappNotificationToggleTest` stay green, because SQLite's `where('id', '5abc')`
# matches nothing while MySQL casts the string and matches row 5. The row's whole residual was the
# missing instrument, and it closed with "NO MYSQL IS AVAILABLE IN THIS CONTAINER" -- the premise
# CLAUDE.md §3 records as having been wrong in both directions, and which this script refutes by
# running.
#
# It keeps the pre-GAP-526 handler body as a PERMANENT CONTROL, the way the coupon verifier keeps
# both of its broken shapes: that arm toggles a row the caller did not name, so if this engine ever
# stops coercing the control goes red and says so instead of the script passing because the hazard
# quietly left.
run_one verify-notification-id-coercion-on-mysql \
  "GAP527_MYSQL_SOCKET=${SOCK}" "GAP527_MYSQL_HOST=${HOST}" "GAP527_MYSQL_PORT=${PORT}" \
  "GAP527_MYSQL_DATABASE=gap527_verify" "GAP527_MYSQL_USERNAME=${USER_NAME}" \
  "GAP527_MYSQL_PASSWORD=${PASS}"

# SEVERAL REQUESTS AT ONCE. The next three start eight processes that do something at the same instant, and
# read the tables after every round (`Tests\Support\Security\MysqlRace`). Each race is first played
# without its safeguard until a round goes wrong; if none does, the run says so and fails.
#
# One order, moved by everybody who may move it: its goods come back once, and it has one answer.
run_one verify-order-move-concurrency-on-mysql \
  "ORDERMOVE_MYSQL_SOCKET=${SOCK}" "ORDERMOVE_MYSQL_HOST=${HOST}" "ORDERMOVE_MYSQL_PORT=${PORT}" \
  "ORDERMOVE_MYSQL_USERNAME=${USER_NAME}" "ORDERMOVE_MYSQL_PASSWORD=${PASS}"

# Points and commissions: earned once, spent once, taken back once.
run_one verify-reward-concurrency-on-mysql \
  "REWARDS_MYSQL_SOCKET=${SOCK}" "REWARDS_MYSQL_HOST=${HOST}" "REWARDS_MYSQL_PORT=${PORT}" \
  "REWARDS_MYSQL_USERNAME=${USER_NAME}" "REWARDS_MYSQL_PASSWORD=${PASS}"

# One basket sent twice becomes one order, and shoppers who have nothing to do with each other do not
# break each other's checkout.
run_one verify-checkout-basket-once-on-mysql \
  "CHECKOUT_MYSQL_SOCKET=${SOCK}" "CHECKOUT_MYSQL_HOST=${HOST}" "CHECKOUT_MYSQL_PORT=${PORT}" \
  "CHECKOUT_MYSQL_USERNAME=${USER_NAME}" "CHECKOUT_MYSQL_PASSWORD=${PASS}"

# A click that arrives twice does its work once, and one place that is left goes to one of those who want it.
run_one verify-merchant-double-click-on-mysql \
  "DOUBLECLICK_MYSQL_SOCKET=${SOCK}" "DOUBLECLICK_MYSQL_HOST=${HOST}" "DOUBLECLICK_MYSQL_PORT=${PORT}" \
  "DOUBLECLICK_MYSQL_USERNAME=${USER_NAME}" "DOUBLECLICK_MYSQL_PASSWORD=${PASS}"

# The cache table is not emptied from inside a transaction, where two of them blocked each other, and an
# old row is not put back into it while one runs.
run_one verify-transaction-aware-cache-on-mysql \
  "TXCACHE_MYSQL_SOCKET=${SOCK}" "TXCACHE_MYSQL_HOST=${HOST}" "TXCACHE_MYSQL_PORT=${PORT}" \
  "TXCACHE_MYSQL_USERNAME=${USER_NAME}" "TXCACHE_MYSQL_PASSWORD=${PASS}"


echo "==========================================================================="
echo "passed: ${#PASSED[@]}   failed: ${#FAILED[@]}   skipped: ${#SKIPPED[@]}"
if [ "${#SKIPPED[@]}" -gt 0 ]; then
  printf '  SKIPPED (measured nothing): %s\n' "${SKIPPED[@]}"
fi

# ===========================================================================================
# COMPLETENESS. EVERY SCRIPT ON DISK IS EITHER INVOKED ABOVE OR NAMED HERE WITH A REASON.
#
# Without this, a script could be written, committed and never run, while this roster went on
# printing "every MySQL verification script reported all assertions held" -- which is what
# happened to fourteen of them. The roster is hand-written on purpose (each script has its own
# env prefix and its own prose explaining why it exists), so the guard against drift has to be a
# check rather than a convention.
#
# The two exemptions need a RESTORED PRODUCTION DATABASE, which this container must not contain:
# incident #120 is an exposed database dump, and committing or restoring one here is forbidden.
# They are not skippable-by-connection like the TCP pair above -- they have no input at all.
declare -a NOT_RUNNABLE_WITHOUT_A_PRODUCTION_RESTORE=(
  verify-gate-f-schema-on-mysql          # takes a restored database NAME to inspect; no name, no subject
  verify-p1sec44-reconciliation-on-mysql # wants a production-shaped dump at storesyria_ecommercego.sql
)

declare -a UNACCOUNTED=()
for f in tests/Support/Security/bin/*-on-mysql.php; do
  base="$(basename "${f}" .php)"
  seen=0
  for inv in "${INVOKED[@]}"; do [ "${inv}" = "${base}" ] && seen=1 && break; done
  for ex in "${NOT_RUNNABLE_WITHOUT_A_PRODUCTION_RESTORE[@]}"; do [ "${ex}" = "${base}" ] && seen=1 && break; done
  [ "${seen}" -eq 0 ] && UNACCOUNTED+=("${base}")
done

if [ "${#UNACCOUNTED[@]}" -gt 0 ]; then
  echo
  echo "INCOMPLETE ROSTER: these scripts exist and this runner never invokes them."
  printf '  %s\n' "${UNACCOUNTED[@]}"
  echo "Add a run_one call for each, or name it in NOT_RUNNABLE_WITHOUT_A_PRODUCTION_RESTORE with"
  echo "a reason. A script nobody runs is not evidence."
  exit 1
fi

if [ "${#FAILED[@]}" -gt 0 ]; then
  printf '  FAILED: %s\n' "${FAILED[@]}"
  exit 1
fi
echo "every MySQL verification script on disk is accounted for, and every script that measured"
echo "anything reported all assertions held."

