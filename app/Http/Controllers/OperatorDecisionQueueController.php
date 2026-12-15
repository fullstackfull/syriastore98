<?php

namespace App\Http\Controllers;

use App\Policies\UserPolicy;
use App\Models\User;
use App\Support\Operator\OperatorDecisionQueue;
use Illuminate\Http\Request;

/**
 * ADM-001 / `J35` — THE OPERATOR'S DECISION QUEUE. ONE GET, AND DELIBERATELY NOTHING ELSE.
 * =================================================================================================
 *
 * The ruling is in `docs/development/phase-6/PHASE-06-J35-OPERATOR-DECISION-QUEUE.md` and the
 * sources, the two exclusions and the read-and-route constraint are in
 * `App\Support\Operator\OperatorDecisionQueue`'s class docblock.
 *
 * WHY THERE IS NO SECOND METHOD HERE. Every item routes to the screen that already owns its
 * decision, each of which carries its own gate, validation, recorded actor / timestamp / reason and
 * bilingual refusal. A decide door on this controller would be a second way to perform the
 * underlying action: the validation would be duplicated and could drift, and an approval recorded
 * by the wrong executor is worse than an approval that took one more click.
 * `OperatorDecisionQueueTest` asserts that no state-changing route exists under this path, so the
 * constraint cannot be relaxed quietly.
 *
 * AND THEREFORE NO STORE-SELECTION REFUSAL IS OWED HERE, which is a statement about this handler
 * and not a general exemption. `OperatorStoreSelection::unchosen()` guards an operator door that
 * WRITES against a store resolved from `getCurrentStore()` — which answers a hard-coded `1` for an
 * operator who has chosen nothing, and store 1 is a real merchant's shop. This handler writes
 * nothing and resolves no current store: every store it names comes from the row being decided
 * (`kyc_verifications.store_id`, `support_access_grants.store_id`), never from the operator's
 * session. The doors that DO write are the existing ones, which carry their own controls.
 *
 * THE GATE IS DOUBLED ON PURPOSE AND THAT IS NOT BELT-AND-BRACES. `PlatformOperatorOnly` on the
 * route `abort(403)`s before the handler runs, so a handler-level check is INVISIBLE to an HTTP
 * test — CLAUDE.md records `PlanController::planDisable` admitting a `Customer` typed
 * `super admin` behind a gate whose HTTP tests were green (`GAP-307`). The test calls this handler
 * directly for exactly that reason, and `instanceof User` comes FIRST because `'type'` is in
 * `Customer::$fillable`, so a shopper can carry the string `super admin`.
 */
class OperatorDecisionQueueController extends Controller
{
    public function index(Request $request)
    {
        if ($refusal = $this->refuseNonOperator()) {
            return $refusal;
        }

        $items = OperatorDecisionQueue::items();

        return view('superadmin.decisions', [
            'items' => $items,
            'counts' => OperatorDecisionQueue::counts(),
            'total' => count($items),
        ]);
    }

    /** A response to refuse with, or null to proceed. `abort(403)`, never a redirect. */
    private function refuseNonOperator(): mixed
    {
        $user = auth()->user();

        if ($user instanceof User && UserPolicy::isOperator($user)) {
            return null;
        }

        if (request()->expectsJson()) {
            return response()->json([
                'status' => false,
                'message' => __('Permission denied.'),
            ], 403);
        }

        /* A REDIRECT WOULD ANSWER HTTP 200 ON THE DASHBOARD, which a status-code assertion
           photographs as the screen. The whole `platform/*` family aborts for this reason. */
        abort(403, __('Permission denied.'));
    }
}
