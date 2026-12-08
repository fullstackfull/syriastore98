#!/usr/bin/env bash
# Renders EVERY preview fixture the two browser-check suites need, into $1.
#
# WHY THIS EXISTS. Both suites are driven from a directory of pre-rendered HTML that is NOT
# committed, and neither suite's docblock lists the full set -- PHASE-02-TEST-EVIDENCE.md named
# `nav2-*` where the code reads `nav3-*`, and said nothing about the `orig-*` baselines at all.
# Reconstructing it by reading failures cost most of an afternoon, twice. A missing fixture does
# not report as missing: it reports as a FAILING CHECK or a harness TypeError, which reads like a
# regression in the thing being tested. This script is the answer to that.
#
# THE `orig-*` BASELINES COME FROM GIT. They are the PRE-REDESIGN pilot screen, whose markup
# (`.tab-pane.active .list-group-item`) no longer exists in the working tree -- the checks compare
# the redesign against it, so rendering the current view as "orig" silently compares it with
# itself.
#
# usage: bash docs/development/phase-2/tools/render-all-fixtures.sh <outDir>
#
# SS_FIXTURE_SET SELECTS WHICH SUITE'S FIXTURES ARE RENDERED: `all` (default), `ds` (the
# design-system suite, `browser-checks.cjs`) or `p02` (the Phase 02 suite, `browser-checks-p02.cjs`).
# Added 2026-12-06 while wiring the suites into CI, for a measured reason rather than a tidy one:
# `set -e` makes this script stop at the FIRST failed render, and the Phase 02 `dashboard-after`
# fixture no longer renders -- `<x-ss.figure>` arrived after the fixture was written, so
# `fixtures/dashboard-after.php` supplies no `$ssRevenueFigure` and
# `App\Support\Metrics\CaveatedFigure`'s own guard throws *"Received NULL for Order value"*. With
# one list and one exit, that rot took the DESIGN-SYSTEM suite's ten fixtures down with it, and
# those ten render perfectly. Splitting the sets lets the half that works be wired and the half
# that does not be named, instead of neither running at all -- which is how both suites came to
# have run exactly once, at the handover.
set -euo pipefail

OUT="${1:?usage: render-all-fixtures.sh <outDir>}"
SET="${SS_FIXTURE_SET:-all}"

case "$SET" in
    all|ds|p02) ;;
    *) echo "render-all-fixtures: SS_FIXTURE_SET must be all, ds or p02 (got '${SET}')" >&2; exit 2;;
esac
cd "$(dirname "$0")/../../../.."

# THE OLD HTML IS DELETED FIRST, AND THAT IS THE POINT OF THIS LINE.
#
# `set -e` makes this script stop on the first failed render, which is correct -- but it leaves
# whatever was rendered LAST TIME sitting in $OUT, and the preview server happily serves it. That
# has already produced the worst kind of result once: moving the status tones into
# `App\Support\OrderStatusTone` broke the harness (no Composer autoloader here), the render exited
# 255, and the browser suite then reported **159/159 against the previous run's HTML**. A false
# green, not a red. PHASE-02-TEST-EVIDENCE records it; WS C hit the same wall with
# `MerchantDashboardAbilities` and is the reason this is now enforced rather than remembered.
#
# With the directory emptied, a failed render leaves the suite with 404s, which fail loudly.
# Guarded on the path being non-empty and not `/`, because this does `rm -rf`.
if [ -n "$OUT" ] && [ "$OUT" != "/" ]; then
    rm -rf -- "${OUT:?}"
fi
mkdir -p "$OUT"

R=docs/design-system/tools/render-preview.php
P2=docs/development/phase-2/tools/previews
PILOT=resources/views/attribute_option/index.blade.php

# The last commit in which the pilot screen still carried its ORIGINAL markup.
#
# TWO CANDIDATES, AND THE FIRST ONE IS NOT ALWAYS REACHABLE — measured 2026-12-06 while wiring the
# browser suites into CI. `c54b4442` is beyond the fetch depth of a SHALLOW clone (`git
# rev-parse --is-shallow-repository` is true in the session container, and in any CI job that does
# not set `fetch-depth: 0`), so `git show` printed *"invalid object name"* and this script exited
# before rendering anything. `5f7fbcc4` — the revision `docs/design-system/tools/README.md` names —
# IS present there and carries the same pre-redesign markup: measured, `tab-pane` and
# `list-group-item` present, zero `ss-*` classes, which is exactly what the before/after checks
# compare the redesign against.
#
# SO IT IS RESOLVED RATHER THAN ASSERTED, and a failure says WHY. Rendering the current view as
# "orig" would compare the redesign with itself and pass, which is why this refuses instead of
# falling back to the working tree.
ORIG_TMP="$(mktemp -d)"
ORIG_COMMIT=""
for __candidate in ${SS_BASELINE_REV:-} c54b4442 5f7fbcc4; do
    [ -n "$__candidate" ] || continue
    if git cat-file -e "${__candidate}:${PILOT}" 2>/dev/null; then
        ORIG_COMMIT="$__candidate"
        break
    fi
done

if [ -z "$ORIG_COMMIT" ]; then
    echo "render-all-fixtures: cannot read ${PILOT} at any known pre-redesign revision." >&2
    echo "  Tried: ${SS_BASELINE_REV:-(SS_BASELINE_REV unset)} c54b4442 5f7fbcc4" >&2
    echo "  This repository is shallow ($(git rev-parse --is-shallow-repository)); in CI set" >&2
    echo "  fetch-depth: 0, or pass SS_BASELINE_REV=<a revision holding the ORIGINAL pilot markup>." >&2
    echo "  NOT falling back to the working tree: that would render the redesign as its own" >&2
    echo "  baseline and every before/after check would pass by comparing a thing with itself." >&2
    exit 4
fi

echo "baseline (orig-*) rendered from ${ORIG_COMMIT}"
git show "${ORIG_COMMIT}:${PILOT}" > "${ORIG_TMP}/index.blade.php"

# ---- design-system suite (browser-checks.cjs) ----
if [ "$SET" = "all" ] || [ "$SET" = "ds" ]; then
php $R "$PILOT" en full   "$OUT/new-en-full.html"       light
php $R "$PILOT" ar full   "$OUT/new-ar-full.html"       light
php $R "$PILOT" en empty  "$OUT/new-en-empty.html"      light
php $R "$PILOT" ar empty  "$OUT/new-ar-empty.html"      light
php $R "$PILOT" en noperm "$OUT/new-en-noperm.html"     light
php $R "$PILOT" en full   "$OUT/new-en-full-dark.html"  dark
php $R "$PILOT" ar full   "$OUT/new-ar-full-dark.html"  dark
php $R "$PILOT" en empty  "$OUT/new-en-empty-dark.html" dark
php $R "${ORIG_TMP}/index.blade.php" en full "$OUT/orig-en-full.html"      light
php $R "${ORIG_TMP}/index.blade.php" en full "$OUT/orig-en-full-dark.html" dark
fi

# ---- Phase 02 suite (browser-checks-p02.cjs) ----
if [ "$SET" = "all" ] || [ "$SET" = "p02" ]; then
for loc in en ar; do
  for st in full empty noperm; do
    for th in light dark; do
      php $R "$P2/dashboard-after.blade.php" "$loc" "$st" "$OUT/after-$loc-$st-$th.html" "$th"
    done
  done
done

php $R "$P2/components.blade.php" en full   "$OUT/comp-en-light.html"  light
php $R "$P2/components.blade.php" ar full   "$OUT/comp-ar-light.html"  light
php $R "$P2/components.blade.php" en noperm "$OUT/comp-en-errors.html" light

# nav2-* is the LEGIBILITY pass (section 9), nav3-* the ZONES pass (section 10 and 14).
for loc in en ar; do
  for th in light dark; do
    php $R "$P2/sidebar-nav.blade.php" "$loc" full   "$OUT/nav2-$loc-$th-full.html"   "$th"
    php $R "$P2/sidebar-nav.blade.php" "$loc" full   "$OUT/nav3-$loc-$th-full.html"   "$th"
    php $R "$P2/sidebar-nav.blade.php" "$loc" bgoff  "$OUT/nav2-$loc-$th-bgoff.html"  "$th"
    php $R "$P2/sidebar-nav.blade.php" "$loc" noperm "$OUT/nav2-$loc-$th-noperm.html" "$th"
  done
done
fi

rm -rf "$ORIG_TMP"
echo
echo "rendered $(ls "$OUT" | wc -l) fixtures into $OUT"
echo "now:  SS_PREVIEW_DIR=$OUT php -S 127.0.0.1:8099 -t public docs/design-system/tools/preview-server.php &"
echo "      node docs/design-system/tools/browser-checks.cjs"
echo "      node docs/development/phase-2/tools/browser-checks-p02.cjs"
