#!/usr/bin/env bash
#
# Launcher for the official Dart/Flutter MCP server (`dart mcp-server`).
#
# `.mcp.json` points here instead of at a bare `dart` so the server also
# attaches when MCP starts before the SessionStart hook has put the Flutter
# SDK on PATH. It looks for Flutter 3.47.7 in $FLUTTER_ROOT,
# $FLUTTER_SDK_DIR/flutter (default $HOME/.sdk/flutter) and /opt/flutter, then
# falls back to a `dart` on PATH. It never installs anything (run
# tool/setup_dev_env.sh first if the SDK is missing).
set -euo pipefail

want="3.47.7"
sdk_parent="${FLUTTER_SDK_DIR:-${HOME:-/root}/.sdk}"

for candidate in "${FLUTTER_ROOT:-}" "${sdk_parent}/flutter" "/opt/flutter"; do
  [ -n "$candidate" ] || continue
  if [ -x "$candidate/bin/dart" ] && grep -qs "\"frameworkVersion\": \"${want}\"" "$candidate/bin/cache/flutter.version.json"; then
    export FLUTTER_ROOT="$candidate"
    export PATH="$candidate/bin:$PATH"
    export FLUTTER_SUPPRESS_ANALYTICS=true
    exec "$candidate/bin/dart" mcp-server "$@"
  fi
done

if command -v dart >/dev/null 2>&1; then
  exec dart mcp-server "$@"
fi

echo "dart_mcp: Flutter ${want} not found; run ./tool/setup_dev_env.sh" >&2
exit 127
