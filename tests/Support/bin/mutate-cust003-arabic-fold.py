#!/usr/bin/env python3
"""`CUST-003` / `J38` — mutation harness for the Arabic fold's two character strips.

Each mutation is applied to `app/Support/Search/ArabicSearchText.php` ALONE, the focused suites are
run, and the file is restored. One predicate at a time: a battery that removes both strips together
cannot tell you which of them any test was actually measuring.

    python3 tests/Support/bin/mutate-cust003-arabic-fold.py

Expected, and the point of recording it: SEVEN of the eight are killed and the EIGHTH SURVIVES BY
BEING EQUIVALENT. `M4` reorders the fold's three passes, and that reordering changes nothing —
which is how the docblock's original claim that the order was load-bearing was found to be FALSE.
The claim was corrected and `ArabicFoldInvisibleAndCombiningTest::the_three_passes_commute` now
asserts the real property, so `M4` surviving is a recorded equivalence rather than an escaped
defect. `M6` and `M7` are that test's own mutants: they break one of the three facts about `MAP`
that make the passes commute, and it catches both.

Restores the file in a `finally`, so an interrupted run does not leave a mutant on disk. Verify with
`git diff --stat -- app/Support/Search/ArabicSearchText.php` afterwards.
"""

import pathlib
import subprocess
import sys

ROOT = pathlib.Path(__file__).resolve().parents[3]
TARGET = ROOT / "app/Support/Search/ArabicSearchText.php"

UNIT = "tests/Unit/Search/ArabicFoldInvisibleAndCombiningTest.php"
PIN = "tests/Unit/Search/ArabicSearchTextTest.php"
DOOR = "tests/Feature/Storefront/ArabicProductSearchTest.php"

MARKS = "'/(?:(?=\\p{Mn})\\p{Arabic}|\\x{0640})/u'"
OLD_RANGE = "'/[\\x{064B}-\\x{0652}\\x{0670}\\x{0640}]/u'"
STRIP_FORMATS = "        $text = preg_replace(self::FORMAT_CONTROLS, '', $text) ?? $text;\n\n"
STRIP_MARKS = "        $text = preg_replace(self::ARABIC_MARKS, '', $text) ?? $text;"

# (label, what it breaks, [(find, replace)], tests, expected)
MUTATIONS = [
    ("M0", "both strips removed -- the TDD re-check that the tests fail without the fix",
     [(STRIP_MARKS + "\n\n" + STRIP_FORMATS.rstrip("\n"), STRIP_MARKS)],
     [UNIT, DOOR], "killed"),
    ("M1", "ARABIC_MARKS reverted to the old U+064B..U+0652 range; FORMAT_CONTROLS kept",
     [(MARKS, OLD_RANGE)], [UNIT, DOOR], "killed"),
    ("M2", "the FORMAT_CONTROLS strip deleted; ARABIC_MARKS kept",
     [(STRIP_FORMATS, "")], [UNIT, DOOR], "killed"),
    ("M3", "the script restriction dropped: bare \\p{Mn}, which also folds Latin accents",
     [(MARKS, "'/(?:\\p{Mn}|\\x{0640})/u'")], [UNIT], "killed"),
    ("M4", "the MAP applied BEFORE the strips",
     [(STRIP_MARKS, "        $text = strtr($text, self::MAP);\n\n" + STRIP_MARKS),
      ("        return strtr($text, self::MAP);", "        return $text;")],
     [UNIT, PIN], "EQUIVALENT -- expected to survive, see this file's docstring"),
    ("M5", "over-strip: \\p{Arabic} wholesale, which erases the letters too",
     [(MARKS, "'/\\p{Arabic}/u'")], [UNIT], "killed"),
    ("M6", "a MULTI-CHARACTER MAP key, which makes the pass order matter",
     [("'\u0629' => '\u0647',", "'\u0629' => '\u0647', '\u0644\u0627' => 'la',")], [UNIT], "killed"),
    ("M7", "a MAP key that is itself a combining mark, same consequence",
     [("'\u0629' => '\u0647',", "'\u0629' => '\u0647', \"\\u{064E}\" => 'a',")], [UNIT], "killed"),
]


def run(tests):
    out = subprocess.run(
        ["php", "artisan", "test", *tests],
        cwd=ROOT, capture_output=True, text=True,
    )
    for line in out.stdout.splitlines():
        if line.strip().startswith("Tests:"):
            return line.strip(), out.returncode
    return "(no Tests: line -- the run did not complete)", out.returncode


def main():
    original = TARGET.read_text(encoding="utf-8")
    verdicts = []

    try:
        for label, what, edits, tests, expected in MUTATIONS:
            mutant = original
            for find, replace in edits:
                if find not in mutant:
                    print(f"  [{label}] SKIPPED -- anchor not found; the source has moved:\n"
                          f"           {find[:90]!r}")
                    verdicts.append((label, "ANCHOR MISSING"))
                    mutant = None
                    break
                mutant = mutant.replace(find, replace, 1)

            if mutant is None:
                continue

            print(f"\n=== {label}  {what}")
            TARGET.write_text(mutant, encoding="utf-8")
            summary, code = run(tests)
            caught = code != 0
            print(f"  {summary}")
            print(f"  verdict: {'CAUGHT' if caught else 'SURVIVED'}   (expected: {expected})")
            verdicts.append((label, "CAUGHT" if caught else "SURVIVED"))
            TARGET.write_text(original, encoding="utf-8")
    finally:
        TARGET.write_text(original, encoding="utf-8")

    print("\n=== restored; confirming the clean tree is green")
    summary, code = run([UNIT, PIN, DOOR])
    print(f"  {summary}")

    print("\n=== summary")
    for label, verdict in verdicts:
        print(f"  {label}: {verdict}")

    expected_survivors = {"M4"}
    survivors = {label for label, verdict in verdicts if verdict == "SURVIVED"}

    if survivors != expected_survivors:
        print(f"\nUNEXPECTED: survivors {sorted(survivors)} != {sorted(expected_survivors)}")
        return 1

    return 0 if code == 0 else 1


if __name__ == "__main__":
    sys.exit(main())
