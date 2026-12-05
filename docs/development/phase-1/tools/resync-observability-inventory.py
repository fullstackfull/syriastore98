#!/usr/bin/env python3
"""Regenerate the KEY CELLS of docs/security/P01-OBSERVABILITY-INVENTORY.md from app/.

WHAT CHANGED ON 2026-12-01, AND WHY THIS SCRIPT NOW HAS ALMOST NOTHING TO DO.

It used to re-point 358 rows keyed on `file:line` at their current line numbers, and it existed
because that key drifted whenever anything above a logged line was edited. The inventory is now
keyed on `(file, message)` -- which is what this script ALREADY used as a row's identity in order
to do the re-pointing, so the key is the part that never moved and the line number was the lossy
copy of it that had to be chased.

The decision to convert rather than keep correcting was taken after the class was counted: six
inventories in this repository keyed an assertion on `path:line`, and the decisive case was a
`\\Log::warning` that moved from `AccountProfileController.php:2014` to `:2096` -- same file, same
message, same call -- which its ratchet reported as an UNDOCUMENTED line. The entry had not
rotted; the KEY had.

SO THE ROUTINE JOB IS GONE. An edit above a logged line now changes nothing here. What is left is
the job this script always refused to do silently, and it is the one worth a human: reporting a log
line that was ADDED or DELETED, because a new row needs a stated destination and reader.

THE KEY IS THE ROW, and that is deliberate. Column 1 is the file; column 2 is the message; a file
holding several IDENTICAL messages disambiguates them with `(n of m)` after the path. So the
message is now part of what the ratchet compares -- under `file:line` a message could be rewritten
in the document or in the code and the ratchet saw nothing, because only the keys were diffed.

WHY THE KEY IS NOT THE ENCLOSING METHOD, which is what CLAUDE.md's convention would suggest. The
method would also catch a log call MOVING between methods in one file, which `(file, message)` does
not. It was rejected on one ground: resolving 358 call sites to their methods needs PHP's
tokeniser, this script is Python, and the test is PHP -- so the method key would mean a SECOND
scanner, in a second language, that has to agree with the first. That is the exact hazard
`Tests\\Support\\ScansPhpMethods` was written to avoid, and on the day of this conversion that
scanner was found to have been ending methods inside string literals for as long as it had existed
(T_CURLY_OPEN is an array token; its closing brace is not), truncating 85 method bodies across 42
files. One scanner, correct, is worth more than a sharper key with two.

    python3 docs/development/phase-1/tools/resync-observability-inventory.py            # dry run
    python3 docs/development/phase-1/tools/resync-observability-inventory.py --write

It edits ONLY the backticked key cell of a row. It never adds, removes or reorders a row, and it
never touches a message, a destination or any prose.
"""
import io, re, os, sys, collections

# The repository root, derived from this file's own location (tools/ -> phase-1/ -> development/
# -> docs/ -> root), so the script is not pinned to one machine's checkout path.
ROOT = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', '..', '..'))
DOC = os.path.join(ROOT, 'docs/security/P01-OBSERVABILITY-INVENTORY.md')
LEVELS = ['critical', 'warning']
PAT = re.compile(r"(?:\\?Log::|logger\(\)->)(" + "|".join(LEVELS) + r")\s*\(\s*(?:__\()?\s*['\"]([^'\"]{10,200})")

OPENER = re.compile(r"(?:\\?Log::|logger\(\)->)(?:" + "|".join(LEVELS) + r")\s*\($")

# --- the source census, same rule as the test ---
#
# THE OPENER-ONLY LOOKAHEAD, AND WITHOUT IT THIS TOOL AND THE TEST DISAGREED.
#
# On 2026-11-26 `SecurityLogInventoryTest` was widened to see a call whose MESSAGE sits on the
# next line --
#
#     \Illuminate\Support\Facades\Log::warning(
#         'variant panel refused: the product is missing or belongs to another store',
#
# -- and this tool was not. It therefore reported FOUR messages as "source has 0 line(s)" when
# `grep` finds each of them exactly once, and refused to write on those false problems, which
# blocked the legitimate addition of a new entry.
#
# Joining only when a line ENDS at the opening parenthesis is the same narrow rule the test uses,
# and it is narrow on purpose: an earlier attempt that joined every line with the two after it
# reported 591 undeclared lines, because each call matched from three overlapping windows.
by_file_msg = collections.defaultdict(list)      # (rel, msg) -> [line, ...]
for dirpath, _dirs, files in os.walk(os.path.join(ROOT, 'app')):
    for f in files:
        if not f.endswith('.php'):
            continue
        full = os.path.join(dirpath, f)
        rel = os.path.relpath(full, ROOT)
        lines = io.open(full, encoding='utf-8', errors='replace').read().splitlines()
        for i, line in enumerate(lines, 1):
            subject = line
            if OPENER.search(line.rstrip()):
                subject = line.rstrip() + (lines[i].lstrip() if i < len(lines) else '')
            m = PAT.search(subject)
            if m:
                by_file_msg[(rel, m.group(2).replace('\\', '').strip())].append(i)


def key_cell(rel, ordinal, total):
    """The backticked key cell for a row: the file, plus `(n of m)` only where it is needed.

    The ordinal appears ONLY for a file that holds several identical messages -- 13 groups of the
    341, covering 17 of the 358 rows. Naming it everywhere would put a positional token on 341
    rows that do not need one, and a key nobody needs is a key that can be wrong.
    """
    return '`%s`%s' % (rel, '' if total == 1 else ' (%d of %d)' % (ordinal, total))


# --- the document ---
doc_lines = io.open(DOC, encoding='utf-8').readlines()

# BOTH SHAPES ARE PARSED, so this script can perform its own migration and then keep working.
# The first is the pre-2026-12-01 `app/path.php:123`; the second is the key it is replaced with.
OLD_ROW = re.compile(r'^\|\s*`(app/[^`]+):(\d+)`\s*\|\s*(.*?)\s*\|\s*$')
NEW_ROW = re.compile(r'^\|\s*`(app/[^`]+?)`(?:\s*\((\d+) of (\d+)\))?\s*\|\s*(.*?)\s*\|\s*$')

rewritten = 0
unchanged = 0
problems = []
documented = collections.Counter()
doc_groups = {}

for idx, line in enumerate(doc_lines):
    m = OLD_ROW.match(line)

    if m:
        path, msg, cell = m.group(1), m.group(3).strip(), '`%s:%s`' % (m.group(1), m.group(2))
    else:
        m = NEW_ROW.match(line)

        if not m:
            continue

        path, msg = m.group(1), m.group(4).strip()
        cell = line[line.index('`'):line.rindex('|', 0, line.rindex('|'))].strip()

    doc_groups.setdefault((path, msg), []).append((idx, cell))

for key, entries in sorted(doc_groups.items()):
    path, msg = key
    found = sorted(by_file_msg.get(key, []))

    if len(found) != len(entries):
        problems.append('COUNT MISMATCH %s %r: document has %d row(s), source has %d'
                        % (path, msg, len(entries), len(found)))
        continue

    for ordinal, (idx, cell) in enumerate(entries, 1):
        documented[key] += 1
        wanted = key_cell(path, ordinal, len(entries))

        if cell != wanted:
            doc_lines[idx] = doc_lines[idx].replace(cell, wanted, 1)
            rewritten += 1
        else:
            unchanged += 1

missing = sorted(k for k in by_file_msg if documented[k] != len(by_file_msg[k]))

print('rows re-keyed   : %d' % rewritten)
print('rows unchanged  : %d' % unchanged)
print('source lines    : %d' % sum(len(v) for v in by_file_msg.values()))
print('documented      : %d' % sum(documented.values()))
for p in problems:
    print('  PROBLEM  ' + p)
for k in missing:
    print('  NOT IN DOC  %s  ::  %s' % (k[0], k[1]))

if '--write' in sys.argv and not problems and not missing:
    io.open(DOC, 'w', encoding='utf-8').writelines(doc_lines)
    print('WROTE ' + DOC)
elif '--write' in sys.argv:
    print('NOT WRITTEN: resolve the problems above first.')
