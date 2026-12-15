<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesActingTenantRoot;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\SupportTeams;
use App\Support\SupportDesk\SupportSubjectKinds;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

/**
 * `SUPPORT-001` — THE MERCHANT'S SUPPORT TEAMS SCREEN.
 * =================================================================================================
 *
 * A grouping with a name, a membership and a routing rule — the third of `SUPPORT-001`'s gap (a),
 * after the assignee and SLA halves landed on 2026-12-05. {@see \App\Services\SupportTeams} is the
 * behaviour and the only writer; {@see \App\Support\SupportDesk\SupportSubjectKinds} is the
 * vocabulary decision and its reasoning.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE PLATFORM OPERATOR IS REFUSED HERE, ON PURPOSE, AND THAT IS NOT THE MISTAKE IT LOOKS LIKE
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md's rule is that an authorization check must test the operator FIRST, because
 * `isAbleTo()` alone refuses them — there is no super-admin bypass, and `FinancePermission` reversed
 * the ordering once and produced a lockout. **This screen deliberately does not do that**, and the
 * reason is that the operator has nothing to be admitted TO:
 *
 * A support team is keyed on the tenant ROOT (`users.id` of a type-`admin` merchant), because
 * `support_tickets.store_id` is nullable and null-store rows demonstrably exist — the team
 * migration's header carries the full argument. The platform operator is type `super admin`, so
 * `creatorId()` returns their own id and {@see actingTenantRoot()} finds no type-`admin` root:
 * **there is no "operator's support desk" for this screen to show.** Admitting them would mean
 * inventing one, or letting them edit a merchant's desk through a screen with no merchant selector
 * — which is `SUPPORT-004`'s consented, time-bounded support-access flow, not this.
 *
 * So {@see refuse()} answers for the operator the same way it answers for anyone else without a
 * root, and `SupportTeamRoutingTest` asserts it as a POSITIVE property rather than leaving it to
 * look like an oversight. The operator reaches a merchant's teams by impersonating with a recorded
 * `SupportAccessGrant`, at which point `auth('web')` IS the merchant and this screen works
 * normally — and the audit row carries the operator's id through
 * `AuditLog::IMPERSONATED_BY`.
 *
 * -------------------------------------------------------------------------------------------------
 *  EVERY HANDLER TAKES ITS TARGET AS A METHOD ARGUMENT AND RE-RESOLVES IT UNDER THE OWNER
 * -------------------------------------------------------------------------------------------------
 *
 * `$team` is the route parameter, not a body key — the skill's §4 rule, after
 * `RequiresTwoPersonApproval` recorded a door that read `input('id')` where the handler took its
 * identifier as an argument and pointed the record at a plan no URL named. And every service call
 * passes `$ownerId` as its first argument, so the tenant predicate is part of the lookup rather
 * than a check performed after one: a team id belonging to another merchant resolves NOTHING here,
 * which is the only shape that cannot be got wrong by a later edit.
 */
class SupportTeamController extends Controller
{
    use ResolvesActingTenantRoot;

    /** The screen. */
    public function index(Request $request)
    {
        $refusal = $this->refuse();

        if ($refusal !== null) {
            return $refusal;
        }

        $root = $this->actingTenantRoot();
        $ownerId = (int) $root->id;

        $colleagues = $this->assignableUsers();

        return view('support_team.index', [
            'teams' => SupportTeams::forOwner($ownerId),
            'colleagues' => $colleagues,
            'kinds' => SupportSubjectKinds::ROUTABLE,
            'claimed' => SupportTeams::claimedKinds($ownerId),
            'maxTeams' => SupportTeams::MAX_TEAMS,
            'nameMax' => SupportTeams::NAME_MAX,
        ]);
    }

    /** Create a team. */
    public function store(Request $request)
    {
        $refusal = $this->refuse();

        if ($refusal !== null) {
            return $refusal;
        }

        $request->validate([
            'name' => 'required|string|max:'.SupportTeams::NAME_MAX,
        ]);

        $actor = Auth::guard('web')->user();

        try {
            SupportTeams::create(
                (int) $this->actingTenantRoot()->id,
                (string) $request->input('name'),
                (int) $actor->id
            );
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('error', $this->refusalText($e));
        }

        return redirect()->route('support_team.index')->with('success', __('The support team was created.'));
    }

    /** Rename a team. */
    public function update(Request $request, string $team)
    {
        $refusal = $this->refuse();

        if ($refusal !== null) {
            return $refusal;
        }

        $request->validate([
            'name' => 'required|string|max:'.SupportTeams::NAME_MAX,
        ]);

        $id = $this->teamId($team);

        if ($id === null) {
            return redirect()->back()->with('error', __('That support team does not belong to this store.'));
        }

        $actor = Auth::guard('web')->user();

        try {
            SupportTeams::rename(
                (int) $this->actingTenantRoot()->id,
                $id,
                (string) $request->input('name'),
                (int) $actor->id
            );
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('error', $this->refusalText($e));
        }

        return redirect()->route('support_team.index')->with('success', __('The support team was renamed.'));
    }

    /** Delete a team, its membership and its routes. */
    public function destroy(Request $request, string $team)
    {
        $refusal = $this->refuse();

        if ($refusal !== null) {
            return $refusal;
        }

        $id = $this->teamId($team);

        if ($id === null) {
            return redirect()->back()->with('error', __('That support team does not belong to this store.'));
        }

        $actor = Auth::guard('web')->user();

        try {
            SupportTeams::delete((int) $this->actingTenantRoot()->id, $id, (int) $actor->id);
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('error', $this->refusalText($e));
        }

        return redirect()->route('support_team.index')->with('success', __('The support team was deleted.'));
    }

    /**
     * Replace a team's membership.
     *
     * The admissible set is {@see assignableUserIds()} — the SAME query the ticket screen's
     * assignee dropdown is built from, so a colleague this screen offers cannot be one the ticket
     * door refuses, and the direction that matters: a colleague this screen does not offer cannot
     * be written.
     */
    public function members(Request $request, string $team)
    {
        $refusal = $this->refuse();

        if ($refusal !== null) {
            return $refusal;
        }

        $id = $this->teamId($team);

        if ($id === null) {
            return redirect()->back()->with('error', __('That support team does not belong to this store.'));
        }

        $actor = Auth::guard('web')->user();

        try {
            SupportTeams::setMembers(
                (int) $this->actingTenantRoot()->id,
                $id,
                (array) $request->input('members', []),
                $this->assignableUserIds(),
                (int) $actor->id
            );
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('error', $this->refusalText($e));
        }

        return redirect()->route('support_team.index')->with('success', __('The team members were updated.'));
    }

    /** Claim which queues a team answers. Claiming one another team holds MOVES it — see the service. */
    public function routes(Request $request, string $team)
    {
        $refusal = $this->refuse();

        if ($refusal !== null) {
            return $refusal;
        }

        $id = $this->teamId($team);

        if ($id === null) {
            return redirect()->back()->with('error', __('That support team does not belong to this store.'));
        }

        $actor = Auth::guard('web')->user();

        try {
            SupportTeams::setRoutes(
                (int) $this->actingTenantRoot()->id,
                $id,
                (array) $request->input('kinds', []),
                (int) $actor->id
            );
        } catch (InvalidArgumentException $e) {
            return redirect()->back()->with('error', $this->refusalText($e));
        }

        return redirect()->route('support_team.index')->with('success', __('The queues this team answers were updated.'));
    }

    /* ---------------------------------------------------------------------------------------- */

    /**
     * The one refusal every handler runs first, or null to proceed.
     *
     * THREE CLAUSES, IN THIS ORDER, AND THE ORDER IS THE CONTROL.
     *
     * 1. `instanceof User` FIRST. `UserPolicy::isOperator()` takes an untyped `$actor` and reads
     *    `$actor->type`, and `customers` HAS a `type` column with `'type'` in `Customer::$fillable`
     *    — so a `Customer` row typed `super admin` satisfies it. That is `GAP-307`, measured at
     *    HTTP 200 on `plan.disable`. `Auth::guard('web')` is read explicitly rather than through
     *    `auth()`, because `CustomAuth` can leave the DEFAULT guard set to `customers`.
     * 2. THE PERMISSION, `isAbleTo()` — Laratrust, never `can()`, which is always false here
     *    (`permissions_as_gates => false`). The same name the ticket desk uses, because a merchant
     *    who may triage tickets is the merchant who decides who triages them; a second permission
     *    name would be a second thing to grant for one job.
     * 3. A TENANT ROOT. The operator has none and is refused here on purpose — see this class's
     *    header. Said with its own message, so the two refusals are distinguishable in a test:
     *    CLAUDE.md's rule that a refusal assertion must key on the REASON, since a 302 from a
     *    permission and a 302 from a missing root are the same status and opposite facts.
     */
    private function refuse()
    {
        $user = Auth::guard('web')->user();

        if (! $user instanceof User || ! $user->isAbleTo('Manage Support Ticket')) {
            return redirect()->route('dashboard')->with('error', __('Permission denied.'));
        }

        if (! SupportTeams::available()) {
            /* The migration is CLAUDE.md §2's owner escalation and may not have run here. Said
               plainly rather than answering 500 — `SupportTicketController::assign()`'s pattern. */
            return redirect()->route('support_ticket.index')
                ->with('error', __('Support teams are not available on this installation.'));
        }

        if ($this->actingTenantRoot() === null) {
            return redirect()->route('support_ticket.index')->with('error', UserPolicy::isOperator($user)
                ? __('Support teams belong to a store. Open a merchant through support access to manage theirs.')
                : __('This account is not part of a store that can own support teams.'));
        }

        return null;
    }

    /**
     * A service refusal, translated.
     *
     * `count` AND `max` ARE PASSED ON EVERY REFUSAL, and that is deliberate rather than lazy. Two
     * of the service's messages carry a number — the team ceiling and the name length — and both
     * are written with a placeholder rather than concatenated, because `__()` on a concatenated
     * sentence is a lookup no catalogue can ever hold and the Arabic merchant reads the English.
     * Laravel ignores a replacement the line does not use, so one call site serves all of them and
     * a new numbered refusal needs no edit here.
     */
    private function refusalText(InvalidArgumentException $e): string
    {
        return __($e->getMessage(), [
            'count' => SupportTeams::MAX_TEAMS,
            'max' => SupportTeams::NAME_MAX,
        ]);
    }

    /**
     * The route parameter as one of THIS merchant's team ids, or null.
     *
     * `FILTER_VALIDATE_INT` and not `is_numeric()`: the skill names the exact substitution, because
     * `is_numeric('5.9')` is true and MySQL reads `'5.9'` as row 5. The `owner_id` predicate is
     * inside {@see SupportTeams::find()}, so a team belonging to another merchant resolves null
     * here rather than being found and then checked.
     */
    private function teamId(string $segment): ?int
    {
        $id = filter_var($segment, FILTER_VALIDATE_INT);

        if ($id === false || $id <= 0) {
            return null;
        }

        $root = $this->actingTenantRoot();

        return SupportTeams::find((int) $root->id, (int) $id) === null ? null : (int) $id;
    }
}
