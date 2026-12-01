#!/usr/bin/env python3
"""
BOTH DIRECTIONS FOR EVERY `path:line` -> SYMBOL CONVERSION (2026-12-01).

Six inventories keyed an assertion on `path:line`. The line is useless in one direction and
useful in the other: it reddens on an insertion above it (noise -- six such notes in
`EloquentScopeBypassInventoryTest` alone, not one of them a finding) and it reddens on a change to
the thing it names (the whole value). A symbol key has to keep the second while losing the first,
and the way a conversion can go wrong is to lose BOTH -- which reads exactly like success, because
the inventory is then green through every change.

So every converted assertion is driven twice here, with the verdict DECLARED per mutation:

  SURVIVE  an insertion above the cited sites, usually a comment, which is what really happened
           each of the six times. The converted ratchet must not notice.
  CAUGHT   a change to the construct, the method or the set the key names. The converted ratchet
           must notice, or it is strictly worse than the line it replaced.

`mutate.run()` does the applying, reverting, mtime restoration and its own three anti-lying
guards (anchor must occur exactly once; the filter must select a test; a Blade mutation clears the
compiled view). This script adds only the EXPECTATION, because `mutate.run()` treats a survivor as
a failure and half of these mutations are supposed to survive. A run whose verdict cannot be read
out of the harness's own output -- an unmatched anchor, a filter that selected nothing -- is a hard
failure here rather than a survivor, since it proves nothing in either direction.

Run from the repository root:  python3 tests/Support/bin/mutate-symbol-keyed-inventories.py
"""

from __future__ import annotations

import contextlib
import io
import sys
import os

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

SURVIVE = 'SURVIVE'
CAUGHT = 'CAUGHT'

# A docblock-shaped insertion high in the file: the real cause of five of the six recorded shifts.
COMMENT_BLOCK = (
    '/*\n'
    + ' * An insertion about something else entirely, of the shape that moved these sites\n' * 20
    + ' */\n'
)


def main() -> int:
    cases: list[tuple[str, Mutation]] = []

    # ---------------------------------------------------------------------------------------
    # EloquentScopeBypassInventoryTest -- the three geographic truncate sites.
    # Keyed on `app/Models/Utility.php:3513` and two more until 2026-12-01; six re-pointing
    # notes, five of them caused by a docblock.
    # ---------------------------------------------------------------------------------------
    cases.append((SURVIVE, Mutation(
        name='truncate inventory / 22 lines of comment inserted above the sites',
        path='app/Models/Utility.php',
        old='class Utility extends Model\n{',
        new='class Utility extends Model\n{\n' + COMMENT_BLOCK,
        test_file='tests/Feature/Tenancy/EloquentScopeBypassInventoryTest.php',
        filter='test_no_first_party_truncate_targets_a_scoped_model',
    )))

    cases.append((CAUGHT, Mutation(
        name='truncate inventory / a FOURTH truncate site appears',
        path='app/Models/Utility.php',
        old='        City::truncate();',
        new='        City::truncate();\n        \\App\\Models\\Product::truncate();',
        test_file='tests/Feature/Tenancy/EloquentScopeBypassInventoryTest.php',
        filter='test_no_first_party_truncate_targets_a_scoped_model',
    )))

    cases.append((CAUGHT, Mutation(
        name='truncate inventory / the method holding a cited site is renamed',
        path='app/Models/Utility.php',
        old='    public static function city_insert()',
        new='    public static function municipality_insert()',
        test_file='tests/Feature/Tenancy/EloquentScopeBypassInventoryTest.php',
        filter='test_no_first_party_truncate_targets_a_scoped_model',
    )))

    cases.append((CAUGHT, Mutation(
        name='truncate inventory / a cited site moves to a different method',
        path='app/Models/Utility.php',
        old='        State::truncate();',
        new='        /* moved */',
        test_file='tests/Feature/Tenancy/EloquentScopeBypassInventoryTest.php',
        filter='test_no_first_party_truncate_targets_a_scoped_model',
    )))

    wrong: list[str] = []

    for expected, mutation in cases:
        buffer = io.StringIO()

        with contextlib.redirect_stdout(buffer):
            run([mutation])

        output = buffer.getvalue()

        if '!!' in output:
            verdict = 'PROVES NOTHING'
        elif '  CAUGHT  ' in output:
            verdict = CAUGHT
        elif '  SURVIVED ' in output:
            verdict = SURVIVE
        else:
            verdict = 'UNREADABLE'

        ok = verdict == expected
        print(f'  {"ok  " if ok else "WRONG"}  expected {expected:<8} got {verdict:<14} {mutation.name}')

        if not ok:
            wrong.append(f'{mutation.name}: expected {expected}, got {verdict}')
            for line in output.splitlines():
                if line.strip():
                    print('           | ' + line)

    print()

    if wrong:
        print('DISAGREEMENTS: ' + '; '.join(wrong))
        return 1

    print(f'ALL {len(cases)} MUTATIONS AGREED WITH THEIR DECLARED VERDICT')

    return 0


if __name__ == '__main__':
    sys.exit(main())
