#!/usr/bin/env python3
"""Inventory of the bundled assets, grouped by what evidence they need.

Why this exists (LIC-4..LIC-6, OI-041, Session 8). One document — the inherited
marketplace template's extended/developer licence — would clear most of the
uncleared asset surface at once. Before paying anyone to redraw hundreds of
files, the owner needs to know exactly which files that document would cover,
which are already first-party, and which nothing references at all and can
simply go. This produces that list, reproducibly, from the tree itself.

It establishes nothing about a licence: it counts, hashes, reads real file
formats (many `.png` names are WebP) and reports whether `lib/` references each
file. The verdicts live in docs/legal/ASSET-PROVENANCE.md.

    python3 tool/asset_evidence.py            # check: fails if the document is stale
    python3 tool/asset_evidence.py --write    # refresh it
"""
from __future__ import annotations

import hashlib
import re
import subprocess
import sys
from collections import defaultdict
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
DOC = ROOT / "docs/legal/TEMPLATE-ASSET-EVIDENCE.md"

# Produced by this project (tool/generate_template_assets.py and friends):
# first-party, CC0, nothing to ask anyone.
FIRST_PARTY_PREFIXES = (
    "assets/launch/",
    "assets/licenses/",
    "assets/config/",
)
FIRST_PARTY_NAMES = re.compile(
    r"(logo\w*\.png|ic_launcher\w*\.png|launcher_icon\.png|notification_icon\.png"
    r"|launch_logo\.png|launch_icon\.png|onboarding_image_\d\.png)$"
)

MAGIC = [
    (b"RIFF", b"WEBP", "webp"),
    (b"\x89PNG\r\n\x1a\n", None, "png"),
    (b"\xff\xd8\xff", None, "jpeg"),
    (b"GIF8", None, "gif"),
    (b"\x00\x00\x01\x00", None, "ico"),
    (b"<svg", None, "svg"),
    (b"<?xml", None, "svg/xml"),
    (b"{", None, "json"),
    (b"ID3", None, "mp3"),
    (b"\xff\xfb", None, "mp3"),
    (b"RIFF", b"WAVE", "wav"),
    (b"\x00\x01\x00\x00", None, "ttf"),
    (b"OTTO", None, "otf"),
]


def real_format(path: Path) -> str:
    head = path.open("rb").read(16)
    for prefix, at8, name in MAGIC:
        if head.startswith(prefix):
            if at8 is None or head[8:12] == at8:
                return name
    return "?"


def _git_ls_files(*args: str) -> list[str]:
    """Tracked paths, NUL-separated.

    `git ls-files` without `-z` C-quotes any path with a non-ASCII character or
    a space ("assets/.../\330\247...webp"), and splitting that on whitespace
    produces fragments that match no file. Twenty of this tree's health
    illustrations have Arabic names with spaces, so the first version of this
    tool silently counted 353 of 373 asset files and understated the inventory
    by 1.5 MB — in the one document whose job is to be complete.
    """
    out = subprocess.run(
        ["git", "ls-files", "-z", *args], cwd=ROOT, capture_output=True,
        check=True).stdout.decode("utf-8", errors="surrogateescape")
    return [p for p in out.split("\0") if p]


def tracked_assets() -> list[Path]:
    return [Path(p) for p in _git_ls_files("assets")]


def source_text() -> str:
    """Every Dart, YAML, XML and plist file that could name an asset."""
    files = _git_ls_files(
        "lib", "test", "tool", "android", "ios", "pubspec.yaml")
    buf = []
    for f in files:
        p = ROOT / f
        if p.suffix.lower() in {".dart", ".yaml", ".yml", ".xml", ".plist", ".json",
                                ".kts", ".gradle", ".pbxproj", ".py", ".sh", ".md"}:
            try:
                buf.append(p.read_text(errors="ignore"))
            except OSError:
                pass
    return "\n".join(buf)


def group_of(rel: str) -> str:
    parts = rel.split("/")
    if rel.startswith("assets/images/health"):
        return "assets/images/health/**"
    if len(parts) >= 3:
        return "/".join(parts[:2]) + "/"
    return "/".join(parts[:-1]) + "/"


def main(argv: list[str]) -> int:
    write = "--write" in argv
    if [a for a in argv if a not in ("--write",)]:
        print("usage: python3 tool/asset_evidence.py [--write]", file=sys.stderr)
        return 2

    sources = source_text()
    groups: dict[str, dict] = defaultdict(
        lambda: {"files": 0, "bytes": 0, "formats": defaultdict(int),
                 "referenced": 0, "first_party": 0, "mislabelled": 0})

    missing: list[str] = []
    for rel in tracked_assets():
        p = ROOT / rel
        if not p.is_file():
            # Tracked but not on disk: a broken symlink, a submodule, or a path
            # this tool failed to read. It is never "nothing to count".
            missing.append(str(rel))
            continue
        g = groups[group_of(str(rel))]
        g["files"] += 1
        g["bytes"] += p.stat().st_size
        fmt = real_format(p)
        g["formats"][fmt] += 1
        suffix = p.suffix.lower().lstrip(".")
        if fmt != "?" and suffix in {"png", "jpg", "jpeg"} and fmt not in (
                suffix, "jpeg" if suffix == "jpg" else suffix):
            g["mislabelled"] += 1
        name = p.name
        if str(rel).startswith(FIRST_PARTY_PREFIXES) or FIRST_PARTY_NAMES.search(name):
            g["first_party"] += 1
        # A file is "referenced" when its name or path appears in the sources.
        if str(rel) in sources or name in sources:
            g["referenced"] += 1

    total_files = sum(g["files"] for g in groups.values())
    total_bytes = sum(g["bytes"] for g in groups.values())
    lines = [
        "# Bundled assets: the evidence list (generated)",
        "",
        "Generated by `python3 tool/asset_evidence.py --write`; **do not edit by hand**.",
        "It counts what is in the tree and whether anything references it. It",
        "establishes no licence: the verdicts are in `ASSET-PROVENANCE.md`, and the",
        "four buckets there are what an owner acts on.",
        "",
        "Why it exists: one document — the inherited marketplace template's",
        "extended/developer licence — would clear most of the uncleared surface at",
        "once. This is the list to put in front of whoever can answer for it, and",
        "the list of files nothing references, which need no answer at all.",
        "",
        f"Totals: **{total_files} tracked asset files**, {total_bytes:,} bytes.",
        "",
        "Scope: the `assets/` tree only. The generated launcher, notification and",
        "splash art under `android/` and `ios/` is first-party by construction",
        "(`tool/generate_template_assets.py`) and is counted in",
        "`ASSET-PROVENANCE.md` bucket 1, not here — which is why the first-party",
        "number below is smaller than that bucket's.",
        "",
        "| Group | Files | Bytes | Real formats | Referenced | First-party | Name ≠ format |",
        "|---|---|---|---|---|---|---|",
    ]
    for name in sorted(groups):
        g = groups[name]
        fmts = ", ".join(f"{k} {v}" for k, v in sorted(g["formats"].items(),
                                                       key=lambda kv: -kv[1]))
        lines.append(
            f"| `{name}` | {g['files']} | {g['bytes']:,} | {fmts} | "
            f"{g['referenced']} | {g['first_party']} | {g['mislabelled']} |")

    unreferenced = sum(g["files"] - g["referenced"] for g in groups.values())
    first_party = sum(g["first_party"] for g in groups.values())
    mislabelled = sum(g["mislabelled"] for g in groups.values())
    lines += [
        "",
        "## What the numbers mean for the question to ask",
        "",
        f"* **{first_party}** files are this project's own (generated art, generated",
        "  audio, licence texts, configuration): no answer needed.",
        f"* **{unreferenced}** files are referenced by nothing in `lib/`, `test/`,",
        "  `tool/`, the native trees or `pubspec.yaml`. They need no licence answer",
        "  either — they need a decision to delete, which is cheaper than clearing",
        "  them. (A reference here is a name match, so this count is conservative:",
        "  a file named in a string built at runtime counts as referenced.)",
        f"* **{mislabelled}** files are named `.png`/`.jpg` but are really another",
        "  format. That matters for any audit that reads metadata by extension —",
        "  it was why an earlier \"no tool tags\" claim was too strong.",
        "* Everything else is what the template licence has to cover. That is the",
        "  list worth paying to clear, and the one worth replacing if the answer is",
        "  no.",
        "",
        "## Status",
        "",
        "**Blocked on the owner, not on engineering** (OI-041 and `ASSET-PROVENANCE.md`",
        "bucket 2): nothing here can be cleared from inside the repository. Until the",
        "licence document exists, every merchant build ships these files under an",
        "unproven right to redistribute them.",
        "",
    ]
    if missing:
        # Loud, not silent: an asset the tool cannot read is exactly the case
        # that produced a short inventory once already.
        sys.stderr.write(
            f"{len(missing)} tracked asset path(s) are not readable files:\n")
        for m in missing[:20]:
            sys.stderr.write(f"  {m}\n")
        return 3

    text = "\n".join(lines)

    if write:
        DOC.parent.mkdir(parents=True, exist_ok=True)
        DOC.write_text(text)
        print(f"wrote {DOC.relative_to(ROOT)} ({total_files} files, "
              f"{len(groups)} groups)")
        return 0

    if not DOC.exists() or DOC.read_text() != text:
        print(f"ERROR: {DOC.relative_to(ROOT)} is missing or stale; run: "
              "python3 tool/asset_evidence.py --write", file=sys.stderr)
        return 1
    print(f"asset evidence ok: {total_files} files in {len(groups)} groups")
    return 0


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
