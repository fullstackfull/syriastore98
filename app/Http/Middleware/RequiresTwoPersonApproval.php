<?php

namespace App\Http\Middleware;

use App\Support\Iam\GateDecision;
use App\Support\Iam\TwoPersonApproval;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `IAM-003` — THE DOOR. Converts an attempt at a governed dangerous action into a recorded request
 * that a SECOND operator must approve, and refuses to let the handler run.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *  WHY MIDDLEWARE AND NOT A CHECK IN `PlanController`
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `PlatformOperatorOnly`'s own docblock settled this for the same handler and the same reason:
 * *"BankTransferController is a plan-purchase gateway controller and belongs to the payments
 * workstream; PlanController is not this workstream's file either."* The gate is attached where
 * this workstream owns the code. A handler edit would also put the ask and the effect in one
 * method, which is the arrangement `IAM-003` exists to break.
 *
 * APPENDED TO THE `web` GROUP, not declared on the route, and that is CLAUDE.md's rule rather than
 * convenience: *"Later route declarations replace earlier ones for the same method+URI, silently
 * dropping the earlier middleware."* A group registration survives that, and it survives
 * `route:cache` too, because the cache stores declared middleware NAMES unexpanded.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *  KEYED ON THE CONTROLLER ACTION, NEVER ON THE URI
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * The skill records four censuses in this repository that missed what they claimed to cover, each
 * because it was keyed on spelling: uri words, `Route::post` lines, a uri prefix. `GOVERNED` maps
 * `$route->getActionName()` to an action key, so a renamed URI or a second declaration of the same
 * handler is still governed, and `…_premise_the_governed_handler_still_exists` fails if the
 * handler is renamed rather than silently governing nothing.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *  THE ANONYMOUS CASE IS NOT OURS
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `web`-group middleware runs BEFORE a route's own `auth`, so this can see a request with no
 * principal on a route that requires one. It passes such a request through, exactly as
 * `PlatformOperatorOnly` does and for the same reason recorded there: answering here would replace
 * the sign-in redirect with a refusal.
 *
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *  THE REFUSAL SHAPE IS THE HANDLER'S OWN, WHICH IS NOT COSMETIC
 * ══════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `plan.disable` answers an `$.ajax` call whose success handler reads `data.success` and
 * `data.error` (`resources/views/plans/index.blade.php:368-373`) without navigating. So an
 * "awaiting approval" outcome returns `error` AND NOT `success`: the plan's state did NOT change,
 * and a success toast beside an unchanged switch is a lie to the operator. HTTP 200 with the
 * error key, because that is the envelope that handler already uses — and never 401, because
 * repo B's `lib/network/network.dart` turns any 401 into a forced logout.
 *
 * `plan.delete` IS THE OTHER SHAPE, AND `refuse()` ALREADY ANSWERS IT WITHOUT A CHANGE.
 * `PlanController::destroy()` answers `redirect()->back()->with('error'|'success', …)` and its
 * affordance is a real `<form method="DELETE">` that `public/js/custom.js`'s `.show_confirm`
 * handler submits with `form.submit()` — a native submit, NOT an `$.ajax` call, measured by
 * reading that handler. So `expectsJson() || ajax()` is false and the non-JSON branch below
 * answers the redirect-with-flash the handler itself would have. For a non-operator that is
 * byte-for-byte the handler's own refusal: both flash `__('Permission denied.')` on a 302 back,
 * which is why wiring this door changes nothing a merchant can observe.
 */
class RequiresTwoPersonApproval
{
    /**
     * `Controller@method` (as `getActionName()` reports it) => the action key in
     * `config/operator_approvals.php`.
     *
     * TWO ENTRIES, AND THEY ARE THE SAME EFFECT THROUGH TWO DOORS. `plan.delete` was added after
     * it was MEASURED that an operator held at `POST /plan-disable` could reach
     * `DELETE /plan/{plan}` and withdraw the plan alone — see `config/operator_approvals.php`'s
     * `actions` block for the measurement. Everything else stays in that file's
     * `proposed_actions`, each with its measured reason: that list is an owner decision, and
     * inventing the rest of it here is what the config file exists to avoid.
     *
     * KEYED ON THE HANDLER, SO A SECOND DECLARATION OF EITHER URI IS STILL GOVERNED. And the two
     * halves cannot drift apart silently:
     * `OperatorPlanDeletionApprovalTest::test_premise_every_wired_action_has_exactly_one_door_and_every_door_is_wired`
     * asserts this map and the config's `actions` describe the same set, in both directions — an
     * action with no door is ungoverned while the config says otherwise, and a door naming an
     * unwired action passes every request through.
     */
    private const GOVERNED = [
        'App\Http\Controllers\PlanController@planDisable' => 'plan.disable',
        'App\Http\Controllers\PlanController@destroy' => 'plan.delete',
        'App\Http\Controllers\SuperAdminHostClaimsController@release' => 'host_claim.release',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();

        if ($route === null) {
            return $next($request);
        }

        $action = self::GOVERNED[ltrim((string) $route->getActionName(), '\\')] ?? null;

        if ($action === null || ! TwoPersonApproval::governs($action)) {
            return $next($request);
        }

        /*
         * `auth('web')` EXPLICITLY, NOT `auth()`. CLAUDE.md's rule, and here it is not decoration:
         * this middleware is appended to the `web` GROUP, so it runs on every `web` request
         * including the storefront, where a shopper may hold a `customers` session. `auth()` reads
         * the DEFAULT guard, and a test that signs a customer in with
         * `actingAs($customer, 'customers')` also calls `shouldUse('customers')` -- so `auth()`
         * would hand this a `Customer`. The gate's own `instanceof User` test refuses one, so
         * either spelling fails closed; the explicit guard is right because the honest answer for
         * a request with no `web` principal is "not mine", which lets the route's own `auth`
         * produce the sign-in redirect rather than this answering 403 in its place.
         *
         * Not ours: the route's own `auth` owns the anonymous case and runs after this, because
         * group middleware precedes route middleware.
         */
        $user = auth('web')->user();

        if (! $user) {
            return $next($request);
        }

        $payload = $this->payloadFor($action, $request);

        if ($payload === null) {
            /*
             * FAIL CLOSED ON A SHAPE WE CANNOT RECORD. If the request does not carry the arguments
             * the executor needs, the ask cannot be replayed at approval time — so letting it
             * through would perform a governed action with no approval, which is the one outcome
             * this middleware exists to prevent. The refusal names the reason.
             */
            return $this->refuse($request, __('This action could not be recorded for approval and has not been performed.'));
        }

        $decision = TwoPersonApproval::gate($action, $payload, $user);

        if ($decision->mayProceed()) {
            return $next($request);
        }

        if ($decision->isAwaitingApproval()) {
            return $this->refuse($request, __(
                'Recorded as request #:id. This action needs a different platform operator to approve it before it takes effect.',
                ['id' => $decision->approval?->id]
            ));
        }

        return $this->refuse($request, __('Permission denied.'), 403);
    }

    /**
     * THE NARROWED ARGUMENTS, per action. Never `$request->all()`.
     *
     * The skill's §4: `Request::__get` reads `all()` BEFORE route parameters, so a posted body key
     * shadows a route parameter — and §12 records a multipart FILE part replacing a merged field
     * for every later reader. `planDisable` itself reads `$request->id` and `$request->is_disable`
     * from the body, so `input()` on those two names is the same two values the handler would
     * have used, and nothing else is stored.
     *
     * **AND THE TWO GOVERNED HANDLERS READ THE IDENTIFIER FROM OPPOSITE PLACES, WHICH IS WHY
     * THERE IS A BRANCH PER ACTION RATHER THAN ONE SHARED READ.** `planDisable` reads
     * `$request->id` — the BODY. `destroy(Request $request, $id)` takes its identifier as a
     * METHOD ARGUMENT, so it reads the ROUTE PARAMETER and a body key cannot change it. A shared
     * `input('id')` would therefore record, for a deletion, whatever the requester put in the
     * body: an approval would then perform the effect on a plan no URL named and no screen
     * showed. `test_the_door_records_the_route_parameter_and_not_a_posted_body_key` drives exactly
     * that request.
     *
     * STRICT INTEGER PARSING, not `is_numeric`: the skill records that `is_numeric` accepts
     * `'5.9'` and rejects `'5abc'` while MySQL coerces `'5abc'` to row 5 in a `WHERE id = ?`.
     *
     * @return array<string,mixed>|null null when the request is not a shape we can record
     */
    private function payloadFor(string $action, Request $request): ?array
    {
        if ($action === 'plan.disable') {
            $planId = filter_var($request->input('id'), FILTER_VALIDATE_INT);
            $isDisable = filter_var($request->input('is_disable'), FILTER_VALIDATE_INT);

            if ($planId === false || $planId <= 0 || ! in_array($isDisable, [0, 1], true)) {
                return null;
            }

            return ['plan_id' => $planId, 'is_disable' => $isDisable];
        }

        if ($action === 'plan.delete') {
            /*
             * THE ROUTE PARAMETER, BY NAME. `Route::resource('plan', PlanController::class)`
             * declares `{plan}`, and the premise case
             * `…_the_governed_delete_handler_and_its_parameter_are_what_the_door_keys_on` asserts
             * it still does — because the failure mode of a rename here is not an ungoverned
             * action but the OPPOSITE: this returns null, the request fails closed, and no
             * operator can delete any plan while enforcement is on. That is the lockout CLAUDE.md
             * names as a failure that has already happened once in this repository, so it gets a
             * test rather than a comment.
             */
            $planId = filter_var($request->route()?->parameter('plan'), FILTER_VALIDATE_INT);

            if ($planId === false || $planId <= 0) {
                return null;
            }

            return ['plan_id' => $planId];
        }

        if ($action === 'host_claim.release') {
            return $this->hostClaimReleasePayload($request);
        }

        return null;
    }

    /**
     * `host_claim.release` — AND THIS ARM CARRIES THE HANDLER'S OWN VALIDATION, WHICH IS NOT
     * DUPLICATION BUT THE WHOLE REASON WIRING A GATE CAN WEAKEN A CONTROL.
     *
     * This middleware runs in the `web` GROUP, so it runs BEFORE
     * `SuperAdminHostClaimsController::release()` and therefore before that handler's
     * `$request->validate()`. When enforcement holds the request, the effect is produced later by
     * `ReleaseHostClaimExecutor` calling `HostClaimRelease::release()` DIRECTLY — the handler, and
     * with it every rule in its `validate()` call, never runs at all. So a payload recorded here
     * without those rules would let an approved release skip them, and the gate meant to require a
     * second operator would also have removed a check. In particular `D4`'s
     * **`verified_ownership`** attestation — "operator-only AFTER VERIFYING OWNERSHIP", the one
     * thing the platform cannot verify for them — is required by the handler and by NOTHING else:
     * `HostClaimRelease::release()` does not ask for it, and neither does the executor. It is
     * required here, so an un-attested ask fails closed and is never recorded.
     *
     * The three rules the service does NOT repeat are therefore enforced here: the attestation,
     * `reason`'s `min:4` (the service only rejects an empty one) and the two lengths. The rules it
     * DOES repeat against the database at approval time — the claim name, the host being held by
     * some store, the destination store existing — are left to it, because a stale answer recorded
     * now is worse than no answer: see `ReleaseHostClaimExecutor`'s docblock.
     *
     * FAILING CLOSED IS THE RIGHT DIRECTION HERE, unlike `plan.delete`, where the comment above
     * records that a null payload means no operator can delete any plan. Here a null means no
     * operator can release a host claim through this screen while enforcement is on, and the
     * screen's own form always posts all five fields — so the only requests this refuses are ones
     * the handler would itself have refused, with a message naming the reason rather than a
     * validation error. `OperatorHostClaimReleaseApprovalTest` drives both directions.
     */
    private function hostClaimReleasePayload(Request $request): ?array
    {
        $name = $request->input('name');
        $host = $request->input('host');
        $reason = $request->input('reason');

        if (! is_string($name) || ! in_array($name, \App\Services\HostClaimRelease::NAMES, true)) {
            return null;
        }

        if (! is_string($host) || trim($host) === '' || strlen($host) > 255) {
            return null;
        }

        if (! is_string($reason) || strlen(trim($reason)) < 4 || strlen($reason) > 500) {
            return null;
        }

        /*
         * `D4`'s attestation, read the way Laravel's `accepted` rule reads it, because the handler
         * uses that rule and the two must agree: a checkbox posts `"on"`, and `"1"`, `"true"` and
         * `"yes"` are the other accepted spellings.
         */
        $attested = $request->input('verified_ownership');

        if (! in_array($attested, ['yes', 'on', '1', 1, true, 'true'], true)) {
            return null;
        }

        $toStoreId = null;

        if ($request->filled('to_store_id')) {
            $toStoreId = filter_var($request->input('to_store_id'), FILTER_VALIDATE_INT);

            if ($toStoreId === false || $toStoreId <= 0) {
                return null;
            }
        }

        return [
            'name' => $name,
            'host' => $host,
            'reason' => $reason,
            'to_store_id' => $toStoreId,
        ];
    }

    /**
     * `error` and not `success`, in the envelope `plans/index.blade.php` reads. See the class
     * docblock: a success toast beside an unchanged switch is a lie.
     */
    private function refuse(Request $request, string $message, int $status = 200): Response
    {
        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['error' => $message], $status);
        }

        return redirect()->back()->with('error', $message);
    }
}
