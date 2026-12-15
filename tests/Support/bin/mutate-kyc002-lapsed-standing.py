#!/usr/bin/env python3
"""
`KYC-002` renewal clause: an approval whose date has passed must not read as an approval.

THE ASYMMETRY THIS ROSTER IS BUILT AROUND. A standing that becomes GENEROUS tells a merchant they
are verified when every gate in the product already says they are not -- the defect this slice
closed, and the one that matters, because the merchant then does nothing. A standing that becomes
STRICT nags a verified merchant to renew, which is noise rather than harm. So six of the eight
mutations make it generous and two attack the plumbing that makes the verdict reach a screen at all.

MUTATION 1 IS THE DEFECT ITSELF, RESTORED. `of()` stops asking `isCurrent()` and answers from the
stored status, which is precisely what `kyc/index.blade.php` used to do: green **Approved** over
*"Valid until <a date in the past>"*.

MUTATION 4 IS THE ONE A CENSUS CANNOT SEE. `verifiesToday()` written as its own comparison is
correct TODAY and is a second rule that can drift from the first -- CLAUDE.md's *two guards that
make each other untestable*, which is how a sibling lane's inverted-eligibility mutation survived.
It is caught by the case that drives every status against every expiry and compares the two answers,
not by any case that asks either one on its own.

MUTATION 6 IS THE DISCONNECTED WIRE: `KycStanding` stays perfect and the screen stops asking it.
Every unit-level case still passes. Filtered onto the case that reads the rendered badge, because
that is the only instrument that sees it -- a status-code assertion photographs the screen.

MUTATION 8 IS THE TENANCY ONE. Giving the platform reader a store parameter is how four separate
defects in this codebase began: a method that accepts a store id can be handed `$request->store_id`,
and a tenant predicate built from caller-supplied input only compares the caller's own two values.

Run from the repository root:
  python3 tests/Support/bin/mutate-kyc002-lapsed-standing.py
  python3 tests/Support/bin/mutate-kyc002-lapsed-standing.py --check
"""

from __future__ import annotations

import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

from mutate import Mutation, main  # noqa: E402

STANDING = 'app/Services/Kyc/KycStanding.php'
RENEWAL = 'app/Services/Kyc/KycRenewal.php'
SCREEN = 'resources/views/kyc/index.blade.php'
TEST = 'tests/Feature/Kyc/LapsedVerificationNeverReadsAsApprovedTest.php'

MUTATIONS = [
    Mutation(
        name='THE ORIGINAL DEFECT: the standing answers from the stored status and ignores the date',
        path=STANDING,
        old="                return $record->isCurrent($asOf) ? self::CURRENT : self::LAPSED;",
        new="                return self::CURRENT;",
        test_file=TEST,
        filter='test_a_verification_whose_date_has_passed_does_not_render_as_approved',
    ),
    Mutation(
        name='GENEROUS: an unreadable status falls through to approved',
        path=STANDING,
        old="""            case KycVerification::UNSUBMITTED:
            default:
                return self::NONE;""",
        new="""            case KycVerification::UNSUBMITTED:
                return self::NONE;

            default:
                return self::CURRENT;""",
        test_file=TEST,
        filter='test_an_unrecognised_status_is_never_current',
    ),
    Mutation(
        name='GENEROUS: a record the sweep has already expired reads as current',
        path=STANDING,
        old="""            case KycVerification::EXPIRED:
                return self::EXPIRED;""",
        new="""            case KycVerification::EXPIRED:
                return self::CURRENT;""",
        test_file=TEST,
        filter='test_the_standings_are_the_declared_set',
    ),
    Mutation(
        name='THE SECOND RULE: the yes/no answer stops being derived from the standing',
        path=STANDING,
        old="        return self::of($record, $asOf) === self::CURRENT;",
        new="        return $record instanceof KycVerification && (string) $record->status === KycVerification::APPROVED;",
        test_file=TEST,
        filter='test_the_yes_no_answer_cannot_disagree_with_the_standing',
    ),
    Mutation(
        name='GENEROUS ON SCREEN: a lapse is painted as a success',
        path=STANDING,
        old="            self::LAPSED, self::EXPIRED => 'warning',",
        new="            self::LAPSED, self::EXPIRED => 'success',",
        test_file=TEST,
        filter='test_a_verification_whose_date_has_passed_does_not_render_as_approved',
    ),
    Mutation(
        name='THE DISCONNECTED WIRE: the screen stops asking the standing for its tone',
        path=SCREEN,
        old='                        :tone="\\App\\Services\\Kyc\\KycStanding::tone($standing)"',
        new='                        :tone="$record ? \'success\' : \'neutral\'"',
        test_file=TEST,
        filter='test_a_verification_whose_date_has_passed_does_not_render_as_approved',
    ),
    Mutation(
        name='THE LAPSE STOPS BEING DATED: the screen still claims validity it has lost',
        path=STANDING,
        old="        return $standing === self::LAPSED || $standing === self::EXPIRED;",
        new="        return $standing === self::EXPIRED;",
        test_file=TEST,
        filter='test_a_verification_whose_date_has_passed_does_not_render_as_approved',
    ),
    Mutation(
        name='TENANCY: the platform reader grows a store parameter a request could fill',
        path=RENEWAL,
        old="    public static function lapsingForPlatform(?DateTimeInterface $asOf = null, int $limit = 200): Collection",
        new="    public static function lapsingForPlatform(?DateTimeInterface $asOf = null, int $limit = 200, ?int $storeId = null): Collection",
        test_file=TEST,
        filter='test_the_platform_reader_takes_no_store_from_anybody',
    ),
]

if __name__ == '__main__':
    sys.exit(main(MUTATIONS))
