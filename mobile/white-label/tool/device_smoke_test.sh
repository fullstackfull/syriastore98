#!/usr/bin/env bash
# Collects the evidence for docs/project/DEVICE-SMOKE-TEST.md from one connected
# Android device: what the device is, a filtered log of the session, screenshots
# you ask for, and a report skeleton with the checklist's questions.
#
# It judges nothing. Every question in the checklist is answered by the person
# running it; this script only makes sure the answers have evidence next to them.
#
# It also does nothing to the device beyond installing the build you point it at:
# no uninstall, no clearing app data, no root, no reboot. A tester runs it on
# their own phone.
#
# The captured log is treated as sensitive: a real session can contain a token,
# an OTP, a phone number or an e-mail, and `adb logcat` output is world-readable
# on the machine that captured it. The script never prints the log; it reports
# how many lines matched a few sensitive patterns so you know what to review
# before the file goes anywhere (.claude/rules/security.md).
set -euo pipefail

usage() {
  cat <<'TXT'
usage: tool/device_smoke_test.sh --apk <file> --out <dir> [--serial <device>]
                                 [--seconds <n>]

  --apk      the build to install (a debug or release APK you already built)
  --out      a new or empty directory for the evidence
  --serial   adb serial, when more than one device is attached
  --seconds  non-interactive capture length; the default is interactive

Run it once per device and per build. See docs/project/DEVICE-SMOKE-TEST.md for
the checklist these files are the evidence for.
TXT
}

APK=""; OUT=""; SERIAL=""; SECONDS_ARG=""
while [ $# -gt 0 ]; do
  case "$1" in
    --apk) APK="${2:-}"; shift 2 ;;
    --out) OUT="${2:-}"; shift 2 ;;
    --serial) SERIAL="${2:-}"; shift 2 ;;
    --seconds) SECONDS_ARG="${2:-}"; shift 2 ;;
    -h|--help) usage; exit 0 ;;
    *) echo "unknown argument: $1" >&2; usage >&2; exit 2 ;;
  esac
done
[ -n "$APK" ] && [ -n "$OUT" ] || { usage >&2; exit 2; }
[ -f "$APK" ] || { echo "no such APK: $APK" >&2; exit 2; }
command -v adb >/dev/null || { echo "adb is not on PATH" >&2; exit 2; }
[ -z "$SERIAL" ] || export ANDROID_SERIAL="$SERIAL"

mkdir -p "$OUT"
LOG="$OUT/logcat.txt"

echo "== devices"
adb devices -l | tee "$OUT/devices.txt"

echo "== device"
for prop in ro.product.model ro.product.manufacturer ro.build.version.release \
            ro.build.version.sdk ro.product.cpu.abi; do
  printf '%s=%s\n' "$prop" "$(adb shell getprop "$prop" | tr -d '\r')"
done | tee "$OUT/device.txt"

echo "== build under test"
printf 'apk=%s\nsha256=%s\nbytes=%s\n' "$APK" \
  "$(sha256sum "$APK" | cut -d' ' -f1)" "$(stat -c%s "$APK")" \
  | tee "$OUT/build.txt"
# The manifest of the installed build, so the report says which identity ran.
if command -v aapt2 >/dev/null; then
  aapt2 dump badging "$APK" | head -5 > "$OUT/badging.txt" || true
fi

echo "== install (install only: nothing is uninstalled or cleared)"
adb install -r "$APK"

echo "== capturing the log"
adb logcat -c || true
adb logcat -v time > "$LOG" &
LOGCAT_PID=$!
trap 'kill "$LOGCAT_PID" 2>/dev/null || true' EXIT

shot() {
  local name="$1"
  adb exec-out screencap -p > "$OUT/$name.png"
  echo "   saved $OUT/$name.png"
}

if [ -n "$SECONDS_ARG" ] || [ ! -t 0 ]; then
  secs="${SECONDS_ARG:-120}"
  echo "   non-interactive: capturing for ${secs}s, then one screenshot"
  sleep "$secs"
  shot "screen-01"
else
  echo "   work through the checklist on the device."
  echo "   press s <enter> for a screenshot, q <enter> when the pass is done."
  i=0
  while IFS= read -r -p "   > " key; do
    case "$key" in
      s) i=$((i + 1)); shot "$(printf 'screen-%02d' "$i")" ;;
      q) break ;;
      *) echo "   s = screenshot, q = done" ;;
    esac
  done
fi

kill "$LOGCAT_PID" 2>/dev/null || true
wait "$LOGCAT_PID" 2>/dev/null || true
trap - EXIT

echo "== what is in the log (counts only; the log itself is not printed)"
{
  printf 'lines=%s\n' "$(wc -l < "$LOG")"
  for pattern in token Bearer otp password passwd phone email \
                 Authorization set-cookie; do
    printf '%s=%s\n' "$pattern" \
      "$(grep -ic -- "$pattern" "$LOG" || true)"
  done
} | tee "$OUT/log-review.txt"
echo "   REVIEW $LOG before it leaves this machine: anything above zero may be"
echo "   a token, an OTP, a phone number or an e-mail (.claude/rules/security.md)."

echo "== report skeleton"
REPORT="$OUT/report.md"
{
  echo "# Device smoke test — $(date -u +%Y-%m-%dT%H:%M:%SZ)"
  echo
  echo "Device: see device.txt · Build: see build.txt · Evidence: this directory."
  echo "Answer every line with yes/no and a screenshot name. An unanswered line"
  echo "is an unverified line; do not leave it blank and call the pass done."
  echo
  sed -n 's/^\([0-9]\+\)\. /- [ ] \1. /p' docs/project/DEVICE-SMOKE-TEST.md
} > "$REPORT"
echo "   wrote $REPORT"
