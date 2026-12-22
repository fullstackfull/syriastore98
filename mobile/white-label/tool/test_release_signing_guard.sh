#!/usr/bin/env bash
#
# Behavioural test for the release-signing guard in android/app/build.gradle.kts.
#   ./tool/test_release_signing_guard.sh
#
# The Android SDK cannot be installed in every environment, but the guard
# itself (the block between the ">>> release-signing-guard" and
# "<<< release-signing-guard" markers) only needs Gradle. This script extracts
# that exact block into a toy Gradle project that defines tasks named like the
# Android Gradle Plugin's, runs it through the scenarios below and checks the
# outcome. It proves the GUARD LOGIC; it does not prove that the Android
# Gradle Plugin signs with the key (that needs `flutter build apk --release`
# on a machine with the SDK and a real keystore).
#
# Needs: gradle on PATH (or GRADLE_BIN), a JDK, no network (runs --offline).
# Exit: 0 all scenarios pass · 1 a scenario failed · 3 Gradle not available.
set -uo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
gradle_bin="${GRADLE_BIN:-$(command -v gradle || true)}"
if [ -z "$gradle_bin" ] || [ ! -x "$gradle_bin" ]; then
  echo "[guard-test] gradle not found (set GRADLE_BIN); cannot run" >&2
  exit 3
fi

src="${GUARD_SRC:-${root}/android/app/build.gradle.kts}"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
export GRADLE_USER_HOME="${work}/gradle-home"

mkdir -p "${work}/app"
echo 'rootProject.name = "toy"
include(":app")' > "${work}/settings.gradle.kts"
{
  echo 'import java.util.Properties'
  echo 'import java.io.FileInputStream'
  echo
  sed -n '/>>> release-signing-guard/,/<<< release-signing-guard/p' "$src"
  echo
  for t in assembleRelease bundleRelease packageRelease installRelease assembleDebug \
           signReleaseBundle validateSigningRelease packageReleaseBundle \
           assembleFooRelease assembleFoo_barRelease bundleFoo_barRelease \
           lintRelease lintVitalRelease compileReleaseKotlin testReleaseUnitTest \
           outputReleaseAppLinkSettings; do
    echo "tasks.register(\"$t\") { doLast { println(\"RAN $t\") } }"
  done
} > "${work}/app/build.gradle.kts"
if ! grep -q 'val hasReleaseKeystore' "${work}/app/build.gradle.kts"; then
  echo "[guard-test] could not extract the guard block from ${src}" >&2
  exit 1
fi

failures=0
total=0
# run <name> <expect: pass|fail> <must-contain|-> <must-not-contain|-> <gradle args...>
run() {
  local name="$1" expect="$2" has="$3" hasnt="$4"; shift 4
  total=$((total + 1))
  local out rc
  out="$("$gradle_bin" --warn --offline --no-daemon -p "$work" "$@" 2>&1)"; rc=$?
  local ok=1
  if [ "$expect" = pass ] && [ $rc -ne 0 ]; then ok=0; fi
  if [ "$expect" = fail ] && [ $rc -eq 0 ]; then ok=0; fi
  if [ "$has" != "-" ] && ! grep -qF -- "$has" <<<"$out"; then ok=0; fi
  if [ "$hasnt" != "-" ] && grep -qF -- "$hasnt" <<<"$out"; then ok=0; fi
  if [ $ok -eq 1 ]; then
    echo "  ok    $name"
  else
    echo "  FAIL  $name (expected $expect, exit $rc)"; sed 's/^/        | /' <<<"$out" | head -12
    failures=$((failures + 1))
  fi
}

keystore() { : > "${work}/app/upload.jks"; }
props() { printf '%s\n' "$@" > "${work}/key.properties"; }
clean() { rm -f "${work}/key.properties" "${work}/app/upload.jks"; }
unset ALLOW_DEBUG_SIGNED_RELEASE || true

echo "[guard-test] no key.properties"
clean
run "assembleRelease is refused"            fail "Release signing is not configured" - assembleRelease
run "the refusal says the file is missing"  fail "android/key.properties is missing" - assembleRelease
run "bundleRelease is refused"              fail "Release signing is not configured" - bundleRelease
run "packageRelease is refused"             fail "Release signing is not configured" - packageRelease
run "installRelease is refused" fail "Release signing is not configured" - installRelease
run "signReleaseBundle is refused"          fail "Release signing is not configured" - signReleaseBundle
run "validateSigningRelease is refused"     fail "Release signing is not configured" - validateSigningRelease
run "packageReleaseBundle is refused"       fail "Release signing is not configured" - packageReleaseBundle
run "a flavour task (assembleFooRelease) is refused" fail "Release signing is not configured" - assembleFooRelease
run "a flavour with an underscore (assembleFoo_barRelease) is refused" fail "Release signing is not configured" - assembleFoo_barRelease
run "a flavour with an underscore (bundleFoo_barRelease) is refused" fail "Release signing is not configured" - bundleFoo_barRelease
run "assembleDebug is unaffected"           pass "RAN assembleDebug" "WARNING" assembleDebug
run "lintRelease is unaffected"             pass "RAN lintRelease" "Release signing" lintRelease
run "lintVitalRelease is unaffected"        pass "RAN lintVitalRelease" "Release signing" lintVitalRelease
run "compileReleaseKotlin is unaffected"    pass "RAN compileReleaseKotlin" "Release signing" compileReleaseKotlin
run "testReleaseUnitTest is unaffected"     pass "RAN testReleaseUnitTest" "Release signing" testReleaseUnitTest
run "outputReleaseAppLinkSettings (flutter analyze --android) is unaffected" \
                                            pass "RAN outputReleaseAppLinkSettings" "Release signing" outputReleaseAppLinkSettings

echo "[guard-test] incomplete key.properties"
clean; keystore
props "storeFile=upload.jks" "keyAlias=upload"
run "missing passwords are named"           fail "missing: storePassword, keyPassword" - assembleRelease
props "storeFile=upload.jks" "storePassword=" "keyAlias=upload" "keyPassword=x"
run "a blank password counts as missing"    fail "missing: storePassword" - assembleRelease
props "storePassword=x" "keyAlias=upload" "keyPassword=x"
run "storeFile is required"                 fail "missing: storeFile" - assembleRelease
props "storeFile=upload.jks" "storePassword=x" "keyPassword=x"
run "keyAlias is required"                  fail "missing: keyAlias" - assembleRelease
props "storeFile=upload.jks" "storePassword=x" "keyAlias=upload"
run "keyPassword is required"               fail "missing: keyPassword" - assembleRelease
clean
props "storeFile=upload.jks" "storePassword=x" "keyAlias=upload" "keyPassword=x"
run "a storeFile that does not exist"       fail "storeFile named in android/key.properties does not exist" - assembleRelease

echo "[guard-test] complete key.properties"
keystore
run "assembleRelease passes the guard with a complete key.properties" pass "RAN assembleRelease" "WARNING" assembleRelease
run "bundleRelease passes the guard with a complete key.properties" pass "RAN bundleRelease" "WARNING" bundleRelease

echo "[guard-test] escape hatch (throw-away local builds only)"
clean
run "-PallowDebugSignedRelease=true builds and warns" pass "WARNING: release build signed with the DEBUG keystore" - -PallowDebugSignedRelease=true assembleRelease
ALLOW_DEBUG_SIGNED_RELEASE=true run "ALLOW_DEBUG_SIGNED_RELEASE=true builds and warns" pass "WARNING: release build signed with the DEBUG keystore" - assembleRelease
run "any other value does not open the hatch" fail "Release signing is not configured" - -PallowDebugSignedRelease=nope assembleRelease

echo "[guard-test] injected signing (Android Studio / CI)"
run "all four android.injected.signing.* properties" pass "RAN assembleRelease" "WARNING" \
  -Pandroid.injected.signing.store.file=/tmp/x.jks -Pandroid.injected.signing.store.password=x \
  -Pandroid.injected.signing.key.alias=a -Pandroid.injected.signing.key.password=x assembleRelease
# Each of the four must be present: drop one at a time.
inj=(store.file=/tmp/x.jks store.password=x key.alias=a key.password=x)
for omit in 0 1 2 3; do
  args=()
  for i in 0 1 2 3; do [ "$i" -ne "$omit" ] && args+=("-Pandroid.injected.signing.${inj[$i]}"); done
  run "injected signing without ${inj[$omit]%%=*} does not count" fail "Release signing is not configured" - "${args[@]}" assembleRelease
done

if [ $failures -eq 0 ]; then
  echo "[guard-test] all ${total} scenarios passed"
  exit 0
fi
echo "[guard-test] ${failures} of ${total} scenario(s) failed" >&2
exit 1
