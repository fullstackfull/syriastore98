<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ConfinesSupportTicketsToTenant;
use App\Http\Controllers\Concerns\ResolvesActingTenantRoot;
use App\Models\SupportTicket;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\SupportQueue;
use App\Services\SupportTeams;
use App\Services\SupportTicketAssignments;
use App\Support\SupportDesk\SupportSubjectKinds;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * `SUPPORT-001` — THE MERCHANT'S SUPPORT QUEUE, AND THE HAND-OVER WHEN SOMEBODY LEAVES.
 * =================================================================================================
 *
 * {@see \App\Services\SupportQueue} is the reading and carries the reasoning for the grouping, the
 * memoised routing rule and what *"departed"* means. This class is the two doors.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE REFUSAL IS `SupportTeamController::refuse()`'S, CLAUSE FOR CLAUSE AND IN ITS ORDER
 * -------------------------------------------------------------------------------------------------
 *
 * 1. `instanceof User` FIRST, through `Auth::guard('web')` and never `auth()`. `UserPolicy::isOperator()`
 *    reads `$actor->type`, and `customers` HAS a `type` column with `'type'` in `Customer::$fillable`
 *    — so a `Customer` row typed `super admin` satisfies it (`GAP-307`, measured at HTTP 200 on
 *    `plan.disable`). `CustomAuth` can leave the DEFAULT guard set to `customers`, which is what
 *    makes the explicit guard load-bearing rather than stylistic.
 * 2. `isAbleTo('Manage Support Ticket')` — Laratrust, never `can()`, which is always false here.
 *    The same permission as the desk and the team screen: a merchant who may triage tickets is the
 *    merchant who decides who holds them, and a third permission name would be a third thing to
 *    grant for one job.
 * 3. A TENANT ROOT. **The platform operator is refused on purpose**, exactly as on the team screen
 *    and for the same reason, which is the one case where CLAUDE.md's operator-first rule reads like
 *    it is being broken and is not: a queue is *the work a desk owes*, a desk belongs to a tenant
 *    root, and the operator (type `super admin`) resolves no type-`admin` root — so there is no
 *    operator's queue to show. Admitting them would mean inventing one, or editing a merchant's desk
 *    through a screen with no merchant selector, which is `SUPPORT-004`'s consented, time-bounded
 *    support-access flow and not this. Through that flow `auth('web')` IS the merchant and this
 *    screen works normally.
 *
 * Each refusal says WHY in its own words, because CLAUDE.md's rule is that a refusal assertion must
 * key on the reason: a 302 from the permission and a 302 from a missing root are the same status and
 * opposite facts.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE HAND-OVER NAMES BOTH PEOPLE IN THE REQUEST AND TRUSTS NEITHER
 * -------------------------------------------------------------------------------------------------
 *
 * `from` and `to` are request input, which CLAUDE.md says can never be a tenant predicate — so
 * neither is one here. The TICKETS are selected from a query already confined by
 * `confineToTenant()`, `to` must be in `assignableUserIds()` (the same set the dropdown is built
 * from, so a candidate the screen does not offer cannot be accepted), and `from` is used only to
 * narrow that confined set further. A `from` naming another tenant's user therefore hands over
 * NOTHING rather than reaching anything: the predicate is the intersection, and the worst a hostile
 * `from` can do is select zero rows.
 */
class SupportQueueController extends Controller
{
    use ResolvesActingTenantRoot;
    use ConfinesSupportTicketsToTenant;

    /** The screen. */
    public function index(Request $request)
    {
        $refusal = $this->refuse();

        if ($refusal !== null) {
            return $refusal;
        }

        $storeIds = $this->actingTenantStoreIds();

        if ($storeIds === []) {
            return redirect()->route('dashboard')->with('error', __('Permission denied.'));
        }

        $root = $this->actingTenantRoot();
        $colleagues = $this->assignableUsers();

        /*
         * `include=solved` IS A VIEW FILTER AND CANNOT WIDEN THE ROW SET. It is read from the query
         * string, which is caller-supplied input — and the only thing it decides is whether rows the
         * tenant predicate has ALREADY admitted are hidden. Said explicitly because this codebase's
         * most expensive recurring defect is a predicate built from request input being mistaken for
         * a tenant check; a filter that can only subtract from a confined set is the safe shape.
         */
        $includeSolved = $request->query('include') === 'solved';

        $queue = SupportQueue::forQuery(
            (int) $root->id,
            $this->confineToTenant(SupportTicket::query(), $storeIds),
            $colleagues->mapWithKeys(fn ($candidate) => [(int) $candidate->id => (string) $candidate->name])->all(),
            $includeSolved
        );

        return view('support_queue.index', [
            'queue' => $queue,
            'colleagues' => $colleagues,
            'includeSolved' => $includeSolved,
            'teamsScreen' => SupportTeams::available(),
            'kindLabels' => collect(SupportSubjectKinds::ALL)
                ->mapWithKeys(fn ($kind) => [$kind => __(SupportSubjectKinds::labelKey($kind))])
                ->all(),
        ]);
    }

    /**
     * HAND EVERY TICKET ONE PERSON HOLDS TO ANOTHER.
     *
     * The deadline on each ticket is deliberately NOT moved — see
     * {@see SupportTicketAssignments::handOver()} for why reusing `assign()` here would clear a
     * breach as a side effect of reassigning it.
     */
    public function reassign(Request $request)
    {
        $refusal = $this->refuse();

        if ($refusal !== null) {
            return $refusal;
        }

        if (! SupportTicketAssignments::available()) {
            /* The migration is CLAUDE.md §2's owner escalation and may not have run here. Said
               plainly rather than answering 500 — `SupportTicketController::assign()`'s pattern. */
            return redirect()->route('support_queue.index')
                ->with('error', __('Ticket assignment is not available on this installation.'));
        }

        $storeIds = $this->actingTenantStoreIds();

        if ($storeIds === []) {
            return redirect()->route('dashboard')->with('error', __('Permission denied.'));
        }

        $from = filter_var($request->input('from'), FILTER_VALIDATE_INT);
        $to = filter_var($request->input('to'), FILTER_VALIDATE_INT);

        /*
         * `FILTER_VALIDATE_INT` AND NOT `is_numeric()`, the substitution the project skill names:
         * `is_numeric('5.9')` is true and MySQL reads `'5.9'` as row 5, and `PlanController::destroy()`
         * carried exactly that defect — `DELETE /plan/<id>.0` deleted the plan.
         */
        if ($from === false || $to === false || $from <= 0 || $to <= 0) {
            return redirect()->route('support_queue.index')->with('error', __('Choose who the tickets are moving from and to.'));
        }

        if ($from === $to) {
            return redirect()->route('support_queue.index')->with('error', __('Those are the same person.'));
        }

        if (! in_array($to, $this->assignableUserIds(), true)) {
            return redirect()->route('support_queue.index')->with('error', __('That is not a member of this team.'));
        }

        $actor = Auth::guard('web')->user();

        /*
         * THE TICKETS COME FROM THE CONFINED QUERY, and `from` only narrows it. A hostile `from`
         * naming another tenant's user intersects to nothing.
         */
        $tickets = $this->confineToTenant(SupportTicket::query(), $storeIds)->pluck('id');

        $moved = 0;

        foreach ($tickets as $ticketId) {
            $assignment = SupportTicketAssignments::forTicket((int) $ticketId);

            if ($assignment === null || (int) $assignment->assigned_to !== $from) {
                continue;
            }

            if (SupportTicketAssignments::handOver((int) $ticketId, $to, $actor === null ? null : (int) $actor->id)) {
                $moved++;
            }
        }

        if ($moved === 0) {
            return redirect()->route('support_queue.index')->with('error', __('That person holds no tickets on this desk.'));
        }

        $newOwner = User::withoutGlobalScopes()->find($to);

        return redirect()->route('support_queue.index')->with('success', trans_choice(
            '{1} One ticket now belongs to :name. Its response deadline is unchanged.|[2,*] :count tickets now belong to :name. Their response deadlines are unchanged.',
            $moved,
            ['count' => $moved, 'name' => $newOwner->name ?? __('Unknown')]
        ));
    }

    /* ---------------------------------------------------------------------------------------- */

    /** The one refusal both handlers run first, or null to proceed. See this class's header. */
    private function refuse()
    {
        $user = Auth::guard('web')->user();

        if (! $user instanceof User || ! $user->isAbleTo('Manage Support Ticket')) {
            return redirect()->route('dashboard')->with('error', __('Permission denied.'));
        }

        if ($this->actingTenantRoot() === null) {
            return redirect()->route('support_ticket.index')->with('error', UserPolicy::isOperator($user)
                ? __('A support queue belongs to a store. Open a merchant through support access to see theirs.')
                : __('This account is not part of a store that can own a support queue.'));
        }

        return null;
    }
}
