#!/usr/bin/env python3
"""The Gradle side of the dependency inventory — the half pub cannot see.

`tool/licenses/license_inventory.py` covers pub packages, and says of itself
that native SDKs resolved through Gradle or CocoaPods are out of its scope.
This covers the Gradle half for Android: the artifacts a real build resolved,
what each one declares, which of them ship prebuilt native libraries, and which
carry a NOTICE that a redistributor has to reproduce (OI-064, OI-047).

Two modes, deliberately separate:

    python3 tool/native_dependency_inventory.py --from-gradle-cache
        Audits a Gradle module cache on a machine that has built this app and
        rewrites docs/legal/native-dependencies.json — the evidence file.

    python3 tool/native_dependency_inventory.py            # --check (CI)
    python3 tool/native_dependency_inventory.py --write
        Renders docs/legal/NATIVE-DEPENDENCIES.md from that evidence and
        compares it (or writes it). Needs no Gradle, no Android SDK and no
        network, so it runs anywhere the tests run.

What it does **not** do: claim that every native dependency is licensed or
cleared. Each row carries how it was verified, and an artifact whose licence
its POM states as "Other" with an empty URL is recorded exactly that way.
The Apple side is absent, not assumed: CocoaPods resolution needs a macOS
machine this project has never had.
"""

from __future__ import annotations

import argparse
import hashlib
import json
import os
import re
import sys
import zipfile

REPO = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
EVIDENCE = os.path.join(REPO, "docs", "legal", "native-dependencies.json")
DOC = os.path.join(REPO, "docs", "legal", "NATIVE-DEPENDENCIES.md")

DEFAULT_CACHE = "/root/.gradle/caches/modules-2/files-2.1"

# Which pub package drags each coordinate in. Written down rather than guessed,
# because "why is a document parser in a shop app" is the first question a
# reader asks.
PULLED_IN_BY = {
    "org.apache.tika:tika-core": "file_picker (file type detection)",
    "eu.simonbinder:sqlite3-native-library": "sqlite3_flutter_libs (via drift)",
    "androidx.datastore:datastore-core-android": "shared_preferences / datastore",
    "com.github.marain87:PdfiumAndroid": "flutter_pdfview (PDF preview)",
    "com.github.marain87:AndroidPdfViewer": "flutter_pdfview (PDF preview)",
    "com.facebook.android:facebook-android-sdk": "facebook_app_events",
    "commons-io:commons-io": "org.apache.tika:tika-core (transitively)",
    "io.flutter:arm64_v8a_release": "the Flutter engine itself",
    "io.flutter:armeabi_v7a_release": "the Flutter engine itself",
    "io.flutter:x86_64_release": "the Flutter engine itself",
}

ABI_DIRS = ("arm64-v8a", "armeabi-v7a", "x86", "x86_64")


def _sha256(path: str) -> str:
    h = hashlib.sha256()
    with open(path, "rb") as fh:
        for chunk in iter(lambda: fh.read(65536), b""):
            h.update(chunk)
    return h.hexdigest()


def _pom_licences(path: str) -> list[dict]:
    try:
        text = open(path, encoding="utf-8", errors="replace").read()
    except OSError:
        return []
    block = re.search(r"<licenses>(.*?)</licenses>", text, re.S)
    if not block:
        return []
    out = []
    for lic in re.findall(r"<license>(.*?)</license>", block.group(1), re.S):
        name = re.search(r"<name>(.*?)</name>", lic, re.S)
        url = re.search(r"<url>(.*?)</url>", lic, re.S)
        out.append({
            "name": (name.group(1).strip() if name else ""),
            "url": (url.group(1).strip() if url else ""),
        })
    return out


def _archive_facts(path: str) -> dict:
    """Native libraries and notice files inside an .aar or .jar."""
    native, notices = [], []
    try:
        with zipfile.ZipFile(path) as zf:
            for info in zf.infolist():
                name = info.filename
                if name.endswith(".so"):
                    parts = name.split("/")
                    abi = next((p for p in parts if p in ABI_DIRS), "?")
                    native.append({"path": name, "abi": abi, "bytes": info.file_size})
                upper = name.upper()
                if upper.endswith(("META-INF/NOTICE", "META-INF/NOTICE.TXT",
                                   "META-INF/LICENSE", "META-INF/LICENSE.TXT")):
                    entry = {"path": name, "bytes": info.file_size}
                    if upper.endswith(("NOTICE", "NOTICE.TXT")):
                        entry["text"] = zf.read(name).decode("utf-8", "replace")
                    notices.append(entry)
    except (OSError, zipfile.BadZipFile):
        pass
    native.sort(key=lambda n: n["path"])
    notices.sort(key=lambda n: n["path"])
    return {"native_libraries": native, "notice_files": notices}


def resolved_coordinates(report: str) -> set[str]:
    """`group:name:version` of everything in a Gradle dependency report.

    Without this the audit would list the Android Gradle Plugin's own build
    tooling — tens of megabytes of compiler internals that never reach an APK —
    next to the libraries that do, which would make the page wrong in the more
    dangerous direction.
    """
    text = open(report, encoding="utf-8", errors="replace").read()
    found = set()
    for line in text.splitlines():
        # "+--- group:name:[range] -> 1.2.3" or "\--- group:name:1.2.3 (*)"
        m = re.search(r"--- ([A-Za-z0-9_.-]+):([A-Za-z0-9_.-]+):(\S+)", line)
        if not m:
            continue
        group, name, version = m.groups()
        arrow = re.search(r"-> ([0-9][A-Za-z0-9_.+-]*)", line)
        if arrow:
            version = arrow.group(1)
        found.add(f"{group}:{name}:{version.strip('()')}")
    return found


def audit_cache(cache: str, keep: set[str] | None = None) -> dict:
    if not os.path.isdir(cache):
        sys.stderr.write(f"no Gradle module cache at {cache}\n")
        raise SystemExit(2)
    artifacts = []
    for group in sorted(os.listdir(cache)):
        gdir = os.path.join(cache, group)
        if not os.path.isdir(gdir):
            continue
        for name in sorted(os.listdir(gdir)):
            ndir = os.path.join(gdir, name)
            for version in sorted(os.listdir(ndir)):
                vdir = os.path.join(ndir, version)
                binary, pom = None, None
                for root, _dirs, files in os.walk(vdir):
                    for f in files:
                        full = os.path.join(root, f)
                        if f.endswith((".aar", ".jar")) and not f.endswith("-sources.jar"):
                            binary = full
                        elif f.endswith(".pom"):
                            pom = full
                if binary is None:
                    continue
                facts = _archive_facts(binary)
                interesting = bool(facts["native_libraries"]) or any(
                    n["path"].upper().endswith(("NOTICE", "NOTICE.TXT"))
                    for n in facts["notice_files"])
                coord = f"{group}:{name}"
                if keep is not None and f"{coord}:{version}" not in keep:
                    continue
                if not interesting and coord not in PULLED_IN_BY:
                    continue
                artifacts.append({
                    "coordinate": f"{coord}:{version}",
                    "group": group,
                    "name": name,
                    "version": version,
                    "file": os.path.basename(binary),
                    "bytes": os.path.getsize(binary),
                    "sha256": _sha256(binary),
                    "licences_declared_in_pom": _pom_licences(pom) if pom else [],
                    "pulled_in_by": PULLED_IN_BY.get(coord, "unrecorded"),
                    **facts,
                })
    artifacts.sort(key=lambda a: a["coordinate"])
    return {
        "scope": "Android, Gradle-resolved artifacts on the app's release "
                 "runtime classpath" if keep is not None
                 else "Android, Gradle-resolved artifacts only",
        "not_covered": [
            "CocoaPods / iOS native dependencies (no macOS machine in this project)",
            "pub packages (tool/licenses/license_inventory.py covers those) "
            "\u2014 including the ones whose native code is COMPILED here "
            "rather than fetched: a debug APK of a generated merchant also "
            "carries libdartjni.so, which the `jni` package builds from "
            "source with CMake and the NDK, so it is a pub dependency and "
            "not a Gradle artifact",
        ],
        "verified_from": "the Gradle module cache of a machine that built this "
                         "application; a coordinate is not an artifact, so each "
                         "row carries the digest of the file that was read",
        "artifacts": artifacts,
    }


def render(evidence: dict) -> str:
    lines = [
        "# Native (Gradle-resolved) dependencies — Android",
        "",
        "<!-- Generated by tool/native_dependency_inventory.py. Do not edit by hand;",
        "     regenerate from the evidence file docs/legal/native-dependencies.json. -->",
        "",
        "`docs/legal/THIRD-PARTY-LICENSES.md` covers **pub** packages and says of itself",
        "that native SDKs resolved through Gradle or CocoaPods are outside its scope.",
        "This page is that scope, for Android (OI-064, OI-047).",
        "",
        f"**How these were verified:** {evidence['verified_from']}.",
        "",
        "**Not covered here:**",
    ]
    for item in evidence["not_covered"]:
        lines.append(f"* {item}")
    lines += [
        "",
        "| Artifact | Pulled in by | Licence declared in its POM | Native libraries | NOTICE inside |",
        "|---|---|---|---|---|",
    ]
    for a in evidence["artifacts"]:
        lic = "; ".join(
            f"{l['name']}" + (f" ({l['url']})" if l["url"] else " (no URL given)")
            for l in a["licences_declared_in_pom"]) or "not in this POM"
        libs = len(a["native_libraries"])
        abis = sorted({n["abi"] for n in a["native_libraries"]})
        native = f"{libs} (" + ", ".join(abis) + ")" if libs else "—"
        notice = "yes" if any(
            n["path"].upper().endswith(("NOTICE", "NOTICE.TXT"))
            for n in a["notice_files"]) else "no"
        lines.append(
            f"| `{a['coordinate']}`<br>{a['bytes']:,} bytes, sha256 `{a['sha256'][:16]}…` "
            f"| {a['pulled_in_by']} | {lic} | {native} | {notice} |")

    lines += [
        "",
        "## What each row means for a redistributor",
        "",
        "* A **NOTICE inside** an Apache-2.0 artifact has to travel with anything built",
        "  from it (§4(d)). Those texts are reproduced verbatim in the in-app licence",
        "  page (`lib/core/licensing/asset_licenses.dart`), not paraphrased here.",
        "* **Native libraries** are prebuilt binaries: their own upstream components are",
        "  not visible from the artifact, which is why the PDFium chain has its own",
        "  entry and its own open issue (OI-047).",
        "* **Not in this POM** means the artifact's own POM declares no licence. A",
        "  parent POM often does (both Apache Commons artifacts above are Apache-2.0",
        "  by their parent, and carry the NOTICE to prove it); this tool reads the",
        "  artifact's own POM only, and says so rather than resolving a chain it did",
        "  not read. A licence named `Other` with an empty URL is recorded as exactly",
        "  that: not an accusation and not a clearance, just what the publisher wrote.",
        "",
        "## Reproducing this",
        "",
        "```",
        "python3 tool/native_dependency_inventory.py --from-gradle-cache   # on a build machine",
        "python3 tool/native_dependency_inventory.py                       # check, anywhere",
        "```",
        "",
        "The evidence file is `docs/legal/native-dependencies.json`; this page is",
        "rendered from it, so the two cannot drift.",
        "",
    ]
    return "\n".join(lines)


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--from-gradle-cache", nargs="?", const=DEFAULT_CACHE,
                        metavar="DIR", help="audit a Gradle module cache")
    parser.add_argument("--runtime-classpath", metavar="FILE",
                        help="output of `gradlew :app:dependencies --configuration "
                             "releaseRuntimeClasspath`; restricts the audit to "
                             "what the app actually ships")
    parser.add_argument("--write", action="store_true",
                        help="render the document from the evidence file")
    args = parser.parse_args(argv)

    if args.from_gradle_cache:
        keep = (resolved_coordinates(args.runtime_classpath)
                if args.runtime_classpath else None)
        evidence = audit_cache(args.from_gradle_cache, keep)
        if keep is not None:
            evidence["verified_from"] += (
                f"; restricted to the {len(keep)} modules on the app's release "
                "runtime classpath, as resolved by Gradle")
        os.makedirs(os.path.dirname(EVIDENCE), exist_ok=True)
        with open(EVIDENCE, "w", encoding="utf-8") as fh:
            json.dump(evidence, fh, indent=1, sort_keys=True, ensure_ascii=False)
            fh.write("\n")
        with open(DOC, "w", encoding="utf-8") as fh:
            fh.write(render(evidence))
        print(f"audited {len(evidence['artifacts'])} artifact(s) from "
              f"{args.from_gradle_cache}")
        return 0

    if not os.path.exists(EVIDENCE):
        sys.stderr.write("missing docs/legal/native-dependencies.json; run with "
                         "--from-gradle-cache on a build machine\n")
        return 1
    with open(EVIDENCE, encoding="utf-8") as fh:
        evidence = json.load(fh)
    text = render(evidence)
    if args.write:
        with open(DOC, "w", encoding="utf-8") as fh:
            fh.write(text)
        print(f"wrote {os.path.relpath(DOC, REPO)}")
        return 0
    if not os.path.exists(DOC) or open(DOC, encoding="utf-8").read() != text:
        sys.stderr.write(f"ERROR: {os.path.relpath(DOC, REPO)} is missing or "
                         "stale; run with --write\n")
        return 1
    print(f"native dependency inventory ok: {len(evidence['artifacts'])} artifact(s)")
    return 0


if __name__ == "__main__":
    raise SystemExit(main(sys.argv[1:]))
