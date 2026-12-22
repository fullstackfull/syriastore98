#!/usr/bin/env bash
#
# Proves, on the real compiler output, that a release binary never keeps the
# developer TLS bypass (OI-030). It compiles tool/probe_release_environment.dart
# the way a release build is compiled (`dart compile exe` = AOT product mode,
# where `dart.vm.product` is true) with different APP_ENV defines and checks
# what the binary says about itself, with a JIT run as the debug control.
#
#   ./tool/test_release_environment.sh
#
# Needs `dart` on PATH and resolved packages (`flutter pub get`). Offline.
# Exit: 0 all checks pass · 1 a check failed · 3 dart not available.
set -uo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
dart_bin="${DART_BIN:-$(command -v dart || true)}"
if [ -z "$dart_bin" ]; then
  echo "[release-env] dart not found (set DART_BIN); cannot run" >&2
  exit 3
fi

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
cd "$root"

failures=0
check() { # <name> <expected substring> <actual output>
  if grep -qF -- "$2" <<<"$3"; then
    echo "  ok    $1"
  else
    echo "  FAIL  $1"; echo "        expected: $2"; echo "        actual:   $3"
    failures=$((failures + 1))
  fi
}
absent() { # <name> <forbidden substring> <actual output>
  if grep -qF -- "$2" <<<"$3"; then
    echo "  FAIL  $1"; echo "        must not contain: $2"; echo "        actual:   $3"
    failures=$((failures + 1))
  else
    echo "  ok    $1"
  fi
}

probe() { # <output name> <compile args...>
  local out="$work/$1"; shift
  "$dart_bin" compile exe "$@" tool/probe_release_environment.dart -o "$out" >/dev/null 2>&1 \
    || { echo "[release-env] compile failed: $*" >&2; exit 1; }
  "$out"
}

echo "[release-env] debug control (JIT, not a release binary)"
jit="$("$dart_bin" run -DAPP_ENV=development tool/probe_release_environment.dart 2>&1 | tail -1)"
check "JIT keeps the developer profile" "release_binary=false" "$jit"
check "JIT keeps the legacy TLS behaviour" "allow_insecure_tls=true" "$jit"

echo "[release-env] release binaries (AOT product mode)"
for variant in "none:" "development:-DAPP_ENV=development" "staging:-DAPP_ENV=staging" "typo:-DAPP_ENV=qa" "production:-DAPP_ENV=production"; do
  name="${variant%%:*}"; arg="${variant#*:}"
  out="$(probe "probe_$name" $arg)"
  check "APP_ENV ${name}: is a release binary" "release_binary=true" "$out"
  check "APP_ENV ${name}: resolves to production" "environment=production" "$out"
  check "APP_ENV ${name}: no TLS bypass" "allow_insecure_tls=false" "$out"
  absent "APP_ENV ${name}: never development" "environment=development" "$out"
done
out="$(probe probe_dev_override -DAPP_ENV=development)"
check "a non-production define is reported as overridden" "overridden=true" "$out"
out="$(probe probe_prod_clean -DAPP_ENV=production)"
check "an explicit production define is not an override" "overridden=false" "$out"

if [ $failures -eq 0 ]; then
  echo "[release-env] all checks passed"
  exit 0
fi
echo "[release-env] ${failures} check(s) failed" >&2
exit 1
