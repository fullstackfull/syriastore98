#!/usr/bin/env python3
"""
SUPPORT-004 -- WHICH OF THE TWO TESTS BEHIND THE ENTRY POINT ACTUALLY PROVES IT IS REACHABLE.

This is NOT a mutation run against the entry point, which the coordinator shipped as `ed8e7f501`
and which this lane did not build. It is a measurement of a CENSUS, kept because the finding is a
property of the census rather than of any one control, and because a census that cannot fail is the
exact shape this project has been bitten by (CLAUDE.md, "the four ways a test passes for the wrong
reason").

ONE MUTATION, driven against TWO tests:

    remove `<x-ss.support-access-link />` from `resources/views/partision/header.blade.php`,
    leaving the component file in place -- i.e. the control exists and NOTHING RENDERS IT.

  * `DeliveredScreenReachabilityTest::test_every_delivered_feature_has_an_entry_point_from_outside_itself`
    is EXPECTED TO SURVIVE. It asks "does a file outside this feature's own surfaces name one of its
    routes", and `resources/views/components/ss/support-access-link.blade.php` does, rendered or
    not. That is the right question for FINDING the defect and the wrong one for PROVING the fix.
    A `SURVIVED` line below is therefore the finding, not a regression -- and the day that line
    reads `CAUGHT`, the census has gained the ability to see renderers and this file is obsolete.

  * `SupportAccessConsentEntryPointTest` is EXPECTED TO CATCH IT. It renders the real chrome for the
    real principal, so an unrendered component is an absent entry point to it.

Run: php artisan view:clear is handled by the harness (the mutated file is a Blade view).
"""

import pathlib
import sys

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent))

from mutate import Mutation, run  # noqa: E402

HEADER = 'resources/views/partision/header.blade.php'
INVOCATION = '<x-ss.support-access-link />'

MUTATIONS = [
    Mutation(
        name='EXPECTED SURVIVOR -- header no longer renders the component; the census still passes',
        path=HEADER,
        old=INVOCATION,
        new='{{-- mutated: the component exists and nothing renders it --}}',
        test_file='tests/Feature/Ui/DeliveredScreenReachabilityTest.php',
        filter='test_every_delivered_feature_has_an_entry_point_from_outside_itself',
    ),
    Mutation(
        name='the entry-point test sees the same mutation',
        path=HEADER,
        old=INVOCATION,
        new='{{-- mutated: the component exists and nothing renders it --}}',
        test_file='tests/Feature/Support/SupportAccessConsentEntryPointTest.php',
        filter='test_the_tenant_root_is_offered_the_consent_screen_from_the_dashboard',
    ),
]

if __name__ == '__main__':
    # Exit code is deliberately NOT `run()`'s: one survivor here is the expected result.
    run(MUTATIONS)
