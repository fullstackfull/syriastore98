#!/usr/bin/env bash
#
# Fails if the pull request modifies any VENDORED module under packages/workdo/.
#
# WHY. The WorkDo addon modules are vendored third-party code from a commercial upstream.
# Editing them in place is unrecoverable in practice: the change is silently reverted by
# the next upstream module update, and there is no patch record of what was changed or
# why. The governing principle for this phase is PRESERVE first, and these modules are
# the single largest body of functionality in the platform.
#
# A genuine fix that appears to need a module file almost always belongs in the host
# application instead (a Policy, a FormRequest, a Gate, a scope, or a route-level
# middleware). If it truly cannot, it is an owner decision about forking the module, not
# a change to slip into a security PR.
#
# FIRST-PARTY MODULES ARE EXEMPT, BY NAME, AND ONLY BY NAME.
#
# The directory is the loader's, not the vendor's: App\Providers\PackageServiceProvider
# discovers addons by scanning packages/workdo/<Name>, so a module this project WRITES has
# nowhere else to live without rewriting the loader. LynomiaChat is such a module -- new
# in this repository, with no upstream counterpart, so there is no upstream update to
# revert it and no vendor patch record to lose. Every reason in the paragraph above is
# about code we did not write, and none of them is true of code we did.
#
# The exemption is an allowlist of exact directory names, deliberately not a pattern: a
# new vendored module cannot fall into it by accident, and adding one is a visible edit to
# this file. Everything outside the list still fails, including an edit to a vendored
# module made in the same commit as a legitimate first-party one.
#
# Usage: .github/scripts/guard-no-workdo-changes.sh <base-ref> [repo-root]
set -euo pipefail

BASE="${1:-}"
ROOT="${2:-.}"

printf 'Guard: packages/workdo/ is unmodified\n'

if [[ -z "${BASE}" ]]; then
    printf '  SKIP: no base ref given, so there is no diff to inspect.\n'
    exit 0
fi

cd "${ROOT}"

# ------------------------------------------------------------------------------------------
# A PATHSPEC THAT CANNOT MATCH IS NOT AN EMPTY DIFF EITHER.
#
# `git diff -- 'packages/workdo/'` resolves its pathspec RELATIVE TO THE CURRENT DIRECTORY, and
# ROOT defaults to `.`. So a run from anywhere but the repository root diffed a path that cannot
# exist and printed "OK: no changes under packages/workdo/", exit 0, with a vendored file really
# modified. MEASURED in a synthetic repository rather than reasoned about: from `app/`, with one
# vendored file edited and the correct base ref, this guard said OK.
#
# `ci.yml` passes `.` from the checkout root, so the SHIPPED invocation was never wrong. What was
# wrong is the one this guard'"'"'s evidence actually rests on: `P05-21` records the guard as having
# been *"run by hand against the merge-base on this head"*, and a by-hand run is made from wherever
# the operator happens to be standing. It is the third cause of the failure the block below names
# twice -- a pathspec that cannot match, rather than a diff that cannot be computed.
#
# Held in both directions by tests/Unit/Ci/WorkdoGuardRefusesWhatItClaimsTest, which executes this
# script against repositories it builds: the subdirectory run must refuse a vendored edit AND must
# still pass a clean tree.
# ------------------------------------------------------------------------------------------
if ! TOPLEVEL="$(git rev-parse --show-toplevel 2>/dev/null)" || [[ -z "${TOPLEVEL}" ]]; then
    printf '  FAIL: %s is not inside a git work tree, so the diff this guard needs cannot be\n' "$(pwd)" >&2
    printf '        computed. A guard that cannot see the diff must not report success.\n' >&2
    exit 1
fi

cd "${TOPLEVEL}"

if ! git rev-parse --verify --quiet "${BASE}" >/dev/null; then
    printf '  FAIL: base ref %s is not available. Fetch it before running this guard;\n' "${BASE}" >&2
    printf '        a guard that cannot see the diff must not report success.\n' >&2
    exit 1
fi

# First-party modules written by this project. Exact directory names only.
FIRST_PARTY_MODULES=(
    LynomiaChat
)


# ------------------------------------------------------------------------------------------
# A DIFF THAT CANNOT BE COMPUTED IS NOT AN EMPTY DIFF.
#
# The `rev-parse --verify` above is NOT sufficient, and believing it was is what made this
# guard able to pass while a violating change was present. `--verify` succeeds for any
# object PRESENT in the store, whether or not the graph can be walked to it. A three-dot
# diff needs a MERGE BASE, and a truncated history has none -- git then says
# `fatal: <base>...HEAD: no merge base`, the `|| true` below turned that into an empty
# result, and an empty result reads as "nothing changed".
#
# MEASURED, in a synthetic repository, not reasoned about: with a full clone the diff
# correctly names the violating file; after `git fetch --no-tags --depth=1 origin main` --
# the exact command `ci.yml` ran one step earlier in this same job -- `rev-parse --verify`
# STILL RESOLVES, `git merge-base` prints nothing, the diff dies with `no merge base`, and
# the guard printed `OK` and exited 0. See docs/security/P01-SECURITY-WORK-QUEUE.md S52.
#
# So the merge base is now a PREMISE, checked and named, and the diff's exit status is
# honoured instead of discarded.
# ------------------------------------------------------------------------------------------
# THREE THINGS, each of which an adversarial review reproduced against the previous version
# of this block. All three were found by TRYING TO BREAK IT rather than by reading it.
#
# `--no-renames` -- WITHOUT IT THIS GUARD COULD BE BYPASSED COMPLETELY. `diff.renames` defaults
# to true, and `--name-only` prints only a rename's DESTINATION. So `git mv` of a vendored file
# (or of a whole vendored module) INTO the exempt `packages/workdo/LynomiaChat/` tree shows as
# one path, the first-party `grep -v` below strips it, and the guard printed
# "OK: no changes under packages/workdo/" while the vendored file no longer existed. Measured:
# `git mv packages/workdo/AdditionalCustomFields packages/workdo/LynomiaChat/...` produced 52
# R100 entries, an empty `git ls-tree` for the original module, and exit 0. With
# `--no-renames` both sides print and the guard fails. This was PRE-EXISTING, and it is fixed
# here because the sentence this script's header makes -- everything outside the list still
# fails -- was not what the code did.
#
# STDOUT ONLY. The previous version captured `2>&1`, which folds git's WARNINGS into the
# variable that is then read as a list of paths. `git diff` warns and still exits 0, so the
# `if !` never fires and every warning line became a phantom changed path. Reproduced two ways:
# `warning: origin/main...HEAD: multiple merge bases` (two merge bases, an ordinary
# criss-cross), and `warning: exhaustive rename detection was skipped due to too many files`
# at 1001 candidates -- the second one DEFEATS THE FIRST-PARTY EXEMPTION, because the grep
# strips the real paths but not the warning, so a change confined to LynomiaChat failed with
# "packages/workdo/ WAS MODIFIED". That was a defect introduced by the previous fix.
#
# THE DIFF IS THE PREMISE, not `git merge-base`. `git merge-base` with no common ancestor
# exits 1 and prints NOTHING, so the old "git said: %s" was always blank on its most common
# failure path -- a shrug, in a change whose whole thesis is that a named reason beats one.
# `git diff A...HEAD` is the thing we actually need and it DOES explain itself
# (`fatal: <base>...HEAD: no merge base`), so it is checked directly and its own words are
# reported. See docs/security/P01-SECURITY-WORK-QUEUE.md S52 and S54.
if ! CHANGED="$(git diff --no-renames --name-only "${BASE}"...HEAD -- 'packages/workdo/' 2>/dev/null)"; then
    DIFF_ERR="$(git diff --no-renames --name-only "${BASE}"...HEAD -- 'packages/workdo/' 2>&1 >/dev/null || true)"
    printf '  FAIL: the diff against %s could not be computed, so this guard could not be\n' "${BASE}" >&2
    printf '        evaluated. git said: %s\n' "${DIFF_ERR:-(nothing)}" >&2
    if ! git merge-base "${BASE}" HEAD >/dev/null 2>&1; then
        printf '        There is no merge base between %s and HEAD.\n' "${BASE}" >&2
    fi
    case "$(git rev-parse --is-shallow-repository 2>/dev/null || printf 'unknown')" in
        true)
            printf '        THE CLONE IS SHALLOW, so the history was truncated. Look for a\n' >&2
            printf '        `git fetch --depth=...` in an EARLIER STEP of this same job.\n' >&2
            ;;
        false)
            printf '        The clone is NOT shallow, so this is not a truncation: the two\n' >&2
            printf '        histories are probably unrelated (a re-created branch, a force-push).\n' >&2
            ;;
        *)
            printf '        Whether the clone is shallow could NOT be determined, so the cause is\n' >&2
            printf '        unknown -- which is not the same as absent.\n' >&2
            ;;
    esac
    printf '        A guard that cannot see the diff must not report success.\n' >&2
    exit 1
fi

for module in "${FIRST_PARTY_MODULES[@]}"; do
    CHANGED="$(printf '%s\n' "${CHANGED}" | grep -v "^packages/workdo/${module}/" || true)"
done

# grep -v on empty input leaves an empty line behind; strip blanks so the test below is honest.
CHANGED="$(printf '%s\n' "${CHANGED}" | sed '/^[[:space:]]*$/d' || true)"

if [[ -n "${CHANGED}" ]]; then
    cat >&2 <<'MSG'

================================================================================
packages/workdo/ WAS MODIFIED. Refusing to proceed.

These addon modules are vendored third-party code. An in-place edit is
silently reverted by the next upstream update and leaves no patch record.
(First-party modules are exempt by name; see the allowlist in this script.)

Put the fix in the host application instead -- a Policy, FormRequest, Gate,
query scope or route middleware. If that is genuinely impossible, forking the
module is an owner decision, not part of a security PR.

Files changed:
MSG
    printf '  %s\n' "${CHANGED}" >&2
    printf '================================================================================\n' >&2
    exit 1
fi

printf '  OK: no changes under packages/workdo/ outside first-party modules.\n'
