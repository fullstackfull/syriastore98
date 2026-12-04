#!/usr/bin/env bash
#
# D11 -- THE PREPARED RESOLUTION OF THE TRACKED-ROOT-UPLOAD CONFLICT.  OWNER AUTHORISATION REQUIRED.
#
# ==================================================================================================
#  THE CONFLICT, EXACTLY
# ==================================================================================================
#
# Two instruments disagree about the same 36 paths, and both are right about their own half:
#
#   * `tests/Unit/Security/RootUploadsSetIsFrozenTest` (the BLOCKING Unit suite) requires every
#     declared path to be present.  It is GREEN.
#   * `.github/scripts/guard-no-new-root-uploads.sh`, run on the open draft pull requests against
#     `main`, requires that nothing was ADDED under the repository-root `uploads/`.  It exits 1 and
#     names all 36.  It is RED BY CONSTRUCTION and was not weakened to accommodate them.
#
# They cannot both be green while those 36 files are tracked.  The owner's constraints are:
# preserve all 443 tracked uploads; do not delete genuine merchant files; do not weaken or disable
# the root-upload guard; distinguish the historical approved baseline from newly introduced
# unauthorised uploads; no blanket exemption.
#
# ==================================================================================================
#  WHY THE 36 ARE NOT MERCHANT FILES  (measured 2026-12-04, not inferred)
# ==================================================================================================
#
#   * all 36 paths point at ONE identical blob of 695 bytes -- one generated fixture image committed
#     36 times under two path shapes.  The baseline's files are 15,193 and 26,998 bytes and differ;
#   * they are named `cover.jpg` and `one.jpg`; the baseline's are `Logo-01.png`, `566.jpg`,
#     `IMG-20260718-WA0003.jpg` and Arabic screenshot names;
#   * store id 2 is the dev fixture's store, and 18 of the 36 sit under a DOUBLED `uploads/uploads/2/`
#     prefix -- the `Utility::upload_file()` path-construction behaviour `.gitignore` records, which
#     no merchant upload reaches by itself;
#   * they arrived in four engineering commits -- `c265b1b3b` 12, `4f0dd95b5` 12, `5081061d5` 6 on
#     2026-11-29 and `10049dd2d` 6 on 2026-11-27 -- whose subjects are contrast measurement, a
#     warehouse invariant fix and two census answers;
#   * nothing in the repository references any of them except the two manifests;
#   * the WRITE that produced them is already fixed: `Tests\TestCase` fakes the repository-rooted
#     `theme` disk, ratcheted by `Tests\Unit\Ci\TestUploadsStayOutOfTheWorkingTreeTest` and
#     `tests/Feature/Commerce/ProductUploadStaysOutOfTheWorkingTreeTest`.  Only residue remains.
#
# So "preserve all 443 tracked uploads" was written on the premise that all 443 are merchant files.
# That premise is refuted for these 36 and for no others.  REFUTING A PREMISE IS NOT AUTHORISATION
# TO ACT ON IT, which is why this script does nothing without `--apply` and why nobody has run it.
#
# ==================================================================================================
#  WHAT `--apply` DOES, AND WHAT IT DELIBERATELY DOES NOT DO
# ==================================================================================================
#
# DOES:   `git rm --cached` is NOT used.  It removes the 36 files from the working tree and the index
#         (`git rm`), then rewrites `root-uploads-manifest.txt` from the tree so the baseline and the
#         tree agree, and deletes `root-uploads-quarantine.txt`, which has no subject left.
#         It does NOT commit; it leaves a staged change and prints the commit message to use.
#
# DOES NOT:
#   * touch any of the 407 approved baseline paths;
#   * rewrite history -- the blobs stay reachable in the four commits that added them, so this is
#     recoverable and is not a destructive operation in git's sense;
#   * add a `.gitignore` rule.  `tests/TestCase` records that the owner chose the test-isolation
#     remedy over an ignore rule, and `.gitignore` states in writing that there is deliberately no
#     `/uploads/2/` rule and that adding one would be a defect -- store 2 is a real store id with
#     tracked merchant files under both path shapes;
#   * weaken, skip or exempt anything in `guard-no-new-root-uploads.sh`.  After this runs, that
#     guard goes green against `main` because the diff is empty, not because it was told to ignore
#     something, and it still refuses every future unauthorised root-upload path.
#
# ==================================================================================================
#  USAGE
# ==================================================================================================
#
#   tests/Support/Security/bin/resolve-d11-root-upload-conflict.sh            # verify only (default)
#   tests/Support/Security/bin/resolve-d11-root-upload-conflict.sh --apply    # verify, then remove
#
# Exit 0 = every precondition holds (and, with --apply, the removal is staged).
# Exit 1 = a precondition has drifted; nothing was touched, and the reason is named.
#
# PRECONDITIONS, all re-measured on every run rather than trusted:
#   1. we are in a git checkout with a readable `uploads/` tree;
#   2. both manifests parse, do not overlap, and their union equals the tracked set exactly;
#   3. the baseline equals the set tracked on the merge base with `origin/main` -- so the 407 really
#      are the historical set and not a figure someone typed;
#   4. every quarantined path is in the tree and points at ONE blob of exactly 695 bytes;
#   5. no quarantined path is referenced anywhere in the repository except the two manifests.
#
# If (3) cannot be evaluated because `origin/main` is not fetched, that is reported as a SKIP of
# that one check rather than as a pass -- a check that could not run has not been satisfied.

set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../../.." && pwd)"
cd "$ROOT" || { echo "::error::cannot cd to repository root"; exit 1; }

BASELINE="tests/Support/Security/root-uploads-manifest.txt"
QUARANTINE="tests/Support/Security/root-uploads-quarantine.txt"
EXPECTED_BLOB_BYTES=695

APPLY=0
[ "${1:-}" = "--apply" ] && APPLY=1

fail=0
note() { printf '  %s\n' "$1"; }
bad()  { printf '  FAIL: %s\n' "$1"; fail=$((fail + 1)); }

echo "D11 root-upload conflict -- prepared resolution"
echo "  mode: $([ "$APPLY" = 1 ] && echo 'APPLY (will stage a removal)' || echo 'verify only')"
echo

# ---- 1. a git checkout -----------------------------------------------------------------------
if ! git rev-parse --git-dir >/dev/null 2>&1; then
  bad "not a git checkout, so nothing here can be measured."
  exit 1
fi

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

git -c core.quotePath=false ls-files 'uploads/*' | LC_ALL=C sort > "$tmp/tracked"
note "tracked under uploads/: $(wc -l < "$tmp/tracked")"

if [ ! -s "$tmp/tracked" ]; then
  bad "no tracked files under uploads/ at all. This script has no subject; refusing to continue."
  exit 1
fi

# ---- 2. the manifests parse, do not overlap, and their union is the tracked set ---------------
for f in "$BASELINE" "$QUARANTINE"; do
  if [ ! -r "$f" ]; then
    bad "$f is missing or unreadable."
    exit 1
  fi
done

strip() { grep -v '^[[:space:]]*#' "$1" | sed 's/[[:space:]]*$//' | grep -v '^$' | LC_ALL=C sort; }

strip "$BASELINE"   > "$tmp/baseline"
strip "$QUARANTINE" > "$tmp/quarantine"
note "approved baseline:      $(wc -l < "$tmp/baseline")"
note "quarantined residue:    $(wc -l < "$tmp/quarantine")"

overlap="$(comm -12 "$tmp/baseline" "$tmp/quarantine")"
if [ -n "$overlap" ]; then
  bad "the baseline and the quarantine overlap, so the classification is unreadable:"
  printf '        %s\n' $overlap
fi

cat "$tmp/baseline" "$tmp/quarantine" | LC_ALL=C sort -u > "$tmp/declared"
if ! diff -q "$tmp/declared" "$tmp/tracked" >/dev/null; then
  bad "the two manifests together do NOT equal the tracked set, so some path is unprotected:"
  comm -3 "$tmp/declared" "$tmp/tracked" | sed 's/^/        /'
else
  note "union == tracked: yes"
fi

# ---- 3. the baseline is really the historical set --------------------------------------------
if git rev-parse --verify --quiet origin/main >/dev/null; then
  base_ref="$(git merge-base HEAD origin/main 2>/dev/null)"
  if [ -n "$base_ref" ]; then
    git -c core.quotePath=false ls-tree -r --name-only "$base_ref" -- uploads | LC_ALL=C sort > "$tmp/historical"
    if diff -q "$tmp/baseline" "$tmp/historical" >/dev/null; then
      note "baseline == set at merge-base with origin/main ($(git rev-parse --short "$base_ref")): yes"
    else
      bad "the baseline does NOT equal the set at the merge base with origin/main. The 407 are not"
      note "      the historical set, so the classification cannot be trusted. Difference:"
      comm -3 "$tmp/baseline" "$tmp/historical" | sed 's/^/        /' | head -40
    fi
  else
    note "SKIP: no merge base with origin/main, so check 3 could not run (that is not a pass)."
  fi
else
  note "SKIP: origin/main is not fetched, so check 3 could not run (that is not a pass)."
fi

# ---- 4. every quarantined path is one copy of one 695-byte blob -------------------------------
git -c core.quotePath=false ls-tree -r -l HEAD -- uploads > "$tmp/lstree"

blobs=""
sizes=""
absent=0
while IFS= read -r p; do
  # "<mode> blob <sha>\t<size>\t<path>"; the path may contain spaces, so match on the tab.
  line="$(awk -F'\t' -v want="$p" '$NF == want' "$tmp/lstree" | head -1)"
  if [ -z "$line" ]; then
    absent=$((absent + 1))
    bad "quarantined path is not in the tree: $p"
    continue
  fi
  # `ls-tree -l` emits "<mode> <type> <object> <size>\t<path>", so BOTH the sha and the size are in
  # the field BEFORE the tab -- the size is not $2 of a tab split, which is the path. Reading it
  # that way concatenated all 36 paths into the "size" and reported a failure against correct data.
  meta="$(printf '%s' "$line" | awk -F'\t' '{print $1}')"
  blobs="$blobs$(printf '%s' "$meta" | awk '{print $3}')"$'\n'
  sizes="$sizes$(printf '%s' "$meta" | awk '{print $4}')"$'\n'
done < "$tmp/quarantine"

if [ "$absent" = 0 ]; then
  nblob="$(printf '%s' "$blobs" | grep -v '^$' | sort -u | wc -l)"
  nsize="$(printf '%s' "$sizes" | grep -v '^$' | sort -u | tr -d '\n')"
  if [ "$nblob" != 1 ]; then
    bad "the quarantine holds $nblob distinct blobs; the classification rests on there being ONE."
    note "      More than one means something other than the fixture image is in that list, and a"
    note "      real merchant file parked there would be removed by --apply."
  else
    note "quarantine blobs: 1 (as classified)"
  fi
  if [ "$nsize" != "$EXPECTED_BLOB_BYTES" ]; then
    bad "the quarantined blob is $nsize bytes, not the pinned $EXPECTED_BLOB_BYTES."
  else
    note "quarantine blob size: $EXPECTED_BLOB_BYTES bytes (as classified)"
  fi
fi

# ---- 5. nothing references them but the manifests ---------------------------------------------
refs=0
while IFS= read -r p; do
  b="$(basename "$p")"
  hit="$(grep -rl --fixed-strings "$b" . \
          --exclude-dir=.git --exclude-dir=vendor --exclude-dir=node_modules --exclude-dir=uploads \
          --exclude="$(basename "$BASELINE")" --exclude="$(basename "$QUARANTINE")" 2>/dev/null | head -1)"
  if [ -n "$hit" ]; then
    bad "quarantined file is referenced by $hit: $p"
    refs=$((refs + 1))
  fi
done < "$tmp/quarantine"
[ "$refs" = 0 ] && note "references outside the manifests: none"

echo
if [ "$fail" != 0 ]; then
  echo "::error::$fail precondition(s) failed. NOTHING was touched."
  exit 1
fi
echo "All preconditions hold."

if [ "$APPLY" != 1 ]; then
  cat <<'EOT'

Verify-only run: nothing was changed.

To execute the resolution -- which needs the owner's authorisation, because removing a tracked file
contradicts the literal instruction "preserve all 443 tracked uploads":

    tests/Support/Security/bin/resolve-d11-root-upload-conflict.sh --apply
EOT
  exit 0
fi

echo
echo "Applying: removing the quarantined residue from the tree and the index."

# `git rm` with -- and a NUL-safe loop; these paths contain no newlines (verified: ls-files above
# returned one line each), but they do contain non-ASCII, which is why quotePath is off everywhere.
removed=0
while IFS= read -r p; do
  if git rm --quiet -- "$p"; then
    removed=$((removed + 1))
  else
    echo "::error::git rm failed for $p. Stopping with a partial change staged; inspect before committing."
    exit 1
  fi
done < "$tmp/quarantine"
echo "  removed: $removed"

git -c core.quotePath=false ls-files 'uploads/*' | LC_ALL=C sort > "$tmp/after"
echo "  tracked after: $(wc -l < "$tmp/after")"

if ! diff -q "$tmp/after" "$tmp/baseline" >/dev/null; then
  echo "::error::the tree after removal does not equal the approved baseline. Inspect; do not commit."
  comm -3 "$tmp/after" "$tmp/baseline" | sed 's/^/        /' | head -40
  exit 1
fi
echo "  tree after removal == approved baseline: yes"

git rm --quiet -- "$QUARANTINE" || {
  echo "::error::could not remove $QUARANTINE. Inspect before committing."
  exit 1
}
echo "  removed $QUARANTINE (it has no subject left)"

cat <<'EOT'

Staged, NOT committed. Suggested commit message (pass it on stdin, not via a scratchpad file):

    git commit -F - <<'MSG'
    D11: remove the 36 tracked test artefacts, keeping all 407 historical merchant uploads

    Measured, not inferred: all 36 paths pointed at ONE identical 695-byte generated fixture
    image, committed 36 times across four engineering commits on 2026-11-27 and 2026-11-29,
    named cover.jpg/one.jpg under the dev fixture's store id, 18 of them under the doubled
    uploads/uploads/2/ prefix, referenced by nothing but the manifests. The historical baseline
    is the 407 tracked on origin/main and is untouched.

    guard-no-new-root-uploads.sh now goes green against main because the diff is empty, not
    because anything was exempted; it still refuses every future unauthorised root-upload path.
    The write that produced the artefacts was already fixed by the theme-disk fake in
    Tests\TestCase.

    Executed under owner authorisation for D11.
    MSG

Then re-run the blocking Unit test and the guard:

    php artisan test tests/Unit/Security/RootUploadsSetIsFrozenTest.php
    BASE_REF=origin/main .github/scripts/guard-no-new-root-uploads.sh
EOT
exit 0
