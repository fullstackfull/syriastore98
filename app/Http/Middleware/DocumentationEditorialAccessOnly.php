<?php

namespace App\Http\Middleware;

use App\Support\Docs\DocumentationEditorialAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `P03-D-04` / OWNER RULING `I10` + `I19` — THE EDITORIAL GATE, WHICH IS NO LONGER OPERATOR-ONLY.
 * =================================================================================================
 *
 * > `I10` / `I19` — Implement the documentation editorial workflow, role-based reviewer permissions,
 * > **delegation** and version history.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS REPLACES `PlatformOperatorOnly` ON TWO ROUTES RATHER THAN SITTING BESIDE IT.
 *
 * `PlatformOperatorOnly::handle()` admits the platform operator and `abort(403)`s everybody else.
 * Middleware cannot un-abort, so with it on `platform/documentation` a delegated reviewer is refused
 * **before any handler runs** — which would make the delegation half of the ruling dead code that
 * every HTTP test agrees with. CLAUDE.md records the mirror of this as a live defect class: *"A
 * HANDLER-LEVEL CHECK BEHIND AN `abort()`ING MIDDLEWARE IS INVISIBLE TO AN HTTP TEST."* Here the
 * invisible thing would have been a FEATURE rather than a hole, and the symptom is the same: green
 * tests either way.
 *
 * **NOTHING IS WIDENED BY THE SWAP, AND THAT IS CHECKED RATHER THAN ASSERTED.** The operator limb
 * below is `PlatformOperatorOnly`'s own, reached through the same `UserPolicy::isOperator()` call
 * behind the same `instanceof User` clause and in the same order. The only principal this admits and
 * that one did not is a user who holds `Review Documentation` **and** has an unrevoked row in
 * `documentation_reviewers` — a row only the operator can write, through a screen only the operator
 * can reach. `DocumentationEditorialAccess`' docblock carries the full argument for why the
 * conjunction is the control; the short form is that a merchant mints their own roles, so the
 * permission alone is substantially self-assignable and would otherwise hand every merchant on the
 * platform the right to read the platform's unreleased content.
 *
 * **AND IT MOVES A RATCHETED FIGURE, WHICH IS WHY THE SWAP IS WRITTEN DOWN HERE.**
 * `PlatformOperatorOnly`'s docblock carries a partition of every route on that gate and
 * `PlatformOperatorOnlyPrincipalTest` asserts it in both directions — *"a group that grows fails,
 * and a group that shrinks fails too"*. These two routes leaving take the `platform/` group from 34
 * to 32 and the total from 62 to 60. Both files are updated in the same change, which is what that
 * test exists to force.
 *
 * -------------------------------------------------------------------------------------------------
 * THE LOCALE IS NOT READ FROM THE REQUEST HERE, AND THE REASON IS WORTH STATING.
 *
 * A delegation can be for the Arabic only — §3.1's *"Arabic reviewer: a native Arabic reader"* — so
 * the gate takes a locale. **This middleware passes none**, which asks the broader question *"has
 * this user any live delegation at all"*, and that is deliberate: the SCREEN lists every article in
 * both languages and an Arabic reviewer must be able to open it. The per-article narrowing happens
 * in the handler, where the article's own locale is known from the library rather than from a query
 * string. A middleware that read `?lang=` would be building the predicate out of caller input, which
 * CLAUDE.md names as the cause of four separate defects.
 *
 * -------------------------------------------------------------------------------------------------
 * 403 AND NEVER 401, and the anonymous case is not ours.
 *
 * These routes already carry `auth`, which runs first and owns the anonymous case; answering 403
 * here would replace the sign-in redirect with a dead end. And repo B's `lib/network/network.dart`
 * maps any 401 to a forced logout that clears stored preferences, so 403 is the status for a
 * signed-in principal who may not pass — `PlatformOperatorOnly` records the same pair of reasons.
 */
class DocumentationEditorialAccessOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = auth()->user();

        /*
         * NOT A DENIAL. See the class docblock: `auth` runs first and owns the anonymous case.
         * `PlatformOperatorOnly` has the identical early return for the identical reason.
         */
        if (! $user) {
            return $next($request);
        }

        if (DocumentationEditorialAccess::allows($user)) {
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
