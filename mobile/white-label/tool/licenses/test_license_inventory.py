#!/usr/bin/env python3
"""Tests for license_inventory.py - synthetic packages only, no network.

    python3 -m unittest discover -s tool/licenses -p 'test_*.py'
"""
import json
import os
import sys
import tempfile
import unittest

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import license_inventory as li  # noqa: E402

MIT = """Copyright (c) 2020 Someone

Permission is hereby granted, free of charge, to any person obtaining a copy of this software and associated documentation files (the "Software"), to deal in the Software without restriction, including without limitation the rights to use, copy, modify, merge, publish, distribute, sublicense, and/or sell copies of the Software, and to permit persons to whom the Software is furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND."""

BSD_BODY = """Redistribution and use in source and binary forms, with or without modification, are permitted provided that the following conditions are met:

1. Redistributions of source code must retain the above copyright notice, this list of conditions and the following disclaimer.
2. Redistributions in binary form must reproduce the above copyright notice, this list of conditions and the following disclaimer in the documentation and/or other materials provided with the distribution.
"""
BSD3 = "Copyright 2019 The Authors.\n\n" + BSD_BODY + \
    "3. Neither the name of the copyright holder nor the names of its contributors may be used to endorse or promote products derived from this software without specific prior written permission.\n\nTHIS SOFTWARE IS PROVIDED AS IS."
BSD2 = "Copyright 2019 The Authors.\n\n" + BSD_BODY + "\nTHIS SOFTWARE IS PROVIDED AS IS."
BSD4 = BSD3 + "\n4. All advertising materials mentioning features or use of this software must display the following acknowledgement."
APACHE = "Apache License\nVersion 2.0, January 2004\n\nTERMS AND CONDITIONS FOR USE, REPRODUCTION, AND DISTRIBUTION\n\nLicensed under the Apache License, Version 2.0 (the \"License\");"
APACHE_HEADER = "Licensed under the Apache License, Version 2.0 (the \"License\"); you may not use this file except in compliance with the License."
ISC = "Permission to use, copy, modify, and/or distribute this software for any purpose with or without fee is hereby granted, provided that the above copyright notice and this permission notice appear in all copies."
ZLIB = "This software is provided 'as-is', without any express or implied warranty.\n\nThe origin of this software must not be misrepresented; you must not claim that you wrote the original software."
MPL = "Mozilla Public License Version 2.0\n\n... Secondary License means either the GNU General Public License, Version 2.0, the GNU Lesser General Public License, Version 2.1, the GNU Affero General Public License, Version 3.0 ..."
GPL = "GNU GENERAL PUBLIC LICENSE\nVersion 3, 29 June 2007"
SYNCFUSION = "The Syncfusion Essential Studio license and copyright\nThis package can be licensed either under the Community License or a commercial license.\nUnder no circumstances can you use this product without (1) either a Community License or a commercial license and (2) without agreeing."


def chromium(text):
    """Chromium-style licence file: wrapped at 60 columns, every line '// '-prefixed,
    so phrases the rules look for are split across lines by the comment marker."""
    import textwrap
    wrapped = []
    for para in text.split("\n"):
        wrapped.extend(textwrap.wrap(para, 60) or [""])
    return "\n".join("// " + line if line else "//" for line in wrapped)


class Classify(unittest.TestCase):
    def test_standard_licences(self):
        for text, label in [(MIT, "MIT"), (BSD3, "BSD-3-Clause"), (BSD2, "BSD-2-Clause"),
                            (APACHE, "Apache-2.0"), (ISC, "ISC"), (ZLIB, "Zlib"),
                            (GPL, "GPL"), (SYNCFUSION, "Syncfusion/commercial")]:
            self.assertEqual(li.classify(text), [label], label)

    def test_apache_header_alone_is_apache(self):
        self.assertEqual(li.classify(APACHE_HEADER), ["Apache-2.0"])
        self.assertEqual(li.classify(APACHE + "\n" + APACHE_HEADER), ["Apache-2.0"])

    def test_chromium_comment_prefix_is_ignored(self):
        self.assertEqual(li.classify(chromium(BSD3)), ["BSD-3-Clause"])

    def test_mpl_is_not_mistaken_for_gpl(self):
        self.assertEqual(li.classify(MPL), ["MPL-2.0"])

    def test_a_four_clause_bsd_is_unknown_not_permissive(self):
        self.assertEqual(li.classify(BSD4), ["UNKNOWN"])

    def test_unrecognised_text_is_unknown(self):
        self.assertEqual(li.classify("Do what you like, mostly."), ["UNKNOWN"])
        self.assertEqual(li.classify(""), ["UNKNOWN"])

    def test_several_licences_in_one_file_are_all_reported(self):
        self.assertEqual(li.classify(MIT + "\n\n" + BSD3), ["BSD-3-Clause", "MIT"])


class Directory(unittest.TestCase):
    def test_labels_union_over_licence_files_and_unknown_is_dropped(self):
        with tempfile.TemporaryDirectory() as d:
            open(os.path.join(d, "LICENSE"), "w").write(MIT)
            open(os.path.join(d, "LICENSE-other.md"), "w").write("see the author")
            open(os.path.join(d, "README.md"), "w").write(GPL)  # not a licence file
            labels, files = li.licence_labels(d)
            self.assertEqual(labels, ["MIT"])
            self.assertEqual(files, ["LICENSE", "LICENSE-other.md"])

    def test_no_licence_file_is_missing(self):
        with tempfile.TemporaryDirectory() as d:
            open(os.path.join(d, "README.md"), "w").write(MIT)
            self.assertEqual(li.licence_labels(d)[0], ["MISSING"])

    def test_only_unknown_text_stays_unknown(self):
        with tempfile.TemporaryDirectory() as d:
            open(os.path.join(d, "COPYING"), "w").write("mystery terms")
            self.assertEqual(li.licence_labels(d)[0], ["UNKNOWN"])


LOCK = """# Generated by pub
packages:
  alpha:
    dependency: "direct main"
    description:
      name: alpha
      sha256: "abc"
      url: "https://pub.dev"
    source: hosted
    version: "1.0.0"
  beta:
    dependency: transitive
    description:
      name: beta
      sha256: def
      url: "https://pub.dev"
    source: hosted
    version: "2.0.0"
  gamma:
    dependency: "direct dev"
    description:
      name: gamma
      sha256: ghi
      url: "https://pub.dev"
    source: hosted
    version: "3.0.0"
  flutter:
    dependency: "direct main"
    description: flutter
    source: sdk
    version: "0.0.0"
"""
GRAPH = {"roots": ["app"], "configVersion": 1, "packages": [
    {"name": "app", "dependencies": ["alpha", "flutter"], "devDependencies": ["gamma"]},
    {"name": "alpha", "dependencies": ["beta"]},
    {"name": "beta", "dependencies": []},
    {"name": "gamma", "dependencies": ["beta"]},
    {"name": "flutter", "dependencies": []},
]}


class Inputs(unittest.TestCase):
    def test_lock_parsing(self):
        with tempfile.NamedTemporaryFile("w", suffix=".lock", delete=False) as f:
            f.write(LOCK)
        try:
            pk = {p["name"]: p for p in li.parse_lock(f.name)}
        finally:
            os.unlink(f.name)
        self.assertEqual(set(pk), {"alpha", "beta", "gamma", "flutter"})
        self.assertEqual(pk["alpha"]["kind"], "direct main")
        self.assertEqual(pk["gamma"]["kind"], "direct dev")
        self.assertEqual(pk["beta"]["version"], "2.0.0")
        self.assertEqual(pk["flutter"]["source"], "sdk")

    def test_runtime_closure_excludes_dev_dependencies(self):
        with tempfile.NamedTemporaryFile("w", suffix=".json", delete=False) as f:
            json.dump(GRAPH, f)
        try:
            self.assertEqual(li.runtime_closure(f.name), {"alpha", "beta", "flutter"})
        finally:
            os.unlink(f.name)


def row(name, labels, scope="runtime"):
    return {"name": name, "version": "1.0.0", "scope": scope, "direct": False,
            "licence": "+".join(labels), "labels": labels, "files": [], "note": ""}


class Policy(unittest.TestCase):
    def errors(self, rows, exc=None):
        return [m for s, m in li.evaluate(rows, {"packages": exc or {}}) if s == "error"]

    def test_permissive_runtime_packages_pass(self):
        self.assertEqual(self.errors([row("a", ["MIT"]), row("b", ["Apache-2.0", "BSD-3-Clause"])]), [])

    def test_weak_copyleft_needs_an_exception(self):
        self.assertEqual(len(self.errors([row("m", ["MPL-2.0"])])), 1)
        self.assertEqual(self.errors([row("m", ["MPL-2.0"])], {"m": {"licence": "MPL-2.0", "reason": "x"}}), [])

    def test_commercial_unknown_and_missing_need_an_exception(self):
        for labels in (["Syncfusion/commercial"], ["UNKNOWN"], ["MISSING"]):
            self.assertEqual(len(self.errors([row("x", labels)])), 1, labels)

    def test_an_exception_does_not_survive_a_licence_change(self):
        errs = self.errors([row("m", ["GPL-free-but-different"])], {"m": {"licence": "MPL-2.0"}})
        self.assertTrue(any("changed licence" in e for e in errs))

    def test_a_stale_exception_is_an_error(self):
        errs = self.errors([row("m", ["MIT"])], {"m": {"licence": "MPL-2.0"}})
        self.assertTrue(any("no longer needed" in e for e in errs))
        errs = self.errors([row("m", ["MPL-2.0"], scope="dev-only")], {"m": {"licence": "MPL-2.0"}})
        self.assertTrue(any("no longer needed" in e for e in errs))

    def test_gpl_family_in_runtime_is_never_excepted(self):
        for lic in ("GPL", "LGPL", "AGPL"):
            errs = self.errors([row("g", [lic])], {"g": {"licence": lic, "reason": "please"}})
            self.assertTrue(any("copyleft is not acceptable" in e for e in errs), lic)

    def test_dev_only_packages_are_not_distributed(self):
        self.assertEqual(self.errors([row("t", ["MPL-2.0"], scope="dev-only"),
                                      row("u", ["UNKNOWN"], scope="dev-only")]), [])
        notes = [m for s, m in li.evaluate([row("t", ["GPL"], scope="dev-only")], {}) if s == "note"]
        self.assertEqual(len(notes), 1)


class EndToEnd(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.TemporaryDirectory()
        d = self.dir.name
        os.makedirs(os.path.join(d, ".dart_tool"))
        os.makedirs(os.path.join(d, "docs", "legal"))
        open(os.path.join(d, "pubspec.lock"), "w").write(LOCK)
        json.dump(GRAPH, open(os.path.join(d, ".dart_tool", "package_graph.json"), "w"))
        self.cache = os.path.join(d, "cache")
        for name, ver, text in (("alpha", "1.0.0", MIT), ("beta", "2.0.0", BSD3), ("gamma", "3.0.0", ISC)):
            pkg = os.path.join(self.cache, "hosted", "pub.dev", "%s-%s" % (name, ver))
            os.makedirs(pkg)
            open(os.path.join(pkg, "LICENSE"), "w").write(text)
        self.flutter = os.path.join(d, "flutter")
        os.makedirs(self.flutter)
        open(os.path.join(self.flutter, "LICENSE"), "w").write(BSD3)

    def tearDown(self):
        self.dir.cleanup()

    def run_tool(self, *extra):
        d = self.dir.name
        return li.main(["--lock", os.path.join(d, "pubspec.lock"),
                        "--graph", os.path.join(d, ".dart_tool", "package_graph.json"),
                        "--pub-cache", self.cache, "--flutter-root", self.flutter,
                        "--doc", os.path.join(d, "docs", "legal", "T.md"),
                        "--exceptions", os.path.join(d, "docs", "legal", "e.json"), *extra])

    def test_write_then_check_passes_and_stale_doc_fails(self):
        self.assertEqual(self.run_tool("--check"), 1, "no document yet")
        self.assertEqual(self.run_tool("--write"), 0)
        self.assertEqual(self.run_tool("--check"), 0)
        doc = os.path.join(self.dir.name, "docs", "legal", "T.md")
        with open(doc, "a") as f:
            f.write("hand edit\n")
        self.assertEqual(self.run_tool("--check"), 1)

    def test_the_document_is_deterministic_and_lists_every_package(self):
        self.run_tool("--write")
        doc = os.path.join(self.dir.name, "docs", "legal", "T.md")
        first = open(doc).read()
        self.run_tool("--write")
        self.assertEqual(open(doc).read(), first)
        for name in ("alpha", "beta", "gamma", "flutter"):
            self.assertIn("`%s`" % name, first)
        self.assertIn("| `gamma` | 3.0.0 | dev-only |", first)
        self.assertNotIn(self.dir.name, first, "no machine paths in the document")

    def test_a_non_permissive_runtime_package_fails_the_check_even_after_write(self):
        pkg = os.path.join(self.cache, "hosted", "pub.dev", "beta-2.0.0", "LICENSE")
        open(pkg, "w").write(GPL)
        self.assertEqual(self.run_tool("--write"), 1)

    def test_a_missing_cache_is_an_environment_error(self):
        os.rename(os.path.join(self.cache, "hosted", "pub.dev", "alpha-1.0.0"),
                  os.path.join(self.cache, "hosted", "pub.dev", "moved"))
        self.assertEqual(self.run_tool("--check"), 2)

    def test_a_missing_graph_is_an_environment_error(self):
        os.unlink(os.path.join(self.dir.name, ".dart_tool", "package_graph.json"))
        self.assertEqual(self.run_tool("--check"), 2)


if __name__ == "__main__":
    unittest.main()
