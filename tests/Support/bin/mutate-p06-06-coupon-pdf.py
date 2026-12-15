#!/usr/bin/env python3
"""
P06-06 -- inversion roster for `tests/Unit/Ui/CouponPdfLandmineCensusTest`.

The census asserts ABSENCES: the jsPDF demo block is gone from both coupon screens, no first-party
Blade view calls the constructor, and nothing shims a bare `jsPDF` global. An absence assertion is
the easiest kind to satisfy by accident -- look in the wrong place, strip the wrong thing, glob an
empty directory, and every one of them passes. So each absence is made present here, and each
premise that explains WHY the removal was safe is inverted too.

Entry 4 is the one that matters most and it is not about the deleted code at all: it adds the
one-line `window.jsPDF = window.jspdf.jsPDF` shim. That shim is the whole reason this block was a
trap rather than dead weight -- the library is already on every admin page via
`partision/footerlink.blade.php`, so the only thing that kept the snippet from running was the UMD
namespace. `PHASE-06-SUPER-ADMIN-UX.md` §17 recorded the cause as "jsPDF is loaded by nothing",
which invites exactly that shim.

Run from the repository root; `--check` for the static half. Measured 2026-12-06: 7 of 7 caught.
"""

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main   # noqa: E402

OPERATOR = 'resources/views/plan-coupon/show.blade.php'
MERCHANT = 'resources/views/coupon/show.blade.php'
FOOTER = 'resources/views/partision/footerlink.blade.php'
LAYOUT = 'resources/views/layouts/app.blade.php'
TEST = 'tests/Unit/Ui/CouponPdfLandmineCensusTest.php'

DEAD_BLOCK = """<script>
    var doc = new jsPDF();
    doc.output("dataurlnewwindow");
</script>
"""

MUTATIONS = [
    Mutation(
        name='1. the block comes back on the OPERATOR screen, by copy-paste',
        path=OPERATOR,
        old="@push('custom-script')\n",
        new="@push('custom-script')\n" + DEAD_BLOCK,
        test_file=TEST,
        filter='test_both_screens_lost_the_block_and_kept_everything_else',
    ),
    Mutation(
        name='2. the block comes back on the MERCHANT screen -- the site §17 never named, and the '
             'one a census of the single documented site would still miss',
        path=MERCHANT,
        old="`tests/Unit/Ui/CouponPdfLandmineCensusTest`. --}}\n",
        new="`tests/Unit/Ui/CouponPdfLandmineCensusTest`. --}}\n\n@push('custom-script')\n"
            + DEAD_BLOCK + '@endpush\n',
        test_file=TEST,
        filter='test_both_screens_lost_the_block_and_kept_everything_else',
    ),
    Mutation(
        name='3. the constructor appears on a THIRD view, which is what the population census '
             'exists for: neither of the two named sites is touched',
        path='resources/views/dashboard.blade.php',
        old="@extends('layouts.app')\n",
        new="@extends('layouts.app')\n<script>var doc = new jsPDF();</script>\n",
        test_file=TEST,
        filter='test_no_first_party_blade_view_calls_the_constructor',
    ),
    Mutation(
        name='4. THE SHIM. `window.jsPDF = window.jspdf.jsPDF` is added to the footer partial -- '
             'one line, a snippet people paste without thinking, and the only thing that stood '
             'between an operator and the removed block running on every page view',
        path=FOOTER,
        old="<script src=\"{{ asset('js/jspdf.umd.min.js') }}\"></script>",
        new="<script src=\"{{ asset('js/jspdf.umd.min.js') }}\"></script>\n"
            "<script>window.jsPDF = window.jspdf.jsPDF;</script>",
        test_file=TEST,
        filter='test_nothing_shims_a_bare_jspdf_global',
    ),
    Mutation(
        name='5. the footer stops loading the bundle, which would make §17\'s "loaded by nothing" '
             'true -- the premise that corrects the record, inverted',
        path=FOOTER,
        old="<script src=\"{{ asset('js/jspdf.umd.min.js') }}\"></script>",
        new='',
        test_file=TEST,
        filter='test_the_library_really_is_loaded_on_every_admin_page',
    ),
    Mutation(
        name='6. the data-table script include is taken with the block, which is what removing the '
             'whole `@push` instead of the one `<script>` would have done on the operator screen',
        path=OPERATOR,
        old="    @include('layouts.includes.datatable-js')\n",
        new='',
        test_file=TEST,
        filter='test_both_screens_lost_the_block_and_kept_everything_else',
    ),
    Mutation(
        name='7. the note explaining the removal is deleted, which is how a deletion gets quietly '
             'reverted by the next reader who thinks a PDF export was lost',
        path=MERCHANT,
        old='P06-06. THE jsPDF BLOCK THAT USED TO SIT HERE IS GONE',
        new='A note with no requirement id',
        test_file=TEST,
        filter='test_both_screens_lost_the_block_and_kept_everything_else',
    ),
]


if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
