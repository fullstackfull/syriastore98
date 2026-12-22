#!/usr/bin/env bash
#
# Scenario tests for the archive-checksum check in tool/setup_dev_env.sh (CI-2).
# No network: a `curl` shim on PATH hands the installer a local file. Needs
# Linux x86_64 (the only platform the installer downloads for), tar with xz,
# and a writable temp dir. Exit 0 all scenarios passed · 1 a scenario failed ·
# 3 the environment cannot run them (reported, never a silent pass).
#
#   ./tool/test_setup_checksum.sh
set -uo pipefail

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
script="${repo_root}/tool/setup_dev_env.sh"

if [ "$(uname -s)" != "Linux" ] || [ "$(uname -m)" != "x86_64" ]; then
  echo "[test] needs Linux x86_64 (this is $(uname -s) $(uname -m))" >&2; exit 3
fi
for tool in tar xz sha256sum; do
  command -v "$tool" >/dev/null 2>&1 || { echo "[test] needs $tool" >&2; exit 3; }
done

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
fails=0; total=0

# --- fixtures --------------------------------------------------------------
mkdir -p "$work/stub/flutter/bin/cache" "$work/shim"
cat > "$work/stub/flutter/bin/flutter" <<'STUB'
#!/bin/sh
case "$1" in
  --version) echo "Flutter 3.47.7 (stub)";;
  *) echo "stub flutter $*";;
esac
exit 0
STUB
chmod +x "$work/stub/flutter/bin/flutter"
echo '{"frameworkVersion": "3.47.7"}' > "$work/stub/flutter/bin/cache/flutter.version.json"
tar -cJf "$work/good.tar.xz" -C "$work/stub" flutter
head -c 4096 /dev/urandom > "$work/bad.tar.xz"
good_sha="$(sha256sum "$work/good.tar.xz" | cut -d' ' -f1)"

# curl shim: copies $SHIM_FILE to the -o target, and records that it ran.
cat > "$work/shim/curl" <<'SHIM'
#!/bin/sh
out=""
while [ $# -gt 0 ]; do
  case "$1" in -o) out="$2"; shift;; esac
  shift
done
echo called >> "$SHIM_LOG"
cp "$SHIM_FILE" "$out"
SHIM
chmod +x "$work/shim/curl"

# run <name> <expected exit 0|nonzero> <archive> [env assignments...] -> sets $out, $code, $home
run() {
  home="$work/home.$total"; mkdir -p "$home"
  : > "$work/shim.log"
  out="$(cd "$repo_root" && env -i HOME="$home" PATH="$work/shim:/usr/bin:/bin" \
    SHIM_FILE="$3" SHIM_LOG="$work/shim.log" FLUTTER_SDK_DIR="$home/sdk" "${@:4}" \
    bash "$script" 2>&1)"
  code=$?
}
check() { # <name> <condition result 0/1> [detail]
  total=$((total + 1))
  if [ "$2" -eq 0 ]; then echo "ok   - $1"; else echo "FAIL - $1 ${3:-}"; fails=$((fails + 1)); fi
}

# --- scenarios --------------------------------------------------------------
# 1. a tampered archive is rejected before anything is extracted
total=$((total + 1)); run tampered x "$work/bad.tar.xz"; total=$((total - 1))
check "tampered archive: exit non-zero" "$([ "$code" -ne 0 ]; echo $?)" "(exit $code)"
check "tampered archive: says CHECKSUM MISMATCH" "$(echo "$out" | grep -q 'CHECKSUM MISMATCH'; echo $?)"
check "tampered archive: nothing extracted" "$([ ! -e "$home/sdk/flutter" ]; echo $?)"
check "tampered archive: staging removed" "$([ -z "$(ls -A "$home/sdk" 2>/dev/null)" ]; echo $?)"

# 2. a good archive with its hash installs
total=$((total + 1)); run good x "$work/good.tar.xz" FLUTTER_ARCHIVE_SHA256="$good_sha"; total=$((total - 1))
check "good archive: exit 0" "$([ "$code" -eq 0 ]; echo $?)" "(exit $code: $out)"
check "good archive: says verified" "$(echo "$out" | grep -q 'Archive checksum verified'; echo $?)"
check "good archive: SDK installed" "$([ -x "$home/sdk/flutter/bin/flutter" ]; echo $?)"

# 3. the hash is compared case-insensitively
upper="$(echo "$good_sha" | tr 'a-f' 'A-F')"
total=$((total + 1)); run upper x "$work/good.tar.xz" FLUTTER_ARCHIVE_SHA256="$upper"; total=$((total - 1))
check "upper-case hash accepted" "$([ "$code" -eq 0 ]; echo $?)" "(exit $code)"

# 4. a wrong hash for a good archive is a mismatch
wrong="$(printf '%064d' 7)"
total=$((total + 1)); run wrong x "$work/good.tar.xz" FLUTTER_ARCHIVE_SHA256="$wrong"; total=$((total - 1))
check "wrong hash: rejected" "$([ "$code" -ne 0 ] && echo "$out" | grep -q 'CHECKSUM MISMATCH'; echo $?)"
check "wrong hash: nothing extracted" "$([ ! -e "$home/sdk/flutter" ]; echo $?)"

# 5. a malformed hash is refused, never treated as "no check"
for bad in xyz "${good_sha%?}" "${good_sha}0" "${good_sha:0:63}g"; do
  total=$((total + 1)); run malformed x "$work/good.tar.xz" FLUTTER_ARCHIVE_SHA256="$bad"; total=$((total - 1))
  check "malformed hash '${bad:0:12}...' refused" "$([ "$code" -ne 0 ] && echo "$out" | grep -q 'not a 64-digit'; echo $?)"
  check "malformed hash '${bad:0:12}...' installs nothing" "$([ ! -e "$home/sdk/flutter" ]; echo $?)"
done

# 6. an SDK that is already there is used without any download
mkdir -p "$work/existing"; cp -r "$work/stub/flutter" "$work/existing/flutter"
total=$((total + 1)); run existing x "$work/bad.tar.xz" FLUTTER_ROOT="$work/existing/flutter"; total=$((total - 1))
check "existing SDK: exit 0" "$([ "$code" -eq 0 ]; echo $?)" "(exit $code: $out)"
check "existing SDK: nothing downloaded" "$([ ! -s "$work/shim.log" ]; echo $?)"

# 7. the pinned default is a 64-digit hex value
pinned="$(sed -n 's/^FLUTTER_ARCHIVE_SHA256=.*:-\([0-9a-f]\{64\}\)}".*/\1/p' "$script")"
check "pinned default is 64 hex digits" "$([ "${#pinned}" -eq 64 ]; echo $?)"

echo "[test] $((total)) checks, $fails failed"
[ "$fails" -eq 0 ]
