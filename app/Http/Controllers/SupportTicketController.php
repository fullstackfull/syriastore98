<?php

namespace App\Http\Controllers;

use App\Models\Conversion;
use App\Models\Store;
use App\Models\SupportConversion;
use App\Models\SupportTicket;
use App\Models\Utility;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\DataTables\SupportTicketDataTable;

class SupportTicketController extends Controller
{
    /**
     * THE STORE IDS THIS PRINCIPAL MAY ACT WITHIN -- `null` for the operator's deliberate bypass,
     * and an EMPTY ARRAY meaning REFUSE.
     *
     * WHY THIS EXISTS, AND IT CORRECTS A CLAIM OF MINE. Both this controller and
     * `TicketStatusChangeAudienceTest` stated that these doors are tenant-safe because
     * `SupportTicket` is in `config/tenancy.php`'s `scoped_models` and registers `StoreScope`. That
     * holds only FOR A PRINCIPAL THAT RESOLVES A TENANT. Independent review challenged it and
     * execution settled it against me: `StoreScope` adds NO predicate on two paths --
     * `MODE_SUPER_ADMIN` (deliberate) and `MODE_UNRESOLVED`, which falls to
     * `applyNullTenantPolicy()` and `null_tenant => 'open'`, which adds nothing. That second one is
     * precisely CLAUDE.md's standing warning: never let the scope be the only tenant check.
     *
     * A `web` principal resolves no tenant when `getCurrentStore()` answers null -- an empty
     * `current_store` AND no store of their own. `UserController` copies the creator's
     * `current_store` onto a new sub-user and the operator's own column is normally empty, so an
     * operator-created staff row starts in exactly that state. Measured before this fix, as a staff
     * member of tenant A against tenant B: the status writer answered `{"status":"success"}` and
     * changed B's row, `edit()` returned 200 with B's ticket TITLE and BODY in the page, and
     * `destroy()` removed B's row.
     *
     * THE TENANT IS DERIVED FROM THE PRINCIPAL'S ROOT, NOT FROM `current_store`, which is what makes
     * this a confinement rather than a lockout: a staff member with an empty column whose tenant
     * does own stores still works normally. `creatorId()` is the user's own id for `admin` and
     * `created_by` for everyone else, and the root must be a type-`admin` merchant -- the P1-SEC-67b
     * rule, because every merchant has `created_by = 1` and a merchant who demotes their own `type`
     * would otherwise resolve the OPERATOR as their root and inherit the operator's stores.
     *
     * IT IS DELIBERATELY NOT `->where('store_id', getCurrentStore())`. That helper returns the
     * hardcoded `1` for the operator, so it would silently confine the platform operator to store 1
     * -- the exact failure `StoreScope`'s operator bypass was written to avoid.
     *
     * `D-P6-14`, whether the status writer should have a permission gate at all, is UNCHANGED and
     * still the owner's. This closes a tenancy hole and decides no audience.
     *
     * @return array<int, int>|null
     */
    private function actingTenantStoreIds(): ?array
    {
        $user = auth('web')->user();

        /*
         * UNREACHABLE BY CONSTRUCTION ON THESE ROUTES, AND NO TEST COVERS IT -- said here because a
         * mutation flipping this to `return null` (fail open) SURVIVED, and the honest reading of
         * that is "dead defensive code", not "tested". Every route on this controller carries `auth`
         * (`routes/web.php` group), so an anonymous request never arrives, and `CustomAuth` logs a
         * `Customer` into the `customers` guard rather than `web`. The branch is kept because it
         * costs nothing and because `auth('web')->user()` is typed `?Authenticatable`, not `?User`.
         */
        if (! $user instanceof \App\Models\User) {
            return [];
        }

        if (\App\Policies\UserPolicy::isOperator($user)) {
            return null;
        }

        $root = $this->actingTenantRoot();

        if ($root === null) {
            return [];
        }

        return Store::withoutGlobalScopes()
            ->where('created_by', $root->id)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * THE TYPE-`admin` MERCHANT AT THE ROOT OF THE ACTING PRINCIPAL'S TENANT, or null.
     *
     * EXTRACTED FROM {@see actingTenantStoreIds()} WITHOUT CHANGING ONE OF ITS ANSWERS, and the
     * reason to extract rather than restate is this repository's most-repeated lesson: a second copy
     * of a rule is the copy nobody updates. `SUPPORT-001`'s assignment door needs the ROOT itself
     * (to ask which users belong to this tenant) where the three older doors need its STORES, and
     * the P1-SEC-67b condition below is the load-bearing half for both.
     *
     * WHY THE ROOT MUST BE TYPE `admin`. Every merchant has `created_by = 1`, and a merchant can
     * demote their own `type` through the product -- which drops `creatorId()` to 1 and used to make
     * `sameTenant()` true against EVERY merchant (`docs/security/P0-USER-DELETION-CASCADE.md` §7).
     * So `created_by = 1` is not a tenant, and a root that is not a type-`admin` row resolves
     * nothing rather than resolving the operator.
     *
     * THE OPERATOR BRANCH STAYS IN THE CALLER, deliberately: `actingTenantStoreIds()` answers `null`
     * for the operator BEFORE asking for a root, because `null` there means "add no predicate" and
     * the operator has no tenant root to find. Moving that branch in here would make this method
     * answer a question it is not asked.
     */
    private function actingTenantRoot(): ?\App\Models\User
    {
        $user = auth('web')->user();

        if (! $user instanceof \App\Models\User) {
            return null;
        }

        $root = $user->creatorId();

        if (empty($root)) {
            return null;
        }

        $rootUser = \App\Models\User::withoutGlobalScopes()->find($root);

        if (! $rootUser || strtolower(trim((string) $rootUser->type)) !== 'admin') {
            return null;
        }

        return $rootUser;
    }

    /** Narrow a ticket query to the acting principal's tenant. Callers refuse on an empty set. */
    private function confineToTenant($query, ?array $storeIds)
    {
        return $storeIds === null ? $query : $query->whereIn('store_id', $storeIds);
    }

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
     * THE FIFTH METHOD ON THIS CONTROLLER, AND THE ONLY ONE THAT ASKED NOTHING.
     *
     * Two defects closed here. A THIRD -- the missing permission gate -- is DELIBERATELY NOT fixed,
     * and that is the most important sentence in this docblock.
     *
     *  0. THE MISSING PERMISSION GATE IS `D-P6-14`, AN OWNER DECISION, AND IT STAYS OPEN.
     *     `index()` asks `Manage Support Ticket`, `edit()` and `conversion_store()` ask
     *     `Replay Support Ticket`, `destroy()` asks `Delete Support Ticket`, and this writer asks
     *     for nothing. The consistency argument for adding the siblings' gate is obvious, and it
     *     was WRITTEN AND THEN REMOVED, because `TicketStatusChangeAudienceTest` already settled
     *     what kind of question this is: the route IS tenant-safe (`SupportTicket` is in
     *     `scoped_models` and registers `StoreScope`, so a cross-tenant id answers "Ticket not
     *     found." and nothing moves -- measured there), so the gap is a PRIVILEGE QUESTION INSIDE A
     *     TENANT, not a cross-tenant write. That file pins today's audience as a measurement
     *     rather than an approval, and its failure message says what to do if a gate is added
     *     deliberately: record the decision and re-point the test. There is no such decision, so
     *     adding the gate here would have been me answering `D-P6-14` myself and silently reducing
     *     who can work a support queue.
     *
     *     ONE NEW MEASUREMENT FOR THAT DECISION, taken while the gate was briefly in place, because
     *     it changes how much the answer costs: a principal holding none of the three support
     *     permissions -- INCLUDING A TENANT OWNER with no seeded role -- already gets 302 from
     *     `GET support_ticket.index` and 302 from `GET support_ticket.edit`. So they cannot reach
     *     the ticket list or the screen the status dropdown lives on, and the only way to this
     *     writer is a hand-made POST. Whoever answers `D-P6-14` should know that gating it is
     *     unlikely to take a working control away from anyone.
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

    /**
     * THE PANEL USERS THE ACTING PRINCIPAL MAY NAME AS AN ASSIGNEE — the tenant root and everyone
     * the root created.
     *
     * DERIVED FROM THE PRINCIPAL'S ROOT AND FROM NOTHING THE REQUEST SAID.
     * {@see actingTenantRoot()} requires that root to be a type-`admin` row, which is the P1-SEC-67b
     * condition: every merchant has `created_by = 1`, so without it a merchant who demoted their own
     * `type` would resolve the OPERATOR as their root and this list would become every panel user on
     * the platform.
     *
     * `withoutGlobalScopes()` because `User` carries no `StoreScope` at all (CLAUDE.md's table), so
     * the call states that the absence of a predicate here is known rather than assumed — the
     * confinement is the `created_by` / `id` pair, which is a real tenant predicate.
     *
     * TWO THINGS DELIBERATELY NOT FILTERED, both for the same reason the migration refuses a foreign
     * key on `assigned_to`: a suspended colleague and a colleague with no support permission are
     * FACTS A MERCHANT SHOULD SEE AND ACT ON, not rows to hide. Hiding them would silently change who
     * can be given work, which is a product decision nobody has made. An operator row is excluded,
     * through `UserPolicy::isOperator()` rather than a second spelling of the string test — belt and
     * braces, since a type-`admin` root can own no operator.
     *
     * @return \Illuminate\Support\Collection<int, \App\Models\User>
     */
    private function assignableUsers()
    {
        $root = $this->actingTenantRoot();

        if ($root === null) {
            return collect();
        }

        return \App\Models\User::withoutGlobalScopes()
            ->where(function ($query) use ($root) {
                $query->where('created_by', $root->id)->orWhere('id', $root->id);
            })
            ->orderBy('name')
            ->get()
            ->reject(fn ($candidate) => \App\Policies\UserPolicy::isOperator($candidate))
            ->values();
    }

    /**
     * The same set as ids. ONE SOURCE: the dropdown the merchant sees and the predicate the door
     * applies are the same query, so a candidate the screen offers cannot be one the door refuses
     * and — the direction that matters — a candidate the screen does not offer cannot be accepted.
     *
     * @return list<int>
     */
    private function assignableUserIds(): array
    {
        return $this->assignableUsers()
            ->map(fn ($candidate) => (int) $candidate->id)
            ->all();
    }
}
