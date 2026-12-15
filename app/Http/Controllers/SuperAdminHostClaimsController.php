<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Store;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\HostClaimRelease;
use Illuminate\Http\Request;

/**
 * THE OPERATOR'S HOST-CLAIM SCREEN — P1-SEC-32 (d), owner decision `D4`.
 * =================================================================================================
 *
 * `HostClaimRelease` has the specification, the audit-record mapping and the reasoning about why no
 * new table was needed. This class is the surface: list every claim, release or transfer one, and
 * show the trail of what has been released before.
 *
 * THE GATE IS IDENTITY, NOT A PERMISSION, and the reasoning is `SuperAdminIncidentsController`'s
 * verbatim because the situation is identical: a merchant creates their own roles through the
 * product, so "holds permission X" is substantially self-assignable while `users.type` is not, and
 * there is no super-admin bypass in Laratrust here, so `isAbleTo()` alone would refuse the platform
 * operator — a permission gate would be wrong in both directions at once.
 *
 * EVERY ACTION CHECKS AGAIN, even though both routes carry `PlatformOperatorOnly`, because
 * `CLAUDE.md` records how a route gate disappears: `RouteCollection::addToCollections()` keys on
 * method+domain+uri, so a later declaration of the same verb and URI REPLACES the earlier one and
 * silently drops its middleware — and `GAP-268` found a real duplicated declaration in
 * `routes/web.php`. Here that would be a stranger taking a merchant's domain away.
 *
 * `instanceof User` FIRST: `UserPolicy::isOperator()` reads `->type` off an untyped actor, and
 * `customers` has a `type` column with `'type'` in `Customer::$fillable`, so a `Customer` typed
 * `super admin` satisfies it. The class clause short-circuits. AND THE SERVICE REFUSES ON ITS OWN
 * TOO — `HostClaimRelease::release()` repeats the test rather than trusting its caller, so the
 * write path is gated even if it is ever called from somewhere this class is not.
 *
 * WHAT IS READ FROM THE REQUEST: the claim's `name` (validated against `HostClaimRelease::NAMES`),
 * the host (taken as a SELECTOR — the service looks it up and refuses a host no store holds), the
 * new holder's store id (looked up; a missing row refuses) and the reason (free text, stored and
 * escaped, never interpreted). NOT the operator, who comes from the guard: `CLAUDE.md` records
 * that a request-supplied actor on an audit trail is a forged signature.
 */
class SuperAdminHostClaimsController extends Controller
{
    public function index(Request $request)
    {
        $this->refuseAnyoneButTheOperator();

        return view('superadmin.host_claims', [
            'claims' => HostClaimRelease::claims(),
            'stores' => Store::query()->orderBy('name')->get(['id', 'name']),
            'trail' => AuditLog::query()
                ->whereIn('action', [HostClaimRelease::ACTION_RELEASED, HostClaimRelease::ACTION_TRANSFERRED])
                ->orderByDesc('id')
                ->limit(50)
                ->get(),
        ]);
    }

    public function release(Request $request)
    {
        $this->refuseAnyoneButTheOperator();

        $request->validate([
            'name' => ['required', 'string', 'in:' . implode(',', HostClaimRelease::NAMES)],
            'host' => ['required', 'string', 'max:255'],
            'reason' => ['required', 'string', 'min:4', 'max:500'],
            'to_store_id' => ['nullable', 'integer'],
            // `D4`: "operator-only AFTER VERIFYING OWNERSHIP". The platform cannot verify that for
            // them, so what it can do is require the operator to assert they did, on the record.
            'verified_ownership' => ['required', 'accepted'],
        ]);

        $toStoreId = $request->filled('to_store_id') ? (int) $request->input('to_store_id') : null;

        $result = HostClaimRelease::release(
            (string) $request->input('name'),
            (string) $request->input('host'),
            auth('web')->user(),
            (string) $request->input('reason'),
            $toStoreId
        );

        return redirect()->route('platform.host-claims.index')
            ->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    /** See this class's docblock for why the class clause comes first and why this is repeated. */
    private function refuseAnyoneButTheOperator(): void
    {
        $user = auth('web')->user();

        if (! $user instanceof User || ! UserPolicy::isOperator($user)) {
            abort(403);
        }
    }
}
