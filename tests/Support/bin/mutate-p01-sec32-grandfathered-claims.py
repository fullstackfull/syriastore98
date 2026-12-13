#!/usr/bin/env python3
"""
`P01-LEDGER-SEC-32` residual (1) -- PROVE THE GRANDFATHERED-CLAIM MEASUREMENTS BITE.

The row's whole remaining disposition rests on one sentence: *"grandfathered live claims are not
retroactively proven, by design -- the operator's screen lists them as 'never proven' and the only
way to act on one is the release path, so an operator sweep of those rows is a product decision, not
engineering."* Whether the sweep happens IS a product decision. Whether the screen lists them, and
whether the holder has a non-destructive remedy, are properties of this code -- and until 2026-12-13
neither was driven by anything, across a 27-case suite that covered the screen's reachability and
said nothing about what the operator reads once they are there.

WHY THESE TWO CASES NEED MUTATING RATHER THAN TRUSTING. Both assert on RENDERED MARKUP, which is the
weakest kind of assertion in this repository for two measured reasons: compiled Blades are a third
cache that reverses mutation results unless `view:clear` runs (which `mutate.py` does), and a
whole-page `assertSee` answers "does this string exist anywhere" rather than "does this claim say
this". The second is why `claimRowFor()` cuts the `<tr>` out first, and mutation 1 is the one that
would survive a page-scoped assertion: with the badges swapped, BOTH strings are still somewhere on
a screen showing two claims.

THE FIXTURE IS RAW ON PURPOSE AND THAT IS PART OF WHAT IS BEING PROVED. A grandfathered row is one
switched on BEFORE the control existed, so it cannot be made through `Setting::create()` -- the
`saving` hook refuses it, which is the control working. `grandfatherSwitchOn()` inserts through
`DB::table()` and then flushes the model cache, because a raw write otherwise leaves every Eloquent
read serving the pre-write row for the rest of the test.
"""
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

TEST = 'tests/Feature/Security/HostClaimControlProofTest.php'
OPERATOR_VIEW = 'resources/views/superadmin/host_claims.blade.php'
RELEASE = 'app/Services/HostClaimRelease.php'
MERCHANT = 'app/Http/Controllers/DomainVerificationController.php'
PROOF = 'app/Services/HostControlProof.php'

LISTED = 'test_a_grandfathered_live_claim_is_listed_to_the_operator_as_never_proven'
OFFERED = 'test_the_merchant_of_a_grandfathered_claim_is_offered_the_record_not_only_a_release'

MUTATIONS = [
    Mutation(
        name='1. the operator screen marks every CHALLENGED claim as proven, so the grandfathered '
             'population is listed but indistinguishable -- the case a page-scoped assertSee would '
             'have passed, both badges still being somewhere on the screen',
        path=OPERATOR_VIEW,
        old="@elseif ($claim['proven'])",
        new="@elseif (true)",
        test_file=TEST,
        filter=LISTED,
    ),
    Mutation(
        name='2. the operator screen reports every claim as needing no proof of control, which hides '
             'the whole population rather than listing it',
        path=OPERATOR_VIEW,
        old="@if (! $claim['challenge_required'])",
        new="@if (true)",
        test_file=TEST,
        filter=LISTED,
    ),
    Mutation(
        name='3. the claim listing stops asking whether control was ever proven and answers yes, so '
             'an operator sweep would be decided off a column that is always the same',
        path=RELEASE,
        old="'proven' => HostControlProof::proven($storeId, $host),",
        new="'proven' => true,",
        test_file=TEST,
        filter=LISTED,
    ),
    Mutation(
        name="4. the merchant's own screen reports a grandfathered host as already verified, so the "
             'holder is never shown the record and the release path really would be the only remedy',
        path=MERCHANT,
        old="'proven' => HostControlProof::proven($storeId, $host),",
        new="'proven' => true,",
        test_file=TEST,
        filter=OFFERED,
    ),
    Mutation(
        name='5. proving control is refused once a host is already live, which is the lockout '
             'reading of "not retroactively proven" -- by design means NOT PROVEN YET, never '
             'UNPROVABLE',
        path=PROOF,
        old="        $name = self::recordName($host);",
        new="        if (HostClaims::row('domains', $host) !== null) { return false; }\n        $name = self::recordName($host);",
        test_file=TEST,
        filter=OFFERED,
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
