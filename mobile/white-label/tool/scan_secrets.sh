#!/usr/bin/env bash
#
# Local secret scan with gitleaks 8.30.1 (idempotent; nothing leaves the machine).
#   ./tool/scan_secrets.sh
# Installs the pinned release into ${GITLEAKS_DIR:-$HOME/.sdk/bin} after checking
# the archive against the SHA-256 PINNED BELOW (not one fetched next to the
# download), then scans the working tree and the git history with
# .gitleaks.toml and --redact=100 (a finding is never echoed).
#
# Exit codes: 0 clean · 1 findings · 2 the scan could not run (unsupported
# platform, failed download or checksum, binary not executable).
set -Eeuo pipefail
# Under set -e a failing mkdir/mktemp/cd would exit 1 - the code for "findings".
# Anything that is not an explicit result below means "could not scan".
trap 'echo "[scan] unexpected failure (line ${LINENO}); the scan did not complete" >&2; exit 2' ERR

V="8.30.1"

# SHA-256 of each release archive, copied from the v8.30.1 release's
# gitleaks_8.30.1_checksums.txt. Updating V means updating these four lines
# from a source you trust, in the same commit.
sha_for() {
  case "$1" in
    linux_x64)    echo "551f6fc83ea457d62a0d98237cbad105af8d557003051f41f3e7ca7b3f2470eb" ;;
    linux_arm64)  echo "e4a487ee7ccd7d3a7f7ec08657610aa3606637dab924210b3aee62570fb4b080" ;;
    darwin_x64)   echo "dfe101a4db2255fc85120ac7f3d25e4342c3c20cf749f2c20a18081af1952709" ;;
    darwin_arm64) echo "b40ab0ae55c505963e365f271a8d3846efbc170aa17f2607f13df610a9aeb6a5" ;;
  esac
}

# SHA-256 of a file: GNU coreutils (Linux) or shasum (stock macOS).
sha256_of() {
  if command -v sha256sum >/dev/null 2>&1; then sha256sum "$1" | cut -d' ' -f1
  elif command -v shasum >/dev/null 2>&1; then shasum -a 256 "$1" | cut -d' ' -f1
  else return 127
  fi
}

case "$(uname -s)" in Linux) os=linux ;; Darwin) os=darwin ;; *) os="" ;; esac
case "$(uname -m)" in x86_64|amd64) arch=x64 ;; arm64|aarch64) arch=arm64 ;; *) arch="" ;; esac
platform="${os}_${arch}"
want="$(sha_for "$platform" || true)"

dir="${GITLEAKS_DIR:-${HOME:-/root}/.sdk/bin}"
bin="${dir}/gitleaks"
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

if [ ! -x "$bin" ] || [ "$("$bin" version 2>/dev/null || true)" != "$V" ]; then
  if [ -z "$want" ]; then
    echo "[scan] no pinned gitleaks ${V} build for $(uname -s) $(uname -m);" >&2
    echo "[scan] install gitleaks ${V} yourself and run it with GITLEAKS_DIR=<dir containing it>." >&2
    exit 2
  fi
  echo "[scan] installing gitleaks ${V} (${platform}) into ${dir}"
  mkdir -p "$dir"
  tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' EXIT
  asset="gitleaks_${V}_${platform}.tar.gz"
  curl -fsSL --retry 3 -o "${tmp}/g.tgz" \
    "https://github.com/gitleaks/gitleaks/releases/download/v${V}/${asset}" \
    || { echo "[scan] download failed" >&2; exit 2; }
  got="$(sha256_of "${tmp}/g.tgz")" || { echo "[scan] neither sha256sum nor shasum is available; cannot verify the download" >&2; exit 2; }
  if [ "$got" != "$want" ]; then
    echo "[scan] SHA-256 of ${asset} does not match the pinned value; not installing" >&2
    exit 2
  fi
  tar -xzf "${tmp}/g.tgz" -C "$dir" gitleaks
fi

if [ "$("$bin" version 2>/dev/null || true)" != "$V" ]; then
  echo "[scan] ${bin} does not run on this machine (expected version ${V})" >&2
  exit 2
fi

cd "$root"
# gitleaks exits 1 for a tool error too, so findings get their own code (7)
# and anything else non-zero is reported as "could not scan", never as a leak.
leaks=7
status=0
scan() { # $1 = label, rest = gitleaks arguments
  local label="$1" rc=0; shift
  echo "[scan] ${label}"
  "$bin" "$@" . --config .gitleaks.toml --redact=100 --no-banner --exit-code "$leaks" || rc=$?
  if [ "$rc" -eq "$leaks" ]; then
    status=1
  elif [ "$rc" -ne 0 ]; then
    echo "[scan] ${label}: gitleaks failed to run (exit ${rc})" >&2
    [ "$status" -eq 1 ] || status=2
  fi
}
scan "working tree" dir
# gitleaks logs a git failure (e.g. "dubious ownership" on a checkout owned by
# another user) and still exits 0 after "0 commits scanned", which would read
# as a clean history. Make sure there is history git can actually read.
if commits="$(git -C "$root" rev-list --count HEAD 2>/dev/null)" && [ "${commits:-0}" -gt 0 ]; then
  # .gitleaks-baseline.json lists findings that are already in the PUBLIC history
  # (client-side identifiers of the former merchant, one fake key in a test); the
  # history is not rewritten (owner directive D-023), so they are recorded, not
  # ignored: anything new still fails the scan.
  #
  # The baseline's fingerprints (and its Commit field) contain commit SHAs. A
  # rebase, an amend or a rebase-merge of the branch gives those commits new
  # SHAs and the same findings then show up as new (exit 1), although nothing
  # new leaked. That is by design (history is not rewritten without the owner's
  # authorisation; a merge commit or a squash merge keeps the SHAs). After an
  # authorised rewrite, regenerate the file from the rewritten history:
  #   gitleaks git --report-format json --report-path .gitleaks-baseline.json --redact
  # review the list (every entry must be a known client-side identifier or the
  # one fake test key), and commit it with the rewrite.
  scan "git history" git --baseline-path .gitleaks-baseline.json
else
  echo "[scan] git history is unreadable or empty (ownership/safe.directory?); it was NOT scanned" >&2
  [ "$status" -eq 1 ] || status=2
fi
exit "$status"
