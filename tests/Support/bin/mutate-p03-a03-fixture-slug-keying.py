#!/usr/bin/env python3
"""Mutation battery for `StorefrontFixtureMediaIsNotServedTest` after the `P03-A-03` slug re-keying.

The fix it guards is small and entirely about a KEY: the committed catalogue tiles moved from
`fixtures/media/<store id>/p3fixt/` to `fixtures/media/by-slug/<store slug>/p3fixt/`, and the
seeder stages them at `uploads/<the id that store has in THIS database>/p3fixt/`. Every way of
undoing that is a silent regression -- the suite stays green, a developer's own database still
renders, and only a clean one breaks -- so each way is driven here and required to go red.

Restores are checked byte-for-byte, and a directory move is restored with the same move.

    python3 tests/Support/bin/mutate-p03-a03-fixture-slug-keying.py
"""

import hashlib
import os
import shutil
import subprocess
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))))
TEST = "tests/Unit/Ci/StorefrontFixtureMediaIsNotServedTest.php"
SEEDER = "docs/development/phase-3/tools/seed-storefront-fixture.php"
IGNORE = ".gitignore"
MEDIA = "docs/development/phase-3/fixtures/media"


def run_test():
    result = subprocess.run(["php", "artisan", "test", TEST],
                            cwd=ROOT, capture_output=True, text=True)
    return result.returncode, result.stdout + result.stderr


def digest_tree(relative):
    """A stable digest of a whole directory: every relative path plus every file's bytes."""
    base = os.path.join(ROOT, relative)
    sha = hashlib.sha256()

    for current, directories, files in os.walk(base):
        directories.sort()
        for name in sorted(files):
            path = os.path.join(current, name)
            sha.update(os.path.relpath(path, base).replace(os.sep, "/").encode())
            with open(path, "rb") as handle:
                sha.update(handle.read())

    return sha.hexdigest()


def text_mutation(label, relative, old, new, expected_case):
    path = os.path.join(ROOT, relative)
    stat = os.stat(path)

    with open(path, encoding="utf-8") as handle:
        source = handle.read()

    if source.count(old) != 1:
        return label + f" (anchor occurs {source.count(old)} times, not once)", None

    with open(path, "w", encoding="utf-8") as handle:
        handle.write(source.replace(old, new, 1))

    code, output = run_test()

    with open(path, "w", encoding="utf-8") as handle:
        handle.write(source)
    os.utime(path, (stat.st_atime, stat.st_mtime))

    return None, (code, output, expected_case)


def main():
    os.chdir(ROOT)

    code, output = run_test()
    if code != 0:
        print("PRECONDITION FAILED: the guard is not green before any mutation.")
        print(output[-2000:])
        return 2

    print("baseline: green\n")

    media_before = digest_tree(MEDIA)
    caught, survived = [], []

    def judge(label, result):
        """A mutation counts as CAUGHT only when the case that was supposed to redden did.

        The expected strings are deliberately SHORT fragments. The first version used full case
        names and the longest one -- "the committed catalogue tiles are keyed by slug and staged by
        resolved id" -- read as WRONG CASE although the right case had failed, because PHPUnit wraps
        its own output and the name was truncated in a captured (non-tty) run. A matcher that
        depends on terminal width turns a caught mutation into a reported survivor.
        """
        code, output, expected_case = result
        if code == 0:
            print(f"  SURVIVED {label}")
            survived.append(label)
        elif expected_case in output:
            print(f"  CAUGHT   {label}\n           by: {expected_case}")
            caught.append(label)
        else:
            print(f"  CAUGHT (WRONG CASE) {label}\n           expected '{expected_case}'")
            survived.append(label + " (wrong case)")

    text_mutations = [
        ("the ignore rule is narrowed back to specific store ids",
         IGNORE, "/uploads/*/p3fixt/", "/uploads/2/p3fixt/\n/uploads/5/p3fixt/\n/uploads/6/p3fixt/",
         "destinations are gitignored"),
        ("the seeder stops treating by-slug/ specially",
         SEEDER, "if (str_starts_with($relative, 'by-slug/')) {", "if (false) {",
         "tiles are keyed by slug"),
        ("the seeder stops resolving a slug to an id",
         SEEDER, "where('slug', $slug)->value('id')", "value('id')",
         "tiles are keyed by slug"),
        ("the staging target stops being the repository-root uploads/",
         SEEDER, "$target = base_path('uploads');", "$target = base_path('public/uploads');",
         "stages the committed media"),
    ]

    for label, relative, old, new, expected_case in text_mutations:
        broken, result = text_mutation(label, relative, old, new, expected_case)
        if broken:
            print(f"  SKIPPED  {broken}")
            survived.append(broken)
            continue
        judge(label, result)

    # A directory move back to the id key, which is the regression a reviewer is most likely to wave
    # through: the tree looks tidier and every existing developer database keeps working.
    source = os.path.join(ROOT, MEDIA, "by-slug", "aleppo-soap")
    target = os.path.join(ROOT, MEDIA, "2")

    if os.path.isdir(source) and not os.path.exists(target):
        shutil.move(source, target)
        code, output = run_test()
        shutil.move(target, source)
        judge("a store's tiles are moved back under an id-named directory",
              (code, output, "tiles are keyed by slug"))
    else:
        print("  SKIPPED  the id-directory move (source or target not in the expected state)")
        survived.append("the id-directory move")

    # A filename shared between two stores, which would make one store serve the other's picture
    # through the shared `uploads/<id>/p3fixt/` destination.
    donor = os.path.join(ROOT, MEDIA, "by-slug", "p3fixt-homs-tech", "p3fixt", "buds-pro.png")
    clash = os.path.join(ROOT, MEDIA, "by-slug", "p3fixt-latakia-green", "p3fixt", "buds-pro.png")

    if os.path.isfile(donor) and not os.path.exists(clash):
        shutil.copy(donor, clash)
        code, output = run_test()
        os.remove(clash)
        judge("two fixture stores are given the same tile filename",
              (code, output, "filename is shared"))
    else:
        print("  SKIPPED  the filename collision (donor missing or clash already present)")
        survived.append("the filename collision")

    if digest_tree(MEDIA) != media_before:
        print("\nRESTORE FAILED: the fixture media tree is not what it was. Check `git status`.")
        return 2

    print(f"\n{len(caught)} caught, {len(survived)} survived, {len(caught) + len(survived)} mutations")

    code, output = run_test()
    if code != 0:
        print("POSTCONDITION FAILED: the guard is not green again after restore.")
        print(output[-2000:])
        return 2

    print("postcondition: green, and the media tree digest is unchanged")

    return 0 if not survived else 1


if __name__ == "__main__":
    sys.exit(main())
