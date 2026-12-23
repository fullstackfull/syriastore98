#!/usr/bin/env bash
#
# Behavioural test for the merchant-config block in android/app/build.gradle.kts.
#   ./tool/test_merchant_properties_block.sh
#
# The block between the ">>> merchant-config" and "<<< merchant-config" markers
# loads android/merchant.properties (missing file or key = template default),
# validates the application id and the Meta privacy flags, and prepares the
# values that defaultConfig.applicationId and manifestPlaceholders receive. It
# only needs Gradle: this script extracts that exact block into a toy Gradle
# project (the same technique as tool/test_release_signing_guard.sh), runs it
# through the scenarios below and checks what it computes.
#
# It proves the LOADER AND VALIDATOR LOGIC. It does not prove that the Android
# Gradle Plugin accepts the values or that the manifest merger substitutes the
# placeholders (that needs the Android SDK: `flutter build apk`).
#
# Needs: gradle on PATH (or GRADLE_BIN), a JDK, no network (runs --offline).
# Exit: 0 all scenarios pass · 1 a scenario failed · 3 Gradle not available.
set -uo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
gradle_bin="${GRADLE_BIN:-$(command -v gradle || true)}"
if [ -z "$gradle_bin" ] || [ ! -x "$gradle_bin" ]; then
  echo "[merchant-test] gradle not found (set GRADLE_BIN); cannot run" >&2
  exit 3
fi

src="${MERCHANT_SRC:-${root}/android/app/build.gradle.kts}"
committed_props="${MERCHANT_PROPERTIES_SRC:-${root}/android/merchant.properties}"
work="$(mktemp -d)"
export GRADLE_USER_HOME="${work}/gradle-home"
# One Gradle daemon serves every scenario (a fresh JVM per scenario costs ~8 s);
# it lives in this script's private GRADLE_USER_HOME and is stopped on exit.
# MERCHANT_TEST_NO_DAEMON=1 gives every scenario a fresh JVM instead.
daemon_flag="--daemon"
[ "${MERCHANT_TEST_NO_DAEMON:-0}" = 1 ] && daemon_flag="--no-daemon"
cleanup() { "$gradle_bin" --stop >/dev/null 2>&1 || true; rm -rf "$work"; }
trap cleanup EXIT

mkdir -p "${work}/app"
echo 'rootProject.name = "toy"
include(":app")' > "${work}/settings.gradle.kts"
{
  echo 'import java.util.Properties'
  echo 'import java.io.FileInputStream'
  echo
  sed -n '/>>> merchant-config/,/<<< merchant-config/p' "$src"
  echo
  # Print what defaultConfig / manifestPlaceholders would receive. The length of
  # the channel id proves the file is read as UTF-8 (a two-byte character read
  # as ISO-8859-1 would count twice) without depending on console encoding.
  cat <<'KTS'
tasks.register("printMerchantConfig") {
    doLast {
        println("MC applicationId=$merchantApplicationId")
        merchantManifestPlaceholders.toSortedMap().forEach { (k, v) -> println("MC placeholder $k=$v") }
        println("MC fcmChannelId.length=${merchantManifestPlaceholders.getValue("fcmChannelId").length}")
    }
}
KTS
} > "${work}/app/build.gradle.kts"
if [ "$(grep -c '>>> merchant-config' "$src")" != 1 ] || [ "$(grep -c '<<< merchant-config' "$src")" != 1 ] ||
   ! grep -q 'val merchantApplicationId' "${work}/app/build.gradle.kts"; then
  echo "[merchant-test] could not extract exactly one merchant-config block from ${src}" >&2
  exit 1
fi

failures=0
total=0
# scenario <name> <expect: pass|fail> <needle>...
#   Runs `gradle printMerchantConfig`; every needle must appear in the output,
#   except a needle starting with "!" which must NOT appear.
scenario() {
  local name="$1" expect="$2"; shift 2
  total=$((total + 1))
  local out rc ok=1 needle
  out="$("$gradle_bin" --warn --offline "$daemon_flag" -p "$work" printMerchantConfig 2>&1)"; rc=$?
  if [ "$expect" = pass ] && [ $rc -ne 0 ]; then ok=0; fi
  if [ "$expect" = fail ] && [ $rc -eq 0 ]; then ok=0; fi
  for needle in "$@"; do
    if [ "${needle:0:1}" = "!" ]; then
      if grep -qF -- "${needle:1}" <<<"$out"; then ok=0; fi
    elif ! grep -qF -- "$needle" <<<"$out"; then
      ok=0
    fi
  done
  if [ $ok -eq 1 ]; then
    echo "  ok    $name"
  else
    echo "  FAIL  $name (expected $expect, exit $rc)"; sed 's/^/        | /' <<<"$out" | head -14
    failures=$((failures + 1))
  fi
}

props() { printf '%s\n' "$@" > "${work}/merchant.properties"; }
clean() { rm -f "${work}/merchant.properties"; }

d_id="MC applicationId=com.example.whitelabel"
d_fcm="MC placeholder fcmChannelId=default_channel"
d_maps="MC placeholder mapsApiKey="
d_adv="MC placeholder metaAdvertiserId=false"
d_init="MC placeholder metaAutoInit=false"
d_log="MC placeholder metaAutoLogEvents=false"

echo "[merchant-test] no merchant.properties: the template defaults"
clean
scenario "the build configures" pass "$d_id"
scenario "every placeholder has its template value" pass "$d_fcm" "$d_maps" "$d_adv" "$d_init" "$d_log"
scenario "the Meta privacy flags are off" pass "!=true"
scenario "nothing is warned about" pass "!WARN" "!unknown key"

echo "[merchant-test] the committed android/merchant.properties"
if [ -f "$committed_props" ]; then
  cp "$committed_props" "${work}/merchant.properties"
  scenario "equals the no-file defaults (applicationId)" pass "$d_id"
  scenario "equals the no-file defaults (placeholders)" pass "$d_fcm" "$d_maps" "$d_adv" "$d_init" "$d_log" "!unknown key"
else
  total=$((total + 1)); failures=$((failures + 1))
  echo "  FAIL  ${committed_props} does not exist"
fi

echo "[merchant-test] a complete merchant.properties"
props "applicationId=com.acme.shop" "fcmChannelId=acme_orders" "mapsApiKey=fictional-maps-key" \
      "metaAdvertiserId=true" "metaAutoInit=true" "metaAutoLogEvents=true"
scenario "the application id flows through" pass "MC applicationId=com.acme.shop" "!com.example.whitelabel"
scenario "every placeholder flows through" pass "MC placeholder fcmChannelId=acme_orders" \
  "MC placeholder mapsApiKey=fictional-maps-key" "MC placeholder metaAdvertiserId=true" \
  "MC placeholder metaAutoInit=true" "MC placeholder metaAutoLogEvents=true"
props "applicationId=com.acme_1.shop2"
scenario "underscores and digits are allowed in later characters" pass "MC applicationId=com.acme_1.shop2"
props "applicationId=  com.acme.shop  "
scenario "surrounding whitespace is trimmed" pass "MC applicationId=com.acme.shop"
props "applicationId=com.acme.shop" "mapsApiKey=a=b=c"
scenario "a value may contain '='" pass "MC placeholder mapsApiKey=a=b=c"
props "applicationId=com.acme.shop" "fcmChannelId=caf$(printf '\303\251')"
scenario "the file is read as UTF-8" pass "MC fcmChannelId.length=4"

echo "[merchant-test] missing or blank keys fall back to the template value"
props "applicationId=com.acme.shop"
scenario "only applicationId given" pass "MC applicationId=com.acme.shop" "$d_fcm" "$d_maps" "$d_adv" "$d_init" "$d_log"
props "fcmChannelId=acme_orders"
scenario "applicationId missing -> template id, other keys kept" pass "$d_id" "MC placeholder fcmChannelId=acme_orders"
props "applicationId=" "fcmChannelId=   " "metaAutoInit="
scenario "blank values count as missing" pass "$d_id" "$d_fcm" "$d_init"
printf '' > "${work}/merchant.properties"
scenario "an empty file is all defaults" pass "$d_id" "$d_fcm"
props "# only a comment" "" "applicationId=com.acme.shop"
scenario "comments and blank lines are ignored" pass "MC applicationId=com.acme.shop" "!unknown key"

echo "[merchant-test] an invalid application id fails the build"
msg="android/merchant.properties: applicationId"
for bad in "Com.Acme.Shop" "com.Acme.shop" "shop" "com..shop" "com.acme." ".com.acme" "1com.acme" "com.1acme" \
           "com.acme-shop" "com.acme shop" "com.acme.sh\$op" "com.acme.shop/"; do
  props "applicationId=${bad}" "fcmChannelId=acme_orders"
  scenario "rejects '${bad}'" fail "$msg" "is not a valid Android application id"
done
props "applicationId=com.acme.shop;exit"
scenario "rejects an id with a shell/Gradle metacharacter" fail "$msg"

echo "[merchant-test] an invalid Meta privacy flag fails the build"
for key in metaAdvertiserId metaAutoInit metaAutoLogEvents; do
  props "applicationId=com.acme.shop" "${key}=yes"
  scenario "${key}=yes is rejected and the key is named" fail "android/merchant.properties: ${key} must be"
  props "applicationId=com.acme.shop" "${key}=TRUE"
  scenario "${key}=TRUE is rejected (exactly true/false)" fail "android/merchant.properties: ${key} must be"
done

echo "[merchant-test] unknown keys are reported, not fatal, and never echo values"
props "applicationId=com.acme.shop" "metaAutoInitt=true"
scenario "a misspelt key warns by name" pass 'unknown key "metaAutoInitt" is ignored' "$d_init" "!=true"

if [ $failures -eq 0 ]; then
  echo "[merchant-test] all ${total} scenarios passed"
  exit 0
fi
echo "[merchant-test] ${failures} of ${total} scenario(s) failed" >&2
exit 1
