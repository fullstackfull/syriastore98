<?php

namespace App\Http\Middleware;

use App\Services\Kyc\KycAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `J31`'s APPROVER LIMB — THE VERIFICATION GATE, WHICH IS NO LONGER OPERATOR-ONLY.
 * =================================================================================================
 *
 * > `J31` — decide the validity periods and **the approver set** on the merits.
 *
 * THE DECISION, IN TWO SENTENCES. The approver set is the platform operator **plus a delegated
 * reviewer**: a user who holds `Review Store Verification` AND has an unrevoked row in
 * `kyc_reviewers` that only an operator can write, scoped to one kind of verification or to all
 * three. There is NO quorum — two approvals do not make a passport more genuine, and
 * `SupportAccessQueue::approvalProgress()` already exists if the owner ever wants one — and a
 * reviewer may never decide a record belonging to their OWN tenant, which is checked at decision
 * time rather than at delegation time because the operator cannot know then which stores a person
 * will later own.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS REPLACES `PlatformOperatorOnly` ON THREE ROUTES RATHER THAN SITTING BESIDE IT.
 *
 * `PlatformOperatorOnly::handle()` admits the operator and `abort(403)`s everybody else. Middleware
 * cannot un-abort, so with it on `platform/verification` a delegated reviewer is refused **before
 * any handler runs** — which would make the approver half of `J31` dead code that every HTTP test
 * agrees with. CLAUDE.md records the mirror of this as a live defect class: *"A HANDLER-LEVEL CHECK
 * BEHIND AN `abort()`ING MIDDLEWARE IS INVISIBLE TO AN HTTP TEST."* Here the invisible thing would
 * be a FEATURE rather than a hole, and the symptom is identical — green either way.
 * `DocumentationEditorialAccessOnly` is the same swap for the same reason, and this class is
 * deliberately its shape so that the two gates cannot drift apart in how they treat a delegate.
 *
 * **NOTHING IS WIDENED BY THE SWAP, AND THAT IS CHECKED RATHER THAN ASSERTED.** The operator limb is
 * `PlatformOperatorOnly`'s own, reached through the same `UserPolicy::isOperator()` call behind the
 * same `instanceof User` clause and in the same order (`KycAccess::permitsReview()`). The only
 * principal this admits and that one did not holds the permission AND the row. The conjunction is
 * the control because **a merchant mints their own roles** — `UserController`'s role path lets a
 * merchant create a role carrying any permission name — so the permission alone is substantially
 * self-assignable, and a permission-only gate on this surface would hand every merchant on the
 * platform the right to read every other merchant's identity papers.
 *
 * **AND IT MOVES A RATCHETED FIGURE, WHICH IS WHY THE SWAP IS WRITTEN DOWN HERE.**
 * `PlatformOperatorOnly`'s docblock carries a partition of every route on that gate and
 * `PlatformOperatorOnlyPrincipalTest` asserts it in both directions. The three `platform/verification`
 * routes leaving and the two `platform/verification/reviewers` writers joining take that gate from
 * 68 to 67. Both files move in the same change, which is what that test exists to force.
 *
 * -------------------------------------------------------------------------------------------------
 * NO AUTHORITY IS PASSED HERE, AND THAT IS DELIBERATE.
 *
 * A delegation can be for one kind of verification only, so the gate takes an authority. **This
 * middleware passes none**, asking the broader question *"has this user any live delegation at
 * all"*. The per-authority narrowing happens in the handler, where the authority is known from the
 * ROW (`KycAccess::permitsReviewOf()`) or from the reviewer's own set (`reviewableAuthorities()`
 * scopes the queue). A middleware that read `?authority=` would be building the predicate out of
 * caller input, which CLAUDE.md names as the cause of four separate defects — and the queue takes
 * exactly that query string for FILTERING, so the distinction is live on this very surface.
 *
 * -------------------------------------------------------------------------------------------------
 * 403 AND NEVER 401, and the anonymous case is not ours.
 *
 * These routes already carry `auth`, which runs first and owns the anonymous case; answering 403
 * here would replace the sign-in redirect with a dead end. And repo B's `lib/network/network.dart`
 * maps any 401 to a forced logout that clears stored preferences, so 403 is the status for a
 * signed-in principal who may not pass.
 */
class KycReviewerOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = auth()->user();

        /*
         * NOT A DENIAL. See the class docblock: `auth` runs first and owns the anonymous case.
         * `PlatformOperatorOnly` and `DocumentationEditorialAccessOnly` have the identical early
         * return for the identical reason.
         */
        if (! $user) {
            return $next($request);
        }

        if (KycAccess::permitsReview($user)) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'status' => false,
                'message' => __('Permission denied.'),
            ], 403);
        }

        abort(403, __('Permission denied.'));
    }
}
