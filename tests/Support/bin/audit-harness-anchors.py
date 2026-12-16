#!/usr/bin/env python3
"""Report every mutation-harness ARM whose anchor no longer resolves to exactly one occurrence.

A mutation whose `old` string occurs zero times changes no bytes, so its test passes and the entry
reports as SURVIVED -- or worse, as "the code is fine". One that occurs twice is not applied at all.
Either way the arm measures NOTHING, and nothing in the repository says so: a harness is registered
nowhere by default, no suite executes it, and the documents that cite its score go on citing it.

THE FIGURES ARE DELIBERATELY NOT RESTATED HERE. They live once, in
`tests/Unit/Governance/MutationHarnessAnchorsResolveTest.php`, where a register is ASSERTED against
what this script measures -- and a figure duplicated into a second file that nothing checks is the
drift this repository records more often than any other defect, which `CLAUDE.md` states as a rule:
delete the copy, do not update it. Run the script to get the numbers.

What is worth recording here is the shape. The finding that started it was
`mutate-p03-acc05-dispositions-ratchet.py`, whose seven "survivors" were all anchors quoting
figures a requirement promotion had moved. The widest found since is
`mutate-mkt006-loyalty-refund-reversal.py`, on a loyalty-points money path. Two harnesses were dead
in EVERY arm, so the batteries written to prove a ratchet CAN fail had themselves stopped landing a
single mutation.

READ-ONLY. It applies nothing and runs no test; `MutationHarnessAnchorsResolveTest` executes it.

-------------------------------------------------------------------------------------------------
 WHAT ITS ZERO COVERS, AND WHAT IT DOES NOT -- READ THIS BEFORE TRUSTING IT
-------------------------------------------------------------------------------------------------

`audit-harness-roots.py` can enumerate its safe set completely: `ast.parse` sees every module-level
assignment, so "computes its root or sets none" catches a spelling nobody thought of. THIS
INSTRUMENT CANNOT MAKE THAT CLAIM, and the difference matters. An arm is checkable only once this
script can find the roster AND evaluate the arm, and a harness may legitimately build either in a
way none of the four strategies below reaches. So:

  * `offenders` is a FLOOR on the dead arms, never a census of them.
  * `unresolvable` is the honest half. A harness listed there has had NOTHING checked, and a reader
    who counts it as clean is making exactly the mistake this file exists to document. The
    companion test asserts the unresolvable LIST, not merely its length, so a harness cannot drift
    from checked to unchecked in silence.

THE FOUR STRATEGIES, each grounded in how the harness itself consumes its roster rather than in a
guessed variable name (a list of likely names is the "dangerous spellings" shape CLAUDE.md records
as always short by the one nobody thought of):

  D  an expression handed to `run()`/`main()`/`check()` outside any loop, evaluated in the
     harness's own namespace, whose entries are `mutate.Mutation`.
  L  a `Mutation(...)` built INSIDE a `for`: the enclosing loops' iterables are evaluated and the
     call itself is re-evaluated per iteration with the loop names bound, exactly as the harness
     evaluates it. A harness that keeps its path in a constant and varies only the anchor resolves
     here; an earlier draft that demanded both be loop variables reported eleven such harnesses as
     unresolvable, which is a census under-stating its own coverage.
  S  a `Mutation(...)` outside any loop whose arguments are all resolvable in the module namespace
     -- the shape used by harnesses that assemble their roster inside a helper function.
  B  a bespoke roster: a `for <targets> in <iterable>` whose body asks `<text>.count(<name>)` for
     one of those targets. That name IS the anchor, by the harness's own use of it, and the file is
     the one the loop WRITES -- `open(x, 'w')` or `x.write_text(...)`, traced back through any
     assignment inside the loop (`path = os.path.join(ROOT, rel)`) to the loop target it came from.
     AN EARLIER DRAFT PICKED THE FILE BY ASKING WHICH ELEMENT OF THE ENTRY HELD THE ANCHOR, and
     that is a false-negative generator: a bespoke entry commonly carries BOTH the file to mutate
     and the test to run, so an anchor dead in the view but present once in the test file was
     credited as live. Measured on `mutate-s-front-storefront-visibility.py`, whose anchor occurs
     SEVEN times in the view it mutates. Asking what the harness writes cannot make that mistake;
     where the written file cannot be traced to one target the arm is unresolvable, not clean.

IMPORTING A HARNESS IS SAFE ONLY BECAUSE OF A PRECONDITION THIS SCRIPT CHECKS FIRST. Every script
under `tests/Support/bin/` guards its entry point with `if __name__ == '__main__'`, so importing
one builds its roster and applies nothing -- but `tests/Support/Security/bin/` holds one that does
NOT (`verify-gap143-patch-charges-once.py`, which runs at import and raised `SystemExit: 3` here).
A file with no such guard is therefore NOT imported at all; it is reported unresolvable. Writes and
subprocesses are blocked during every import regardless, as a second line, and a harness that trips
either is reported rather than run.

Usage:
    audit-harness-anchors.py [--json] DIR [DIR ...]

Exit 0 when every arm this could resolve lands exactly once; 1 when any does not, or when a file
does not parse. An unresolvable harness alone does NOT set the exit code -- the companion test
asserts that list separately, because a script that exited 1 for "I cannot see this one" could not
be used as a ratchet at all.
"""
import ast
import builtins
import importlib.util
import json
import os
import subprocess
import sys

# AN INSTRUMENT MUST NOT WRITE INTO THE TREE IT MEASURES. Importing a harness otherwise leaves a
# `__pycache__/` beside it -- untracked files in `tests/Support/bin/` from a read-only audit, and
# in the companion test's fixture directory a leftover that made its cleanup emit PHP warnings and
# the case RISKY. Set before any import happens.
sys.dont_write_bytecode = True

DRIVERS = {'run', 'main', 'check'}
_real_open = builtins.open


class SideEffect(Exception):
    """A harness tried to act during the import that was only meant to build its roster."""


def _blocked(*_args, **_kwargs):
    raise SideEffect('the harness started a subprocess while being imported')


def _guarded_open(file, mode='r', *args, **kwargs):
    if any(flag in mode for flag in 'wxa+'):
        raise SideEffect('the harness opened %r for writing while being imported' % (file,))
    return _real_open(file, mode, *args, **kwargs)


def _guards_its_entry_point(tree):
    """Does the module wrap its work in `if __name__ == '__main__'`?"""
    for node in ast.walk(tree):
        if isinstance(node, ast.If) and isinstance(node.test, ast.Compare) \
                and isinstance(node.test.left, ast.Name) and node.test.left.id == '__name__':
            return True
    return False


def _import(path):
    """Import one harness with writes and subprocesses blocked. (module, error)."""
    saved = (subprocess.run, subprocess.Popen, subprocess.call, subprocess.check_output,
             builtins.open)
    subprocess.run = subprocess.Popen = subprocess.call = subprocess.check_output = _blocked
    builtins.open = _guarded_open
    try:
        spec = importlib.util.spec_from_file_location('harness_under_audit', path)
        module = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(module)
        return module, None
    except BaseException as problem:                     # noqa: BLE001 - reported, never raised
        return None, '%s: %s' % (type(problem).__name__, problem)
    finally:
        (subprocess.run, subprocess.Popen, subprocess.call, subprocess.check_output,
         builtins.open) = saved
        sys.modules.pop('harness_under_audit', None)


def _targets(loop):
    target = loop.target
    if isinstance(target, ast.Name):
        return [target.id]
    if isinstance(target, (ast.Tuple, ast.List)):
        return [e.id if isinstance(e, ast.Name) else None for e in target.elts]
    return []


def _loops_containing(tree, wanted):
    """The `for` statements containing `wanted`, outermost first."""
    chain = []

    def walk(node, ancestors):
        if node is wanted:
            chain.extend(a for a in ancestors if isinstance(a, ast.For))
            return True
        return any(walk(child, ancestors + [node]) for child in ast.iter_child_nodes(node))

    walk(tree, [])
    return chain


def _plans(tree):
    """[(strategy, payload)] for one parsed harness."""
    in_loop = set()
    for loop in (n for n in ast.walk(tree) if isinstance(n, (ast.For, ast.AsyncFor))):
        in_loop.update(id(n) for n in ast.walk(loop))

    plans = []

    for node in ast.walk(tree):
        if isinstance(node, ast.Call) and isinstance(node.func, ast.Name) \
                and node.func.id in DRIVERS and node.args and id(node) not in in_loop:
            payload = ast.unparse(node.args[0])
            if ('D', payload) not in plans:
                plans.append(('D', payload))

    for call in (c for c in ast.walk(tree) if isinstance(c, ast.Call)
                 and isinstance(c.func, ast.Name) and c.func.id == 'Mutation'):
        loops = _loops_containing(tree, call)
        if not loops:
            plans.append(('S', ast.unparse(call)))
            continue
        binds = []
        for loop in loops:
            names = _targets(loop)
            if not names or any(name is None for name in names):
                binds = None
                break
            binds.append((names, ast.unparse(loop.iter)))
        if binds is not None:
            plans.append(('L', (ast.unparse(call), binds)))

    for loop in (n for n in ast.walk(tree) if isinstance(n, ast.For)):
        names = _targets(loop)
        if len(names) < 2 or any(name is None for name in names):
            continue
        anchors = {c.args[0].id for c in ast.walk(loop)
                   if isinstance(c, ast.Call) and isinstance(c.func, ast.Attribute)
                   and c.func.attr == 'count' and len(c.args) == 1
                   and isinstance(c.args[0], ast.Name) and c.args[0].id in names}
        if len(anchors) != 1:
            continue

        # WHICH FILE DOES THIS LOOP WRITE? Aliases first: `path = os.path.join(ROOT, rel)` makes
        # `path` stand for the loop target `rel`.
        alias = {}
        for assign in (n for n in ast.walk(loop) if isinstance(n, ast.Assign)):
            mentioned = {n.id for n in ast.walk(assign.value)
                         if isinstance(n, ast.Name) and n.id in names}
            for target in assign.targets:
                if isinstance(target, ast.Name) and len(mentioned) == 1:
                    alias[target.id] = next(iter(mentioned))

        def origin(node):
            if not isinstance(node, ast.Name):
                return None
            if node.id in names:
                return node.id
            return alias.get(node.id)

        written = set()
        for call in (c for c in ast.walk(loop) if isinstance(c, ast.Call)):
            func = call.func
            opens = (isinstance(func, ast.Name) and func.id == 'open') \
                or (isinstance(func, ast.Attribute) and func.attr == 'open')
            if opens and len(call.args) >= 2 \
                    and isinstance(call.args[1], ast.Constant) \
                    and isinstance(call.args[1].value, str) \
                    and any(flag in call.args[1].value for flag in 'wxa+'):
                written.add(origin(call.args[0]))
            if isinstance(func, ast.Attribute) and func.attr in ('write_text', 'write_bytes'):
                written.add(origin(func.value))

        written.discard(None)
        written.discard(anchors and next(iter(anchors)))

        outer = []
        for enclosing in _loops_containing(tree, loop):
            enclosing_names = _targets(enclosing)
            if not enclosing_names or any(n is None for n in enclosing_names):
                outer = None
                break
            outer.append((enclosing_names, ast.unparse(enclosing.iter)))

        if outer is None:
            plans.append(('B?', (ast.unparse(loop.iter),
                                 'an enclosing loop does not unpack into plain names')))
        elif len(written) == 1:
            plans.append(('B', (ast.unparse(loop.iter), names, next(iter(anchors)),
                                names.index(written.pop()), outer)))
        else:
            plans.append(('B?', (ast.unparse(loop.iter),
                                 'it writes %d distinguishable files' % len(written))))

    return plans


def _existing(root, value):
    """The absolute path `value` names, if it is a path to a file that exists."""
    try:
        text = str(value)
    except Exception:                                    # noqa: BLE001
        return None
    if not text or '\n' in text:
        return None
    candidate = text if os.path.isabs(text) else os.path.join(root, text)
    return candidate if os.path.isfile(candidate) else None


def audit_file(path, root):
    """{'file', 'arms', 'offenders', 'unresolvable'} for one harness script."""
    name = os.path.relpath(path, root)
    record = {'file': name, 'arms': 0, 'offenders': [], 'unresolvable': []}

    # ONE ARM IS ONE ARM, HOWEVER MANY STRATEGIES SEE IT. A module-level `run(MUTATIONS)` is
    # reached by D, and every `Mutation(...)` inside that same list is also reachable by S, so the
    # first draft counted the whole repository TWICE -- 6,674 arms against a real 3,416, and 180
    # dead against 93. A doubled denominator reads as wider coverage than there is, which is the
    # one direction a coverage figure must never be wrong in. Keyed on the arm itself (file,
    # anchor, label), so a genuine duplicate inside one roster collapses too -- which is correct:
    # it is one anchor in one file either way.
    seen = set()

    try:
        tree = ast.parse(_real_open(path, encoding='utf-8').read())
    except (SyntaxError, UnicodeDecodeError) as problem:
        record['offenders'].append({'arm': '(unparseable)', 'path': name, 'count': -1,
                                   'why': str(problem)})
        return record

    plans = _plans(tree)
    if not plans:
        record['unresolvable'].append(
            'no roster is reachable: nothing is handed to the shared driver outside a loop, no '
            '`Mutation(...)` can be evaluated, and no loop asks `.count()` of one of its own '
            'targets. Its arms are checked by NOTHING.')
        return record

    if not _guards_its_entry_point(tree):
        record['unresolvable'].append(
            "it does not guard its entry point with `if __name__ == '__main__'`, so importing it "
            'would RUN it. Nothing here was checked, deliberately.')
        return record

    module, problem = _import(path)
    if module is None:
        record['unresolvable'].append('import failed, so no arm was checked -- %s' % problem)
        return record

    def note(target, old, label):
        if not isinstance(old, str):
            record['unresolvable'].append('%s: the anchor is a %s, not a string'
                                          % (label, type(old).__name__))
            return
        full = _existing(root, target)
        if full is None:
            if ('(missing)', str(target), str(label)) not in seen:
                seen.add(('(missing)', str(target), str(label)))
                record['offenders'].append({'arm': label, 'path': str(target), 'count': -1,
                                            'why': 'the file this arm names does not exist'})
            return
        key = (os.path.relpath(full, root), old, str(label))
        if key in seen:
            return
        seen.add(key)

        occurrences = _real_open(full, encoding='utf-8').read().count(old)
        record['arms'] += 1
        if occurrences != 1:
            record['offenders'].append({
                'arm': label, 'path': os.path.relpath(full, root), 'count': occurrences,
                'why': 'anchor occurs %d times, not once' % occurrences})

    def note_bespoke(entry, names, anchor, path_index, label_source):
        try:
            old = entry[names.index(anchor)]
            target = entry[path_index]
        except Exception as problem:                     # noqa: BLE001
            record['unresolvable'].append('%s: cannot read the arm -- %s'
                                          % (label_source, problem))
            return
        note(target, old, label_source)

    for strategy, payload in plans:
        if strategy == 'D':
            try:
                entries = list(eval(payload, vars(module)))         # noqa: S307
            except BaseException as problem:                        # noqa: BLE001
                record['unresolvable'].append('the roster %r will not evaluate -- %s: %s'
                                              % (payload, type(problem).__name__, problem))
                continue
            if not entries:
                record['unresolvable'].append('the roster %r is EMPTY' % payload)
            for index, entry in enumerate(entries):
                if type(entry).__name__ == 'Mutation':
                    note(entry.path, entry.old, entry.name)
                else:
                    record['unresolvable'].append(
                        'entry %d of %r is a %s, not a Mutation: its layout is the consuming '
                        'loop\'s business and is not known here' % (index, payload,
                                                                   type(entry).__name__))
        elif strategy == 'S':
            try:
                built = eval(payload, vars(module))                 # noqa: S307
            except BaseException as problem:                        # noqa: BLE001
                record['unresolvable'].append('a Mutation(...) will not evaluate -- %s: %s'
                                              % (type(problem).__name__, problem))
                continue
            note(built.path, built.old, built.name)
        elif strategy == 'L':
            call_source, binds = payload

            def expand(level, namespace, call_source=call_source, binds=binds):
                if level == len(binds):
                    try:
                        built = eval(call_source, namespace)        # noqa: S307
                    except BaseException as problem:                # noqa: BLE001
                        record['unresolvable'].append(
                            'a loop-built Mutation(...) will not evaluate -- %s: %s'
                            % (type(problem).__name__, problem))
                        return
                    note(built.path, built.old, built.name)
                    return
                names, iterable = binds[level]
                try:
                    entries = list(eval(iterable, namespace))       # noqa: S307
                except BaseException as problem:                    # noqa: BLE001
                    record['unresolvable'].append('the loop over %r will not evaluate -- %s: %s'
                                                  % (iterable, type(problem).__name__, problem))
                    return
                for entry in entries:
                    inner = dict(namespace)
                    try:
                        if len(names) == 1:
                            inner[names[0]] = entry
                        else:
                            for key, value in zip(names, entry, strict=True):
                                inner[key] = value
                    except BaseException as problem:                # noqa: BLE001
                        record['unresolvable'].append('the loop over %r does not unpack -- %s'
                                                      % (iterable, problem))
                        continue
                    expand(level + 1, inner)

            expand(0, dict(vars(module)))
        elif strategy == 'B?':
            iterable, reason = payload
            record['unresolvable'].append(
                'the bespoke loop over %r cannot be read: %s, so which element of each entry it '
                'mutates is not known here' % (iterable, reason))
        else:
            iterable, names, anchor, path_index, outer = payload

            def walk_bespoke(level, namespace, iterable=iterable, names=names, anchor=anchor,
                             path_index=path_index, outer=outer):
                if level < len(outer):
                    enclosing_names, enclosing_iter = outer[level]
                    try:
                        entries = list(eval(enclosing_iter, namespace))   # noqa: S307
                    except BaseException as problem:                      # noqa: BLE001
                        record['unresolvable'].append(
                            'the loop over %r will not evaluate -- %s: %s'
                            % (enclosing_iter, type(problem).__name__, problem))
                        return
                    for entry in entries:
                        inner = dict(namespace)
                        try:
                            if len(enclosing_names) == 1:
                                inner[enclosing_names[0]] = entry
                            else:
                                for key, value in zip(enclosing_names, entry, strict=True):
                                    inner[key] = value
                        except BaseException as problem:                  # noqa: BLE001
                            record['unresolvable'].append('the loop over %r does not unpack -- %s'
                                                          % (enclosing_iter, problem))
                            continue
                        walk_bespoke(level + 1, inner)
                    return

                try:
                    entries = list(eval(iterable, namespace))             # noqa: S307
                except BaseException as problem:                          # noqa: BLE001
                    record['unresolvable'].append(
                        'the bespoke roster %r will not evaluate -- %s: %s'
                        % (iterable, type(problem).__name__, problem))
                    return
                for index, entry in enumerate(entries):
                    note_bespoke(entry, names, anchor, path_index,
                                 '%s[%d]' % (iterable, index))

            walk_bespoke(0, dict(vars(module)))

    if not record['arms'] and not record['offenders'] and not record['unresolvable']:
        record['unresolvable'].append('a roster was found but it yielded no arm at all')

    return record


def main(argv):
    as_json = '--json' in argv
    directories = [a for a in argv[1:] if a != '--json']

    if not directories:
        print(__doc__)
        return 1

    root = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)),
                                        '..', '..', '..'))
    os.chdir(root)
    sys.path.insert(0, os.path.join(root, 'tests', 'Support', 'bin'))

    report = {'scanned': 0, 'arms': 0, 'offenders': [], 'unresolvable': [],
              'directories': directories}

    for directory in directories:
        if not os.path.isdir(directory):
            report['offenders'].append({'file': directory, 'arm': '(missing directory)',
                                        'path': '', 'count': -1, 'why': 'not a directory'})
            continue
        for name in sorted(os.listdir(directory)):
            if not name.endswith('.py') or name == 'mutate.py':
                continue
            found = audit_file(os.path.join(root, directory, name), root)
            report['scanned'] += 1
            report['arms'] += found['arms']
            for offender in found['offenders']:
                offender['file'] = found['file']
                report['offenders'].append(offender)
            for reason in found['unresolvable']:
                report['unresolvable'].append({'file': found['file'], 'why': reason})

    if as_json:
        print(json.dumps(report, indent=2, sort_keys=True))
    else:
        print('scanned %d harness script(s); %d arm(s) checked'
              % (report['scanned'], report['arms']))
        for offender in report['offenders']:
            print('  DEAD   %s :: %s\n         %s (%s)'
                  % (offender['file'], offender['arm'], offender['why'], offender['path']))
        for reason in report['unresolvable']:
            print('  UNSEEN %s\n         %s' % (reason['file'], reason['why']))
        print('dead arms: %d   unresolvable notes: %d'
              % (len(report['offenders']), len(report['unresolvable'])))

    return 1 if report['offenders'] else 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
