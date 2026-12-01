<?php

namespace App\Http\Controllers;

use App\Models\SupportAccessApproval;
use App\Models\SupportAccessGrant;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\SupportAccess\AccessKind;
use App\Support\SupportAccess\SupportAccessGrants;
use App\Support\SupportAccess\SupportAccessOperatorDesk;
use App\Support\SupportAccess\SupportAccessScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

/**
 * `SUPPORT-005` / `SUPPORT-004` — THE OPERATOR'S SUPPORT-ACCESS DESK. ASK, APPROVE, DECLINE, END.
 * =================================================================================================
 *
 * THE ONE PIECE BOTH REQUIREMENT ROWS NAME AS OUTSTANDING ENGINEERING.
 * `SUPPORT-005`'s *Next action*: *"Still to build: the operator approval screen --
 * `SupportAccessGrants::decide()` is callable and nothing calls it from a surface."* So the
 * N-approver rule that makes «موافقات أعلى» mean more than one person was enforced in code and
 * reachable only from a test. `SUPPORT-004`'s gap (b) names the other half: the operator-facing
 * REQUEST screen, whose absence is also why `SupportAccessConsentController` ships without a
 * merchant "request access" control — *"a merchant who can request their own access with nobody to
 * answer it would be a door to nowhere"*.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE GATE IS ASKED TWICE, AND THE SECOND TIME IS THE ONE THAT NEEDED A TEST
 * -------------------------------------------------------------------------------------------------
 *
 * The five routes carry `PlatformOperatorOnly`, which `abort(403)`s — and CLAUDE.md records that a
 * handler-level check behind an `abort()`ing middleware is INVISIBLE to an HTTP test (`GAP-307`:
 * `PlanController::planDisable` admitted a `Customer` typed `super admin` behind a gate whose HTTP
 * tests were green). So `refuseAnyoneButTheOperator()` is here as well, and
 * `SupportAccessOperatorDeskTest::test_every_action_refuses_a_non_operator_with_the_route_gate_removed`
 * calls all five handlers DIRECTLY — the only way to see this clause at all. The route gate is not
 * trusted alone for the reason `SuperAdminResourcesController`,
 * `PlatformFeatureControlController` and `SuperAdminIncidentsController` each give: relying on
 * route grouping has failed in this repository before, and a later edit that moves one route out of
 * the group would otherwise open a cross-tenant surface silently.
 *
 * `instanceof User` BEFORE `isOperator()`. `UserPolicy::isOperator()` takes an untyped actor and
 * reads `$actor->type`, and `customers` HAS a `type` column with `'type'` in `Customer::$fillable`.
 * A `Customer` row typed `super admin` satisfies the string test — measured, not supposed.
 *
 * AND ON THESE ROUTES THAT CLAUSE IS DEAD DEFENSIVE CODE, WHICH IS SAID HERE BECAUSE A MUTATION
 * DELETING IT SURVIVED. The honest reading of a surviving mutant is "untested", not "fine", and the
 * cause is the guard choice one line above it: `Auth::guard('web')->user()` resolves through the
 * `web` guard's `users` provider, so it can only ever answer a `User` or null, and
 * `isOperator(null)` is already `false`. A `Customer` signed into the `customers` guard makes this
 * call answer null and is refused without the class ever being asked.
 * `SupportTicketController::actingTenantStoreIds()` records the same measurement about its own
 * equivalent branch, and the same conclusion: kept because it costs nothing, because
 * `Auth::guard('web')->user()` is typed `?Authenticatable` rather than `?User`, and because a later
 * author who swaps that line for `auth()->user()` -- whose default guard `CustomAuth` can leave
 * pointing at `customers` -- would make it live again.
 * `SupportAccessOperatorDesk::permits()` carries the same clause and THERE it is reached and
 * tested, because `test_grants_answers_nothing_for_a_principal_who_may_not_use_the_desk` hands it
 * the `Customer` object directly rather than through a guard.
 *
 * 403 AND NEVER 401 for a signed-in principal who may not: repo B's `lib/network/network.dart` maps
 * any 401 to a forced logout that clears stored preferences.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT IS TAKEN FROM THE REQUEST, AND WHY `store_id` IS NOT THE DEFECT IT LOOKS LIKE
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md: *a tenant predicate built from caller-supplied input is not a tenant check — it only
 * compares the caller's own two values*, four separate defects. That rule is about deriving the
 * CALLER's tenant from what the caller sent. Here the caller is the platform operator, who has no
 * tenant and whose cross-tenant reach IS the capability: the gate above decides whether they may
 * touch any store at all, and `store_id` then chooses which one — the same shape as
 * `platform/stores/{store}` and `plan.upgrade`.
 *
 * The control that matters is downstream and already existed: `SupportAccessGrants::request()`
 * derives `merchant_id` FROM `$store->created_by`, never from a parameter, and the resulting grant
 * AUTHORISES NOTHING until the store's own merchant consents (or, for emergency, until N other
 * operators approve). `test_an_operator_can_ask_for_access_and_the_grant_authorises_nothing_yet`
 * asserts both halves against the raw row.
 *
 * THE GRANT ID IS READ AS DIGITS OR NOT AT ALL, and NOT through route-model binding.
 * `SupportAccessGrant` carries no `StoreScope` (see the model — the usual reader is the operator,
 * for whom a scope would be wrong), so a binding would resolve every tenant's grants and the
 * authorization would become a separate statement somebody could forget; and `whereKey('abc')`
 * matches a row whose id is 0 on SQLite, which is `KycVerificationController::numericId()`'s
 * measured reason for refusing anything that is not a run of digits.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE WRITERS REFUSE BY THROWING, AND THEIR MESSAGES ARE NOT SHOWN TO ANYBODY
 * -------------------------------------------------------------------------------------------------
 *
 * Every method on `SupportAccessGrants` refuses with `InvalidArgumentException` naming the clause
 * that refused — right for a log and wrong for a screen, because those sentences are developer
 * English with no translation. An Arabic-reading operator would get an English sentence with no
 * error and no log line, which is the quietest failure this project records. So each handler
 * pre-checks with the SAME predicate the view drew its control from, and the `catch` is the race
 * and the forged control only. A bare uncaught throw would also be an HTTP 500 for a mistyped store
 * id, which `test_a_request_naming_no_store_is_refused_rather_than_answering_500` forbids.
 *
 * NOTHING HERE READS THE RUN-TIME SWITCH IN `config/support_access.php`. `J30` (2026-11-30) is
 * *"Measure first, then enforce."* — the surfaces and the measurement are authorised and the
 * door-level change is not. Asserted as a census over this file's comment-stripped source.
 */
class PlatformSupportAccessController extends Controller
{
    /** The desk: every grant on the platform, what state it is in, and what I may do about it. */
    public function index(Request $request)
    {
        $this->refuseAnyoneButTheOperator();

        $user = Auth::guard('web')->user();
        $grants = SupportAccessOperatorDesk::grants($user);

        return view('support_access.operator', [
            'grants' => $grants,
            'subjects' => SupportAccessOperatorDesk::subjectsFor($grants),
            'storeChoices' => SupportAccessOperatorDesk::storeChoices($user),
            'kinds' => AccessKind::all(),
            'scopes' => SupportAccessScope::all(),
            'maxSupportMinutes' => AccessKind::maxDurationMinutes(AccessKind::SUPPORT),
            'maxEmergencyMinutes' => AccessKind::maxDurationMinutes(AccessKind::EMERGENCY),
        ]);
    }

    /**
     * Ask for access to one store.
     *
     * THE VALIDATION IS NOT THE CONTROL AND IS NOT TRYING TO BE. `SupportAccessGrants::request()`
     * re-checks the kind, the scope, the reason, the ceiling, the store's existence and who may
     * ask — this layer exists so the operator gets a translated sentence instead of the writer's
     * developer English, and so a mistyped store id is a refusal rather than an HTTP 500.
     */
    public function store(Request $request)
    {
        $this->refuseAnyoneButTheOperator();

        /** @var User $user */
        $user = Auth::guard('web')->user();

        $validated = $request->validate([
            'store_id' => 'required|integer|min:1',
            'kind' => 'required|string|in:' . implode(',', AccessKind::all()),
            'scope' => 'required|string|in:' . implode(',', SupportAccessScope::all()),
            'reason' => 'required|string|max:1000',
            'duration_minutes' => 'required|integer|min:1',
        ]);

        /*
         * TRIMMED, AND THERE IS DELIBERATELY NO `=== ''` BRANCH BESIDE IT -- WHICH IS A CORRECTION
         * MADE BY MEASUREMENT RATHER THAN A STYLE CHOICE.
         *
         * This handler first carried `if ($reason === '') { return $this->refusal(...); }` with its
         * own translated sentence, on the belief that `required` admits a string of spaces. IT DOES
         * NOT: `Validator::validateRequired()` tests `is_string($value) && trim($value) === ''`, so
         * a reason of `'   '` is refused by the rule above and this handler is never reached. The
         * branch was therefore unreachable, and a mutation turning it into a no-op SURVIVED -- which
         * is how it was found. A translated sentence nothing can ever show is worse than no branch:
         * a later reader takes it as the reachable path and stops looking.
         *
         * So the blank reason is refused by `reason => required` and the operator gets a FIELD-level
         * error naming the control, which is better than a page-level flash anyway.
         * `test_a_request_with_no_reason_is_refused_and_writes_nothing` keys on
         * `assertSessionHasErrors('reason')` for exactly that reason -- a count of 0 alone is also
         * what a crash, a 404 and the writer's own throw produce.
         *
         * THE TRIM ITSELF STAYS, and it is not the same question: `'  Order 4120  '` passes
         * `required` and would be STORED with its padding, printed to the merchant on their consent
         * screen and compared by `SupportAccessGrants::request()`'s own `trim($reason) === ''`.
         */
        $reason = trim((string) $validated['reason']);

        try {
            SupportAccessGrants::request(
                $user,
                (int) $validated['store_id'],
                (string) $validated['kind'],
                (string) $validated['scope'],
                $reason,
                (int) $validated['duration_minutes']
            );
        } catch (InvalidArgumentException $refusal) {
            return $this->refusal(__('That request could not be recorded. Check the store, the length and the reason, then try again.'));
        }

        return redirect()->route('platform.support_access.index')->with(
            'success',
            __('The request has been recorded. It allows nothing until it is answered.')
        );
    }

    /** One approver says yes. `SUPPORT-005`'s «موافقات أعلى». */
    public function approve(Request $request, string $grant)
    {
        return $this->record($request, $grant, SupportAccessApproval::APPROVED);
    }

    /**
     * One approver says no, and one no is fatal.
     *
     * AS REACHABLE AS APPROVING, which is the point rather than symmetry for its own sake. The
     * N-approver rule is a control only if dissent is as easy to record as assent; a desk offering
     * one button asks a leading question of the person whose refusal is the whole mechanism.
     */
    public function decline(Request $request, string $grant)
    {
        return $this->record($request, $grant, SupportAccessApproval::DECLINED);
    }

    /** End a grant now, whatever its kind and whoever asked for it. */
    public function end(Request $request, string $grant)
    {
        $this->refuseAnyoneButTheOperator();

        /** @var User $user */
        $user = Auth::guard('web')->user();

        $found = $this->grantFor($grant);

        if ($found === null) {
            return $this->refusal(__('No such support access request.'));
        }

        if (! SupportAccessOperatorDesk::isEndableBy($found, $user)) {
            return $this->refusal(__('That access has already ended.'));
        }

        try {
            SupportAccessGrants::revoke($found, $user);
        } catch (InvalidArgumentException $refusal) {
            return $this->refusal(__('That access could not be ended. Please reload this page and try again.'));
        }

        return redirect()->route('platform.support_access.index')->with(
            'success',
            __('The access has been ended.')
        );
    }

    /**
     * ONE BODY FOR BOTH DECISIONS, because the gate, the lookup and the refusal are identical and
     * only the recorded word differs. Two copies would be two places for the predicate to drift,
     * and a drift that admitted an approval but not a decline would quietly turn the N-approver
     * rule into a rubber stamp.
     */
    private function record(Request $request, string $grant, string $decision)
    {
        $this->refuseAnyoneButTheOperator();

        /** @var User $user */
        $user = Auth::guard('web')->user();

        $found = $this->grantFor($grant);

        if ($found === null) {
            return $this->refusal(__('No such support access request.'));
        }

        /*
         * THE SAME PREDICATE THE VIEW DREW THE CONTROL FROM. Reached when the state changed between
         * the page being rendered and the button being pressed — or when the control was FORGED,
         * which is the case that matters here: `SUPPORT-005` makes emergency access a separate path
         * authorised by approvals INSTEAD of merchant consent, and this refusal is what keeps a
         * posted approval from authorising an ordinary support grant the merchant has not answered.
         * `test_a_posted_approval_against_an_ordinary_support_grant_writes_nothing` drives it, with
         * a control proving the same approver and the same form DO write against an emergency one.
         */
        if (! SupportAccessOperatorDesk::isApprovableBy($found, $user)) {
            return $this->refusal(__('That request is not yours to decide, or it has already been decided.'));
        }

        $note = trim((string) $request->input('note', ''));

        try {
            SupportAccessGrants::decide($found, $user, $decision, $note === '' ? null : $note);
        } catch (InvalidArgumentException $refusal) {
            return $this->refusal(__('That decision could not be recorded. Please reload this page and try again.'));
        }

        return redirect()->route('platform.support_access.index')->with(
            'success',
            $decision === SupportAccessApproval::APPROVED
                ? __('Your approval has been recorded.')
                : __('Your refusal has been recorded. This request cannot proceed.')
        );
    }

    /**
     * The grant a route segment names, or null.
     *
     * NO STORE PREDICATE, deliberately, and see `SupportAccessOperatorDesk`'s docblock: the reader
     * is the platform operator, who has no tenant, and an approver confined to one store could not
     * answer a request about any other. The gate is identity, asked at the top of every action.
     */
    private function grantFor(string $id): ?SupportAccessGrant
    {
        if (! ctype_digit($id) || (int) $id <= 0) {
            return null;
        }

        /*
         * NO `withoutGlobalScopes()`, WHICH IS A CORRECTION TO MY OWN FIRST DRAFT, FOUND BY WALKING
         * `tenant-authz-reviewer`'s shape 3 over this file.
         *
         * It had one, and it was a no-op that said the opposite of the truth. `SupportAccessGrant`
         * carries NO scope in EITHER sense -- no `BelongsToStore`, so no `StoreScope` is registered
         * at all, and it is absent from `config/tenancy.php`'s `scoped_models` -- which its own
         * docblock states as a deliberate decision, with the consequence that *"every read in
         * `SupportAccessGate` names `store_id` explicitly"*. So the call removed nothing, and
         * writing it implied to a reader that there WAS a scope here to drop. That is the
         * `Product`/`Category` trap in reverse: there, `getGlobalScopes()` answers `[StoreScope]`
         * for a model the scope never filters, and checking it asks the wrong question.
         *
         * It was also the ONLY lookup in this feature spelled that way -- `SupportAccessConsent`'s
         * `grantsFor()` and `grantFor()` and this class's `grants()` all query the model plainly --
         * so a reviewer comparing the four had one divergence to explain and nothing behind it.
         *
         * WHAT ACTUALLY AUTHORISES THIS READ is `refuseAnyoneButTheOperator()` at the top of every
         * action that calls it. There is deliberately no store predicate: the reader is the platform
         * operator, who has no tenant, and an approver confined to one store could not answer a
         * request about another. See `SupportAccessOperatorDesk`'s class docblock.
         */
        return SupportAccessGrant::query()->whereKey((int) $id)->first();
    }

    /** One place that turns a refusal into something an operator can read, in their own language. */
    private function refusal(string $message)
    {
        return redirect()->route('platform.support_access.index')->with('error', $message);
    }

    /**
     * THE HANDLER'S OWN GATE. Copied in shape from `SuperAdminResourcesController`, and here for
     * `GAP-307`'s reason rather than for defence-in-depth as a slogan: the route's
     * `PlatformOperatorOnly` answers 403 before any handler runs, so without this clause every HTTP
     * refusal test in this feature would be green against a handler that checked nothing.
     */
    private function refuseAnyoneButTheOperator(): void
    {
        $user = Auth::guard('web')->user();

        if (! $user instanceof User || ! UserPolicy::isOperator($user)) {
            abort(403, __('Permission denied.'));
        }
    }
}
