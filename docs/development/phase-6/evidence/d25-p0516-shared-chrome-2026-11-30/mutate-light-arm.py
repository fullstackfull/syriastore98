"""D-25 light arm -- apply ONE mutation to ONE rule body of store-syria-ds.css, or refuse.

Each entry's search string must match EXACTLY ONCE; otherwise nothing is written and the run says
so, because a mutation that silently matched twice (or zero times) is not a mutation -- it is a
reading of a file that was never changed. `logs/mutation-light.txt` is the run.

usage:  python3 mutate-light-arm.py <name>

RESTORE FROM A SAVED COPY, NOT FROM `git checkout --`, while the arm is uncommitted: `checkout`
restores HEAD, which during this slice's own run meant discarding the fix rather than the mutation.
That happened once here and cost a re-apply. Once the arm is committed, `checkout` is correct.
"""
import io, os, sys

P = os.path.join(os.path.dirname(os.path.abspath(__file__)), '../../../../../public/css/store-syria-ds.css')

LIGHT_REPOINT = """[data-ss-admin] .dash-sidebar .dash-navbar > .dash-item.active > .dash-link,
[data-ss-admin] .dash-sidebar .dash-navbar > .dash-item:hover > .dash-link,
[data-ss-admin] .dash-sidebar .dash-navbar > .dash-item:focus > .dash-link,
[data-ss-admin] .dash-content .list-group-item.active,
[data-ss-admin] .dash-content .list-group-item-action.active,
[data-ss-admin] .btn-primary {
    --ss-on-brand: var(--ss-onbrand, #ffffff);
}"""

LIGHT_RAIL = """[data-ss-admin] .dash-content .list-group-item.active,
[data-ss-admin] .dash-content .list-group-item-action.active {
    color: var(--ss-on-brand, #fff);
}"""

DARK_REPOINT = """[data-ss-theme="dark"] .dash-sidebar .dash-navbar > .dash-item.active > .dash-link,
[data-ss-theme="dark"] .dash-sidebar .dash-navbar > .dash-item:hover > .dash-link,
[data-ss-theme="dark"] .dash-sidebar .dash-navbar > .dash-item:focus > .dash-link,
[data-ss-theme="dark"] .dash-content .list-group-item.active,
[data-ss-theme="dark"] .dash-content .list-group-item-action.active,
[data-ss-theme="dark"] .btn-primary {
    --ss-on-brand: var(--ss-onbrand, #ffffff);
}"""

MUTATIONS = {
    'M1-drop-light-repoint':      (LIGHT_REPOINT, ''),
    'M2-drop-light-rail-ink':     (LIGHT_RAIL, ''),
    'M3-drop-btn-primary-from-light-repoint': (
        '[data-ss-admin] .dash-content .list-group-item-action.active,\n[data-ss-admin] .btn-primary {\n    --ss-on-brand: var(--ss-onbrand, #ffffff);\n}',
        '[data-ss-admin] .dash-content .list-group-item-action.active {\n    --ss-on-brand: var(--ss-onbrand, #ffffff);\n}'),
    'M4-light-repoint-literal-white': (
        '[data-ss-admin] .btn-primary {\n    --ss-on-brand: var(--ss-onbrand, #ffffff);\n}',
        '[data-ss-admin] .btn-primary {\n    --ss-on-brand: #ffffff;\n}'),
    'M5-light-repoint-on-theme-light': (
        LIGHT_REPOINT, LIGHT_REPOINT.replace('[data-ss-admin]', '[data-ss-theme="light"]')),
    'M6-light-repoint-dark-fallback': (
        '[data-ss-admin] .btn-primary {\n    --ss-on-brand: var(--ss-onbrand, #ffffff);\n}',
        '[data-ss-admin] .btn-primary {\n    --ss-on-brand: var(--ss-onbrand, #11181c);\n}'),
    'M7-drop-dark-repoint':       (DARK_REPOINT, ''),
}

if len(sys.argv) < 2 or sys.argv[1] not in MUTATIONS:
    sys.stderr.write('usage: mutate-light-arm.py <%s>\n' % '|'.join(MUTATIONS))
    sys.exit(2)

name = sys.argv[1]
old, new = MUTATIONS[name]
s = io.open(P, encoding='utf-8').read()
n = s.count(old)
if n != 1:
    print('PREMISE FAILURE: %s matched %d times, expected 1 -- NOT applied' % (name, n))
    sys.exit(2)
s = s.replace(old, new, 1)
io.open(P, 'w', encoding='utf-8').write(s)
print('applied %s' % name)
