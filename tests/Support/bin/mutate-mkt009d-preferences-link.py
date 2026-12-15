#!/usr/bin/env python3
"""
MUTATION PROOF FOR `MKT-009`(d) — the communication-preferences page is reachable.

Run from the repository root:
  python3 tests/Support/bin/mutate-mkt009d-preferences-link.py

  M1  the link is removed                       -> the sidebar case must red (the revert)
  M2  the signed-in condition is dropped        -> the signed-out case must red
  M3  the label is written in English directly  -> the Arabic case must red
  M4  the href points at a sibling account page -> the sidebar case must red

M2 IS THE ONE THAT NEEDED THINKING ABOUT, because the signed-out case PASSED on the unbuilt tree
-- for the only reason available then, which is that the link did not exist at all. That is this
project's "the test cannot tell the two readings apart", and M2 is what proves the case is now
watching the guard rather than the absence of a feature.

M3 IS NOT DECORATION. CLAUDE.md: a missing key makes `__()` return the key, so an Arabic page
renders ENGLISH at HTTP 200 and nothing sees it. Writing the words directly instead of through
`__()` is exactly what that failure looks like from the outside, and the Arabic case is the only
thing that can tell them apart.

M1 AND M4 DID NOT APPLY ON THE FIRST RUN and the harness said so instead of counting them as
survivors -- both anchors carried 20 spaces of indentation where the view has 16. That is the
first way a mutation run lies, named in `mutate.py`'s own docblock, and it is worth recording that
it happened here: the two mutations that "survived" were the two most important ones, so a harness
that had reported a score rather than refusing would have printed 2 of 4 and meant nothing.
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, run  # noqa: E402

VIEW = 'resources/views/front_end/common/account-tab.blade.php'
TEST = 'tests/Feature/Marketing/CommunicationPreferencesAreReachableTest.php'

MUTATIONS = [
    Mutation(
        name='MKT009d/M1 the link is removed (the revert)',
        path=VIEW,
        old="                <a href=\"{{ route('marketing.preferences.show', $store->slug) }}\"",
        new="                <a href=\"#\"",
        test_file=TEST,
        filter='test_the_account_sidebar_links_a_signed_in_shopper_to_their_preferences',
    ),
    Mutation(
        name='MKT009d/M2 the signed-in condition is dropped',
        path=VIEW,
        old="            @if (auth('customers')->user())\n            <li>\n                <a href=\"{{ route('marketing.preferences.show', $store->slug) }}\"",
        new="            @if (true)\n            <li>\n                <a href=\"{{ route('marketing.preferences.show', $store->slug) }}\"",
        test_file=TEST,
        filter='test_a_signed_out_visitor_is_not_offered_it',
    ),
    Mutation(
        name='MKT009d/M3 the label is written in English directly',
        path=VIEW,
        old="<span>{{ __('Communication preferences') }}</span>",
        new="<span>Communication preferences</span>",
        test_file=TEST,
        filter='test_the_arabic_sidebar_prints_the_arabic_label',
    ),
    Mutation(
        name='MKT009d/M4 the href points at a sibling account page',
        path=VIEW,
        old="                <a href=\"{{ route('marketing.preferences.show', $store->slug) }}\"\n                    class=\"block py-2 px-3 rounded-md hover:bg-primary/10 transition-all duration-300\">\n                    <div class=\"flex items-center gap-3\">\n                        <i class=\"fas fa-bell text-gray-500\"></i>",
        new="                <a href=\"{{ route('my-account.index', $store->slug) }}\"\n                    class=\"block py-2 px-3 rounded-md hover:bg-primary/10 transition-all duration-300\">\n                    <div class=\"flex items-center gap-3\">\n                        <i class=\"fas fa-bell text-gray-500\"></i>",
        test_file=TEST,
        filter='test_the_account_sidebar_links_a_signed_in_shopper_to_their_preferences',
    ),
]

if __name__ == '__main__':
    sys.exit(run(MUTATIONS))
