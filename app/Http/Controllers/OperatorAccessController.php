<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Iam\OperatorAreaAccess;
use App\Support\Iam\OperatorAreas;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * `IAM-001` — THE OPERATOR'S OWN SCREEN FOR SCOPING SUPER ADMIN STAFF.
 * =================================================================================================
 *
 * «صلاحيات دقيقة لموظفي Super Admin.» — *Fine-grained permissions for Super Admin staff.* One
 * screen that lists every operator account, says which areas each may reach, and lets an
 * UNRESTRICTED operator scope or unscope another one.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE GATE IS BELT AND BRACES, DELIBERATELY, AND THE TWO HALVES ARE NOT INTERCHANGEABLE
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md: *"A HANDLER-LEVEL CHECK BEHIND AN `abort()`ING MIDDLEWARE IS INVISIBLE TO AN HTTP
 * TEST"* — `PlanController::planDisable` admitted a `Customer` typed `super admin` behind a gate
 * whose HTTP tests were green, because the middleware answered and the handler was never reached.
 * That is an argument for calling the handler DIRECTLY in tests, not for dropping one of the two
 * checks, and the two here answer different questions:
 *
 *   - `PlatformOperatorOnly` on the route answers *"is this the platform operator, and may they
 *     reach the `operator-access` area"* — and because `operator-access` is un-grantable, that
 *     second half already refuses every RESTRICTED operator.
 *   - `OperatorAreaAccess::isUnrestrictedOperator()` in each handler below answers the same
 *     question again from the principal, so the refusal survives a route whose middleware is
 *     dropped, replaced, or shadowed by a later duplicate declaration (CLAUDE.md: later
 *     declarations replace earlier ones for the same method+URI and silently drop the earlier
 *     middleware).
 *
 * `OperatorAccessDoorsTest` drives BOTH: the handler directly with a restricted operator, and the
 * route with the middleware in place.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE REFUSAL NAMES ITS REASON
 * -------------------------------------------------------------------------------------------------
 *
 * Every refusal here flashes the reason the predicate returned, because a 302 from a missing row
 * and a 302 from a gate are the same status and opposite facts. The three reasons are distinct
 * sentences in both languages, so a test can tell "you are not an unrestricted operator" from "you
 * cannot scope yourself" from "that account is not an operator" without reading a status code.
 */
class OperatorAccessController extends Controller
{
    /** Every operator account, with the areas each may reach. */
    public function index(Request $request)
    {
        $actor = Auth::guard('web')->user();

        if (! OperatorAreaAccess::isUnrestrictedOperator($actor)) {
            abort(403);
        }

        /*
         * THE OPERATOR POPULATION, AND `type` IS THE ONLY WAY TO ASK.
         *
         * `users.type` is a string column and operator status is a string comparison on it, so
         * `where('type', UserPolicy::PLATFORM_ADMIN)` is the population — there is no role, flag or
         * pivot to read. Rows are then filtered through `UserPolicy::isOperator()` as well, which
         * is deliberately stricter than the SQL: MySQL's PAD SPACE makes `'super admin '` equal to
         * the literal in a comparison and the helper's `rtrim` matches that, while a LEADING space
         * is an operator to neither. Listing a row the gates refuse would invite somebody to scope
         * an account that cannot sign in to the surface anyway.
         */
        $operators = User::query()
            ->where('type', UserPolicy::PLATFORM_ADMIN)
            ->orderBy('id')
            ->get()
            ->filter(static fn (User $candidate): bool => UserPolicy::isOperator($candidate))
            ->values();

        $restrictions = [];

        foreach ($operators as $operator) {
            $restrictions[(int) $operator->getKey()] = OperatorAreaAccess::restrictionFor($operator);
        }

        return view('iam.operator-access', [
            'actorId' => (int) $actor->getKey(),
            'operators' => $operators,
            'restrictions' => $restrictions,
            'grantable' => OperatorAreas::grantable(),
            'selfGoverning' => OperatorAreas::SELF_GOVERNING,
            'residualPrefixes' => OperatorAreas::RESIDUAL_PREFIXES,
        ]);
    }

    /** Scope one operator account to a set of areas. */
    public function restrict(Request $request, string $user)
    {
        $actor = Auth::guard('web')->user();

        if (! OperatorAreaAccess::isUnrestrictedOperator($actor)) {
            abort(403);
        }

        $subject = $this->operatorOr404($user);

        $refusal = OperatorAreaAccess::restrict($actor, $subject, $request->input('areas', []));

        if ($refusal !== null) {
            return redirect()->route('platform.operator-access.index')
                ->with('error', $this->refusalMessage($refusal));
        }

        return redirect()->route('platform.operator-access.index')
            ->with('success', __('This account is now limited to the areas you chose.'));
    }

    /** Make one operator account a full operator again. */
    public function lift(Request $request, string $user)
    {
        $actor = Auth::guard('web')->user();

        if (! OperatorAreaAccess::isUnrestrictedOperator($actor)) {
            abort(403);
        }

        $subject = $this->operatorOr404($user);

        $refusal = OperatorAreaAccess::lift($actor, $subject);

        if ($refusal !== null) {
            return redirect()->route('platform.operator-access.index')
                ->with('error', $this->refusalMessage($refusal));
        }

        return redirect()->route('platform.operator-access.index')
            ->with('success', __('This account can reach the whole platform again.'));
    }

    /**
     * The subject, by id, or 404.
     *
     * A ROUTE PARAMETER AND NOT A FORM FIELD, and read as an integer rather than bound: the point
     * is that the id names WHOSE restriction is being written, and the write refusals above are
     * what authorise it. 404 for a row that is not there keeps "no such account" distinguishable
     * from the three refusals, which flash instead.
     */
    private function operatorOr404(string $user): User
    {
        $id = (int) $user;

        $subject = $id > 0 ? User::query()->where('id', $id)->first() : null;

        if (! $subject instanceof User) {
            abort(404);
        }

        return $subject;
    }

    private function refusalMessage(string $reason): string
    {
        return match ($reason) {
            OperatorAreaAccess::REASON_SELF => __('You cannot limit your own access.'),
            OperatorAreaAccess::REASON_NOT_AN_OPERATOR => __('That account is not a platform operator.'),
            default => __('Only an operator with full access can change what other operators may reach.'),
        };
    }
}
