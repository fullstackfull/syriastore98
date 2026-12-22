#!/usr/bin/env bash
#
# Rebuild the native launch assets (drawable-*/launch_logo.png, launch_icon.png
# and the iOS LaunchImage set). A thin wrapper: every argument goes to
# tool/generate_launch_assets.py, whose help lists the inputs (a wordmark, a
# colour, a font, an SVG mark, or a JSON file holding them).
#
#   ./tool/generate_launch_assets.sh                       the neutral template
#   ./tool/generate_launch_assets.sh --wordmark "Acme"     bake a wordmark into the band
#   ./tool/generate_launch_assets.sh --config launch.json --out build/workspace
#
# Needs python3 with Pillow. A wordmark needs the font file (Arabic also needs
# Pillow built with libraqm); a custom --mark SVG needs rsvg-convert. The script
# says which one is missing.
set -euo pipefail

cd "$(dirname "$0")/.."
command -v python3 >/dev/null || { echo "need python3 with Pillow (pip install Pillow)"; exit 2; }

exec python3 tool/generate_launch_assets.py "$@"
