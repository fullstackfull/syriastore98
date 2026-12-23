#!/usr/bin/env python3
"""Licence inventory of the dependency graph (LIC-6, D-021).

Reads pubspec.lock, the packages' LICENSE files from the pub cache and
.dart_tool/package_graph.json (written by `flutter pub get`), classifies every
package by the text of its licence, and either writes or checks
docs/legal/THIRD-PARTY-LICENSES.md.

    python3 tool/licenses/license_inventory.py --check   # CI: policy + doc is current
    python3 tool/licenses/license_inventory.py --write   # regenerate the document

Policy (owner decision D-021: prefer free, commercially redistributable
components; never assume a licence): every package that ships in the app
(the runtime closure of the direct dependencies) must be permissive (MIT,
BSD-2/3, Apache-2.0, ISC, Zlib, Unlicense, CC0). Anything else - weak copyleft
(MPL-2.0, EPL), commercial (Syncfusion), unknown, missing - fails unless it is
listed in docs/legal/license-exceptions.json with a reason, and an exception
only holds while the package keeps exactly the licence it was granted for.
GPL/LGPL/AGPL in the runtime closure is never excepted.

Classification is by phrases in the licence text (deterministic, no network,
nothing guessed from a package's metadata); the one thing it cannot do is read
a licence it has no rule for: such a package is reported UNKNOWN, never
assumed permissive. Exit codes: 0 ok; 1 policy violation or stale document;
2 the environment is incomplete (lock, graph or pub cache missing).
"""
import argparse
import json
import os
import re
import sys

PERMISSIVE = {"MIT", "BSD-2-Clause", "BSD-3-Clause", "Apache-2.0", "ISC", "Zlib",
              "Unlicense", "CC0"}
WEAK_COPYLEFT = {"MPL-2.0", "EPL"}
FORBIDDEN = {"GPL", "LGPL", "AGPL"}
COMMERCIAL = {"Syncfusion/commercial"}

Q = "[\"'‘’“”`]"


def collapse(text):
    """Whitespace-collapsed text; Chromium-style '// ' comment prefixes removed."""
    text = re.sub(r"(?m)^[ \t]*//+[ \t]?", "", text)
    return re.sub(r"\s+", " ", text)


# (label, [regexes that must all match], index of the decisive regex)
RULES = [
    ("Syncfusion/commercial", [
        r"syncfusion", r"under no circumstances can you use this product without"], 1),
    ("MPL-2.0", [r"mozilla public license,? version 2\.0"], 0),
    ("EPL", [r"eclipse public license"], 0),
    ("Apache-2.0", [r"apache license,? version 2\.0",
                    r"terms and conditions for use, reproduction, and distribution"], 1),
    ("Apache-2.0(header)", [r"licensed under the apache license, version 2\.0"], 0),
    ("MIT", [r"permission is hereby granted, free of charge, to any person obtaining a copy",
             r"the above copyright notice and this permission notice shall be included in all copies or substantial portions of the software"], 0),
    ("BSD-3-Clause", [
        r"redistribution and use in source and binary forms, with or without modification, are permitted provided that the following conditions are met",
        r"(neither the names? of|the names? of its contributors|may be used to endorse or promote products derived from)"], 1),
    ("ISC", [
        r"permission to use, copy, modify, and(/or)? distribute this software for any purpose with or without fee is hereby granted",
        r"provided that the above copyright notice and this permission notice appear in all copies"], 0),
    ("Zlib", [
        r"this software is provided " + Q + r"?as-is" + Q + r"?, without any express or implied warranty",
        r"the origin of this software must not be misrepresented"], 1),
    ("Unlicense", [r"this is free and unencumbered software released into the public domain"], 0),
    ("CC0", [r"cc0 1\.0 universal"], 0),
    ("AGPL", [r"gnu affero general public license"], 0),
    ("LGPL", [r"gnu lesser general public license|gnu library general public license"], 0),
    ("GPL", [r"gnu general public license"], 0),
]
BSD_PREAMBLE = (r"redistribution and use in source and binary forms, with or without "
                r"modification, are permitted provided that the following conditions are met")
BSD_SRC = r"redistributions of source code must retain the above copyright notice"
BSD_BIN = r"redistributions in binary form must reproduce the above copyright notice"
BSD_ADVERT = r"all advertising materials mentioning features or use of this software must display"


def classify(raw_text):
    """Labels found in one licence text, sorted; ['UNKNOWN'] if none is recognised."""
    text = collapse(raw_text)
    labels = []
    for label, patterns, _ in RULES:
        if all(re.search(p, text, re.I) for p in patterns):
            labels.append(label)
    if "BSD-3-Clause" not in labels and re.search(BSD_PREAMBLE, text, re.I) \
            and re.search(BSD_SRC, text, re.I) and re.search(BSD_BIN, text, re.I):
        labels.append("BSD-2-Clause")
    if re.search(BSD_ADVERT, text, re.I):  # a 4-clause BSD is not what the rules assume
        labels = [l for l in labels if l not in ("BSD-2-Clause", "BSD-3-Clause")]
        labels.append("UNKNOWN")
    if "Apache-2.0" in labels and "Apache-2.0(header)" in labels:
        labels.remove("Apache-2.0(header)")
    if "Apache-2.0(header)" in labels:
        labels[labels.index("Apache-2.0(header)")] = "Apache-2.0"
    if "MPL-2.0" in labels:  # MPL names the GNU licences as Secondary Licenses
        labels = [l for l in labels if l not in FORBIDDEN]
    return sorted(set(labels)) or ["UNKNOWN"]


LICENCE_FILE = re.compile(r"^(licen[cs]e|copying|unlicense|copyright)([-_.].*)?$", re.I)


def read_text(path):
    with open(path, "rb") as f:
        raw = f.read()
    try:
        return raw.decode("utf-8")
    except UnicodeDecodeError:
        return raw.decode("latin-1")


def licence_labels(directory):
    """(labels, file_names) from every licence file at the top of [directory]."""
    names = sorted(n for n in os.listdir(directory)
                   if LICENCE_FILE.match(n) and os.path.isfile(os.path.join(directory, n)))
    labels = set()
    for n in names:
        labels.update(classify(read_text(os.path.join(directory, n))))
    if len(labels) > 1:
        labels.discard("UNKNOWN")
    return sorted(labels) or ["MISSING"], names


# ---------------------------------------------------------------- inputs

def parse_lock(path):
    """[{name, version, kind, source}] from pubspec.lock (no YAML dependency)."""
    packages, current = [], None
    in_desc = False
    with open(path, encoding="utf-8") as f:
        lines = f.read().splitlines()
    for line in lines:
        if re.match(r"^  \S.*:\s*$", line) and not line.startswith("    "):
            current = {"name": line.strip().rstrip(":"), "kind": "", "source": "",
                       "version": "", "url": ""}
            packages.append(current)
            in_desc = False
        elif current is not None:
            s = line.strip()
            if s.startswith("dependency:"):
                current["kind"] = s.split(":", 1)[1].strip().strip('"')
            elif s.startswith("source:"):
                current["source"] = s.split(":", 1)[1].strip()
            elif s.startswith("version:"):
                current["version"] = s.split(":", 1)[1].strip().strip('"')
            elif s.startswith("description:"):
                in_desc = True
            elif in_desc and s.startswith("url:"):
                current["url"] = s.split(":", 1)[1].strip().strip('"')
    return packages


def runtime_closure(graph_path, root_name=None):
    with open(graph_path, encoding="utf-8") as f:
        graph = json.load(f)
    by_name = {p["name"]: p for p in graph["packages"]}
    root = root_name or graph["roots"][0]
    seen, stack = set(), list(by_name[root].get("dependencies", []))
    while stack:
        n = stack.pop()
        if n in seen or n not in by_name:
            continue
        seen.add(n)
        stack.extend(by_name[n].get("dependencies", []))
    return seen


def cache_dir_for(pub_cache, pkg):
    host = re.sub(r"^https?://", "", pkg["url"] or "https://pub.dev").replace(":", "%58")
    return os.path.join(pub_cache, "hosted", host, "%s-%s" % (pkg["name"], pkg["version"]))


# -------------------------------------------------------------- inventory

# Facts about specific packages that the phrase rules cannot express.
NOTES = {
    "sky_engine": "Carries the Flutter engine's third-party notice file (about 1,600 sections: "
                  "ICU/Unicode, Skia, HarfBuzz, libjpeg-turbo, FreeType, ...). The rules recognise "
                  "only part of it; the rest is not classified here. The in-app licence page shows "
                  "the full text.",
    "flutter_localizations": "Has no LICENSE file of its own; covered by the Flutter repository LICENSE.",
    "flutter_web_plugins": "Has no LICENSE file of its own; covered by the Flutter repository LICENSE.",
    "flutter_test": "Has no LICENSE file of its own; covered by the Flutter repository LICENSE.",
}


def sdk_licence(name, flutter_root):
    """Licence of an SDK package: its own file if it has one, else the repository's."""
    if not flutter_root:
        return ["MISSING"], []
    for base in (os.path.join(flutter_root, "packages"), os.path.join(flutter_root, "bin", "cache", "pkg")):
        d = os.path.join(base, name)
        if os.path.isdir(d):
            labels, files = licence_labels(d)
            if labels != ["MISSING"]:
                return labels, files
    root = os.path.join(flutter_root, "LICENSE")
    if os.path.isfile(root):
        return classify(read_text(root)), ["(Flutter repository LICENSE)"]
    return ["MISSING"], []


def build_inventory(lock, closure, pub_cache, flutter_root):
    rows = []
    for pkg in lock:
        if pkg["source"] == "sdk":
            labels, files = sdk_licence(pkg["name"], flutter_root)
        elif pkg["source"] == "hosted":
            d = cache_dir_for(pub_cache, pkg)
            if not os.path.isdir(d):
                raise EnvironmentError("package not in the pub cache: %s" % d)
            labels, files = licence_labels(d)
        else:
            labels, files = ["UNKNOWN"], []
        rows.append({
            "name": pkg["name"], "version": pkg["version"],
            "scope": "runtime" if pkg["name"] in closure else "dev-only",
            "direct": pkg["kind"].startswith("direct"),
            "licence": "+".join(labels), "labels": labels, "files": files,
            "note": NOTES.get(pkg["name"], ""),
        })
    rows.sort(key=lambda r: r["name"])
    return rows


def evaluate(rows, exceptions):
    """[(severity, message)]; severity 'error' fails the check."""
    problems = []
    granted = exceptions.get("packages", {})
    used = set()
    for r in rows:
        labels = set(r["labels"])
        if r["scope"] != "runtime":
            if labels & FORBIDDEN:
                problems.append(("note", "%s is dev-only and %s (not distributed)"
                                 % (r["name"], r["licence"])))
            continue
        if labels & FORBIDDEN:
            problems.append(("error", "%s %s is %s: copyleft is not acceptable in the app"
                             % (r["name"], r["version"], r["licence"])))
            continue
        if labels and labels <= PERMISSIVE:
            continue
        grant = granted.get(r["name"])
        if grant is None:
            problems.append(("error", "%s %s is %s: not permissive and has no exception in "
                             "docs/legal/license-exceptions.json" % (r["name"], r["version"], r["licence"])))
        elif grant.get("licence") != r["licence"]:
            problems.append(("error", "%s changed licence (%s, exception granted for %s)"
                             % (r["name"], r["licence"], grant.get("licence"))))
            used.add(r["name"])
        else:
            used.add(r["name"])
    for name in sorted(set(granted) - used):
        problems.append(("error", "exception for %s is no longer needed (not in the runtime "
                         "closure or now permissive): remove it" % name))
    return problems


# --------------------------------------------------------------- document

def render(rows, exceptions):
    runtime = [r for r in rows if r["scope"] == "runtime"]
    counts = {}
    for r in rows:
        counts[r["licence"]] = counts.get(r["licence"], 0) + 1
    out = []
    w = out.append
    w("# Third-party licences (generated)\n")
    w("> Generated by `tool/licenses/license_inventory.py --write` from `pubspec.lock`, the packages' "
      "LICENSE files and `.dart_tool/package_graph.json`. **Do not edit by hand**; CI runs "
      "`--check`, which fails when this file is stale or the policy is broken. "
      "Owner decision D-021: prefer free, commercially redistributable components.\n")
    w("This table classifies each package by the *text* of its licence file (phrase rules, no "
      "network). It is an engineering inventory, not legal advice. Native SDKs pulled in through "
      "Gradle or CocoaPods (Firebase, Facebook, Google Maps, ExoPlayer, ...) and bundled non-code "
      "assets are **not** covered here; see `ASSET-PROVENANCE.md`. The in-app page "
      "(More > Open-source licenses) shows the licence texts themselves.\n")
    w("## Policy\n")
    w("Every package in the runtime closure must be permissive (%s). Anything else needs an entry "
      "in `license-exceptions.json` with a reason, valid only while the package keeps the "
      "licence it was granted for; GPL/LGPL/AGPL is never accepted.\n" % ", ".join(sorted(PERMISSIVE)))
    w("## Summary\n")
    w("- packages in `pubspec.lock`: **%d** (%d runtime, %d dev-only)" %
      (len(rows), len(runtime), len(rows) - len(runtime)))
    w("")
    w("| Licence (by text) | Packages |")
    w("|---|---|")
    for lic in sorted(counts, key=lambda k: (-counts[k], k)):
        w("| %s | %d |" % (lic, counts[lic]))
    w("")
    w("## Exceptions in force\n")
    granted = exceptions.get("packages", {})
    if granted:
        w("| Package | Licence | Why it is allowed for now |")
        w("|---|---|---|")
        for name in sorted(granted):
            g = granted[name]
            w("| `%s` | %s | %s |" % (name, g.get("licence", ""), g.get("reason", "")))
    else:
        w("None.")
    w("")
    w("## Runtime packages that are not plainly permissive\n")
    flagged = [r for r in runtime if not set(r["labels"]) <= PERMISSIVE or len(r["labels"]) > 1]
    if flagged:
        w("| Package | Version | Licence (by text) | Direct |")
        w("|---|---|---|---|")
        for r in flagged:
            w("| `%s` | %s | %s | %s |" % (r["name"], r["version"], r["licence"],
                                           "yes" if r["direct"] else "no"))
        w("")
        w("Mixed labels (`A+B`) mean the package's licence files contain several licences "
          "(for example an extra third-party notice); read the file for the exact terms.")
    else:
        w("None.")
    w("")
    noted = [r for r in rows if r["note"]]
    if noted:
        w("## Notes\n")
        for r in noted:
            w("- `%s` (%s): %s" % (r["name"], r["licence"], r["note"]))
        w("")
    w("## All packages\n")
    w("| Package | Version | Scope | Direct | Licence (by text) |")
    w("|---|---|---|---|---|")
    for r in rows:
        w("| `%s` | %s | %s | %s | %s |" % (r["name"], r["version"], r["scope"],
                                             "yes" if r["direct"] else "", r["licence"]))
    w("")
    return "\n".join(out)


def main(argv=None):
    ap = argparse.ArgumentParser(description=__doc__.split("\n")[0])
    mode = ap.add_mutually_exclusive_group()
    mode.add_argument("--check", action="store_true", help="policy + document is current (default)")
    mode.add_argument("--write", action="store_true", help="regenerate the document")
    ap.add_argument("--lock", default="pubspec.lock")
    ap.add_argument("--graph", default=".dart_tool/package_graph.json")
    ap.add_argument("--pub-cache", default=os.environ.get("PUB_CACHE") or os.path.expanduser("~/.pub-cache"))
    ap.add_argument("--flutter-root", default=os.environ.get("FLUTTER_ROOT") or "")
    ap.add_argument("--doc", default="docs/legal/THIRD-PARTY-LICENSES.md")
    ap.add_argument("--exceptions", default="docs/legal/license-exceptions.json")
    a = ap.parse_args(argv)

    if not a.flutter_root:  # derive from `flutter` on PATH
        for d in os.environ.get("PATH", "").split(os.pathsep):
            exe = os.path.join(d, "flutter")
            if os.path.isfile(exe):
                a.flutter_root = os.path.dirname(os.path.dirname(os.path.realpath(exe)))
                break
    try:
        lock = parse_lock(a.lock)
        closure = runtime_closure(a.graph)
        rows = build_inventory(lock, closure, a.pub_cache, a.flutter_root)
    except (OSError, KeyError, ValueError) as e:
        print("license_inventory: environment incomplete: %s" % e, file=sys.stderr)
        print("(run `flutter pub get --enforce-lockfile` first)", file=sys.stderr)
        return 2
    exceptions = {}
    if os.path.isfile(a.exceptions):
        with open(a.exceptions, encoding="utf-8") as f:
            exceptions = json.load(f)

    problems = evaluate(rows, exceptions)
    for sev, msg in problems:
        print("%s: %s" % (sev.upper(), msg))
    document = render(rows, exceptions)

    if a.write:
        os.makedirs(os.path.dirname(a.doc), exist_ok=True)
        with open(a.doc, "w", encoding="utf-8") as f:
            f.write(document)
        print("wrote %s (%d packages)" % (a.doc, len(rows)))
        return 1 if any(s == "error" for s, _ in problems) else 0

    failed = any(s == "error" for s, _ in problems)
    current = read_text(a.doc) if os.path.isfile(a.doc) else None
    if current != document:
        print("ERROR: %s is missing or stale; run: python3 tool/licenses/license_inventory.py --write" % a.doc)
        failed = True
    if not failed:
        print("license inventory ok: %d packages, %d exception(s) in force"
              % (len(rows), len(exceptions.get("packages", {}))))
    return 1 if failed else 0


if __name__ == "__main__":
    sys.exit(main())
