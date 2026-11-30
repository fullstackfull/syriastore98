#!/usr/bin/env python3
"""
`SUPPORT-004` / `J30` — mutations for the consent screen's navigation entry point.

The entry point is eight lines of Blade, so the risk is not that it is wrong but that the tests
cannot tell a correct one from a plausible-looking wrong one. Each mutation below is a way somebody
could write this control and get the chrome question wrong, and the tests have to notice which.

The last two are the ones a reviewer would reach for as a "simplification", and they are the two
that matter: dropping the gate puts a 403 link in every staff member's header, and swapping
`Auth::guard('web')` for `auth()->user()` reintroduces the `CustomAuth` guard hazard CLAUDE.md
records as the single most productive defect pattern in this codebase.

The harness restores mtime and runs `view:clear` after a Blade mutation -- without that a stale
compiled view serves the MUTATION after the revert, which has produced a false reading here before.

Run from the worktree root:
  python3 tests/Support/bin/mutate-support004-entry-point.py
"""

import sys

sys.path.insert(0, 'tests/Support/bin')

from mutate import Mutation, run  # noqa: E402

COMPONENT = 'resources/views/components/ss/support-access-link.blade.php'
HEADER = 'resources/views/partision/header.blade.php'
ENTRY = 'tests/Feature/Support/SupportAccessConsentEntryPointTest.php'
REACH = 'tests/Feature/Ui/DeliveredScreenReachabilityTest.php'

MUTATIONS = [
    Mutation(
        name='the control is removed from the header (the original defect)',
        path=HEADER,
        old='                    <x-ss.support-access-link />',
        new='',
        test_file=ENTRY,
        filter='test_the_tenant_root_has_a_navigation_entry_point_to_their_consent_screen',
    ),
    # AN HONEST SURVIVOR, KEPT IN THE LIST WITH ITS EXPLANATION RATHER THAN DELETED, because the
    # reason it survives is a FINDING about the census and not about this control.
    #
    # MEASURED: with the header line removed, `DeliveredScreenReachabilityTest`'s
    # entry-point case still PASSES -- because the component FILE
    # (resources/views/components/ss/support-access-link.blade.php) names
    # `route('support-access.index')` and sits outside the feature's own directory, so the census
    # counts it as an entry point whether or not anything renders it.
    #
    # SO THAT CENSUS CANNOT, BY ITSELF, PROVE REACHABILITY. It asks "does a file outside this
    # feature name one of its screens", which is the right question for finding the defect and the
    # wrong one for proving the fix: a component nobody includes satisfies it. The earlier
    # revert-and-confirm removed BOTH the component and the header line and the census did fail,
    # which is what made this visible -- a one-file revert would have read as "still green, fix
    # unnecessary".
    #
    # The test that CAN prove it is SupportAccessConsentEntryPointTest, which renders the real
    # chrome for the real principal: the same mutation against it is CAUGHT (the first entry
    # above). Both are kept, and nothing is weakened; this entry exists so the next reader knows
    # which of the two is load-bearing.
    Mutation(
        name='the control is removed from the header, against the census that found it',
        path=HEADER,
        old='                    <x-ss.support-access-link />',
        new='',
        test_file=REACH,
        filter='test_every_delivered_feature_has_an_entry_point_from_outside_itself',
    ),
    Mutation(
        name='the gate is dropped, so staff get a link their screen refuses',
        path=COMPONENT,
        old='@if (\\App\\Support\\SupportAccess\\SupportAccessConsent::permits($supportAccessPrincipal))',
        new='@if ($supportAccessPrincipal)',
        test_file=ENTRY,
        filter='test_staff_of_the_tenant_are_not_offered_a_control_that_would_refuse_them',
    ),
    Mutation(
        name="the gate is dropped, so the OPERATOR is offered the merchant's consent control",
        path=COMPONENT,
        old='@if (\\App\\Support\\SupportAccess\\SupportAccessConsent::permits($supportAccessPrincipal))',
        new='@if ($supportAccessPrincipal)',
        test_file=ENTRY,
        filter='test_the_platform_operator_is_not_offered_the_merchants_consent_control',
    ),
    Mutation(
        name='the gate becomes a type check instead of the screen\'s own predicate',
        path=COMPONENT,
        old='@if (\\App\\Support\\SupportAccess\\SupportAccessConsent::permits($supportAccessPrincipal))',
        new="@if ($supportAccessPrincipal && $supportAccessPrincipal->type === 'admin')",
        test_file=ENTRY,
        filter='test_the_entry_point_is_gated_on_the_screens_own_predicate_and_reads_the_web_guard',
    ),
    Mutation(
        name='the component reads the DEFAULT guard, reintroducing the CustomAuth hazard',
        path=COMPONENT,
        old="    $supportAccessPrincipal = \\Illuminate\\Support\\Facades\\Auth::guard('web')->user();",
        new='    $supportAccessPrincipal = auth()->user();',
        test_file=ENTRY,
        filter='test_the_entry_point_is_gated_on_the_screens_own_predicate_and_reads_the_web_guard',
    ),
    Mutation(
        # SURVIVED the first time, and the TEST was corrected rather than the mutation weakened:
        # the case looked for `Support access` loose in the chrome and the `title` attribute
        # carries those same words, so it could not tell "has an accessible name" from "has a
        # tooltip". It now asserts the whole `aria-label="..."` attribute with the LONGER string
        # only that attribute carries, and drives the tooltip separately so the two cannot be
        # collapsed into one.
        name='the accessible name is dropped, leaving an icon with no name',
        path=COMPONENT,
        old="           aria-label=\"{{ __('Support access to your store') }}\">",
        new='>',
        test_file=ENTRY,
        filter='test_the_entry_point_carries_an_accessible_name_in_both_languages',
    ),
]

sys.exit(run(MUTATIONS))
