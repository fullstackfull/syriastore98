#!/usr/bin/env python3
"""
BUILD THE PHASE 03 COVERAGE MATRIX FROM THE EVIDENCE ON DISK, NOT FROM MEMORY.
=================================================================================================

`P03-M7-01` asks for "a closeout package in the Phase 2.5 shape: a coverage matrix, an evidence
index, suite results, blocked dispositions, and an owner-facing acceptance report". The
dispositions landed on 2026-12-01. This is the matrix, and the reason it did not exist before is
not that nobody wrote the document.

WHAT THE REAL PROBLEM WAS, MEASURED BEFORE ANYTHING WAS BUILT. Phase 2.5's matrix is generated from
`PHASE-2.5-SURFACE-INVENTORY.md` -- a hand-maintained inventory that is its single source, with a
`--check` mode that fails when the two disagree. Phase 03 has no such inventory, so the first
question was what the inventory IS, not what the document looks like. The answer is on disk:
**1,068 PNG captures across nine evidence directories** -- but in **four mutually incompatible
naming conventions**, so no single reader could answer "which surface has evidence in which
combinations" and the question needed five documents and a human to answer.

THE DIMENSIONS ARE IN THE FILENAMES, SO THE INVENTORY IS DERIVED RATHER THAN DECLARED, which is
better than Phase 2.5's hand-maintained one: an inventory nobody types cannot disagree with the
evidence it describes. What IS declared is the convention each directory uses -- and that is the
part that must be declared, for the reason below.

ENUMERATE THE SAFE SET, NOT THE SPELLINGS. A single parser that sniffed the convention from the
filename would be a hand-written matcher, and this project has measured twice in one day what those
cost: a label census that read `id="x"` and missed `'id' => 'x'`, and a cross-reference census whose
`P0\\d-[A-Z]+-\\d+` pattern matched neither `P01-F4` nor `P02-D12` and so reported 38 references
against a real 107. Convention number five arrives with the next lane's evidence and a sniffing
parser drops it in silence. So `DIRECTORIES` declares each directory's convention, and a directory
holding captures with no declared convention is **reported as unclassified, never skipped**. The
unclassified counts are printed on every run, including when they are zero.

WHAT A ROW IN THIS MATRIX MEANS, AND WHAT IT DOES NOT. A capture is evidence that a surface rendered
in a combination. It is **not** acceptance, it is **not** a contrast or axe result, and it is **not**
a claim that the screen is right -- `P03-A-02` carries human visual acceptance and no Phase 03
surface has had it. The matrix says what was photographed. Phase 2.5's own dispositions put it
best: *"a 200 with a byte count is evidence the route executes, not evidence the screen looks right
in four combinations."*

AND THE APPEARANCE DIMENSION IS ABSENT FROM THE M1 FAMILY, which is recorded rather than filled in.
Those captures predate the appearance work, so their filenames carry no appearance field at all.
They are counted as `(not captured)` and never as `light` -- CLAUDE.md records that a figure taken
on one appearance and reported without the word "light" is how 32 focus-ring failures sat behind a
documented pass.

usage:
    docs/development/phase-3/tools/build-coverage-matrix.py            # write the matrix
    docs/development/phase-3/tools/build-coverage-matrix.py --check    # fail if it is out of date

`--check` is what makes this a ratchet rather than a snapshot: it regenerates in memory and exits 1
if the committed document disagrees, so the matrix cannot be hand-edited and cannot go stale while
new evidence lands. `Phase03CoverageMatrixIsGeneratedTest` runs it.
"""

from __future__ import annotations

import collections
import os
import sys

ROOT = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', '..', '..', '..'))
EVIDENCE = os.path.join(ROOT, 'docs/development/phase-3/evidence')
OUT = os.path.join(ROOT, 'docs/development/phase-3/PHASE-03-COVERAGE-MATRIX.md')

# The storefront fixture stores. Enumerated because a surface name can contain an underscore
# (`track_order`, `contact_us`, `product_list`): splitting on the LAST underscore produced
# "damascus-textiles_track" as a store and "order" as a surface. The slug is the known part.
STORES = [
    'damascus-textiles',
    'aleppo-soap',
    'p3fixt-homs-tech',
    'p3fixt-latakia-green',
    'p3fixt-no-theme',
]

NOT_CAPTURED = '(not captured)'

# THE STOREFRONT SURFACES, ENUMERATED, AND MATCHED LONGEST-FIRST.
#
# `/product/{slug}` is a PARAMETERISED route, so the harness names its capture
# `{store}_product_{slug}__{locale}_{appearance}_{viewport}` -- and taking the whole remainder as
# the surface would put one row in §3 per product photographed, which is an instance and not a
# surface. Taking the first segment instead is ambiguous the other way: `product-list` becomes
# `product_list`, and `product` is a prefix of it.
#
# So the surfaces are enumerated and matched longest-first: `product_list` wins over `product` for
# `product_list`, and `product` wins for `product_silk_wall_hanging`, whose remainder is recorded
# as the INSTANCE rather than discarded. A capture whose surface is not on this list is REPORTED as
# unparsed, never filed under a guess -- the same safe-set rule as `STORES` above, one level down.
SURFACES = [
    'product_list', 'track_order', 'contact_us', 'collections', 'checkout', 'wishlist',
    'product', 'home', 'cart',

    # ADDED 2026-12-16 with the typeface directory below, and purely additive: the matrix
    # reported 0 unparsed captures before it, so no existing capture names this surface. The
    # storefront `/login` page is where a shopper first reads the store's own type, and it is one
    # of the four routes the typeface census drives.
    'login',
]


def parse_storefront(stem: str):
    """`{store}_{surface}__{locale}[_{appearance}]_{viewport}` — the six storefront directories."""
    if '__' not in stem:
        return None

    left, right = stem.split('__', 1)
    parts = right.split('_')

    if len(parts) == 3:
        locale, appearance, viewport = parts
    elif len(parts) == 2:
        # The M1 family predates the appearance dimension. Recorded, not assumed to be light.
        locale, appearance, viewport = parts[0], NOT_CAPTURED, parts[1]
    else:
        return None

    for store in sorted(STORES, key=len, reverse=True):
        if left != store and not left.startswith(store + '_'):
            continue

        rest = left[len(store) + 1:]

        for surface in sorted(SURFACES, key=len, reverse=True):
            if rest == surface or rest.startswith(surface + '_'):
                return {
                    'variant': store,
                    'surface': surface,
                    'instance': rest[len(surface) + 1:] or None,
                    'locale': locale,
                    'appearance': appearance,
                    'viewport': viewport,
                }

        # A real capture of a surface this list does not know. Reported, not guessed at.
        return None

    return None


def parse_platform(stem: str):
    """`{surface}--{locale}--{appearance}` — the public platform site and docs."""
    parts = stem.split('--')

    if len(parts) != 3:
        return None

    return {
        'variant': 'platform',
        'surface': parts[0],
        'locale': parts[1],
        'appearance': parts[2],
        'viewport': 'desktop',
    }


def parse_editor(stem: str):
    """`{screen}.{appearance}-{locale}` — the merchant theme editor shell."""
    if '.' not in stem:
        return None

    screen, tail = stem.rsplit('.', 1)
    bits = tail.split('-')

    if len(bits) != 2:
        return None

    return {
        'variant': 'theme-editor',
        'surface': screen,
        'locale': bits[1],
        'appearance': bits[0],
        'viewport': 'desktop',
    }


def parse_site_content(stem: str):
    """`{surface}-{locale}-{appearance}` — the official-site content editor and its public pages."""
    bits = stem.split('-')

    if len(bits) < 3:
        return None

    return {
        'variant': 'site-content',
        'surface': '-'.join(bits[:-2]),
        'locale': bits[-2],
        'appearance': bits[-1],
        'viewport': 'desktop',
    }


CONVENTIONS = {
    'storefront': parse_storefront,
    'platform': parse_platform,
    'editor': parse_editor,
    'site-content': parse_site_content,
}

# EVERY DIRECTORY THAT HOLDS CAPTURES DECLARES ITS CONVENTION AND WHAT IT IS EVIDENCE OF.
# A directory absent from here is reported as unclassified rather than skipped, which is the whole
# point: the next lane's evidence shows up in the report instead of vanishing.
DIRECTORIES = {
    'storefront-baseline-2026-11-12': ('storefront', 'M0/M1 storefront baseline, first pass'),
    'storefront-baseline-2026-11-12b': ('storefront', 'M0/M1 storefront baseline, second pass'),
    'm1-storefront-baseline-2026-11-12': ('storefront', 'M1 three-theme baseline'),
    'm2b-stylique-2026-11-12': ('storefront', 'M2-B stylique premium pass'),
    'm2c-techzonix-2026-11-12': ('storefront', 'M2-C techzonix premium pass'),
    'm2e-all-stores-2026-11-12': ('storefront', 'M2-E cross-store matrix, both appearances'),
    'm7-platform-2026-11-15': ('platform', 'M7 public platform site and documentation centre'),
    'p03-b02-theme-editor-shell': ('editor', 'P03-B-02/E-03 theme editor shell, four combinations'),
    'gap104-site-content-2026-11-26': ('site-content', 'GAP-104 official-site content editor'),

    # DECLARED 2026-12-01, THE DAY THE CAPTURES LANDED, AND THE ROUTE THERE IS THE POINT. This
    # directory appeared and the generator REPORTED it as undeclared and failed its own test,
    # rather than absorbing it silently or dropping it. Declaring it is the workflow; the report
    # is what made the declaration necessary.
    'p03-a03-product-checkout-shots-2026-12-01': (
        'storefront', 'P03-A-03 product detail and checkout, 2 of 5 fixture stores'),

    # DECLARED 2026-12-01. The directory above photographed the two stores that render stylique
    # and stylique-2; this one photographs the two that render TECHZONIX and GREENTIC, which no
    # Phase 03 capture or axe run had ever reached on these two surfaces. The split is deliberate:
    # the two sets were taken from different fixtures on different days and merging them would
    # make one dated measurement read as the other's.
    'p03-a03-themes-product-checkout-2026-12-01': (
        'storefront', 'P03-A-03 product detail and checkout on techzonix and greentic'),

    # DECLARED 2026-12-16, AND ITS CAPTURES WERE RENAMED TO THIS CONVENTION RATHER THAN GIVEN A
    # FIFTH PARSER. They were written `{theme}_{route}_{locale}_{appearance}`, because the subject
    # is per-THEME typeface behaviour -- but each theme maps to exactly one fixture store in that
    # run, so a theme-keyed parser would have introduced a second taxonomy into a matrix indexed by
    # store, and a second implementation of the same rule is a second thing to drift. Holds
    # `before-shots/` and `after-shots/`, so each of the 48 combinations appears TWICE on purpose:
    # the pair IS the evidence, the before half being the undeclared-typeface state.
    'p03-arabic-typeface-2026-12-16': (
        'storefront', 'P03-A-02 Arabic typeface, before and after, 4 stores x 3 surfaces'),
}


def collect():
    """Every capture on disk, parsed, plus everything that could not be."""
    records = []
    unparsed = []
    undeclared = collections.Counter()
    no_captures = []

    for name in sorted(os.listdir(EVIDENCE)):
        path = os.path.join(EVIDENCE, name)

        if not os.path.isdir(path):
            continue

        pngs = [
            os.path.join(dirpath, f)
            for dirpath, _, files in os.walk(path)
            for f in sorted(files) if f.endswith('.png')
        ]

        if not pngs:
            # Evidence that is not a picture — a run log, a README. Named, not counted as a gap.
            no_captures.append(name)
            continue

        if name not in DIRECTORIES:
            undeclared[name] = len(pngs)
            continue

        convention, label = DIRECTORIES[name]
        parse = CONVENTIONS[convention]

        for png in pngs:
            stem = os.path.basename(png)[:-4]
            parsed = parse(stem)

            if parsed is None:
                unparsed.append((name, os.path.basename(png)))
                continue

            parsed['directory'] = name
            parsed['set'] = label
            parsed['convention'] = convention
            records.append(parsed)

    return records, unparsed, undeclared, no_captures


def render(records, unparsed, undeclared, no_captures) -> str:
    out = []
    w = out.append

    w('# Phase 03 — coverage matrix')
    w('')
    w('**GENERATED. Do not edit this file.** `docs/development/phase-3/tools/build-coverage-matrix.py`')
    w('writes it from the captures on disk, and `--check` fails when the two disagree — so it cannot')
    w('be hand-edited and cannot go stale while new evidence lands.')
    w('')
    w('## What a row here means, and what it does not')
    w('')
    w('A capture is evidence that a surface **rendered** in a combination. It is **not** acceptance,')
    w('**not** a contrast or axe result, and **not** a claim that the screen is right. No Phase 03')
    w('surface has had human visual acceptance — that is `P03-A-02`, and it is outstanding. Phase')
    w("2.5's dispositions put the limit best: *\"a 200 with a byte count is evidence the route")
    w('executes, not evidence the screen looks right in four combinations."*')
    w('')
    w('Counts are counts. There are no percentages in this document, by the same rule that governs')
    w('every figure in the traceability matrix.')
    w('')

    w(f'## 1. Totals')
    w('')
    w('| | |')
    w('|---|---|')
    w(f'| captures parsed | **{len(records)}** |')
    w(f'| evidence directories declared | **{len(DIRECTORIES)}** |')
    w(f'| captures that could not be parsed | **{len(unparsed)}** |')
    w(f'| directories holding captures with no declared convention | **{len(undeclared)}** |')
    w('')

    missing_appearance = [r for r in records if r['appearance'] == NOT_CAPTURED]

    w('### 1.1 Two things these totals make visible for the first time')
    w('')
    w('Both are derived from the counts above, not asserted:')
    w('')
    w('- **{} of {} captures carry NO appearance dimension at all.** They are the M0/M1 baseline'.format(
        len(missing_appearance), len(records)))
    w('  family, taken before the appearance work existed, so their filenames have no appearance')
    w('  field. **They are not light captures** — the appearance was never photographed, and')
    w('  counting them as light is the mistake CLAUDE.md records as how 32 focus-ring failures sat')
    w('  behind a documented pass.')
    storefront_surfaces = {r['surface'] for r in records if r['convention'] == 'storefront'}
    high_value = {'product', 'checkout'}
    photographed = sorted(high_value & storefront_surfaces)
    unphotographed = sorted(high_value - storefront_surfaces)

    w('- **The storefront capture set is {} surfaces** (§3). `P03-A-03`\'s two highest-value'.format(
        len(storefront_surfaces)))
    w('  shopper surfaces, `product` and `checkout`, are the ones that question turned on:')

    if photographed:
        shots = sum(1 for r in records if r['surface'] in photographed)
        w('  **{} now photographed** ({}), in {} capture(s).'.format(
            ', '.join('`%s`' % s for s in photographed), 'both locales x both appearances', shots))

    if unphotographed:
        w('  **{} still un-photographed** — measured on 2026-12-01 (axe, focus indicators, tab'.format(
            ', '.join('`%s`' % s for s in unphotographed)))
        w('  order) but with HTML captures and run logs rather than pictures, which is not the same')
        w('  thing as having been captured.')
    else:
        w('  Nothing in that pair is left un-photographed. Until 2026-12-01 BOTH were: the work')
        w('  that measured them produced HTML captures and run logs, and "captured" in that row')
        w('  meant the harness\'s HTML rather than a picture.')

    w('  **THIS BULLET USED TO BE HAND-WRITTEN AND WENT STALE THE SAME DAY.** It asserted the pair')
    w('  were "not among them" beside a surface count that updated itself, so the moment the')
    w('  captures landed the document contradicted its own table. A generated document must not')
    w('  carry hand-written claims about its own data — which is the staleness class this')
    w('  project closed in the traceability matrix on the same day, reappearing one layer down.')
    w('')
    w('## 2. By evidence set')
    w('')
    w('| set | directory | convention | captures | surfaces | locales | appearances | viewports |')
    w('|---|---|---|---|---|---|---|---|')

    by_dir = collections.defaultdict(list)
    for r in records:
        by_dir[r['directory']].append(r)

    for name in sorted(by_dir):
        rs = by_dir[name]
        w('| {} | `{}` | {} | {} | {} | {} | {} | {} |'.format(
            rs[0]['set'], name, rs[0]['convention'], len(rs),
            len({r['surface'] for r in rs}),
            ', '.join(sorted({r['locale'] for r in rs})),
            ', '.join(sorted({r['appearance'] for r in rs})),
            ', '.join(sorted({r['viewport'] for r in rs})),
        ))
    w('')

    w('## 3. By surface — which combinations exist')
    w('')
    w('`ar`/`en` are the two locales; `light`/`dark` the two appearances. **`(not captured)` is an')
    w('appearance that was never photographed, not a light capture under another name** — the M1')
    w('family predates the appearance dimension, and CLAUDE.md records that a figure taken on one')
    w('appearance and reported without the word "light" is how 32 focus-ring failures sat behind a')
    w('documented pass.')
    w('')
    w('| variant | surface | captures | locales | appearances | viewports |')
    w('|---|---|---|---|---|---|')

    keyed = collections.defaultdict(list)
    for r in records:
        keyed[(r['variant'], r['surface'])].append(r)

    for (variant, surface) in sorted(keyed):
        rs = keyed[(variant, surface)]
        w('| {} | `{}` | {} | {} | {} | {} |'.format(
            variant, surface, len(rs),
            ', '.join(sorted({r['locale'] for r in rs})),
            ', '.join(sorted({r['appearance'] for r in rs})),
            ', '.join(sorted({r['viewport'] for r in rs})),
        ))
    w('')

    w('## 4. What this instrument could not classify — printed even when empty')
    w('')
    w('An unclassified bucket that only appears when it is non-empty reads as a clean bill of health')
    w('when it is absent. These three lists are printed on every run.')
    w('')

    w('**Captures whose filename its directory\'s declared convention could not parse:**')
    w('')
    if not unparsed:
        w('- (none)')
    else:
        for name, f in unparsed[:40]:
            w(f'- `{name}` :: `{f}`')
        if len(unparsed) > 40:
            w(f'- …and {len(unparsed) - 40} more')
    w('')

    w('**Directories holding captures with NO declared convention** — these are evidence this matrix')
    w('cannot read, which is a gap in this instrument and not in the evidence:')
    w('')
    if not undeclared:
        w('- (none)')
    else:
        for name, n in sorted(undeclared.items()):
            w(f'- `{name}` — {n} capture(s). Add it to `DIRECTORIES` with its convention.')
    w('')

    w('**Directories holding no captures at all** — run logs, READMEs and measurements rather than')
    w('pictures. Named so their absence from the tables above is not read as a finding:')
    w('')
    if not no_captures:
        w('- (none)')
    else:
        for name in no_captures:
            w(f'- `{name}`')
    w('')

    w('## 5. What is NOT in this matrix')
    w('')
    w('Stated so the matrix is not read as the whole evidence base:')
    w('')
    w('- **Contrast, axe and keyboard results.** Those are run logs, not captures, and they live in')
    w('  their own evidence directories (§4\'s third list). `P03-A-03`\'s axe and focus-indicator')
    w('  figures are in `p03-a03-product-checkout-2026-12-01/`.')
    w('- **Human acceptance.** `P03-A-02`. No Phase 03 surface has it.')
    w('- **Requirement status.** `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`\'s Phase 03 section is the')
    w('  single source for that, and duplicating its figures here would create the second source')
    w('  that this project has repeatedly measured drifting. This matrix answers "what was')
    w('  photographed", not "what is done".')
    w('')

    return '\n'.join(out) + '\n'


def main() -> int:
    check = '--check' in sys.argv

    records, unparsed, undeclared, no_captures = collect()
    rendered = render(records, unparsed, undeclared, no_captures)

    if check:
        if not os.path.exists(OUT):
            print(f'MISSING: {OUT} has never been generated. Run this script without --check.')
            return 1

        with open(OUT, encoding='utf-8') as fh:
            current = fh.read()

        if current != rendered:
            print('OUT OF DATE: the committed coverage matrix disagrees with the evidence on disk.')
            print('  Run: docs/development/phase-3/tools/build-coverage-matrix.py')
            return 1

        print(f'up to date: {len(records)} capture(s), {len(unparsed)} unparsed, '
              f'{len(undeclared)} undeclared directory/ies')
        return 0

    with open(OUT, 'w', encoding='utf-8') as fh:
        fh.write(rendered)

    print(f'wrote {OUT}')
    print(f'  {len(records)} capture(s) parsed across {len(DIRECTORIES)} declared directory/ies')
    print(f'  {len(unparsed)} unparsed, {len(undeclared)} undeclared directory/ies, '
          f'{len(no_captures)} directory/ies with no captures')

    return 0


if __name__ == '__main__':
    sys.exit(main())
