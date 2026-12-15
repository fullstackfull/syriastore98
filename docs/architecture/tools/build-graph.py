#!/usr/bin/env python3
"""
Build the sanitized first-party architecture graph for syriastore98.

LOCAL ONLY. This script opens no socket, imports nothing outside the standard library, and reads
nothing but the repository's own first-party source. It is the generator for
docs/architecture/graphify-out/graph.json.

WHY IT IS A PURPOSE-BUILT SCRIPT AND NOT A THIRD-PARTY EXTRACTOR
----------------------------------------------------------------
The owner's standing condition on Graphify is that extraction may only be used "if local-only
operation can be verified and sensitive project data remains protected". Graphify's own
documentation states that code parsing is local, but it does not establish zero egress, and its
hosted MCP / semantic passes are authenticated remote services. These are PRIVATE repositories with
an open data-exposure incident (#120), so the condition is not met by documentation alone. A local
script also lets the graph carry Laravel semantics a generic extractor has no concept of:
routes-to, middleware attachment, Eloquent relationships, policy bindings, which models are really
tenant-scoped, and which classes sit on a money path.

SCOPE IS AN ALLOWLIST, NEVER A DENYLIST
---------------------------------------
CLAUDE.md records that a census which hunts for dangerous things is "always short by the one nobody
thought of" -- a concatenation census keyed on dangerous spellings reported one dynamic raw-SQL site
where there were fifteen. The same logic applies to sanitization: an exclusion list of secret-ish
paths would be short by the one nobody thought of. So INCLUDE_DIRS below is an allowlist of
first-party source directories, and everything else -- vendor/, all 70 vendored packages/workdo/
modules, node_modules/, storage/, uploads/, public/, *.sql, .env*, anything under incident #120 --
is excluded by not being named. Comments are stripped by PHP's tokenizer first (see
strip-comments.php for why a regex would be wrong).
"""

import json
import os
import re
import subprocess
import sys
import tempfile
from collections import Counter, defaultdict

ROOT = os.path.abspath(sys.argv[1] if len(sys.argv) > 1 else '.')
OUT = os.path.join(ROOT, 'docs/architecture/graphify-out')
TOOLS = os.path.join(ROOT, 'docs/architecture/tools')

# --- the allowlist -------------------------------------------------------------------------
INCLUDE_DIRS = [
    'app',            # all first-party PHP: controllers, models, services, support, policies, ...
]
INCLUDE_FILES_GLOBS = ['routes']           # routes/*.php
MASTERPLAN_DIR = 'docs/development/master-plan'

CATEGORY_BY_PREFIX = [
    ('app/Http/Controllers/', 'controller'),
    ('app/Http/Middleware/', 'middleware'),
    ('app/Http/Requests/', 'request'),
    ('app/Models/', 'model'),
    ('app/Policies/', 'policy'),
    ('app/Services/', 'service'),
    ('app/Support/', 'support'),
    ('app/Providers/', 'provider'),
    ('app/Console/', 'console'),
    ('app/Observers/', 'observer'),
    ('app/Listeners/', 'listener'),
    ('app/Events/', 'event'),
    ('app/Notifications/', 'notification'),
    ('app/Mail/', 'mail'),
    ('app/Rules/', 'rule'),
    ('app/Scopes/', 'scope'),
    ('app/DataTables/', 'other'),
    ('app/Payments/', 'payment'),
    ('app/Coingate/', 'payment'),
    ('app/Khalti/', 'payment'),
    ('app/Xendit/', 'payment'),
]

# A class is marked `financial: true` when its own name or its directory puts it on a money path.
# This is a VIEWER HINT, not a security control, and the report says so.
FINANCIAL_RE = re.compile(
    r'(order|payment|pay|refund|invoice|wallet|price|pricing|coupon|discount|tax|cod|settle'
    r'|withdraw|billing|plan|subscription|loyalty|reward|revenue|money|currency|checkout|cart'
    r'|stripe|paypal|midtrans|payhere|razorpay|paystack|flutterwave|coingate|khalti|xendit'
    r'|yookassa|benefit|aamarpay|cashfree|braintree|authorize|banktransfer|sspay|toyyibpay'
    r'|paytab|paytm|phonepe|mercado|iyzico|skrill|payfast|payumoney|nmi|myfatoorah|tap|thawani'
    r'|easebuzz|epoint|fedapay|mollie|opayo|ozow|paddle|payhere|paiement|payhere)', re.I)


def sh(args, **kw):
    return subprocess.run(args, cwd=ROOT, capture_output=True, text=True, **kw)


def git(*a):
    r = sh(['git'] + list(a))
    return r.stdout.strip()


def first_party_php():
    """Every first-party PHP path, from git's own index -- never a filesystem walk."""
    out = []
    for d in INCLUDE_DIRS:
        r = git('ls-files', '-z', d)
        out += [p for p in r.split('\0') if p.endswith('.php')]
    r = git('ls-files', '-z', 'routes')
    out += [p for p in r.split('\0') if p.endswith('.php')]
    return sorted(set(p for p in out if p))


def strip_all(paths):
    """Run every file through PHP's tokenizer; return {relpath: stripped source}."""
    tmp = tempfile.mkdtemp(prefix='ssgraph-strip-')
    listing = os.path.join(tmp, '_paths.txt')
    with open(listing, 'w', encoding='utf-8') as fh:
        fh.write('\n'.join(paths))
    r = sh(['php', os.path.join(TOOLS, 'strip-comments.php'), ROOT, tmp, listing])
    sys.stderr.write(r.stdout + r.stderr)
    src = {}
    for p in paths:
        fp = os.path.join(tmp, p)
        if os.path.exists(fp):
            with open(fp, encoding='utf-8', errors='replace') as fh:
                src[p] = fh.read()
    return src, tmp


# --- PHP surface parsing (over STRIPPED source) -------------------------------------------
NS_RE = re.compile(r'^\s*namespace\s+([A-Za-z0-9_\\]+)\s*;', re.M)
USE_RE = re.compile(r'^\s*use\s+([A-Za-z0-9_\\]+)(?:\s+as\s+[A-Za-z0-9_]+)?\s*;', re.M)
DECL_RE = re.compile(
    r'^\s*(?:final\s+|abstract\s+|readonly\s+)*(class|interface|trait|enum)\s+([A-Za-z0-9_]+)'
    r'(?:\s*:\s*[A-Za-z0-9_]+)?'          # enum backing type
    r'(?:\s+extends\s+([A-Za-z0-9_\\]+))?'
    r'(?:\s+implements\s+([A-Za-z0-9_\\,\s]+?))?\s*\{', re.M)
REL_RE = re.compile(
    r'\$this->(hasMany|hasOne|belongsTo|belongsToMany|hasManyThrough|hasOneThrough|morphMany'
    r'|morphOne|morphTo|morphToMany)\s*\(\s*([A-Za-z0-9_\\]+)::class')
CACHABLE_RE = re.compile(r'\buse\s+[^;]*\bCachable\b', re.M)


def category_for(path):
    for prefix, cat in CATEGORY_BY_PREFIX:
        if path.startswith(prefix):
            return cat
    return 'other'


def resolve(name, ns, imports):
    """Resolve a PHP type reference to an FQCN using the file's namespace and use-imports."""
    if not name:
        return None
    name = name.strip().lstrip('\\')
    if not name:
        return None
    head, _, rest = name.partition('\\')
    if head in imports:
        return imports[head] + (('\\' + rest) if rest else '')
    if '\\' in name:
        return name
    # Unqualified and not imported: same namespace.
    return (ns + '\\' + name) if ns else name


def main():
    paths = first_party_php()
    src, tmpdir = strip_all(paths)

    nodes = {}
    edges = []
    fqcn_by_file = {}

    def add_node(nid, **kw):
        if nid in nodes:
            nodes[nid].update({k: v for k, v in kw.items() if v is not None})
        else:
            nodes[nid] = dict(id=nid, **kw)
        return nodes[nid]

    # ---- pass 1: declarations -------------------------------------------------------------
    file_meta = {}
    for path, code in src.items():
        if path.startswith('routes/'):
            continue
        ns_m = NS_RE.search(code)
        ns = ns_m.group(1) if ns_m else ''
        imports = {}
        for imp in USE_RE.findall(code):
            imports[imp.rsplit('\\', 1)[-1]] = imp
        file_meta[path] = (ns, imports)

        for kind, name, ext, impl in DECL_RE.findall(code):
            fq = (ns + '\\' + name) if ns else name
            cat = category_for(path)
            financial = bool(FINANCIAL_RE.search(name) or FINANCIAL_RE.search(path))
            n = add_node(fq, label=name, kind=kind, category=cat, file=path, financial=financial)
            if cat == 'model':
                n['cached'] = bool(CACHABLE_RE.search(code))
            fqcn_by_file.setdefault(path, []).append(fq)

    # ---- pass 2: edges from each file's own declarations ---------------------------------
    for path, code in src.items():
        if path.startswith('routes/'):
            continue
        ns, imports = file_meta[path]
        owners = fqcn_by_file.get(path, [])
        if not owners:
            continue
        primary = owners[0]

        for kind, name, ext, impl in DECL_RE.findall(code):
            fq = (ns + '\\' + name) if ns else name
            if ext:
                t = resolve(ext, ns, imports)
                if t:
                    if t not in nodes:
                        add_node(t, label=t.rsplit('\\', 1)[-1], kind='class',
                                 category='external_base', file=None, financial=False)
                    edges.append({'source': fq, 'target': t, 'type': 'extends'})
            for i in [x.strip() for x in (impl or '').split(',') if x.strip()]:
                t = resolve(i, ns, imports)
                if t and t in nodes:
                    edges.append({'source': fq, 'target': t, 'type': 'implements'})

        # `uses` -- an import that resolves to another first-party node.
        for imp in USE_RE.findall(code):
            if imp in nodes and imp != primary:
                edges.append({'source': primary, 'target': imp, 'type': 'uses'})

        # Eloquent relationships.
        if category_for(path) == 'model':
            for rel, target in REL_RE.findall(code):
                t = resolve(target, ns, imports)
                if t and t in nodes:
                    edges.append({'source': primary, 'target': t, 'type': 'relationship', 'rel': rel})

        # Policy bindings: a *Policy class maps to the model of the same stem.
        if category_for(path) == 'policy':
            stem = primary.rsplit('\\', 1)[-1]
            if stem.endswith('Policy'):
                guess = 'App\\Models\\' + stem[:-len('Policy')]
                if guess in nodes:
                    edges.append({'source': primary, 'target': guess, 'type': 'policy_for'})

    # ---- pass 3: routes -------------------------------------------------------------------
    route_decl = re.compile(
        r"Route::(get|post|put|patch|delete|options|any|match|resource|apiResource)\s*\(\s*"
        r"(['\"])(.*?)\2(.*?)(?:;|\n)", re.S)
    ctrl_ref = re.compile(r'\[\s*([A-Za-z0-9_\\]+)::class\s*,\s*[\'"]([A-Za-z0-9_]+)[\'"]\s*\]')
    name_ref = re.compile(r'->name\(\s*[\'"]([^\'"]+)[\'"]\s*\)')
    mw_ref = re.compile(r'->middleware\(\s*(\[[^\]]*\]|[\'"][^\'"]+[\'"])')
    alias_map = middleware_aliases()

    route_stats = Counter()
    for path, code in src.items():
        if not path.startswith('routes/'):
            continue
        ns, imports = file_meta.get(path, ('', {}))
        if not imports:
            imports = {imp.rsplit('\\', 1)[-1]: imp for imp in USE_RE.findall(code)}
        for verb, _q, uri, tail in route_decl.findall(code):
            v = 'ANY' if verb in ('any', 'match', 'resource', 'apiResource') else verb.upper()
            nm = name_ref.search(tail)
            rname = nm.group(1) if nm else None
            rid = 'route::%s::%s%s' % (v, uri, ('::' + rname) if rname else '')
            financial = bool(FINANCIAL_RE.search(uri) or (rname and FINANCIAL_RE.search(rname)))
            add_node(rid, label='%s /%s' % (v, uri.lstrip('/')), kind='route', category='route',
                     file=path, verb=v, uri='/' + uri.lstrip('/'), route_name=rname,
                     financial=financial)
            route_stats['total'] += 1
            if rname:
                route_stats['with_name'] += 1

            c = ctrl_ref.search(tail)
            if c:
                target = resolve(c.group(1), ns, imports)
                if target and target in nodes:
                    edges.append({'source': rid, 'target': target, 'type': 'routes_to'})
                    route_stats['with_controller'] += 1
            elif 'function' in tail or 'fn (' in tail or 'fn(' in tail:
                route_stats['closures'] += 1

            m = mw_ref.search(tail)
            if m:
                raw = m.group(1)
                got = False
                for alias in re.findall(r'[\'"]([^\'"]+)[\'"]', raw):
                    cls = alias_map.get(alias.split(':')[0])
                    if cls and cls in nodes:
                        edges.append({'source': rid, 'target': cls, 'type': 'has_middleware'})
                        got = True
                if got:
                    route_stats['with_mw'] += 1

    # ---- pass 4: master-plan documents ----------------------------------------------------
    for p in sorted((git('ls-files', '-z', MASTERPLAN_DIR) or '').split('\0')):
        if not p.endswith('.md'):
            continue
        title = p.rsplit('/', 1)[-1]
        try:
            with open(os.path.join(ROOT, p), encoding='utf-8', errors='replace') as fh:
                for line in fh:
                    if line.startswith('# '):
                        title = line[2:].strip()
                        break
        except OSError:
            pass
        add_node('doc::' + p.rsplit('/', 1)[-1], label=title, kind='doc',
                 category='masterplan_doc', file=p, financial=False)

    # ---- de-duplicate, degree, layout ----------------------------------------------------
    seen = set()
    uniq = []
    for e in edges:
        if e['source'] not in nodes or e['target'] not in nodes:
            continue
        key = (e['source'], e['target'], e['type'], e.get('rel'))
        if key in seen:
            continue
        seen.add(key)
        uniq.append(e)
    edges = uniq

    deg = Counter()
    for e in edges:
        deg[e['source']] += 1
        deg[e['target']] += 1
    for nid, n in nodes.items():
        n['degree'] = deg[nid]

    layout(nodes, edges)

    meta = {
        'project': 'Store Syria (syriastore98) — Laravel multi-tenant e-commerce SaaS',
        'scope': 'first-party only: app/**, routes/*.php, config/tenancy.php, bootstrap/app.php, '
                 'docs/development/master-plan/**',
        'excluded': 'vendor/, packages/workdo/ (70 vendored WorkDo modules), node_modules/, '
                    'storage/, uploads/, public/, *.sql dumps, .env and any secret/key/token, '
                    'customer PII, and anything under incident #120',
        'source_commit': git('rev-parse', 'HEAD'),
        'source_branch': git('rev-parse', '--abbrev-ref', 'HEAD'),
        'generated': subprocess.run(['date', '-u', '+%Y-%m-%dT%H:%M:%SZ'],
                                    capture_output=True, text=True).stdout.strip(),
        'tool': 'local static-analysis script v2 (PHP tokenizer comment-strip + Python graph '
                'build); docs/architecture/tools/ -- no network access',
        'directed': True,
        'paths': 'repo-relative',
        'tenancy': tenancy_facts(),
        'counts': {
            'nodes': len(nodes),
            'edges': len(edges),
            'by_category': dict(sorted(Counter(n['category'] for n in nodes.values()).items())),
            'by_edge_type': dict(sorted(Counter(e['type'] for e in edges).items())),
            'by_kind': dict(sorted(Counter(n['kind'] for n in nodes.values()).items())),
            'financial_nodes': sum(1 for n in nodes.values() if n.get('financial')),
        },
        'route_stats': dict(route_stats),
        'middleware_aliases': alias_map,
    }

    os.makedirs(OUT, exist_ok=True)
    with open(os.path.join(OUT, 'graph.json'), 'w', encoding='utf-8') as fh:
        json.dump({'meta': meta, 'nodes': list(nodes.values()), 'edges': edges},
                  fh, indent=1, sort_keys=False)
        fh.write('\n')

    print('nodes=%d edges=%d commit=%s' % (len(nodes), len(edges), meta['source_commit'][:9]))
    print('categories: %s' % meta['counts']['by_category'])
    print('edge types: %s' % meta['counts']['by_edge_type'])
    subprocess.run(['rm', '-rf', tmpdir])


def middleware_aliases():
    """Read the alias => class map from bootstrap/app.php (stripped is unnecessary: a regex over
    `'alias' => Class::class` pairs inside withMiddleware)."""
    p = os.path.join(ROOT, 'bootstrap/app.php')
    out = {}
    if not os.path.exists(p):
        return out
    # Comment-stripped first, for the same reason as tenancy_facts(): an alias named in a comment
    # is not an alias, and this file explains its own middleware wiring in prose.
    r = sh(['php', '-r',
            'foreach (token_get_all(file_get_contents("bootstrap/app.php")) as $t) {'
            ' if (is_string($t)) { echo $t; continue; }'
            ' if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) { continue; }'
            ' echo $t[1]; }'])
    code = r.stdout if r.stdout else ''
    for alias, cls in re.findall(r"['\"]([A-Za-z0-9_.\-]+)['\"]\s*=>\s*([A-Za-z0-9_\\]+)::class", code):
        out[alias] = cls.lstrip('\\')
    return out


def tenancy_facts():
    """Read config/tenancy.php by LETTING PHP EVALUATE IT, never by regexing the source.

    The first version of this function regexed the raw file and was wrong in the way this
    repository documents over and over: config/tenancy.php carries several hundred lines of
    explanatory comment, and those comments QUOTE the very strings the regex looked for -- the
    phrase `null_tenant => 'open'` appears in prose at least twice, and the real `scoped_models`
    array sits far below a comment block that mentions model names. Measured: the regex returned
    SIX scoped models and no null_tenant, against a real ELEVEN and 'open'. An undercount here is
    worse than an omission, because CLAUDE.md's whole tenancy section turns on exactly which
    models are really scoped, and a graph that quietly says six would be believed.

    `include` is the authoritative reader: it is what Laravel itself does. `env()` is shimmed to
    return the declared default, so no .env is read and no secret can enter the artifact.
    """
    p = os.path.join(ROOT, 'config/tenancy.php')
    if not os.path.exists(p):
        return {}
    php = (
        'function env($k,$d=null){return $d;} '
        '$c = include "config/tenancy.php"; '
        'echo json_encode(["null_tenant"=>$c["null_tenant"]??null,'
        '"enforcement_enabled"=>$c["enforcement_enabled"]??null,'
        '"scoped_models"=>$c["scoped_models"]??[]]);'
    )
    r = sh(['php', '-r', php])
    try:
        raw = json.loads(r.stdout)
    except ValueError:
        sys.stderr.write('WARNING: could not evaluate config/tenancy.php: %s\n' % r.stderr[:300])
        return {}
    return {
        'null_tenant': raw.get('null_tenant'),
        'enforcement_enabled': raw.get('enforcement_enabled'),
        'scoped_models': sorted(m.rsplit('\\', 1)[-1] for m in (raw.get('scoped_models') or [])),
    }


def layout(nodes, edges):
    """A deterministic, dependency-free layered layout: x by category band, y by degree rank.

    Not a force simulation -- the viewer needs stable coordinates that do not change between runs
    for the same input, so a diff of graph.json shows real structural change rather than jitter.
    """
    bands = ['route', 'middleware', 'policy', 'controller', 'request', 'service', 'support',
             'payment', 'model', 'scope', 'observer', 'listener', 'event', 'notification', 'mail',
             'provider', 'console', 'rule', 'other', 'external_base', 'masterplan_doc']
    by_cat = defaultdict(list)
    for n in nodes.values():
        by_cat[n['category']].append(n)

    # Each band is a TALL block: roughly three rows per column, so the whole picture is nearer
    # square than a letterbox. The x origin of each band is CUMULATIVE over the real width of the
    # bands before it -- a fixed per-band gap is what the first version used, and because a band
    # 31 columns wide is far wider than the gap, the large bands (route, support, controller) were
    # drawn ON TOP OF one another. Measured: it looked like one dense strip because it WAS.
    col_w, row_h, band_gap = 34.0, 46.0, 190.0
    x_cursor = 0.0
    for cat in bands:
        group = sorted(by_cat.get(cat, []), key=lambda n: (-n['degree'], n['id']))
        if not group:
            continue
        cols = max(1, int(round((len(group) / 3.0) ** 0.5)))
        for j, n in enumerate(group):
            n['x'] = round(x_cursor + (j % cols) * col_w, 1)
            n['y'] = round((j // cols) * row_h, 1)
        x_cursor += cols * col_w + band_gap


if __name__ == '__main__':
    main()
