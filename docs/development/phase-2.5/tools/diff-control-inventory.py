#!/usr/bin/env python3
"""
P2.5-F-04 -- THE CONTROL INVENTORY DIFF: CONTROLS BEFORE, CONTROLS AFTER, PER SURFACE.
=================================================================================================

`P2.5-F-04`'s remaining limb is a measurement, not a decision:

    "The preservation claim is proved for the specific changes most likely to break it, not across
     all 295 surfaces. There is no phase-wide inventory asserting that no merchant control was
     removed or hidden."
    "If a phase-wide claim is wanted, produce a control inventory (per surface: controls before,
     controls after) rather than inferring it from per-slice reviews."

So this reads two `measurements.json` files produced by `measure-merchant-admin-sweep.cjs` -- one
driven against the BEFORE tree, one against the AFTER tree -- and reports, per surface, the exact
control counts on each side and the NAMED controls that are on one side and not the other.

WHY NAMES AND NOT ONLY COUNTS. A count that moved cannot say which control moved, and a count that
did not move cannot say that none did: two controls can be swapped for two others and the total
holds. CLAUDE.md records the general form of this failure -- "a mutation dropping one component's
44px target survived because another component had the same rule" -- so the inventory keys every
control by tag, accessible name and the path or field it acts on, and the diff is over those keys.

AND WHY `all` RATHER THAN `visible` IS THE PRESERVATION TEST. The prohibition is "nothing is
removed OR HIDDEN without an accessible way to reach it". A control inside a closed dropdown or an
unopened modal is present in the DOM and reachable by the journey that opens it, so counting only
what is painted at 1440x900 would read a tidier menu as a lost capability. Both numbers are
reported for every surface; the GATE is on DOM presence, and a control that is present but became
unpaintable in every combination is reported separately as `hidden-everywhere`.

Exit codes:
  0  no surface lost a control, and the run checked something
  1  at least one surface lost a named control
  2  PREMISE FAILED -- a file is missing, holds no cells, or the two sides share no surface.
     "Checked nothing" is never a pass; that is the silent guard this repository has already filed
     once as a green release gate.

usage:
  diff-control-inventory.py <before/measurements.json> <after/measurements.json> [--markdown]
"""

from __future__ import annotations

import json
import re
import sys
from collections import Counter


def load(path: str) -> dict:
    with open(path, encoding='utf-8') as fh:
        return json.load(fh)


def cells_by_surface(doc: dict) -> dict:
    """surface -> {combo: cell}. Later cells for the same key would overwrite silently, so count."""
    out: dict = {}
    for cell in doc.get('cells') or []:
        out.setdefault(cell['uri'], {})[cell['combo']] = cell
    return out


"""
THREE KEY LEVELS, BECAUSE ONE LEVEL ANSWERED THE WRONG QUESTION -- MEASURED, 2026-12-01.
=================================================================================================

The exact key (tag | accessible name | target) is the right MEASUREMENT and the wrong COMPARATOR.
Run against the 2026-11-02 tree and today's, it reported 38 of 46 shared surfaces as having lost a
control. Every one was triaged by hand and NOT ONE was a lost capability. Three distinct reasons,
each of which the exact key cannot see past:

 1. AN ENCRYPTED ID IS DIFFERENT ON EVERY RENDER. `Crypt::encrypt()` is AES-CBC with a random IV,
    so `/order-view/eyJpdiI6...` never matches between two runs -- 32 "lost" order links on
    /order-grid and 62 on /order-kanban, with the same number "added".

 2. THE NAME IS SUPPOSED TO HAVE CHANGED. Phase 2.5 gave controls accessible names on purpose:
    `input:checkbox||field:select-all` became `input:checkbox|Select all rows|field:select-all`,
    and the pagination arrows went from `icon:ti ti-chevron-left` to `Previous`. Reading the Arabic
    pass as well means the SAME control also appears under its Arabic name.

 3. THE ELEMENT TYPE IS SUPPOSED TO HAVE CHANGED. /setting's 21 tabs moved from `<a>` to
    `<button>` -- the ARIA tab pattern -- with identical names and identical targets. The exact key
    called all 21 lost and all 21 added.

So the gate is now the CAPABILITY key: the target alone, with an encrypted segment and a numeric id
normalised and the query string dropped. "Can a merchant still reach X from this screen" is the
question the requirement asks ("Nothing is removed or hidden without an accessible way to reach
it"), and the target is what answers it. The other two levels are still reported, because a name
that moved is worth seeing even when the capability did not.

At the capability level the same two runs reported 7 surfaces, and all 7 were dispositioned from
source and from live renders: see PHASE-2.5-MERCHANT-ADMIN-SWEEP-2026-12-01.md.
"""


OPAQUE = re.compile(r'[A-Za-z0-9+/_=-]{40,}')


def split_key(key: str) -> tuple:
    parts = key.split('|', 2)
    while len(parts) < 3:
        parts.append('')
    return parts[0], parts[1], parts[2]


def normalise_target(target: str) -> str:
    """Drop the query string, and normalise a per-render encrypted blob and a numeric id."""
    out = target.split('?')[0]
    out = OPAQUE.sub('<opaque>', out)
    return re.sub(r'/\d+(?=/|$)', '/<id>', out)


def stable_key(key: str) -> str:
    """tag + normalised target. Ignores the (deliberately improved, translated) accessible name."""
    tag, _name, target = split_key(key)
    return tag + '|' + normalise_target(target)


def capability_key(key: str) -> str:
    """The normalised target alone: what the control DOES, regardless of name or element type."""
    return normalise_target(split_key(key)[2])


def union_keys(cells: dict) -> Counter:
    """
    A control's multiplicity matters: two "Delete" buttons on two rows are two controls. But a
    control present in SOME combinations and not others is still present, so the inventory for a
    surface is the per-combination MAXIMUM of each key's count, not the sum (which would multiply
    everything by four) and not the intersection (which would drop an RTL-only control).
    """
    return projected_keys(cells, lambda k: k)


def projected_keys(cells: dict, project) -> Counter:
    """The same per-combination maximum, over keys passed through `project`."""
    best: Counter = Counter()
    for cell in cells.values():
        c = Counter(project(k) for k in (cell.get('controlKeys') or []))
        for k, n in c.items():
            if n > best[k]:
                best[k] = n
    return best


def main() -> int:
    args = [a for a in sys.argv[1:] if not a.startswith('--')]
    markdown = '--markdown' in sys.argv[1:]
    if len(args) != 2:
        print(__doc__)
        return 2

    premise = []
    try:
        before, after = load(args[0]), load(args[1])
    except (OSError, ValueError) as exc:
        print(f'PREMISE FAILED: {exc}')
        return 2

    b, a = cells_by_surface(before), cells_by_surface(after)
    if not b:
        premise.append(f'{args[0]} records no measured cell')
    if not a:
        premise.append(f'{args[1]} records no measured cell')
    shared = sorted(set(b) & set(a))
    if not shared:
        premise.append('the two runs share no surface, so nothing was compared')

    if premise:
        print('PREMISE FAILED -- this run did not check what it was asked to check:')
        for p in premise:
            print(f'  ! {p}')
        print('A gate that checked nothing is not a pass.')
        return 2

    only_before = sorted(set(b) - set(a))
    only_after = sorted(set(a) - set(b))

    rows = []
    losses = []
    hidden_everywhere = []

    exact_losses = []
    name_moves = []

    for uri in shared:
        kb, ka = union_keys(b[uri]), union_keys(a[uri])

        # THE PER-SURFACE TOTAL IS A PER-COMBINATION COUNT, NOT THE UNION OF KEYS.
        #
        # The union exists so a control present in only SOME combinations still counts for the
        # loss analysis -- an RTL-only control must not read as absent. As a TOTAL it is wrong, and
        # measurably so: a control's key carries its accessible NAME, so the same button appears
        # once under "Move" and once under "نقل", and a run covering four combinations reported
        # /dashboard at 93 controls where every single cell measured 51. The before run covers one
        # combination (the 2026-11-02 tree has no server-side dark theme and did not derive its
        # direction from the user's language, so its ar and dark cells all failed their premises),
        # so the union would have compared 53 against a doubled 93.
        #
        # `controls.page.all` is a count of NODES on one render, which is language-independent, and
        # the maximum across combinations is the right reading of "how many controls does this
        # surface have".
        nb = max((c['controls']['page']['all'] for c in b[uri].values()), default=0)
        na = max((c['controls']['page']['all'] for c in a[uri].values()), default=0)

        # Level 1, the raw measurement: reported, never gated. See the module note above.
        for key, n in kb.items():
            if n - ka.get(key, 0) > 0:
                exact_losses.append((uri, key, n, ka.get(key, 0)))

        # Level 2: the same control under a different name. Worth seeing; not a capability loss.
        sb, sa = projected_keys(b[uri], stable_key), projected_keys(a[uri], stable_key)
        for key, n in sb.items():
            if n - sa.get(key, 0) > 0:
                name_moves.append((uri, key, n, sa.get(key, 0)))

        # Level 3, THE GATE: can a merchant still reach the same thing from this screen?
        cb, ca = projected_keys(b[uri], capability_key), projected_keys(a[uri], capability_key)
        gone = []
        for key, n in cb.items():
            delta = n - ca.get(key, 0)
            if delta > 0:
                gone.append((key, n, ca.get(key, 0)))
        added = sorted(k for k in ca if k not in cb)

        vis_b = max((c['controls']['page']['visible'] for c in b[uri].values()), default=0)
        vis_a = max((c['controls']['page']['visible'] for c in a[uri].values()), default=0)

        rows.append((uri, nb, na, vis_b, vis_a, len(gone), len(added)))
        if gone:
            losses.append((uri, sorted(gone)))
        if na > 0 and vis_a == 0:
            hidden_everywhere.append(uri)

    header = ('surface', 'controls before', 'controls after', 'visible before', 'visible after',
              'lost', 'added')
    if markdown:
        print('| ' + ' | '.join(header) + ' |')
        print('|---|---:|---:|---:|---:|---:|---:|')
        for r in rows:
            print('| `' + r[0] + '` | ' + ' | '.join(str(x) for x in r[1:]) + ' |')
    else:
        print(f'{header[0]:<42}{"before":>9}{"after":>9}{"vis-b":>8}{"vis-a":>8}{"lost":>7}{"added":>7}')
        for r in rows:
            print(f'{r[0]:<42}{r[1]:>9}{r[2]:>9}{r[3]:>8}{r[4]:>8}{r[5]:>7}{r[6]:>7}')

    print('\n================ RESULT ================')
    print(f'surfaces on both sides     {len(shared)}')
    print(f'surfaces only in before    {len(only_before)}' + (('  ' + ' '.join(only_before)) if only_before else ''))
    print(f'surfaces only in after     {len(only_after)}' + (('  ' + ' '.join(only_after)) if only_after else ''))
    print(f'controls before (total)    {sum(r[1] for r in rows)}')
    print(f'controls after  (total)    {sum(r[2] for r in rows)}')
    print(f'surfaces that lost one     {len(losses)}   (CAPABILITY level -- the gate)')
    print(f'exact-key losses           {len(exact_losses)} on '
          f'{len({u for u, *_ in exact_losses})} surfaces   (reported, not gated: a per-render'
          ' encrypted id and a renamed control both land here)')
    print(f'name-only moves            {len(name_moves)} on '
          f'{len({u for u, *_ in name_moves})} surfaces   (same tag and target, different name)')
    print(f'present but never painted  {len(hidden_everywhere)}'
          + (('  ' + ' '.join(hidden_everywhere)) if hidden_everywhere else ''))

    for uri, gone in losses:
        print(f'\n  CAPABILITY LOST on {uri}:')
        for key, nb, na in gone:
            print(f'      {nb} -> {na}   {key}')

    if '--all-levels' in sys.argv[1:]:
        for label, rows in (('EXACT-KEY', exact_losses), ('NAME-ONLY', name_moves)):
            print(f'\n================ {label} differences ================')
            for uri, key, nb, na in rows:
                print(f'  {uri:<34} {nb} -> {na}   {key[:100]}')

    print('\n' + ('FAIL' if losses else 'PASS'))
    return 1 if losses else 0


if __name__ == '__main__':
    sys.exit(main())
