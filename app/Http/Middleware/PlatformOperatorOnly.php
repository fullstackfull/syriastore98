<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * NEW-PLAN-APPROVE-UNGATED-01 / NEW-PLAN-REFUND-UNGATED-01 -- a route-level platform-operator
 * gate, for SaaS billing actions whose controllers belong to another workstream.
 *
 * WHY THIS EXISTS AS MIDDLEWARE AND NOT AS A CHECK IN THE CONTROLLER. Three routes perform
 * platform-side SaaS billing decisions with no authorization at all:
 *
 *   routes/web.php:624  order.approve      BankTransferController::orderapprove:119
 *   routes/web.php:625  order.reject       BankTransferController::orderreject
 *   routes/web.php:517  plan.order.refund  PlanController::refund
 *
 * `orderapprove` does `PlanOrder::find($id)`, sets payment_status = 'Approved' and calls
 * `$user->assignPlan($order->plan_id, $plann->duration)` -- so ANY authenticated user could
 * approve their OWN pending bank-transfer order and receive a paid plan without paying, or
 * approve anyone else's. `PlanController::refund` marks any plan order `is_refund = 1` and then
 * `$user->assignPlan(1)` on a caller-supplied user_id -- so it also downgrades an ARBITRARY
 * merchant to the free plan, which is sabotage of a third party rather than a self-serve action.
 *
 * BankTransferController is a plan-purchase gateway controller and belongs to the payments
 * workstream; PlanController is not this workstream's file either. routes/** IS. So the control
 * is attached where this workstream owns the code, and the need for a second check INSIDE those
 * controllers (defence in depth, the pattern SEC-F2 established after relying on grouping alone
 * failed) is recorded as a cross-agent dependency rather than smuggled in here.
 *
 * WHY PLATFORM-OPERATOR AND NOT AN OWNERSHIP CHECK -- decided from the application's own UI, not
 * from taste:
 *   - the Refund affordance is rendered only inside `@foreach ($userOrders ...)` in
 *     resources/views/plans/action.blade.php:20-23, and `$userOrders` is populated ONLY for
 *     `type == 'super admin'` (app/DataTables/PlanOrderDataTable.php:22-32). It is already a
 *     super-admin-only button; the route simply never enforced it.
 *   - Approval/Reject (resources/views/order/show.blade.php:39-40) is the platform reviewing an
 *     uploaded bank-transfer receipt. A merchant approving their own payment is the defect, and
 *     the fact that the modal currently renders those buttons for the payer IS the finding, not
 *     a workflow to preserve.
 *
 * 403, NEVER 401: repo B's lib/network/network.dart maps any 401 to a forced logout that clears
 * stored preferences, and 403 to a plain "not allowed".
 */
class PlatformOperatorOnly
{
    public const PLATFORM_ADMIN = 'super admin';

    public function handle(Request $request, Closure $next): Response
    {
        $user = auth()->user();

        // NOT a denial: these routes already carry `auth`, which runs first and owns the
        // anonymous case. Answering 403 here would replace the sign-in redirect.
        if (! $user) {
            return $next($request);
        }

        /*
         * `UserPolicy::isOperator()` AND NOT A SECOND SPELLING OF THE SAME TEST. What stood here
         * was `strtolower(trim((string) $user->type))`, and `trim` strips a LEADING space while
         * the canonical helper deliberately does not: `strtolower(rtrim($type, ' '))`, because
         * MySQL's PAD SPACE ignores a trailing space and does NOT ignore a leading one. So a row
         * typed `' super admin'` was a NON-operator to the engine, to `User::isPlatformAdmin()`
         * and to `OperatorCheckCensusTest`'s own data provider -- which asserts that string must
         * be refused -- and an OPERATOR to this middleware.
         *
         * LATENT, NOT LIVE, and that was established rather than assumed: the only writers of
         * `users.type` are the seeder's exact `'super admin'` and `UserController`'s role-name
         * path, which normalises before refusing the reserved names, so no tenant can mint a
         * variant. It needs a hand-edited row. It is fixed anyway, because this middleware is the
         * ONLY check on routes whose handlers document that they rely on it
         * (`BankTransferController::orderapprove`, `PlanController::refund`).
         *
         * Found by an independent review of the `plan.disable` gate, which this middleware now
         * also carries -- there the handler's own strict `!==` refused the lookalike, so the pair
         * composed fail-closed and the middleware's looseness was invisible.
         *
         * THAT COMPOSITION DOES NOT HOLD FOR THE OTHER DEFECT, and reading it as though it did
         * would overstate `plan.disable`'s protection. `planDisable`'s own check is
         * `$actor->type !== UserPolicy::PLATFORM_ADMIN` -- a plain string comparison that never
         * asks what CLASS the principal is -- so a `Customer` typed exactly `super admin`
         * satisfies it. MEASURED 2026-11-26 by removing the `instanceof` clause below: that
         * request answered **200** carrying the handler's own business-logic JSON, in a loop and
         * in isolation. So for `plan.disable` the clause below is the ONLY thing standing there,
         * not the second of two. Pinned by the five-group case in
         * `PlatformOperatorOnlyPrincipalTest`.
         */
        /*
         * THE PRINCIPAL MUST BE A `User` BEFORE ITS `type` MEANS ANYTHING, and that clause is the
         * second latent defect found in this one line.
         *
         * `UserPolicy::isOperator()` takes an UNTYPED `$actor` and reads `$actor->type` -- and
         * `customers` HAS a `type` column, with `'type'` in `Customer::$fillable`. So a `Customer`
         * row whose `type` read `super admin` passed this middleware, which is the ONLY check on
         * **74** routes.
         *
         * THIS SENTENCE SAID 57 UNTIL 2026-12-01, and an independent review of `P05-18` noticed it
         * in passing. The partition table below and
         * `PlatformOperatorOnlyPrincipalTest::test_premise_the_measured_blast_radius_matches_the_recorded_partition`
         * both said 62 and agreed with each other; this one prose sentence was the only thing
         * behind, which is why nothing caught it -- the ratchet asserts the TABLE, not the sentence
         * above it. The two absolute line citations that stood here
         * (`UserPolicy.php:239`, `Customer.php:35`) are dropped in the same edit for CLAUDE.md §3's
         * reason: cite the METHOD or the field, never the line, because an insertion above either
         * one makes it wrong silently and no test reads a docblock citation. THIS SAID "14 ... AND THE THREE `platform/*` SCREENS" UNTIL 2026-11-26, when
         * it was measured at 37. FIVE WORKSTREAMS THEN ADDED TO THIS GATE INDEPENDENTLY, FROM
         * THAT SAME BASE, AND EACH CORRECTLY UPDATED THIS TABLE TO ITS OWN TOTAL: `ADM-002` added
         * Store 360's `platform/stores` and `platform/stores/{store}` and wrote 39; `IAM-003`
         * added three `platform/approvals` routes (the two-person approval queue) and wrote 40;
         * `KYC-002` added three `platform/verification` routes and did not touch this table;
         * `OPS-001`/`OPS-003` added `platform/operations` and five `platform/incidents` and wrote
         * 43; and `CTRL-001`/`002`/`003` added four `platform/feature-control` routes and two
         * `platform/maintenance` ones and also wrote 43.
         * A SIXTH then added five more: `SUPPORT-004`/`SUPPORT-005`'s `platform/support-access`
         * queue, which took 57 to 62 -- four of its five are WRITERS, and they are the first
         * routes behind this gate that can author a cross-tenant AUTHORIZATION rather than a
         * disclosure or a configuration change. Only part of one: a grant written there allows
         * nothing until the merchant consents or two other operators approve, which is
         * `SUPPORT-004`'s whole requirement and is asserted by asking the gate rather than by
         * reading the column.
         * None was wrong and none was the answer -- the merged total is the UNION, and taking
         * any one side would have dropped the others' routes out of a partition whose purpose is
         * to account for every one. THE INTEGRATOR'S OWN ARITHMETIC SAID 42, because it reconciled
         * the two conflicting sides and never asked whether a THIRD branch had added routes without
         * conflicting. The ratchet measured 45 and refused it. The number is written out as a partition
         * because a count living only in prose is exactly what went stale here -- measured from
         * the booted route table, and asserted in both directions by
         * `PlatformOperatorOnlyPrincipalTest::test_premise_the_measured_blast_radius_matches_the_recorded_partition`,
         * so the next route that joins the
         * gate reddens a test instead of quietly making this comment wrong again:
         *
         *     LynomiaChat super-admin group                                      15
         *     platform/* operator screens (NOT three: analytics x2, resources,
         *       revenue, site-content x3, stores x2, approvals x3,
         *       verification/reviewers x2, operations, incidents x5,
         *       feature-control x4, maintenance x2, release-notes x2,
         *       documentation/delegate, support-access x5, host-claims x2,
         *       security-log, staff x5, operator-access x3, decisions,
         *       support-console x2)                                               48
         *     plan-coupon                                                         7
         *     plan.order.refund, plan.disable, order.approve, order.reject        4
         *     zid/{storeId}/*                                                     2
         *                                                                       ---
         *                                                                        76
         *
         * 2026-12-13 -- 74 -> 76, `SUPPORT-004`'s FOURTH CLAUSE. `platform/support-console` index
         * and its one parameterised reader (`SupportAccessConsoleController`), the surface that
         * finally SERVES a narrow scope instead of only refusing on it. BOTH ARE READERS, which is
         * the first movement onto this gate that adds no writer: the pair carries the gate's
         * operator refusal and then THREE more of its own -- the grant must be the signed-in
         * operator's own (`grantee_id`, never a store id from the URL), the slice must be one the
         * console serves, and `SupportAccessGate::grantIsActive()` must still say yes on every hit.
         * Measured from the booted route table by the ratchet below, not summed.
         *
         * 2026-12-07 -- 70 -> 74 AT THE p-h-saas INTEGRATION. `IAM-001`'s
         * `platform/operator-access` (OperatorAccessController: index + restrict + lift, the last
         * two deciding another OPERATOR's access) and the `platform/decisions` queue
         * (OperatorDecisionQueueController) added four `platform/*` routes; no other group moved.
         * MEASURED from the booted route table by `PlatformOperatorOnlyPrincipalTest`, not summed.
         *
         * 2026-12-06 -- 66 AND 67 BOTH BECAME 70 AT THE MERGE, which is worth a line of its own
         * because neither branch's total was wrong and neither was the answer. Two rounds landed
         * on this gate from the same base: `P01-LEDGER-SEC-32`/`P01-F7` (+3, measured 66) and
         * `IAM-001`/`J31` (+5 then -3 then +2, measured 67). The partition is a UNION, so the
         * merged `platform/*` row carries every route both rounds named -- `verification x3` LEFT
         * for `KycReviewerOnly` and does not come back because one side still listed it -- and the
         * total was then MEASURED from the booted route table by the ratchet below rather than
         * reconciled by arithmetic. Taking either side's figure would have dropped the other's
         * routes out of a partition whose entire purpose is to account for every one, which is the
         * mistake the paragraph above records the integrator making at 42.
         *
         *
         * 2026-12-06 -- 63 -> 66, A SEVENTH ROUND, and the first in which one of the new routes is
         * ALSO governed by two-person approval. `P01-LEDGER-SEC-32` added `platform/host-claims`
         * index and release; `P01-F7` added `platform/security-log`. All three are `platform/`, so
         * only that group's figure moves. The two reads are classified
         * `route_dispositions.safe` in `config/operator_approvals.php`; `@release` is WIRED there as
         * the action `host_claim.release`, so it is the first route behind this gate that one
         * operator cannot use alone once `operator_approvals.enforced` is on -- which is the
         * direction this docblock's whole argument has been asking for since it recorded that this
         * middleware is the ONLY check on every route in the table.
         *
         *
         * 2026-12-06 -- 68 -> 67, OWNER-DELEGATED RULING `J31`, AND THE FIRST NET-NEGATIVE
         * MOVEMENT THIS GATE HAS HAD. The three `platform/verification` routes LEFT for
         * `KycReviewerOnly` and two `platform/verification/reviewers` writers joined. The reason is
         * `I10`/`I19`'s exactly: `J31` puts the approver set at the operator PLUS a delegated
         * reviewer -- a user holding `Review Store Verification` AND an unrevoked `kyc_reviewers`
         * row that only an operator can write -- and this middleware cannot express that, because
         * it `abort(403)`s every non-operator before any handler runs, so the delegate would have
         * been refused before the handler's own gate was reached and every HTTP test would have
         * agreed. Nothing is widened: `KycReviewerOnly`'s operator limb is the clause below,
         * through the same `UserPolicy::isOperator()` call behind the same `instanceof User` check
         * in the same order. The two writers that JOINED are deliberately narrower than the screen
         * they sit on -- a delegate must not delegate onward, or revoking one row leaves a row it
         * created standing -- which is `platform/documentation/delegate`'s asymmetry again.
         * `KycReviewerDelegationTest` drives both halves alone before driving them together, and
         * calls both writers with the route gate removed.
         *
         * 2026-12-06 -- 63 -> 68, `IAM-001`'s `platform/staff` index and four writers: the operator
         * staff and capability-delegation screen. **THE FIRST SET ON THIS GATE WHOSE SUBJECT IS THE
         * OPERATOR SURFACE ITSELF.** Every route above decides something about a merchant, a plan, a
         * feature or the platform's own words; these five decide who may open the others, so the
         * clause below now stands between a non-`User` principal and the delegation of platform
         * access. `OperatorStaffController` repeats the test in all five actions AND adds a third
         * refusal that none of its neighbours has -- `refuseAnyoneButAFullOperator()` refuses a
         * SCOPED operator too, because one request there is permanent self-escalation -- and
         * `OperatorCapabilityDelegationTest` drives every one of them with the route gate removed,
         * mandatory here for `GAP-307`'s measured reason.
         *
         * 2026-12-02 -- 62 -> 63, AND IT IS THE FIRST TIME ROUTES LEFT THIS GATE. Three movements,
         * written out because the net +1 hides them:
         *   +2  `platform/release-notes` index and apply (owner ruling `J46`, the operator side of
         *       the merchant-readable release notes).
         *   -2  `platform/documentation` index and preview LEFT, for
         *       `DocumentationEditorialAccessOnly`. Owner ruling `I10`/`I19` authorises delegating
         *       documentation review to a non-operator, and THIS MIDDLEWARE CANNOT EXPRESS THAT:
         *       it `abort(403)`s every non-operator before any handler runs, so a delegate would
         *       have been refused before the handler's own gate was reached and every HTTP test
         *       would have agreed. Nothing is widened -- the new middleware's operator limb is the
         *       clause below, through the same `UserPolicy::isOperator()` call behind the same
         *       `instanceof User` check in the same order -- and the only principal it admits that
         *       this one did not holds `Review Documentation` AND an unrevoked row in
         *       `documentation_reviewers`, which only an operator can write.
         *   +1  `platform/documentation/delegate`, which is deliberately NARROWER than the screen
         *       it sits on: a delegate must not be able to delegate onward.
         *
         * AND THE SIX `OPS-001`/`OPS-003` ROUTES CHANGED WHAT A BYPASS WOULD COST, which is worth
         * saying exactly where the blast radius is counted. Restored on 2026-11-27 from
         * `ws/p6-ops`, whose docblock carried it at a total of 43; the integration merge took the
         * reconciled 51 and dropped this paragraph with the number, and nothing replaced it.
         * `platform/operations` (1) and the incident log (5 -- index, store, show, transition,
         * note) ARE THE FIRST WRITING ROUTES BEHIND THIS GATE: every route in the table above this
         * line DISCLOSES, and three of those six let a caller WRITE the platform's own operational
         * history. A `Customer` row typed `super admin` getting through would not have read a
         * number -- it would have signed one. `SuperAdminIncidentsController` repeats the test in
         * all five actions, and
         * `PlatformIncidentsScreenTest::test_every_action_refuses_a_non_operator_with_the_route_gate_removed`
         * drives each of them directly, with no middleware in the way, asserting EXACTLY 403 and
         * that the tables are unchanged.
         *
         * AND `CTRL-001`/`002`/`003`'S FOUR WRITE ROUTES ARE A NARROWER CATEGORY STILL, which is
         * why both paragraphs stand rather than one replacing the other. OPS-003's writes RECORD
         * what already happened to the platform; these four CHANGE ITS CONFIGURATION -- three
         * `platform/feature-control` writes decide which features reach which stores, and
         * `platform/maintenance` publishes a notice to every merchant on the platform. So the
         * clause below now stands between a non-`User` principal and a feature switch, not only
         * between it and a disclosure or a log entry. CTRL's own docblock claimed these were "the
         * first on this gate that change platform configuration rather than read it", which was
         * true from its base of 37 and is not after OPS-003 landed first; the distinction that
         * survives is CONFIGURATION against HISTORY, not first against later.
         *
         * AND `SUPPORT-005`/`SUPPORT-004`'S FIVE SUPPORT-ACCESS DESK ROUTES ARE A THIRD CATEGORY,
         * which is why this paragraph stands beside the two above rather than replacing either.
         * `platform/support-access` is where an operator ASKS to reach a merchant's data, and where
         * another operator approves or refuses an emergency request that does not ask the merchant
         * at all. Three of the five WRITE, and what they write is an AUTHORISATION rather than a
         * configuration or a history entry: a non-`User` principal getting through would not have
         * read a number or flipped a switch -- it would have supplied one of the N approvals that
         * stand in for the merchant's consent. `SupportAccessOperatorController` repeats the test
         * in every action, and the queue's own Feature test drives them with the route gate
         * removed -- mandatory here, because `GAP-307` measured a handler-level check behind an
         * `abort()`ing middleware being invisible to its own green HTTP tests.
         *
         * THIS PARAGRAPH NAMED TWO FILES THAT DO NOT EXIST UNTIL 2026-12-01, AND THAT IS WORTH
         * LEAVING ON THE RECORD. Two lanes built this queue independently -- both requirement rows
         * name it as their outstanding engineering -- and the one that was merged second was
         * withdrawn at integration, because the two declared the same three URIs and the later
         * declarations would have silently replaced a reviewed controller with an unreviewed one.
         * This paragraph arrived with the withdrawn branch and cited ITS controller and ITS test by
         * name. `CitedMethodsExistTest` caught the shape on the next run; the names are corrected
         * to the queue that actually shipped.
         *
         * `PlatformFeatureControlController` and `PlatformMaintenanceController` each repeat the
         * test in every action (`refuseAnyoneButTheOperator()`, copied character-for-character
         * from `SuperAdminResourcesController`), and
         * `PlatformFeatureControlScreenTest` and `MaintenanceAnnouncementTest` drive them with the
         * route gate removed -- mandatory here, because CLAUDE.md records that a handler-level
         * check behind an `abort()`ing middleware is invisible to an HTTP test (`GAP-307`).
         *
         * It grew with the Lynomia group and with the screens `GAP-192`, `GAP-195`, `GAP-107` and
         * `GAP-232` (Store 360: `platform/stores` and `platform/stores/{store}`)
         * added. Nothing behaved wrongly at 14; what was understated by 23 routes is how much
         * rests on the one clause below -- handlers whose own docblocks say they rely on it
         * (`BankTransferController:128`, `PlanController::refund()` -- cited as a METHOD because
         * `PlanController:625` was MEASURED stale at the commit that added the plan-deletion gate:
         * line 625 held a trial-eligibility comment and the docblock meant is `refund()`'s, ~60
         * lines further down. CLAUDE.md's convention, and a grep finds a method name.)
         *
         * LATENT, NOT LIVE, AND BOTH LINKS WERE MEASURED rather than assumed:
         *
         *   1. Nothing in production makes `customers` the default guard. `shouldUse(` appears
         *      ZERO times outside `tests/` and prose, so `auth()->user()` on a `web` route cannot
         *      be a `Customer`.
         *   2. No path writes `customers.type` from input. Every `Customer` creator in `app/`
         *      hard-codes `'customer'` -- `PaymentController:2378`, `CustomerController:196`,
         *      `Api\AuthController:260`, `Api\DashboardController:11356`,
         *      `Customer\Auth\CustomerLoginController:1165`, `ShopifyCustomerController:149,265`.
         *      (Not swept across the 70 vendored modules; that claim is scoped to `app/`.)
         *
         * Two independent missing links, so this is hardening. Fixed anyway, because the blast
         * radius if either link ever closes is every route above, and the cost is one clause.
         * Found by the independent review of the `/platform/documentation` surface, whose
         * controller carries the identical guard for the identical reason.
         *
         * The ORDER matters: `instanceof` short-circuits, so `isOperator()` never reads `->type`
         * off a non-`User` at all.
         */
        if ($user instanceof \App\Models\User && \App\Policies\UserPolicy::isOperator($user)) {
            /*
             * `IAM-001` -- FINE-GRAINED AREAS FOR SUPER ADMIN STAFF, AND IT ONLY EVER SUBTRACTS.
             *
             * The identity test above is unchanged and still owns the question "is this the
             * platform operator". This clause asks a second, narrower one: of the operator
             * surface, may THIS account reach THIS area? An account with no restriction row --
             * every operator today -- is permitted, so installing this changed nothing for
             * anybody until somebody deliberately scopes a staff account.
             *
             * THE AREA COMES FROM THE ROUTE PATH AND FROM NOTHING ELSE. Not a query value, not a
             * header, not a form field: CLAUDE.md records a predicate built from caller-supplied
             * input as four separate defects, and `OperatorAreas::forPath()` reads
             * `$request->path()`, which the router matched.
             *
             * A PATH THIS CONTROL DOES NOT GOVERN ANSWERS `null` AND IS PERMITTED HERE, not
             * refused -- the operator-gated routes outside `platform/` (the Lynomia integration
             * family, two `zid/*` routes) are a STATED residual, declared in
             * `OperatorAreas::RESIDUAL_PREFIXES` and censused in both directions, because a
             * control whose reach is unstated is the second-door shape `GAP-198` paid for.
             */
            if (! \App\Support\Iam\OperatorAreaAccess::permits($user, \App\Support\Iam\OperatorAreas::forPath($request->path()))) {
                if ($request->expectsJson()) {
                    return response()->json([
                        'status' => 0,
                        'message' => __('You do not have access to this part of the platform.'),
                    ], 403);
                }

                abort(403);
            }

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
