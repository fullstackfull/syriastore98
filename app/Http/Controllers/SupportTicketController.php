<?php

namespace App\Http\Controllers;

use App\Models\Conversion;
use App\Models\Store;
use App\Models\SupportConversion;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\Utility;
use App\Policies\UserPolicy;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\DataTables\SupportTicketDataTable;

class SupportTicketController extends Controller
{
    /*
     * `SUPPORT-001`. `actingTenantRoot()`, `assignableUsers()` and `assignableUserIds()` MOVED OUT
     * VERBATIM on 2026-12-06, so the team screen asks the same two questions through the same code
     * rather than through a second copy — which is the lesson `actingTenantRoot()`'s own docblock
     * records: *"a second copy of a rule is the copy nobody updates."* `actingTenantStoreIds()` and
     * `confineToTenant()` MOVED OUT THE SAME WAY LATER THAT DAY, when the support QUEUE screen
     * became a third caller of them; they are in their OWN trait rather than in that one, because
     * `ResolvesActingTenantRoot`'s header states as a decision that the team screen must not be
     * offered a store predicate, and that is still true. Both traits came with their docblocks and
     * no answer changed; only the visibility, `private` to `protected`, which a trait needs.
     */
    use \App\Http\Controllers\Concerns\ResolvesActingTenantRoot;
    use \App\Http\Controllers\Concerns\ConfinesSupportTicketsToTenant;

    public function index(SupportTicketDataTable $dataTable)
    {
        if(auth()->user() && auth()->user()->type != 'super admin')
        {
            if(auth()->user() && auth()->user()->isAbleTo('Manage Support Ticket'))
            {
                return $dataTable->render('support.index');
            }
            else
            {
                return redirect()->back()->with('error', __('Permission denied.'));
            }
        }
        else
        {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    public function edit(SupportTicket $support,$id)
    {
        if(auth()->user() && auth()->user()->isAbleTo('Replay Support Ticket'))
        {
            $storeIds = $this->actingTenantStoreIds();

            if ($storeIds === []) {
                return redirect()->back()->with('error', __('Permission denied.'));
            }

            $ticket = $this->confineToTenant(SupportTicket::query(), $storeIds)->find($id);
            if($ticket)
            {
                /*
                 * `SUPPORT-001` -- the assignment and SLA card's data.
                 *
                 * `assignmentAvailable` IS ASKED RATHER THAN ASSUMED. The migration that creates
                 * `support_ticket_assignments` is not authorised against production (CLAUDE.md §2),
                 * so on an installation where it has not run the card must be ABSENT and the rest of
                 * this screen must still work -- the `OrderShipments::available()` pattern. A view
                 * that read the table unconditionally would answer HTTP 500 on the merchant's own
                 * reply screen.
                 *
                 * `canAssign` IS A SEPARATE PERMISSION FROM THIS SCREEN'S OWN. `edit()` asks
                 * `Replay Support Ticket`; the assign door asks `Manage Support Ticket`, the desk's
                 * permission. A reply-only principal therefore SEES the owner and the deadline and
                 * is offered no control to change them, which is what the two permissions already
                 * mean elsewhere on this desk.
                 */
                $assignmentAvailable = \App\Services\SupportTicketAssignments::available();
                $canAssign = (bool) (auth()->user() && auth()->user()->isAbleTo('Manage Support Ticket'));
                $assignment = $assignmentAvailable
                    ? \App\Services\SupportTicketAssignments::forTicket((int) $ticket->id)
                    : null;

                /*
                 * THE ASSIGNEE'S NAME IS RESOLVED HERE AND NOT IN THE VIEW, and it is read
                 * INDEPENDENTLY of the dropdown's list rather than looked up inside it. The two
                 * sets differ on purpose: a staff member who has since been deleted, or one moved
                 * out of this tenant, is no longer assignable but IS still named on the row -- and
                 * the migration's header argues that this is a fact the merchant should see and
                 * re-assign, not one to hide. A view that resolved the name from `assignableUsers`
                 * would render those tickets as assigned to nobody.
                 *
                 * `withoutGlobalScopes()` because `User` carries no StoreScope at all; the row was
                 * already confined to this tenant when it was written.
                 */
                $assigneeName = null;

                if ($assignment !== null) {
                    $assignee = \App\Models\User::withoutGlobalScopes()->find($assignment->assigned_to);
                    $assigneeName = $assignee->name ?? __('Unknown');
                }

                return view('support.edit', [
                    'ticket' => $ticket,
                    'assignmentAvailable' => $assignmentAvailable,
                    'canAssign' => $canAssign && $assignmentAvailable,
                    'assignment' => $assignment,
                    'assigneeName' => $assigneeName,
                    'sla' => $assignmentAvailable
                        ? \App\Services\SupportTicketAssignments::slaStateFor((int) $ticket->id)
                        : null,
                    'assignableUsers' => $canAssign ? $this->assignableUsers() : collect(),

                    /*
                     * `SUPPORT-001` — THE ROUTING RULE'S ANSWER FOR THIS TICKET.
                     *
                     * The team that should answer it, and that team's people, so the assignee
                     * dropdown can offer the right colleagues FIRST rather than alphabetically
                     * among everyone. Null is a real answer the view renders: a desk with no teams
                     * is the shipped state and must not look like an error.
                     *
                     * THE TICKET ROW IS PASSED, NOT ITS ID. `SupportTicket` IS in
                     * `config/tenancy.php`'s `scoped_models` and really filters, so a `find()`
                     * inside the service would answer against whichever tenant happened to be
                     * resolved rather than against the table — CLAUDE.md's measured false-reading
                     * shape. This row was already confined by `actingTenantStoreIds()` above.
                     *
                     * AND THE OWNER IS THE TENANT ROOT, from the principal, never from the
                     * ticket's `store_id`: a team is keyed on the root precisely because
                     * `support_tickets.store_id` is nullable and null-store rows exist.
                     */
                    'routedTeam' => $this->routedTeamForTicket($ticket),
                    'routedTeamMembers' => $this->routedTeamMemberIds($ticket),
                    'dueWindows' => \App\Services\SupportTicketAssignments::DUE_WITHIN_HOURS,
                    'defaultDueWindow' => \App\Services\SupportTicketAssignments::DEFAULT_DUE_WITHIN_HOURS,
                ]);
            }
        }
        else
        {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    /**
     * `SUPPORT-001` — the team the routing rule sends this ticket to, or null.
     *
     * Null when the capability is not installed, when the principal has no tenant root (the
     * platform operator, who has no desk of their own — `SupportTeamController`'s header argues
     * it), or when the merchant has built no team that claims this ticket's queue and has no
     * fallback team. All four read the same on the screen: *"no team answers this yet"*, which is
     * the honest state and not an error.
     */
    private function routedTeamForTicket($ticket): ?object
    {
        if (! \App\Services\SupportTeams::available()) {
            return null;
        }

        $root = $this->actingTenantRoot();

        if ($root === null) {
            return null;
        }

        return \App\Services\SupportTeams::teamForTicket((int) $root->id, $ticket);
    }

    /**
     * The routed team's members, intersected with the assignable set, in the dropdown's own order.
     *
     * INTERSECTED RATHER THAN TRUSTED: a colleague whose account is gone, or who was moved out of
     * this tenant, is still a stored membership row and must not be offered. The team migration's
     * header states this as the reason it carries no foreign keys — the filter is on READ, so
     * nothing has to cascade when somebody leaves.
     *
     * @return list<int>
     */
    private function routedTeamMemberIds($ticket): array
    {
        $team = $this->routedTeamForTicket($ticket);

        if ($team === null) {
            return [];
        }

        $root = $this->actingTenantRoot();

        return \App\Services\SupportTeams::membersOf((int) $root->id, $team->id, $this->assignableUserIds());
    }

    /**
     * THE FOURTH DOOR, AND IT WAS LEFT OUT OF THE CONFINEMENT THE OTHER THREE GOT.
     *
     * `edit()`, `destroy()` and `ticket_status_change()` resolve the ticket through
     * `actingTenantStoreIds()` because `StoreScope` adds NO predicate on `MODE_UNRESOLVED`
     * (`null_tenant => 'open'`). This method resolved it with a bare `SupportTicket::find()` and
     * relied on the scope -- the one thing CLAUDE.md says never to rely on alone. Measured on this
     * branch as a staff member of tenant A with `Replay Support Ticket` and `current_store = null`
     * (the state `UserController` leaves an operator-created staff row in): one POST wrote a reply
     * into tenant B's support thread, which B's merchant and the shopper who raised the ticket both
     * read.
     *
     * THE TEST THAT CLAIMED TO COVER THIS PASSED ON THE OPEN DOOR.
     * `SupportTicketTenantConfinementTest::test_an_unresolved_principal_cannot_reply_on_another_tenants_ticket`
     * posted `description`; the validator below requires `reply_description`, so the request was
     * refused before the lookup and "no row was written" held either way. Both that case and
     * `SupportTicketReplyConfinementTest` now drive the field the handler actually reads, and the
     * latter carries the control that proves it.
     *
     * THE ROW'S `store_id` AND THE ATTACHMENT FOLDER NOW COME FROM THE TICKET, NOT FROM
     * `getCurrentStore()`, which answers the ACTOR's store: `null` for the unresolved staff member
     * above and the hardcoded `1` for the platform operator, who keeps a deliberate cross-store
     * reach here. `SupportConversion` is in `scoped_models` and really filters, so an operator reply
     * on tenant B's ticket was filed under store 1 -- invisible to B's merchant reading
     * `$ticket->conversions()` and attached to a ticket store 1's merchant cannot open. The folder
     * was `uploads/<actor store>/reply_tickets`, which for those two principals is
     * `uploads//reply_tickets` and `uploads/1/reply_tickets`: the merchant-side twin of P1-SEC-71's
     * "a folder no store's id is part of", which was fixed on the storefront path only. Files
     * already on the server do not move, as there.
     *
     * `D-P6-14` is untouched: this door has always required `Replay Support Ticket`.
     */
    public function conversion_store(Request $request,$ticket_id)
    {
        if(auth()->user() && auth()->user()->isAbleTo('Replay Support Ticket'))
        {
            $user =auth()->user();

            $storeIds = $this->actingTenantStoreIds();

            if ($storeIds === []) {
                return redirect()->back()->with('error', __('Permission denied.'));
            }

            $ticket = $this->confineToTenant(SupportTicket::query(), $storeIds)->find($ticket_id);
            if($ticket) {

                $validator = \Validator::make(
                    $request->all(),
                    [
                        'reply_description' => 'required',
                    ]
                );

                if($validator->fails())
                {
                    $messages = $validator->getMessageBag();
                    return redirect()->back()->with('error', $messages->first());
                }

                $post = [];
                $post['sender'] = ($user)?$user->id:$ticket->UserData->name;
                $post['ticket_id'] = $ticket->id;
                $post['description'] = $request->reply_description;
                $post['user_id'] = $user->id;
                // The ticket's store, never the actor's: see this method's docblock.
                $post['store_id'] = $ticket->store_id;

                $data = [];

                if($request->hasfile('reply_attachments'))
                {
                    $errors=[];
                    foreach($request->file('reply_attachments') as $filekey => $file)
                    {
                        $file_size = $file->getSize();
                        $result = Utility::updateStorageLimit(auth()->user()->creatorId(), $file_size);
                        if($result==1)
                        {
                            /*
                             * P1-SEC-71, MERCHANT SIDE — THE HALF THAT FIX DID NOT REACH.
                             *
                             * This was `$file->getClientOriginalName()`, passed straight to the
                             * uploader. P1-SEC-71 replaced exactly that on the STOREFRONT paths and
                             * scoped itself there: `AccountProfileController` calls `storedName()`
                             * at six upload sites and this door, the merchant's reply, kept the
                             * client's name.
                             *
                             * THE COLLISION IS INSIDE ONE STORE, AND IT WAS REPRODUCED. The sibling
                             * change that made the folder `uploads/<TICKET's store>/reply_tickets`
                             * closed the cross-TENANT case; what remained is two replies on two
                             * different shoppers' tickets, each attaching `invoice.pdf`. Measured
                             * by driving this route twice: ONE file on disk. The second write lands
                             * on the first one's path, and shopper A's reply row -- which stores
                             * the path -- then serves shopper B's document to shopper A. Both are
                             * customers of the same store, so `StoreScope` cannot help: it is a
                             * customer-to-customer disclosure within a tenant, read through the
                             * shopper's own ticket thread.
                             *
                             * `storedName()` appends the time and eight random hex digits, so the
                             * name can be neither collided with nor guessed in advance. The
                             * fallback is `attachment`, matching the six storefront sites, for a
                             * name of which nothing survives the reduction (`ملف.png`).
                             *
                             * WHY THE UPLOADER'S OWN GUARD DOES NOT COVER THIS. The uploader calls
                             * `PlatformUploadPolicy::nonReplacingName()`, but that applies only to
                             * SHOPPER requests by design -- a merchant replacing their own gallery
                             * image under its own name is the product -- and a merchant reply is a
                             * panel request. So the generated NAME is the control here, as it is on
                             * the storefront doors.
                             *
                             * FILES ALREADY ON THE SERVER DO NOT MOVE, as with P1-SEC-71.
                             */
                            $imageName = \App\Services\PlatformUploadPolicy::storedName($file, 'attachment');
                            // The ticket's store, never the actor's: see this method's docblock.
                            $dir        = 'uploads/' . $ticket->store_id . '/reply_tickets';
                            $path = Utility::keyWiseUpload_file($request,'reply_attachments',$imageName,$dir,$filekey,[]);
                            if($path['flag'] == 1){
                                $data[] = $path['url'];
                            }
                            else{
                                $errors = __($path['msg']);
                            }
                        }
                        else
                        {
                            return redirect()->back()->with('error', $result);
                        }
                    $file   = 'reply_tickets/'.$imageName;

                    }
                }

                $post['attachments'] = json_encode($data);
                $conversion = SupportConversion::create($post);
                // SupportConversion::change_status($ticket_id);

                return redirect()->back()->with('success', __('Reply added successfully') . ((isset($error_msg)) ? '<br> <span class="text-danger">' . $error_msg . '</span>' : '') .((isset($result) && $result!=1) ? '<br> <span class="text-danger">' . $result . '</span>' : ''));
            }else{
                /*
                 * A DENIAL, NOT AN HTTP 500. This was `return view('403')`, and there is no
                 * `403.blade.php` anywhere in `resources/views` or in any theme -- Laravel's own
                 * bare template lives in the `errors::` namespace, so `view('403')` raises
                 * `View [403] not found`. It was the only such call site in the repository and it
                 * went unnoticed because it used to be reached only for a non-existent ticket id.
                 *
                 * THE TENANT CONFINEMENT ABOVE MADE IT THE ORDINARY CROSS-TENANT REFUSAL, so a
                 * merchant got a server error where a denial belongs. Found by the independent
                 * review of that change; every refusal case in
                 * `SupportTicketReplyConfinementTest` was blind to it, because they assert that no
                 * conversation row was written and a 500 satisfies that perfectly.
                 *
                 * Now the same answer the three already-confined siblings give.
                 */
                return redirect()->back()->with('error', __('Ticket not found'));
            }
        }
        else
        {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    public function destroy(SupportTicket $support,$id)
    {

        if(auth()->user() && auth()->user()->isAbleTo('Delete Support Ticket'))
        {
            $storeIds = $this->actingTenantStoreIds();

            if ($storeIds === []) {
                return redirect()->back()->with('error', __('Permission denied.'));
            }

            // THE TICKET IS RESOLVED FIRST, inside the tenant, and the conversation is deleted by
            // the resolved ticket's own id. Deleting `SupportConversion where ticket_id = $id`
            // directly would destroy another tenant's replies even when the ticket row itself was
            // out of reach: `SupportConversion` is scoped too, so it had the same null-tenant hole.
            $ticket = $this->confineToTenant(SupportTicket::query(), $storeIds)->find($id);

            if (! $ticket) {
                return redirect()->back()->with('error', __('Ticket not found'));
            }

            SupportConversion::where('ticket_id', $ticket->id)->delete();
            // `SUPPORT-001` -- the assignment goes with the ticket, by the RESOLVED ticket's id for
            // the same reason the conversation does. There is no database-level cascade on purpose:
            // the migration's header gives the reason (foreign keys are off on this application's
            // SQLite connection, so a cascade would hold on MySQL and not in the suite).
            \App\Services\SupportTicketAssignments::forget((int) $ticket->id);
            SupportTicket::where('id', $ticket->id)->delete();
            return redirect()->back()->with('success', __('Ticket Delete succefully.'));
        }
        else
        {
            return redirect()->back()->with('error', __('Permission denied.'));
        }
    }

    /**
     * THE FIFTH METHOD ON THIS CONTROLLER, AND IT IS NO LONGER THE ONE THAT ASKS NOTHING.
     *
     * Three defects closed here. The third is the permission gate, and the paragraph below records
     * the decision that let it land rather than the deferral that kept it out.
     *
     *  0. `D-P6-14` IS ANSWERED, 2026-12-13, UNDER THE OWNER'S DELEGATION OF ROUTINE PRODUCT,
     *     DESIGN, ARCHITECTURE AND ENGINEERING DECISIONS -- AND THE ANSWER IS THE SIBLINGS' ONE.
     *     `index()` asks `Manage Support Ticket`, `edit()` and `conversion_store()` ask
     *     `Replay Support Ticket`, `destroy()` asks `Delete Support Ticket`, and this writer asked
     *     for nothing. It now admits a principal holding EITHER `Replay Support Ticket` -- the
     *     permission that gates the only screen the status control exists on -- OR
     *     `Manage Support Ticket`, the one that gates the list, `assign()`, the teams screen and
     *     the queue. Either, not both, because narrowing to one of them would refuse a person the
     *     product already lets act on this ticket from an adjacent control.
     *
     *     WHY THAT IS A ROUTINE CHOICE AND NOT AN OWNER ONE. The cost of the answer was MEASURED
     *     before it was taken, and it is zero: a principal holding none of the three support
     *     permissions -- INCLUDING A TENANT OWNER with no seeded role -- already gets 302 from
     *     `GET support_ticket.index` and 302 from `GET support_ticket.edit`, so they can reach
     *     neither the ticket list nor the screen the status dropdown lives on, and the only route
     *     to this writer is a hand-made POST. The gate therefore takes no working control away
     *     from anybody; it refuses exactly the principals who can open no support screen at all.
     *     No new permission name was invented: a dedicated "Change Support Ticket Status" would
     *     need seeding, a role-editor row and a decision about who holds it, and a permission no
     *     row exists for can be held by no role, which is a permanent refusal rather than a gate.
     *
     *     THE GATE WAS WRITTEN AND REMOVED ONCE BEFORE (`PHASE-06-TICKET-STATUS-DOOR.md` SS1), because
     *     `TicketStatusChangeAudienceTest` pinned today's audience as `D-P6-14`'s recorded starting
     *     fact and its failure message said: *"If a gate was added deliberately, record the
     *     decision and re-point this test at the new contract."* That is what this change does --
     *     the decision is recorded here and in the commit message, and that test now pins the new
     *     contract in both directions. The control worked exactly as designed: it stopped a gate
     *     being added by ACCIDENT, and it never forbade one being added on purpose.
     *
     *  0b. THE PLATFORM OPERATOR IS REFUSED HERE, WITH ITS OWN REASON, AND THAT CLOSES THE ONE
     *     CROSS-TENANT WRITE ON THIS CONTROLLER. `TicketStatusChangeAudienceTest` recorded the
     *     fact that made this urgent: this writer *"is the ONLY method on this controller the
     *     platform operator can reach"*, because the four siblings are bare `isAbleTo()` calls
     *     that refuse the operator by name while `actingTenantStoreIds()` hands the operator
     *     `null` -- no store predicate at all. So the one door with no gate was also the one door
     *     with no tenant confinement, and an operator who held the desk permission could set the
     *     status of ANY merchant's ticket with no consent grant and no audit record.
     *
     *     The refusal is EXPLICIT rather than left to `isAbleTo()` answering false by luck, and it
     *     carries a DIFFERENT message from the permission clause, because CLAUDE.md's rule is that
     *     a refusal assertion keys on the REASON and two refusals with one message are
     *     indistinguishable in a test. It is the same arrangement `SupportTeamController::refuse()`
     *     uses and the same decision its header states: the operator reaches a merchant's support
     *     desk through `SUPPORT-004`'s consented, time-bounded grant, at which point `auth('web')`
     *     IS the merchant -- so there is no "operator's support desk" for this door to serve, and
     *     admitting them would mean inventing one. `index()`'s own `type != 'super admin'` test is
     *     UNCHANGED by this decision: the shipped audience stays merchant-facing on every door.
     *
     *     CONSEQUENCE FOR THE TRAIT, SAID RATHER THAN SILENTLY CREATED: `actingTenantStoreIds()`'s
     *     `null` branch is now unreachable FROM THIS METHOD. It is not removed, because `edit()`,
     *     `destroy()` and the queue still call the same trait and the branch is their deliberate
     *     operator bypass.
     *
     *     AND THE ASYMMETRY WITH `conversion_store()` IS DELIBERATE, NOT AN OVERSIGHT -- it was
     *     considered and left standing. An operator who HOLDS `Replay Support Ticket` can still
     *     reply across stores on the thread door, and `SupportTicketReplyConfinementTest` asserts
     *     that as the shipped contract, filed under the TICKET's store. Two facts separate the two
     *     doors. (1) The reply door has always required a permission `Utility::addNewData()` does
     *     not grant the operator, so admitting them takes a deliberate role grant; this door
     *     required NOTHING, which is the defect being closed, and a gate that merely says
     *     "`isAbleTo()`" would leave the cross-tenant write one role grant away with no consent and
     *     no audit record. (2) A reply is additive and attributable; a status is the merchant's own
     *     workflow state, and `SUPPORT-001`'s SLA now reads `met`/`missed` off it. Widening or
     *     narrowing the REPLY door is a separate decision with its own asserted contract, and
     *     changing it here would answer it by a side effect -- the mistake this docblock's SS0
     *     records being avoided for a month. If the owner rules the other way for this door, the
     *     `UserPolicy::isOperator()` clause below is the one line to delete, and
     *     `TicketStatusChangeDoorTest::test_the_platform_operator_is_refused_with_its_own_reason()`
     *     plus the re-pointed case in `SupportTicketTenantConfinementTest` are the two to re-point.
     *
     *  1. THE TICKET CAME FROM THE REQUEST BODY. The route is
     *     `POST ticket-status-change/{id}` and this read `$request->id`, so a posted `id` beat the
     *     URL. `HelpdeskTicketOwnershipTest` already encodes the opposite rule for the Helpdesk row
     *     routes ("judged by the route parameter not by the body"); this handler did not follow it.
     *     The route parameter is now the only source. BE PRECISE ABOUT WHAT THAT BUYS: it is not an
     *     authorization change. `Request::__get` reads input first and falls back to the route
     *     parameter, so both spellings are caller-supplied and an attacker names the id they want
     *     either way; what the old form additionally allowed was naming a DIFFERENT id than the URL,
     *     which made the written row invisible in access logs and would defeat any future
     *     route-bound policy. Nor is this CLAUDE.md's dangerous body-id shape, which is a FALLBACK
     *     THAT REPLACES THE PRINCIPAL (`if (! auth('customers')->user()) { $id = $request->x; }`) --
     *     there is no such fallback here. The tenant control is `actingTenantStoreIds()` above, not
     *     this line; an earlier draft of this paragraph quoted CLAUDE.md's "the scope must never be
     *     the only tenant check" while leaving the scope as exactly that, which independent review
     *     correctly called self-contradictory.
     *
     *  2. AN UNKNOWN STATUS WAS AN HTTP 500. The cause is on
     *     `SupportTicket::ticket_status_change()`, which returned an implicit NULL for a status it
     *     did not recognise; `$responce['status']` on null raises a warning Laravel promotes to
     *     `ErrorException`. Both halves are fixed: the model returns an array on every path, and
     *     the status is validated here against `SupportTicket::STATUSES` before the writer is
     *     called at all.
     */
    public function ticket_status_change(Request $request, $id)
    {
        /*
         * AUTHORIZATION BEFORE ANYTHING THE REQUEST SAID. `Auth::guard('web')` is read explicitly
         * rather than through `auth()`, because `CustomAuth` logs a token's owner into whichever
         * guard matches its tokenable class and can leave the DEFAULT guard set to `customers`;
         * and `instanceof User` comes first because `UserPolicy::isOperator()` reads a `type`
         * attribute that a `Customer` row also has (`GAP-307`, measured at HTTP 200 on
         * `plan.disable`).
         */
        $user = Auth::guard('web')->user();

        if (! $user instanceof User || ! $this->mayChangeATicketStatus($user)) {
            return response()->json([
                'status' => 'error',
                'message' => __('Permission denied.'),
            ]);
        }

        if (UserPolicy::isOperator($user)) {
            return response()->json([
                'status' => 'error',
                'message' => __('Support tickets belong to a store. Open a merchant through support access to work theirs.'),
            ]);
        }

        if (! in_array($request->status, SupportTicket::STATUSES, true)) {
            return response()->json([
                'status' => 'error',
                'message' => __('That is not a ticket status.'),
            ]);
        }

        $storeIds = $this->actingTenantStoreIds();

        if ($storeIds === []) {
            return response()->json([
                'status' => 'error',
                'message' => __('Ticket not found'),
            ]);
        }

        if ($this->confineToTenant(SupportTicket::query(), $storeIds)->whereKey($id)->doesntExist()) {
            return response()->json([
                'status' => 'error',
                'message' => __('Ticket not found'),
            ]);
        }

        $data['ticket_id'] = $id;
        $data['ticket_status'] = $request->status;
        $responce = SupportTicket::ticket_status_change($data);
        if($responce['status'] == 'success') {
            $return['status'] = 'success';
            $return['message'] = $responce['message'];
            $return['ticket_status'] = $data['ticket_status'];
            return response()->json($return);
        } else {
            $return['status'] = 'error';
            $return['message'] = $responce['message'];
            return response()->json($return);
        }
    }

    /**
     * MAY THIS PRINCIPAL CHANGE A TICKET'S STATUS? `D-P6-14`'s answer, in one place.
     *
     * EITHER of the desk's two working permissions, never a new third name. `Replay Support Ticket`
     * gates `edit()` and `conversion_store()` -- the screen the status dropdown is rendered on and
     * the reply that usually accompanies a status change -- and `Manage Support Ticket` gates
     * `index()`, `assign()`, the teams screen and the queue. A merchant who may triage tickets from
     * the list and a colleague who may answer one on the thread are both principals the product
     * already lets act on this ticket, so refusing either here would be an inconsistency rather
     * than a control. `isAbleTo()` and NEVER `can()`: `permissions_as_gates => false`, so
     * `$user->can('Replay Support Ticket')` is always false in this application.
     *
     * The `||` is deliberate and is asserted in both directions, because an `&&` would read as
     * "stricter" while in fact refusing a reply-only colleague from the one control on their own
     * screen -- and the mutation that swaps the two operators is in this door's roster.
     */
    private function mayChangeATicketStatus(User $user): bool
    {
        return $user->isAbleTo('Replay Support Ticket')
            || $user->isAbleTo('Manage Support Ticket');
    }

    /**
     * `SUPPORT-001` — GIVE A TICKET AN OWNER AND A RESPONSE DEADLINE.
     *
     * ---------------------------------------------------------------------------------------------
     *  THE AUDIENCE IS THE DESK'S OWN, AND `D-P6-14` IS NOT ANSWERED HERE
     * ---------------------------------------------------------------------------------------------
     *
     * This door asks `Manage Support Ticket` — the permission `index()` already asks for the ticket
     * list — and adds **no operator bypass**. That is a deliberate non-decision, not an oversight of
     * CLAUDE.md's operator-first rule:
     *
     *   - `isAbleTo()` refuses the platform operator by construction (`permissions_as_gates => false`
     *     and there is no super-admin bypass), and `index()` additionally excludes them with a
     *     `type != 'super admin'` string test. So the shipped support desk is MERCHANT-FACING.
     *   - `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md` records that exclusion as *"the shipped audience
     *     and part of `D-P6-14`"* — an OPEN owner question. Writing `if ($isOperator || …)` here
     *     would answer it by a side effect, in the one direction that widens who can act inside a
     *     merchant's tenant.
     *
     * `TicketAssignmentAndSlaTest::test_the_platform_operator_is_refused_like_the_rest_of_this_desk`
     * pins today's answer as a MEASUREMENT rather than an approval. If the owner rules the other way,
     * that case is the line to change.
     *
     * ---------------------------------------------------------------------------------------------
     *  THE ASSIGNEE ARRIVES AS A USER ID IN REQUEST INPUT, WHICH IS THE WHOLE RISK
     * ---------------------------------------------------------------------------------------------
     *
     * CLAUDE.md: *"Always derive the target from the authenticated principal; never from request
     * input"* — the shape behind five handlers in S16 and twenty-six more in S19. A `users.id` is
     * exactly that input, and nothing about the column can defend it: without a predicate a merchant
     * may attach ANY tenant's staff member to their own ticket, and that person's real name then
     * renders on the screen beside the shopper's message — a cross-tenant disclosure of staff
     * identity out of a field neither tenant can see.
     *
     * So the candidate is checked against {@see assignableUserIds()}, which is built from the ACTING
     * PRINCIPAL'S OWN TENANT ROOT and never from anything the request said. `in_array(…, true)` —
     * strict, because `in_array('5abc', [5])` is true in PHP's loose mode and the id comes off a
     * query string as a string.
     *
     * ---------------------------------------------------------------------------------------------
     *  THE REST, BRIEFLY
     * ---------------------------------------------------------------------------------------------
     *
     *  - **THE TICKET COMES FROM THE ROUTE PARAMETER.** `ticket_status_change()`'s first defect was
     *    reading `$request->id` so a posted id beat the URL; this handler never reads a body id.
     *  - **TENANT CONFINEMENT IS EXPLICIT**, through `actingTenantStoreIds()`, because `StoreScope`
     *    adds no predicate for an unresolved principal (`null_tenant => 'open'`) — the hole measured
     *    on `edit()`, `destroy()`, `ticket_status_change()` and `conversion_store()` in turn.
     *  - **THE ROW'S `store_id` IS THE TICKET'S**, never `getCurrentStore()`, which answers the
     *    ACTOR's store: `null` for an unresolved staff member and the hardcoded `1` for the operator.
     *    That is the measured defect that filed an operator's reply under store 1.
     *  - **THE WINDOW IS A SAFE SET**, `SupportTicketAssignments::DUE_WITHIN_HOURS`, shared with the
     *    control that renders it so the two cannot disagree about what is valid.
     */
    public function assign(Request $request, $id)
    {
        $user = auth()->user();

        if (! $user || ! $user->isAbleTo('Manage Support Ticket')) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        if (! \App\Services\SupportTicketAssignments::available()) {
            // The capability is not installed on this instance: the migration is CLAUDE.md §2's
            // owner escalation and may not have run. Said plainly rather than answering 500.
            return redirect()->back()->with('error', __('Ticket assignment is not available on this installation.'));
        }

        $storeIds = $this->actingTenantStoreIds();

        if ($storeIds === []) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        $ticket = $this->confineToTenant(SupportTicket::query(), $storeIds)->find($id);

        if (! $ticket) {
            return redirect()->back()->with('error', __('Ticket not found'));
        }

        $assignee = $request->input('assigned_to');

        if (! is_numeric($assignee) || ! in_array((int) $assignee, $this->assignableUserIds(), true)) {
            return redirect()->back()->with('error', __('That is not a member of this team.'));
        }

        $window = $request->input('response_due_hours');

        if ($window !== null && $window !== '' && ! \App\Services\SupportTicketAssignments::isAllowedWindow($window)) {
            return redirect()->back()->with('error', __('That is not a response window this desk offers.'));
        }

        \App\Services\SupportTicketAssignments::assign(
            (int) $ticket->id,
            // The TICKET's store, never the actor's: see this method's docblock.
            $ticket->store_id === null ? null : (int) $ticket->store_id,
            (int) $assignee,
            (int) $user->id,
            ($window === null || $window === '') ? null : (int) $window
        );

        return redirect()->back()->with('success', __('Ticket assigned successfully.'));
    }
}
