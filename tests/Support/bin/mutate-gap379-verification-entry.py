#!/usr/bin/env python3
"""
MUTATIONS FOR `GAP-379` — THE MERCHANT'S ENTRY POINT TO THEIR OWN VERIFICATION SCREEN.

`MerchantFindsTheirVerificationScreenTest` passed on its FIRST run, which is the state this project
treats as unproven: a test that has never been red has not been shown to measure anything. So each
mutation below names the one case that should go red, and the harness rejects an anchor that does
not match and a filter that selects nothing.

The surface is one Blade component and one line of the shared header, which is small enough to look
self-evidently correct and is exactly where a conditional-link gate goes quietly wrong: the link is
ADVERTISING, and an advertisement that disagrees with the gate is wrong in one direction (it offers
a screen that answers 403) or in the other (it hides a screen that would admit the reader). Both
directions are mutated.

WHY EACH ONE IS HERE RATHER THAN BEING OBVIOUS:

 H1  The header include. A component nothing renders is the same unreachable screen one directory
     further in -- which is the defect this slice closes, so it is the first thing to prove is live.
 G2  The gate removed altogether. Caught on the OPERATOR, who is refused 403 by the handler: an
     ungated link tells the platform operator a merchant screen is theirs.
 G3  The permission limb removed, store resolution kept. Caught on STAFF WITHOUT the permission --
     `Manage Store Verification` is deliberately not seeded, so that is every employee by default
     and identity papers must fail closed for them.
 G4  The rule RESTATED as `type === 'admin'` instead of asked of `KycAccess`. This is the mutation
     worth the most, because it passes every other case in the file: the tenant root is type
     `admin`, the operator is not, a demoted merchant is not. Only a staff member the merchant has
     GRANTED the permission tells the two apart, which is why that case exists.
 T5  The store resolved from REQUEST INPUT instead of from the principal. CLAUDE.md records four
     separate defects from a tenant predicate built out of caller-supplied input; here it degrades
     to "nobody is offered the link", so it is caught on the merchant rather than on an attacker.
 R6  The href pointed at the operator's queue. A control that opens the wrong screen is not a
     reachability fix, and the test's left-anchored path regex is what distinguishes
     `/verification` from `/platform/verification`.
 L7  The accessible name swapped for a key with no Arabic entry. A missing `__()` key renders
     English with no error and no log line, so an icon-only control silently names itself in one
     language for every merchant.

 S8  A DELIBERATELY EQUIVALENT MUTATION, kept as a permanent control: dropping the `!== null` guard
     and casting instead. `KycAccess::permitsOwnDocuments()` refuses `$storeId <= 0` in its own
     first clause, so `(int) null` is already refused there and this really is equivalent. It is
     declared `survives` so the roster says which half of the condition is the control (the
     predicate) and which is defence in depth (the guard) -- a reader who assumed the guard was
     load-bearing would "simplify" the predicate instead.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

COMPONENT = 'resources/views/components/ss/verification-link.blade.php'
HEADER = 'resources/views/partision/header.blade.php'
TEST = 'tests/Feature/Kyc/MerchantFindsTheirVerificationScreenTest.php'

GATE = (
    "@if ($ssKycOwnStore !== null && "
    "\\App\\Services\\Kyc\\KycAccess::permitsOwnDocuments($ssKycPrincipal, $ssKycOwnStore))"
)

MUTATIONS = [
    Mutation(
        name='H1 the shared header no longer renders the control',
        path=HEADER,
        old='                    <x-ss.verification-link />',
        new='                    {{-- the control is not rendered --}}',
        test_file=TEST,
        filter='test_the_tenant_root_is_offered_their_verification_screen',
    ),
    Mutation(
        name='G2 the control is offered to everybody, the operator included',
        path=COMPONENT,
        old=GATE,
        new='@if (true)',
        test_file=TEST,
        filter='test_the_platform_operator_is_neither_offered_nor_admitted',
    ),
    Mutation(
        name='G3 the permission limb is dropped, so staff are offered a screen that refuses them',
        path=COMPONENT,
        old=GATE,
        new='@if ($ssKycOwnStore !== null)',
        test_file=TEST,
        filter='test_staff_without_the_permission_are_neither_offered_nor_admitted',
    ),
    Mutation(
        name='G4 the rule is restated as a type comparison instead of asked of KycAccess',
        path=COMPONENT,
        old=GATE,
        new="@if ($ssKycPrincipal && $ssKycPrincipal->type === 'admin')",
        test_file=TEST,
        filter='test_staff_with_the_permission_are_offered_it_and_admitted',
    ),
    Mutation(
        name='T5 the store comes from request input instead of from the principal',
        path=COMPONENT,
        old='    $ssKycOwnStore = \\App\\Services\\Kyc\\KycAccess::ownStore($ssKycPrincipal);',
        new="    $ssKycOwnStore = (int) request('store_id');",
        test_file=TEST,
        filter='test_the_tenant_root_is_offered_their_verification_screen',
    ),
    Mutation(
        name="R6 the control opens the operator's queue instead of the merchant's own screen",
        path=COMPONENT,
        old="        <a href=\"{{ route('kyc.index') }}\"",
        new="        <a href=\"{{ route('kyc.queue') }}\"",
        test_file=TEST,
        filter='test_the_tenant_root_is_offered_their_verification_screen',
    ),
    Mutation(
        name='L7 the accessible name loses its Arabic entry',
        path=COMPONENT,
        old="           aria-label=\"{{ __('Verification documents for your store') }}\">",
        new="           aria-label=\"{{ __('Verification documents of this store') }}\">",
        test_file=TEST,
        filter='test_the_control_is_named_in_arabic_for_an_arabic_merchant',
    ),
    Mutation(
        name='S8 CONTROL: the null guard is dropped and cast instead (really equivalent)',
        path=COMPONENT,
        old=GATE,
        new=(
            '@if (\\App\\Services\\Kyc\\KycAccess::permitsOwnDocuments('
            '$ssKycPrincipal, (int) $ssKycOwnStore))'
        ),
        test_file=TEST,
        filter='test_the_platform_operator_is_neither_offered_nor_admitted',
        expected='survives',
    ),
]


if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
