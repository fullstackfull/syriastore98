#!/usr/bin/env python3
"""
MUTATION PROOF for the Tailwind-paginator defect the four-combination merchant-admin sweep found:
six bare `->links()` call sites rendering `pagination::tailwind` in an admin that has no Tailwind,
measured at 1.21:1 and 3.07:1 on /warehouses/stock in dark mode.

EACH MUTATION IS A REVERT OF ONE CALL SITE, which is deliberate: the census' whole value is that it
sees all six, five of which were LATENT (their fixture data fits one page, so
`@if ($paginator->hasPages())` rendered nothing and the sweep could not see them). A mutation list
that only reverted the one visible site would prove the census notices the surface that was already
failing, not the five that were not.

The two premises are mutated in both directions as well -- the framework default moving away from
Tailwind, and the admin paginator view losing the `aria-label`s its arrows need -- because a census
that only forbids the wrong thing passes just as happily when the right thing stops existing.

Run from the repository root:  python3 tests/Support/bin/mutate-p25-admin-paginator-view.py
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, run  # noqa: E402

TEST = 'tests/Unit/Ui/MerchantAdminPaginatorViewTest.php'
CENSUS = 'test_no_merchant_admin_view_falls_through_to_the_default_paginator'
PAGINATOR = 'resources/views/layouts/global-pagination.blade.php'

SITES = [
    ('warehouses/stock -- the ONE surface the sweep could see',
     'resources/views/warehouses/stock.blade.php',
     "{{ $products->links('layouts.global-pagination') }}",
     '{{ $products->links() }}'),
    ('finance/index, transactions -- LATENT (one page of fixture data)',
     'resources/views/finance/index.blade.php',
     "{{ $transactions->withQueryString()->links('layouts.global-pagination') }}",
     '{{ $transactions->withQueryString()->links() }}'),
    ('finance/index, order financials -- LATENT',
     'resources/views/finance/index.blade.php',
     "{{ $orderFinancials->withQueryString()->links('layouts.global-pagination') }}",
     '{{ $orderFinancials->withQueryString()->links() }}'),
    ('finance/withdrawals -- LATENT',
     'resources/views/finance/withdrawals.blade.php',
     "{{ $withdrawals->links('layouts.global-pagination') }}",
     '{{ $withdrawals->links() }}'),
    ('recovery_queue/index -- LATENT',
     'resources/views/recovery_queue/index.blade.php',
     "{{ $candidates->links('layouts.global-pagination') }}",
     '{{ $candidates->links() }}'),
    ('customer_segments/show -- LATENT',
     'resources/views/customer_segments/show.blade.php',
     "{{ $customers->links('layouts.global-pagination') }}",
     '{{ $customers->links() }}'),
]

MUTATIONS = [
    Mutation(name=name, path=path, old=old, new=new, test_file=TEST, filter=CENSUS)
    for name, path, old, new in SITES
]

MUTATIONS += [
    # A VARIABLE IS NOT A NAMED VIEW. `->links($view)` falls through to $defaultView whenever that
    # variable is null or undefined, which is the shape a "configurable" paginator usually takes.
    Mutation(
        name='the call site names a VARIABLE instead of a view',
        path='resources/views/warehouses/stock.blade.php',
        old="$products->links('layouts.global-pagination')",
        new='$products->links($paginatorView)',
        test_file=TEST,
        filter=CENSUS,
    ),
    Mutation(
        name='the admin paginator loses the aria-labels its icon-only arrows need',
        path=PAGINATOR,
        # A UNIQUE ANCHOR, because `aria-label` occurs SIX times in that file and mutate.py
        # refuses a non-unique anchor rather than silently changing the first -- its recorded
        # failure #1, which fired on the first draft of this list. And the premise had to become
        # a COUNT for this to bite at all: "contains aria-label" still passes with five of six
        # left, which is CLAUDE.md's own 44px lesson -- an assertion not scoped to the thing that
        # moved survives a mutation that removes it.
        old='''href="{{ $paginator->previousPageUrl() }}" rel="prev" aria-label="@lang('pagination.previous')"''',
        new='''href="{{ $paginator->previousPageUrl() }}" rel="prev"''',
        test_file=TEST,
        filter='test_premise_the_merchant_admin_paginator_view_exists_and_is_not_tailwind',
    ),
    Mutation(
        name='the admin paginator starts carrying Tailwind utility classes',
        path=PAGINATOR,
        old='<div class="nex-prev-btn-wrp d-flex align-items-center justify-content-center">',
        new='<div class="nex-prev-btn-wrp inline-flex items-center justify-center">',
        test_file=TEST,
        filter='test_premise_the_merchant_admin_paginator_view_exists_and_is_not_tailwind',
    ),
    Mutation(
        name='the census file list goes empty (the silent-guard shape)',
        path=TEST,
        old="            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {",
        new="            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.no-such-ext')) {",
        test_file=TEST,
        filter='test_premise_the_census_reads_the_views_that_paginate',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
