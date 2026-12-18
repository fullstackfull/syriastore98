#!/usr/bin/env python3
"""
`J31`'s APPROVER SET — WOULD THE SUITE NOTICE IF EITHER HALF OF THE CONJUNCTION STOPPED MATTERING?

The control is a CONJUNCTION: `Review Store Verification` (which a merchant can mint for themselves,
because `UserController`'s role path lets them create a role carrying any permission name) AND an
unrevoked `kyc_reviewers` row (which only an operator can write). Dropping either half leaves a
screen that still works for the operator and for a correctly-delegated reviewer, so the whole roster
is built around removals that produce no error and no visible change on the happy path.

  A1  the permission half goes -- a row alone admits, so any merchant who was ever delegated and
      then had their role stripped keeps reading identity papers.
  A2  the row half goes -- the permission alone admits, which hands every merchant on the platform
      the right to read every other merchant's passport by minting their own role.
  A3  the authority scope is ignored -- a `store_syria` delegate reviews payment-provider records,
      which is exactly what `KYC-003`'s separation forbids.
  A4  the queue's scoping predicate goes -- the delegate's screen lists every authority's rows, each
      with a link to a document they may not open.
  A5  the self-tenant refusal goes -- a reviewer approves their own store's verification, which is
      the one invariant this surface exists to protect.
  A6  revocation stops ending access -- the operator revokes, the screen says "Ended", the access
      carries on.
  A7  a second delegation inserts rather than refreshes -- revoking once leaves a duplicate live row
      nobody can see, so revocation becomes a thing you must do the right number of times.
  A8  the operator becomes delegable -- a revocable-looking row appears beside a principal whose
      access does not depend on it, and revoking it suggests their review was withdrawn.
  A9  the appointment gate admits any REVIEWER -- onward delegation, which makes the operator's
      revocation unreliable. Driven with the ROUTE GATE REMOVED, because the middleware would
      otherwise answer 403 and the handler would never run (`GAP-307`).
  A9b the appointment gate admits a SCOPED operator -- who then appoints further readers of every
      tenant's identity papers, growing that set without the full operator who scoped them ever
      deciding so. Invisible to the capability map (which admits them by design) and to any HTTP
      request (the middleware answers first), so this is the only instrument that sees it.

      A9 AND A9b MUTATE THE SAME ONE CLAUSE, which is the point rather than an accident. That
      clause was TWO until this roster ran: `instanceof User && isOperator()` and then
      `isFullOperator()`, which already contains both -- and A9 SURVIVED, because the second half
      refused the principal the first half had stopped checking. Two guards that make each other
      untestable are not twice as safe, so the redundant half was deleted and the single decision
      point is now mutated once per principal it has to refuse.
  A10 the review routes go back to the operator-only gate -- the approver limb becomes dead code
      that every HTTP test agrees with, which is the failure mode the swap exists to avoid.
  A11 the delegation section is shown to a delegate -- a reviewer gets the grant form, i.e. onward
      delegation offered in the UI even though the writer refuses it.
  A12 the roster null-guard goes -- `$roster` is null for a delegate, so the reviewer's only screen
      is a fatal error. The one mutation here whose symptom is loud; it is in the roster because the
      guard is invisible on the operator's path, which is the path everything else drives.
  A13 the screen stops distinguishing a live row from a GRANTING one -- a half-made delegation reads
      as complete, and the operator concludes the feature is broken rather than unfinished.
  A14 `normalise()` runs before the allowlist check again -- an unknown authority throws instead of
      refusing. Not reachable from the shipped screen, which is exactly why it needs a test: a
      writer correct only because its one caller guards it is the `GAP-307` shape.
"""

import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

from mutate import Mutation, main  # noqa: E402

REVIEWERS = 'app/Services/Kyc/KycReviewers.php'
ACCESS = 'app/Services/Kyc/KycAccess.php'
CONTROLLER = 'app/Http/Controllers/KycVerificationController.php'
ROUTES = 'routes/web.php'
QUEUE_VIEW = 'resources/views/kyc/queue.blade.php'

TEST = 'tests/Feature/Kyc/KycReviewerDelegationTest.php'
DOORS = 'tests/Feature/Kyc/KycDoorsTest.php'
SCREENS = 'tests/Feature/Kyc/KycScreensRenderBilinguallyTest.php'

MUTATIONS = [
    Mutation(
        name='A1 the permission half stops mattering',
        path=REVIEWERS,
        old="        if (! $user->isAbleTo(self::PERMISSION)) {\n            return [];\n        }",
        new="        if (false) {\n            return [];\n        }",
        test_file=TEST,
        filter='test_the_delegation_row_alone_grants_nothing',
    ),
    Mutation(
        name='A2 the row half stops mattering',
        path=ACCESS,
        old="        return KycReviewers::isDelegate($user, $authority);",
        new="        return $user->isAbleTo(KycReviewers::PERMISSION);",
        test_file=TEST,
        filter='test_the_permission_alone_grants_nothing',
    ),
    Mutation(
        name='A3 the authority scope is ignored',
        path=REVIEWERS,
        old="        return $authority === null || in_array(KycAuthority::normalise($authority), $held, true);",
        new="        return true;",
        test_file=TEST,
        filter='test_a_delegate_may_not_reach_a_document_of_another_authority',
    ),
    Mutation(
        name='A4 the queue stops scoping to the reviewable authorities',
        path=CONTROLLER,
        old="            ->whereIn('authority', $reviewable)\n",
        new="",
        test_file=TEST,
        filter='test_the_queue_shows_only_the_authorities_the_delegation_names',
    ),
    Mutation(
        name='A5 the self-tenant refusal goes',
        path=ACCESS,
        old="    public static function permitsReviewOf(mixed $user, int $storeId, ?string $authority = null): bool\n    {",
        new="    public static function permitsReviewOf(mixed $user, int $storeId, ?string $authority = null): bool\n    {\n        return self::permitsReview($user, $authority);",
        test_file=TEST,
        filter='test_a_reviewer_may_not_decide_a_record_of_their_own_tenant',
    ),
    Mutation(
        name='A6 revocation stops ending access',
        path=REVIEWERS,
        old="            ->where('reviewer_id', (int) $user->id)\n            ->whereNull('revoked_at')\n            ->pluck('authority')",
        new="            ->where('reviewer_id', (int) $user->id)\n            ->pluck('authority')",
        test_file=TEST,
        filter='test_revoking_ends_the_access_and_keeps_the_history',
    ),
    Mutation(
        name='A7 a second delegation inserts a duplicate live row',
        path=REVIEWERS,
        old="        if ($existing !== null) {",
        new="        if (false) {",
        test_file=TEST,
        filter='test_delegating_twice_refreshes_one_row_so_revoking_once_really_ends_it',
    ),
    Mutation(
        name='A8 the operator becomes delegable',
        path=REVIEWERS,
        old="        if (\\App\\Policies\\UserPolicy::isOperator($reviewer)) {\n            return null;\n        }",
        new="        if (false) {\n            return null;\n        }",
        test_file=TEST,
        filter='test_the_platform_operator_cannot_be_delegated_to',
    ),
    Mutation(
        name='A9 the appointment gate admits any reviewer',
        path=CONTROLLER,
        old="        if (! \\App\\Support\\Iam\\OperatorDelegations::isFullOperator($user)) {",
        new="        if (! KycAccess::permitsReview($user)) {",
        test_file=TEST,
        filter='test_a_delegate_may_not_delegate_onward_with_the_route_gate_removed',
    ),
    Mutation(
        name='A9b the appointment gate admits a scoped operator',
        path=CONTROLLER,
        old="        if (! \\App\\Support\\Iam\\OperatorDelegations::isFullOperator($user)) {",
        new="        if (! ($user instanceof User && \\App\\Policies\\UserPolicy::isOperator($user))) {",
        test_file=TEST,
        filter='test_a_scoped_operator_may_review_but_may_not_appoint_a_reviewer',
    ),
    Mutation(
        name='A10 the review routes go back to the operator-only gate',
        path=ROUTES,
        old="  Route::get('platform/verification', [\\App\\Http\\Controllers\\KycVerificationController::class, 'queue'])\n      ->middleware(\\App\\Http\\Middleware\\KycReviewerOnly::class)",
        new="  Route::get('platform/verification', [\\App\\Http\\Controllers\\KycVerificationController::class, 'queue'])\n      ->middleware(\\App\\Http\\Middleware\\PlatformOperatorOnly::class)",
        test_file=DOORS,
        filter='test_the_routes_carry_the_middleware_they_are_believed_to',
    ),
    Mutation(
        name='A11 the delegation section is shown to a delegate',
        path=QUEUE_VIEW,
        old="@if ($isOperator)\n                <section class=\"ss-op-section\" id=\"kyc-reviewers\"",
        new="@if (true)\n                <section class=\"ss-op-section\" id=\"kyc-reviewers\"",
        test_file=TEST,
        filter='test_the_platform_wide_roster_and_the_delegation_section_are_the_operators_alone',
    ),
    Mutation(
        name='A12 the roster null-guard goes',
        path=CONTROLLER,
        old="        $roster = $isOperator\n            ? KycRoster::forOperator(null, is_string($authority) ? $authority : null)\n            : null;",
        new="        $roster = KycRoster::forOperator(null, is_string($authority) ? $authority : null);",
        test_file=TEST,
        filter='test_the_platform_wide_roster_and_the_delegation_section_are_the_operators_alone',
    ),
    Mutation(
        name='A13 the screen stops distinguishing a granting row from a live one',
        path=QUEUE_VIEW,
        old="                                            @elseif ($delegation->holds_permission)",
        new="                                            @elseif (true)",
        test_file=TEST,
        filter='test_the_screen_says_when_a_delegation_grants_nothing_yet',
    ),
    Mutation(
        name='A14 normalise runs before the allowlist check again',
        path=REVIEWERS,
        old="        $authority = trim($authority);\n\n        if ($authority !== self::AUTHORITY_ANY && ! KycAuthority::isKnown($authority)) {",
        new="        $authority = trim($authority) === self::AUTHORITY_ANY\n            ? self::AUTHORITY_ANY\n            : KycAuthority::normalise($authority);\n\n        if ($authority !== self::AUTHORITY_ANY && ! KycAuthority::isKnown($authority)) {",
        test_file=TEST,
        filter='test_an_unknown_kind_of_verification_delegates_nothing',
    ),
]

if __name__ == '__main__':
    main(MUTATIONS)
