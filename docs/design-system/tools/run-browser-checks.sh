#!/usr/bin/env bash
#
# WIRING FOR THE BROWSER HALF OF THE DESIGN-SYSTEM VERIFICATION.
# `P01-LEDGER-OWN-05` (c) — *"browser checks: still a documented manual run, not wired with
# Playwright in CI"* — and the instrument half of `P01-G8`.
# =================================================================================================
#
# WHAT WAS ACTUALLY MISSING WAS NOT A DECISION. `.github/workflows/ci.yml` carried the reason beside
# the token-level contrast step: *"THE BROWSER HALF IS DELIBERATELY NOT HERE ... Adding that to
# every run is a dependency and a runtime decision for the owner, not something to slip into a
# security sprint. It stays a documented manual run."* That was a fair call in a security sprint and
# it has had the consequence a manual run always has — **it ran at the handover and nothing has run
# it since**, so neither suite's checks have been in force for a single commit. Measured 2026-12-06:
# `render-preview.php` exited 255 on EVERY fixture with *"Class App\Support\DesignSystemAssets not
# found"*, the third time a class extracted out of a Blade view has silently taken these suites down
# (`OrderStatusTone`, `MerchantDashboardAbilities`, now this). **A manual harness decays into an
# unrunnable one, and nothing says so.** That shim is now in `render-preview.php` with the other two.
#
# WHY A NAIVE `run: node browser-checks.cjs` WOULD HAVE BEEN A GREEN NO-OP, which is the part worth
# reading before changing this file. Both suites print `PASS`/`FAIL` per check and **exit 0 either
# way**: the verdict is in the output, not in the status. And a missing fixture does not report as
# missing — the page 404s, has no `.ss-card`, no focus ring and no overflow, so a check against it
# either passes vacuously or fails for a reason that reads like a regression in the thing under
# test. Worse, it has already produced a FALSE GREEN rather than a red: when `OrderStatusTone` broke
# the renders, the suite reported **159/159 against the PREVIOUS run's HTML**, still sitting on disk
# and still being served. So this script reads the verdict out of the output, and carries a
# non-vacuity floor per suite.
#
# REUSES `render-all-fixtures.sh` RATHER THAN RE-DERIVING THE FIXTURE LIST, and that is a
# correctness decision, not tidiness. That script is the only place the full set is written down —
# both suites' docblocks are incomplete and `PHASE-02-TEST-EVIDENCE.md` named `nav2-*` where the
# code reads `nav3-*` — it takes the `orig-*` baselines from the right git revision (`c54b4442`;
# this file's own README says `5f7fbcc4`, and rendering the current view as "orig" would compare the
# redesign with itself), and **it deletes its output directory first**, which is what turns a failed
# render into loud 404s instead of last run's green.
#
# `APP_DEBUG` IS NOT A FACTOR AND THAT IS ASSERTED, NOT ASSUMED. The control is the setting and
# never a subtracted constant (`CLAUDE.md`: a contrast harness measures `span.phpdebugbar-badge` at
# 3.89:1 and reports findings per surface that are not in the product, and the COUNT varies by
# surface, so a harness subtracting a constant is wrong on the next one). These previews are
# rendered by `render-preview.php` OUTSIDE Laravel, so the bar is never injected — and this script
# greps every rendered fixture for `phpdebugbar` and refuses rather than leaving a reader to trust
# that.
#
# usage:  docs/design-system/tools/run-browser-checks.sh
#
# env:    SS_PREVIEW_PORT    loopback port to serve on (default 8099)
#         SS_MIN_DS_CHECKS   non-vacuity floor for the design-system suite (default 60; 66 at handover)
#         SS_MIN_P02_CHECKS  non-vacuity floor for the Phase 02 suite    (default 120; 160 measured
#                            2026-12-13, 159 at handover -- a FLOOR, deliberately not the count)
#         SS_RUN_P02         0 to SKIP the Phase 02 suite. It runs by DEFAULT from 2026-12-13; the
#                            fixture it was waiting on is repaired (see below)
#         SS_CHROMIUM        passed through to the suites
#         SS_KNOWN_OUTCOMES  path to the declared-failure manifest
#                            (default docs/design-system/tools/browser-check-known-outcomes.json)
#
# ---------------------------------------------------------------------------------------------
#  DECLARED FAILURES, IN BOTH DIRECTIONS — and why that is the only honest way to wire this
# ---------------------------------------------------------------------------------------------
#
# The design-system suite is not all-green on the tree it was wired into, and the reason matters:
# three of its checks were keyed on COUNTS taken at the Sprint 01 handover (13 tab stops, 10 row
# actions) and the pilot screen has since gained a keyboard reorder control per record. Two of those
# are now read out of the DOM instead, which is a correction and strictly stronger. The third is a
# claim about the PRE-design-system screen that this harness can no longer reproduce, because both
# fixtures are served today's stylesheets and today's `store-syria-ds.css` has a global
# `:focus-visible` rule the original never had.
#
# **CONVERTING THAT ASSERTION INTO A PRINTED NOTE WAS TRIED AND IS WRONG**, and it is recorded here
# because the next person will reach for it: it removes a safeguard to get a green run, which is
# exactly what a wired harness must never be able to buy. So the assertion stays, the failure is
# DECLARED by label in `browser-check-known-outcomes.json` with its measurement and what would
# close it, and this script asserts the declared set in BOTH directions — an undeclared failure
# fails the run, and so does a declared failure that has started passing. That is the same mechanism
# and the same wording as `.github/known-test-outcomes.json` for the PHPUnit Feature suite, which
# *requires* a resolved entry to be deleted.
#
# ---------------------------------------------------------------------------------------------
#  THE PHASE 02 SUITE NOW RUNS BY DEFAULT — 2026-12-13, and what had to be true first
# ---------------------------------------------------------------------------------------------
#
# THE SWITCH WAS THE ONLY THING LEFT TO FLIP, as the paragraph this replaces predicted. What it was
# waiting for: `<x-ss.figure>` arrived after `fixtures/dashboard-after.php` was written, so the
# fixture supplied no `$ssRevenueFigure` and `App\Support\Metrics\CaveatedFigure`'s own guard threw
# *"Received NULL for Order value"* on every one of the twelve dashboard renders. That fixture now
# builds a REAL `MetricResult` and folds it through the REAL `DashboardOrderValueFigure::make()`, so
# the tile's caveats are the metric's and not a harness's; the duplicate caveat list it has to state
# is ratcheted against the shipped metric by
# `tests/Feature/Merchant/DashboardPreviewFigureCarriesTheRealCaveatsTest`, which RUNS
# `GrossMerchandiseValue` rather than scanning source.
#
# TWO FURTHER DEFECTS HAD TO BE FIXED BEFORE THE SUITE SAID ANYTHING TRUE, and both are the kind a
# green run hides:
#
#   1. `render-preview.php`'s component expander could not see past a compiled echo inside an
#      opening tag. `{{ $attributes }}` — which `figure.blade.php` writes inside its nested
#      `<x-ss.stat ... />` — compiles to `<?php echo e_($attributes); ?>`, and the `>` of that `?>`
#      ended the tag match early, so the stat tag was reported "unclosed", DROPPED, and its literal
#      ` />` left in the page. The fixture rendered, exit 0, and the order-value tile was simply not
#      there. Two further false "unclosed component" warnings came from `figure.blade.php` naming
#      `<x-ss.figure>` inside its own exception strings, and stood beside the real one for as long
#      as the suite was out of CI.
#   2. The preview head omitted `assets/css/customizer.css`, which `layouts/app.blade.php` loads
#      UNCONDITIONALLY and which is the only stylesheet in `public/` that sets
#      `.dash-sidebar.light-sidebar { background: #fff }`. Without it the preview's drawer fell back
#      to `style.css`'s `.dash-sidebar { background: #1c232f }` and this suite reported TEN contrast
#      failures (label `#333333` on `#1c232f`, 1.25:1, at 360/390/768/1024px in both languages)
#      against a surface no merchant sees. That is the shape `CLAUDE.md` warns about twice over: a
#      harness measuring something the product does not render, and a contrast probe reporting a
#      failure the real page does not have.
#
# MEASURED AFTER ALL THREE: 160 passed, 0 failed, and the `phase-02` manifest declares no failure,
# so the both-directions assertion below holds it at zero. `SS_RUN_P02=0` still skips it.

set -uo pipefail

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
cd "$REPO" || exit 1

PORT="${SS_PREVIEW_PORT:-8099}"
MIN_DS="${SS_MIN_DS_CHECKS:-60}"
MIN_P02="${SS_MIN_P02_CHECKS:-120}"
KNOWN="${SS_KNOWN_OUTCOMES:-docs/design-system/tools/browser-check-known-outcomes.json}"

WORK="$(mktemp -d)"
PREVIEW="$WORK/preview"

SERVER_PID=""
cleanup() {
  if [ -n "$SERVER_PID" ] && kill -0 "$SERVER_PID" 2>/dev/null; then
    kill "$SERVER_PID" 2>/dev/null
    wait "$SERVER_PID" 2>/dev/null
  fi
  rm -rf "$WORK"
}
trap cleanup EXIT

fail() { echo "::error::$*"; exit 1; }

# ── 1. THE FIXTURES ─────────────────────────────────────────────────────────────────────────────
echo "== rendering preview fixtures =="

FIXTURE_SET="ds"
[ "${SS_RUN_P02:-1}" = "1" ] && FIXTURE_SET="all"

if ! SS_FIXTURE_SET="$FIXTURE_SET" bash docs/development/phase-2/tools/render-all-fixtures.sh "$PREVIEW" > "$WORK/render.log" 2>&1; then
  tail -40 "$WORK/render.log"
  fail "render-all-fixtures.sh failed. Every fixture is now absent rather than stale (it empties its output directory first), so no suite below could report a false green on old HTML. A 'class not found' here means a class was extracted out of a Blade view and render-preview.php needs the same require the OrderStatusTone / MerchantDashboardAbilities / DesignSystemAssets shims carry."
fi

RENDERED="$(find "$PREVIEW" -maxdepth 1 -name '*.html' | wc -l | tr -d ' ')"
echo "  ${RENDERED} fixtures rendered (set: ${FIXTURE_SET})"

# A render pass that produced almost nothing is the vacuity case one step before the 404s.
MIN_FIXTURES=10
[ "$FIXTURE_SET" = "all" ] && MIN_FIXTURES=40
[ "$RENDERED" -ge "$MIN_FIXTURES" ] || fail "only ${RENDERED} fixtures rendered (expected at least ${MIN_FIXTURES} for set '${FIXTURE_SET}'), so this run would be measuring 404s"

# THE CONTROL IS THE SETTING. See the header.
if grep -rqi 'phpdebugbar' "$PREVIEW"; then
  fail "a rendered fixture contains phpdebugbar markup. These previews render outside Laravel so this should be impossible; if the harness ever renders through the application, exclude .phpdebugbar BY ANCESTOR and state which APP_DEBUG the run used — never subtract a count."
fi
echo "  none carries debug-bar markup (rendered outside Laravel; APP_DEBUG is not a factor here)"

# ── 2. SERVE, AND WAIT FOR AN ANSWER RATHER THAN SLEEPING ───────────────────────────────────────
#
# A flat sleep is how a harness measures a page that has not loaded — the failure CLAUDE.md records
# as "passed having measured LESS, undetectably".
SS_PREVIEW_DIR="$PREVIEW" php -S "127.0.0.1:${PORT}" -t public docs/design-system/tools/preview-server.php \
  > "$WORK/server.log" 2>&1 &
SERVER_PID=$!

FIRST="$(basename "$(find "$PREVIEW" -maxdepth 1 -name '*.html' | sort | head -1)")"
ready=0
for _ in $(seq 1 60); do
  if curl -fsS --max-time 2 "http://127.0.0.1:${PORT}/preview/${FIRST}" > /dev/null 2>&1; then
    ready=1; break
  fi
  kill -0 "$SERVER_PID" 2>/dev/null || break
  sleep 0.2
done

if [ "$ready" -ne 1 ]; then
  echo "--- preview server log ---"; cat "$WORK/server.log" || true
  fail "the preview server never answered on 127.0.0.1:${PORT}"
fi
echo "  preview server answering on 127.0.0.1:${PORT}"

# ── 3. EACH SUITE, WITH ITS VERDICT READ OUT OF ITS OUTPUT ──────────────────────────────────────
STATUS=0

run_suite() {
  # SPLIT, NOT ONE `local` LINE: bash expands every word of a `local` command BEFORE performing
  # any of its assignments, so `out="$WORK/$(basename "$script")"` on the same line read `$script`
  # while it was still unset and `set -u` aborted the function. Measured 2026-12-06 -- and the
  # symptom was the shape worth noting: the suite still ran and still printed its 68 checks, so the
  # output LOOKED like a result while the verdict logic below had been skipped entirely.
  local label="$1"
  local script="$2"
  local floor="$3"
  # ALSO KEPT OUTSIDE THE TEMP DIR, so CI can upload it. The temp directory is removed on exit,
  # and a harness whose output nobody can read after the fact is only half wired: the FAIL lines
  # name measured values, and those are the finding.
  local out="$WORK/$(basename "$script").txt"
  local keep="storage/logs/browser-checks-$(basename "$script" .cjs).txt"

  echo
  echo "== ${label} =="

  if [ ! -f "$script" ]; then
    echo "::error::${script} is missing"
    STATUS=1
    return
  fi

  SS_PREVIEW_BASE="http://127.0.0.1:${PORT}/preview/" node "$script" > "$out" 2>&1
  local node_status=$?

  mkdir -p storage/logs
  cp "$out" "$keep" 2>/dev/null || true

  local passed failed total
  passed="$(grep -cE '^[[:space:]]*PASS' "$out" || true)"
  failed="$(grep -cE '^[[:space:]]*FAIL' "$out" || true)"
  total=$(( passed + failed ))

  # A CRASH IS NOT A VERDICT, AND THE HEADER'S FIRST VERSION OF THIS PARAGRAPH WAS WRONG — measured,
  # which is why it is written down. `browser-checks.cjs` DOES `process.exit(1)` when checks fail
  # (its tail prints `65 PASSED, 3 FAILED` and exits 1), so a non-zero status is usually the
  # verdict. What a status cannot tell you is the difference between "ran and failed" and "died
  # before measuring anything", and the second is the dangerous one: a harness that crashes on a
  # missing element reports as a regression in the thing under test. So the distinction is drawn on
  # the COUNT, not the status — below the non-vacuity floor, a non-zero exit is a crash and is
  # reported as one; above it, the FAIL lines are the result.
  if [ "$node_status" -ne 0 ] && [ "$total" -lt "$floor" ]; then
    tail -40 "$out"
    echo "::error::${label}: the harness exited ${node_status} having reported only ${total} checks (floor ${floor}). That is a crash, not a verdict — the checks it did print are not a result."
    STATUS=1
    return
  fi

  if [ "$failed" -gt 0 ]; then
    grep -E '^[[:space:]]*FAIL' "$out" || true
  fi

  echo "  ${passed} passed, ${failed} failed, ${total} checks"

  if [ "$total" -lt "$floor" ]; then
    echo "::error::${label}: only ${total} checks ran (floor ${floor}). A harness that measured almost nothing passes without checking anything — the same vacuity floor the PHP-lint step carries."
    STATUS=1
    return
  fi

  # THE DECLARED SET, IN BOTH DIRECTIONS. See the header.
  if ! python3 docs/design-system/tools/assert-known-browser-outcomes.py "$KNOWN" "$4" "$out"; then
    STATUS=1
  fi
}

run_suite "design-system suite (browser-checks.cjs)" \
          docs/design-system/tools/browser-checks.cjs "$MIN_DS" design-system

if [ "${SS_RUN_P02:-1}" = "1" ]; then
  run_suite "Phase 02 suite (browser-checks-p02.cjs)" \
            docs/development/phase-2/tools/browser-checks-p02.cjs "$MIN_P02" phase-02
else
  echo
  echo "== Phase 02 suite (browser-checks-p02.cjs): SKIPPED by SS_RUN_P02=0 =="
  echo "  It runs by default since 2026-12-13, when its dashboard-after fixture was repaired to"
  echo "  build a real CaveatedFigure through the real metric layer. Skipping it is an explicit"
  echo "  choice by whoever set SS_RUN_P02=0, not a standing condition of the tree."
fi

echo
if [ "$STATUS" -eq 0 ]; then
  echo "browser checks: all suites passed"
else
  echo "browser checks: FAILED"
fi

exit "$STATUS"
