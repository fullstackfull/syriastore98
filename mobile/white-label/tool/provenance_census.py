#!/usr/bin/env python3
"""Counts where this tree's files come from: the purchased source, or this work.

A factual census, not a judgement. The baseline commit is where this branch
forked from the purchased application, so every path present there is
inherited, and everything added since is this project's own. Running it over a
generated export answers the question that actually matters for a delivery
decision: how much of what a merchant receives is still the original material.

    python3 tool/provenance_census.py                 # the repository
    python3 tool/provenance_census.py <export dir>    # and one merchant export
    python3 tool/provenance_census.py --json <dir>    # machine-readable

The numbers it produced on 2026-10-28 are written up, with their consequences,
in docs/legal/SOURCE-PROVENANCE-MATRIX.md. Re-run it rather than trusting that
page after the tree has moved.
"""

from __future__ import annotations

import argparse
import collections
import json
import os
import subprocess
import sys

REPO = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

# Where this branch left the purchased source. Changing this is changing the
# definition of "inherited", so it is named here once and nowhere else.
BASELINE = "9b4206c"
BASELINE_LIST = os.path.join(REPO, "tool", "provenance_baseline.tsv")

KINDS = (
    "INHERITED_UNMODIFIED",
    "INHERITED_MODIFIED",
    "FIRST_PARTY",
    "GENERATED_OR_MERCHANT",
)

# Build output that a developer's run leaves inside an export; it is not part
# of what was generated and must not be counted.
BUILD_OUTPUT = (
    ".dart_tool",
    "build",
    "android/.gradle",
    "android/local.properties",
    "ios/Flutter/ephemeral",
    "ios/Flutter/Generated.xcconfig",
    ".flutter-plugins",
    ".flutter-plugins-dependencies",
)

CODE_SUFFIXES = (".dart", ".kt", ".java", ".swift", ".gradle", ".kts")


def _git(*args: str) -> str:
    out = subprocess.run(["git", "-C", REPO, *args], capture_output=True, check=True)
    return out.stdout.decode("utf-8", errors="surrogateescape")


def _zsplit(text: str) -> list[str]:
    return [p for p in text.split("\0") if p]


def _baseline() -> dict[str, tuple[str, str]]:
    """path -> (mode, blob) of the purchased source, from the frozen list."""
    out = {}
    with open(BASELINE_LIST, encoding="utf-8") as fh:
        for line in fh:
            if line.startswith("#") or not line.strip():
                continue
            mode, blob, path = line.rstrip("\n").split("\t", 2)
            out[path] = (mode, blob)
    return out


def _history():
    """Compares content with the frozen baseline: no commit history is needed.

    `git ls-files -s` prints the same blob ids the baseline list holds, so "is
    this file still exactly what was purchased" is answered by content. Only the
    size of a change (lines added and removed) needed the old text; it was
    measured in the source repository and is in SOURCE-PROVENANCE-MATRIX.md.
    """
    baseline = _baseline()
    current = {}
    for entry in _zsplit(_git("ls-files", "-s", "-z")):
        meta, path = entry.split("\t", 1)
        mode, blob, _stage = meta.split(" ")
        current[path] = (mode, blob)
    changed = {p for p, v in current.items() if p in baseline and baseline[p] != v}
    return set(baseline), set(current), changed


def _is_build_output(rel: str) -> bool:
    return any(rel == s or rel.startswith(s + os.sep) or rel.startswith(s + "/")
               for s in BUILD_OUTPUT)


def _export_paths(root: str) -> list[str]:
    found = []
    for dirpath, _dirs, files in os.walk(root):
        rel_dir = os.path.relpath(dirpath, root)
        rel_dir = "" if rel_dir == "." else rel_dir
        if rel_dir and _is_build_output(rel_dir):
            continue
        for name in files:
            rel = os.path.join(rel_dir, name) if rel_dir else name
            if not _is_build_output(rel):
                found.append(rel)
    return sorted(found)


def census(paths: list[str], size_root: str, base, head, changed) -> dict:
    buckets = {k: {"files": 0, "bytes": 0, "code_lines": 0}
               for k in KINDS}
    by_dir: dict[str, collections.Counter] = collections.defaultdict(collections.Counter)
    for rel in paths:
        if rel in base and rel in head:
            kind = "INHERITED_MODIFIED" if rel in changed else "INHERITED_UNMODIFIED"
        elif rel in head:
            kind = "FIRST_PARTY"
        else:
            kind = "GENERATED_OR_MERCHANT"
        row = buckets[kind]
        row["files"] += 1
        full = os.path.join(size_root, rel)
        try:
            row["bytes"] += os.path.getsize(full)
            if rel.endswith(CODE_SUFFIXES):
                with open(full, "rb") as fh:
                    row["code_lines"] += fh.read().count(b"\n")
        except OSError:
            pass
        by_dir[rel.split("/")[0] if "/" in rel else "(root)"][kind] += 1
    return {
        "total_files": len(paths),
        "buckets": buckets,
        "by_directory": {k: dict(v) for k, v in sorted(by_dir.items())},
    }


def print_census(title: str, result: dict) -> None:
    total = result["total_files"]
    print(f"\n=== {title}: {total} files")
    for kind in KINDS:
        row = result["buckets"][kind]
        if row["files"] == 0 and kind == "GENERATED_OR_MERCHANT":
            continue
        share = 100.0 * row["files"] / total if total else 0.0
        print(f"  {kind:22} {row['files']:5} files {share:5.1f}%  "
              f"{row['bytes']:12,} bytes  {row['code_lines']:7,} code lines")
    print("  by top-level directory:")
    for name, row in result["by_directory"].items():
        parts = "  ".join(f"{k}={v}" for k, v in sorted(row.items()))
        print(f"    {name:14} {parts}")


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("export", nargs="?", help="a generated merchant export")
    parser.add_argument("--json", action="store_true", help="machine-readable output")
    args = parser.parse_args(argv)

    base, head, changed = _history()
    repo = census(sorted(head), REPO, base, head, changed)
    out = {"baseline": BASELINE, "repository": repo}

    if args.export:
        if not os.path.isdir(args.export):
            sys.stderr.write(f"not a directory: {args.export}\n")
            return 2
        out["export"] = census(_export_paths(args.export), args.export, base, head, changed)

    if args.json:
        json.dump(out, sys.stdout, indent=1, sort_keys=True)
        sys.stdout.write("\n")
        return 0

    print(f"baseline {BASELINE}: {len(base)} files · tracked now: {len(head)}")
    print_census("WHOLE REPOSITORY (tracked)", repo)
    if "export" in out:
        print_census(f"MERCHANT EXPORT ({args.export})", out["export"])
    return 0


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
