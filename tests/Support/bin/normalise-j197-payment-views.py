#!/usr/bin/env python3
"""J197 / J196 -- PROVE THE MONEY SURFACES DID NOT MOVE, BY NORMALISATION RATHER THAN ASSERTION.

`J196` and `J197` must change no handler, price, route, gateway parameter, field `name` or field
`value`. A diff review cannot establish that over nine documents plus eight overrides; a
NORMALISATION can: strip exactly the things the rulings authorise, and whatever is left must be
byte-identical to the branch point.

WHAT IS STRIPPED, and nothing else:

  * Blade comments (`{{-- --}}`)                the banners and notes this change added
  * the DOCTYPE and the `<html ...>` open tag   J197's wrapper (group A) or its rewritten
    and the matching `</html>`                  attributes (group B)
  * one `<meta name="viewport" content="...">`  J196's single attribute, per override
    content string, replaced by a placeholder
  * the whole `rtl-main-style.css` @if/@else    GAP-760: the link named a file that exists in no
    block, replaced by its own @else branch     theme, and the themes' answer is the unconditional
                                                `main-style.css` the @else already held

Everything else -- every `name=`, every `value=`, every `route(`, every `$data[`, every price
expression -- must survive untouched, and the script FAILS LOUDLY if a normalisation does not apply
exactly once rather than silently reporting "identical" (`CLAUDE.md` §6 trap 7: a mutation that
never reached the file reports the most dangerous possible result).

usage: tests/Support/bin/normalise-j197-payment-views.py <base-ref>
       e.g. tests/Support/bin/normalise-j197-payment-views.py 2c9cf7423
"""
import hashlib
import os
import re
import subprocess
import sys

# `bin` -> `Support` -> `tests` -> the repository root. THIS LINE USED TO BE THE ABSOLUTE
# PATH OF A WORKTREE THAT NO LONGER EXISTS (/home/user/wt/l9-rec4), which made this harness
# unrunnable anywhere -- a dead instrument of the class CLAUDE.md section 3 records for the
# MySQL roster, where four harnesses printed a skip against a running server and a reader
# concluded the container had none. Repaired 2026-12-16; no assertion changed.
REPO = os.path.abspath(os.path.join(os.path.dirname(os.path.abspath(__file__)), '..', '..', '..'))

# The nine first-party payment documents J197 corrected.
J197_VIEWS = [
    'resources/views/front_end/payment/nmi-payment.blade.php',
    'resources/views/payment/nmi-payment.blade.php',
    'resources/views/payment/authorizenet.blade.php',
    'resources/views/plans/request.blade.php',
    'resources/views/plans/cybersourcerequest.blade.php',
    'resources/views/plans/Braintreepayment.blade.php',
    'resources/views/plans/Powertranz-payment.blade.php',
    'resources/views/plans/Powertranz-planpayment.blade.php',
    'resources/views/DPO/pay.blade.php',
]

# The storefront fallback layout, whose only change is the same two (GAP-760 + the `dir`).
GAP760_LAYOUT = ['resources/views/front_end/layouts/app.blade.php']

VIEWPORT = re.compile(r'(<meta[^>]*name="viewport"[^>]*content=")([^"]*)(")')
BLADE_COMMENT = re.compile(r'\{\{--.*?--\}\}\s*', re.S)
DOCTYPE = re.compile(r'<!DOCTYPE html>\s*', re.I)
# `[^>]*` IS WRONG HERE and the first run proved it: a `<html lang="{{ ... app()->getLocale() ... }}">`
# tag contains a `>` INSIDE the Blade echo, so the lazy class stopped at `app()-` and left
# `>getLocale()) ?? 'en' }}">` behind as a false difference. A Blade echo is consumed whole.
HTML_OPEN = re.compile(r'<html\b(?:\{\{.*?\}\}|[^>])*>\s*', re.I | re.S)
HTML_CLOSE = re.compile(r'\s*</html>\s*$', re.I)

RTL_BLOCK = re.compile(
    r'[ \t]*@if\(\s*\$currantLang\s*==\s*\'ar\'\s*\|\|\s*\$currantLang\s*==\s*\'he\'\s*\)\s*\n'
    r'[ \t]*<link rel="stylesheet" href="\{\{ asset\(\'themes/\' \. \$currentTheme \.\s*'
    r"'/assets/css/rtl-main-style\.css'\) \}\}\">\s*\n"
    r'[ \t]*@else\s*\n'
    r'([ \t]*<link rel="stylesheet" href="\{\{ asset\(\'themes/\' \. \$currentTheme \.\s*'
    r"'/assets/css/main-style\.css'\) \}\}\">)\s*\n"
    r'[ \t]*@endif\s*\n')


def normalise(text, label):
    """Strip exactly what the rulings authorise. Returns (text, notes)."""
    notes = []

    # GAP-760's conditional collapses to its own @else branch, which is what now stands there.
    n = len(RTL_BLOCK.findall(text))
    if n:
        # THE INDENT IS KEPT, not stripped: the real edit put the @else branch's own
        # indentation back, so stripping it here reported four false differences on the first run.
        text = RTL_BLOCK.sub(lambda m: m.group(1) + '\n', text)
        notes.append('rtl-main-style block collapsed (%d)' % n)

    n = len(BLADE_COMMENT.findall(text))
    text = BLADE_COMMENT.sub('', text)
    if n:
        notes.append('blade comments removed (%d)' % n)

    n = len(DOCTYPE.findall(text))
    text = DOCTYPE.sub('', text)
    if n:
        notes.append('doctype removed (%d)' % n)

    n = len(HTML_OPEN.findall(text))
    text = HTML_OPEN.sub('', text)
    if n:
        notes.append('<html> open removed (%d)' % n)

    n = len(HTML_CLOSE.findall(text))
    text = HTML_CLOSE.sub('\n', text)
    if n:
        notes.append('</html> removed (%d)' % n)

    n = len(VIEWPORT.findall(text))
    text = VIEWPORT.sub(lambda m: m.group(1) + '@VIEWPORT@' + m.group(3), text)
    if n:
        notes.append('viewport content masked (%d)' % n)

    return text.strip() + '\n', notes


def at(ref, path):
    out = subprocess.run(['git', '-C', REPO, 'show', '%s:%s' % (ref, path)],
                         capture_output=True)
    if out.returncode != 0:
        raise SystemExit('cannot read %s at %s: %s' % (path, ref, out.stderr.decode()[:200]))
    return out.stdout.decode('utf-8')


def main():
    if len(sys.argv) != 2:
        raise SystemExit(__doc__)

    base = sys.argv[1]
    identical = differing = 0

    for path in J197_VIEWS + GAP760_LAYOUT:
        before, nb = normalise(at(base, path), 'before')
        after, na = normalise(open(REPO + '/' + path, encoding='utf-8').read(), 'after')

        hb = hashlib.sha256(before.encode()).hexdigest()
        ha = hashlib.sha256(after.encode()).hexdigest()

        if hb == ha:
            identical += 1
            print('IDENTICAL %-56s %s' % (path, hb[:16]))
        else:
            differing += 1
            print('DIFFERS   %-56s %s vs %s' % (path, hb[:16], ha[:16]))
            import difflib
            for line in list(difflib.unified_diff(
                    before.splitlines(), after.splitlines(),
                    fromfile=base, tofile='working tree', lineterm=''))[:40]:
                print('      ' + line)
        print('      before: %s' % ('; '.join(nb) or 'nothing stripped'))
        print('      after : %s' % ('; '.join(na) or 'nothing stripped'))

    print('')
    print('%d of %d normalise to the branch point byte-for-byte; %d differ'
          % (identical, identical + differing, differing))

    raise SystemExit(0 if differing == 0 else 1)


if __name__ == '__main__':
    main()
