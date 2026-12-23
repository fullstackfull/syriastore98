#!/usr/bin/env bash
#
# Idempotent developer / cloud-session environment setup.
#
#   ./tool/setup_dev_env.sh            # ensure Flutter + resolve dependencies
#   FLUTTER_SDK_DIR=/opt ./tool/setup_dev_env.sh   # SDK goes to /opt/flutter
#
# FLUTTER_SDK_DIR is the PARENT directory (default $HOME/.sdk); the SDK lives
# in $FLUTTER_SDK_DIR/flutter. An existing Flutter elsewhere is used as is:
# set FLUTTER_ROOT, or put it on PATH.
#
# What it does:
#   1. Finds Flutter 3.47.7 (the version pubspec.lock was resolved with) or
#      downloads exactly that stable release from Google's release bucket and
#      verifies its SHA-256 before unpacking it. On a first install it also
#      adds the SDK directory to git's global `safe.directory` list.
#   2. Runs `flutter config --no-analytics` (Flutter's per-user settings) and
#      `flutter pub get --enforce-lockfile` (fills the global pub cache).
#   3. In a Claude Code cloud session, persists PATH via $CLAUDE_ENV_FILE
#      (before step 2, so a pub failure still leaves the session a toolchain).
#
# The automatic download is Linux x86_64 only (Google's release bucket layout
# used below); elsewhere install Flutter 3.47.7 yourself and rerun.
#
# It never touches secrets and never signs anything. Outside the SDK directory
# and the repository's own .dart_tool it writes only: ~/.gitconfig
# (safe.directory, first install only), Flutter's user settings, ~/.pub-cache,
# $CLAUDE_ENV_FILE and a temporary log file.
# Android SDK and Xcode are NOT installed here (see docs/project/OPEN-ISSUES.md ENV-1/ENV-2).
set -euo pipefail

FLUTTER_VERSION="3.47.7"
ARCHIVE="flutter_linux_${FLUTTER_VERSION}-stable.tar.xz"
URL="https://storage.googleapis.com/flutter_infra_release/releases/stable/linux/${ARCHIVE}"
# SHA-256 of that archive. Source: Google's release manifest
# (https://storage.googleapis.com/flutter_infra_release/releases/releases_linux.json,
# entry 3.47.7 stable); on 2026-10-21 the archive was also downloaded and hashed
# here, and the two values agree. The download is checked against it BEFORE
# anything is extracted, so a tampered or truncated archive is never unpacked.
# Changing FLUTTER_VERSION means changing this value from the manifest (an
# explicit FLUTTER_ARCHIVE_SHA256 in the environment replaces it, e.g. for tests).
FLUTTER_ARCHIVE_SHA256="${FLUTTER_ARCHIVE_SHA256:-af7455f540df951184c7953fbe3cf884766e7541dacf8571f9f582db03dd6230}"

repo_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
sdk_parent="${FLUTTER_SDK_DIR:-${HOME:-/root}/.sdk}"

sha256_of() { # $1 = file
  if command -v sha256sum >/dev/null 2>&1; then
    sha256sum "$1" | cut -d' ' -f1
  else
    shasum -a 256 "$1" | cut -d' ' -f1
  fi
}

has_version() { # $1 = sdk dir
  local f="$1/bin/cache/flutter.version.json"
  [ -x "$1/bin/flutter" ] && [ -f "$f" ] && grep -q "\"frameworkVersion\": \"${FLUTTER_VERSION}\"" "$f"
}

find_flutter() {
  local candidate
  for candidate in "${FLUTTER_ROOT:-}" "${sdk_parent}/flutter" "/opt/flutter"; do
    [ -n "$candidate" ] && has_version "$candidate" && { echo "$candidate"; return 0; }
  done
  if command -v flutter >/dev/null 2>&1; then
    candidate="$(cd "$(dirname "$(readlink -f "$(command -v flutter)")")/.." && pwd)"
    has_version "$candidate" && { echo "$candidate"; return 0; }
  fi
  return 1
}

if flutter_dir="$(find_flutter)"; then
  echo "[setup] Flutter ${FLUTTER_VERSION} found at ${flutter_dir}"
else
  if [ "$(uname -s)" != "Linux" ] || [ "$(uname -m)" != "x86_64" ]; then
    echo "[setup] Flutter ${FLUTTER_VERSION} was not found and the automatic install" >&2
    echo "[setup] supports Linux x86_64 only (this is $(uname -s) $(uname -m))." >&2
    echo "[setup] Install ${FLUTTER_VERSION} from https://docs.flutter.dev/install/archive," >&2
    echo "[setup] then rerun with FLUTTER_ROOT=<sdk dir> or with flutter on PATH." >&2
    exit 1
  fi
  target="${sdk_parent}/flutter"
  # Never delete something that is not a Flutter SDK (a wrong FLUTTER_SDK_DIR
  # must not cost anybody their files). A missing or empty directory is fine.
  if [ -e "$target" ] && [ ! -x "$target/bin/flutter" ] && [ -n "$(ls -A "$target" 2>/dev/null)" ]; then
    echo "[setup] ${target} exists, is not empty and is not a Flutter SDK; refusing to replace it." >&2
    echo "[setup] Point FLUTTER_SDK_DIR at another parent directory." >&2
    exit 1
  fi
  echo "[setup] Installing Flutter ${FLUTTER_VERSION} into ${target}"
  mkdir -p "$sdk_parent"
  # Download and extract next to the target first, then swap: a failed
  # download or a full disk leaves any existing SDK in place.
  staging="$(mktemp -d "${sdk_parent}/.flutter-staging.XXXXXX")"
  trap 'rm -rf "$staging"' EXIT
  curl -fsSL --retry 4 --retry-delay 2 -o "${staging}/${ARCHIVE}" "$URL"
  expected="$(printf '%s' "$FLUTTER_ARCHIVE_SHA256" | tr 'A-F' 'a-f')"
  case "$expected" in
    *[!0-9a-f]* | "") expected="" ;;
  esac
  if [ "${#expected}" -ne 64 ]; then
    echo "[setup] FLUTTER_ARCHIVE_SHA256 is not a 64-digit hex SHA-256; refusing to install." >&2
    exit 1
  fi
  actual="$(sha256_of "${staging}/${ARCHIVE}")"
  if [ "$actual" != "$expected" ]; then
    echo "[setup] CHECKSUM MISMATCH for ${ARCHIVE}: expected ${expected}, got ${actual}." >&2
    echo "[setup] Nothing was extracted. The download may be corrupt or tampered with; retry, and if it persists do not use it." >&2
    exit 1
  fi
  echo "[setup] Archive checksum verified"
  tar -xJf "${staging}/${ARCHIVE}" -C "$staging"
  rm -rf "$target"
  mv "${staging}/flutter" "$target"
  flutter_dir="$target"
  git config --global --add safe.directory "$flutter_dir" 2>/dev/null || true
fi

export PATH="${flutter_dir}/bin:${PATH}"
export FLUTTER_SUPPRESS_ANALYTICS=true BOT=true
flutter config --no-analytics >/dev/null 2>&1 || true

if [ -n "${CLAUDE_ENV_FILE:-}" ]; then
  {
    echo "export PATH=\"${flutter_dir}/bin:\$PATH\""
    echo "export FLUTTER_SUPPRESS_ANALYTICS=true"
  } >> "$CLAUDE_ENV_FILE"
  echo "[setup] PATH persisted for the session"
fi

echo "[setup] Resolving dependencies from pubspec.lock"
pub_log="$(mktemp)"
if (cd "$repo_root" && flutter pub get --enforce-lockfile >"$pub_log" 2>&1); then
  tail -n 2 "$pub_log"
else
  cat "$pub_log"
  rm -f "$pub_log"
  echo "[setup] flutter pub get --enforce-lockfile FAILED" >&2
  exit 1
fi
rm -f "$pub_log"

echo "[setup] Ready: $(flutter --version 2>/dev/null | head -1)"
