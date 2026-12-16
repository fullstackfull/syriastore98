#!/usr/bin/env python3
"""Report every harness script that pins its repository root to an absolute path.

A harness whose root is `/home/user/wt/<some-branch>` cannot run once that worktree is removed, and
nothing says so: it is not registered anywhere, no suite executes it, and the documents that cite it
as evidence go on citing it. Ten such scripts were found on 2026-12-16, pointing at five worktrees
that had all been deleted -- the same class CLAUDE.md section 3 records for the MySQL roster, where
four harnesses printed a skip against a running server and a reader concluded the container had no
MySQL at all.

READ-ONLY. It repairs nothing; `MutationHarnessRootsAreComputedTest` executes it.

WHY THE AST AND NOT A REGEX. A docstring or a comment can contain the very assignment this hunts
for -- the paragraph above nearly does, and this project has had a census satisfied or broken by
prose about its own subject eight times. `ast.parse` sees statements, so prose cannot reach it. The
cost is that a file which does not parse is reported as such rather than silently passing.

Usage:
    audit-harness-roots.py [--json] DIR [DIR ...]

Exit 0 when every scanned script computes its root or sets none; 1 when any pins an absolute path,
or when a file does not parse.
"""
import ast
import io
import json
import os
import sys

# The names a harness uses for "the repository". A new spelling is caught by the companion test's
# fixture case rather than by guessing: the fixture asserts the instrument reports what it is shown.
NAMES = {'ROOT', 'REPO', 'BASE', 'REPO_ROOT', 'PROJECT', 'PROJECT_ROOT'}


def offenders_in(path):
    """[{name, literal, line}] for module-level `NAME = '/abs/path'` in one file."""
    try:
        tree = ast.parse(io.open(path, encoding='utf-8').read())
    except (SyntaxError, UnicodeDecodeError) as exc:
        return [{'name': '(unparseable)', 'literal': str(exc), 'line': 0}]

    out = []

    for node in tree.body:
        if not isinstance(node, ast.Assign):
            continue

        for target in node.targets:
            if not isinstance(target, ast.Name) or target.id not in NAMES:
                continue

            value = node.value

            if isinstance(value, ast.Constant) and isinstance(value.value, str) \
                    and value.value.startswith('/'):
                out.append({'name': target.id, 'literal': value.value, 'line': node.lineno})

    return out


def main(argv):
    as_json = '--json' in argv
    dirs = [a for a in argv[1:] if a != '--json']

    if not dirs:
        print(__doc__)
        return 1

    report = {'scanned': 0, 'offenders': [], 'directories': dirs}

    for d in dirs:
        if not os.path.isdir(d):
            report['offenders'].append({'file': d, 'name': '(missing directory)',
                                        'literal': '', 'line': 0})
            continue

        for name in sorted(os.listdir(d)):
            if not name.endswith('.py'):
                continue

            path = os.path.join(d, name)
            report['scanned'] += 1

            for hit in offenders_in(path):
                hit['file'] = path
                report['offenders'].append(hit)

    if as_json:
        print(json.dumps(report, indent=2, sort_keys=True))
    else:
        print('scanned %d python harness script(s) in %s' % (report['scanned'], ', '.join(dirs)))

        for hit in report['offenders']:
            print('  %s:%d  %s = %r' % (hit['file'], hit['line'], hit['name'], hit['literal']))

        print('offenders: %d' % len(report['offenders']))

    return 1 if report['offenders'] else 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
