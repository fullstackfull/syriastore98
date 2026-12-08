<?php

namespace App\Http\Controllers;

use App\Models\SupportAccessApproval;
use App\Models\SupportAccessGrant;
use App\Models\User;
use App\Support\SupportAccess\AccessKind;
use App\Support\SupportAccess\SupportAccessGrants;
use App\Support\SupportAccess\SupportAccessQueue;
use App\Support\SupportAccess\SupportAccessScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * `SUPPORT-004` / `SUPPORT-005` / `P06-03` — THE OPERATOR'S SUPPORT-ACCESS QUEUE.
 * =================================================================================================
 *
 * THE HALF BOTH ROWS NAME AND BOTH PUT ON PHASE 06 RATHER THAN ON THE OWNER. `SUPPORT-004` (b):
 * *"what is still absent is the operator-facing request and approval UI — which is also why the
 * merchant screen has no 'request access' control, since `request()` admits the store's merchant
 * but nothing would answer such a request."* `SUPPORT-005`: *"The operator-facing approval UI is
 * still absent — `SupportAccessGrants::decide()` is callable and nothing calls it from a screen, so
 * the N-approver rule is enforced in code and exercised only by tests."*
 *
 * So the mechanism has been complete and unreachable since 2026-11-26, and the merchant's consent
 * screen since 2026-11-30 has had a deliberate hole in it for want of this one — its own docblock
 * says so: *"a merchant who can request their own access with nobody to answer it would be a door
 * to nowhere."*
 *
 * ENFORCEMENT IS NOT TOUCHED AND IS NOT READ. `J30` (2026-11-30) is *"measure first, then
 * enforce."* `config('support_access.enforce')` stays `false`, no file in this change reads it, and
 * a census in `SupportAccessOperatorQueueTest` asserts that over the comment-stripped source of all
 * three new files — comment-stripped because a docblock explaining that enforcement is NOT read
 * would otherwise satisfy the search it is explaining, which CLAUDE.md records happening eight
 * times.
 *
 * NOR IS ANY OWNER VALUE CHOSEN HERE. The duration ceiling, the scope vocabulary and the approver
 * count are `J30`'s remaining three placeholders; this screen READS them (and enforces the ceiling,
 * which a configured ceiling nothing checks would not be) and decides none of them. The approver
 * identity question — who may approve — is `SUPPORT-005` (a) and stays the owner's: with
 * `approver_permission` unset, `SupportAccessGate::approverIsEligible()`'s rule is "any platform
 * operator but the grantee", and this screen inherits that rule rather than inventing a role.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS SCREEN CAN AND CANNOT CREATE, AND WHY THAT IS NOT SELF-AUTHORISATION
 * -------------------------------------------------------------------------------------------------
 *
 * An operator can ask for access here. **The row it writes authorises nothing.** A `support` grant
 * has no `consented_at` and `SupportAccessGate::grantIsActive()` refuses it; an `emergency` grant
 * has no approvals and is refused the same way. That separation is the whole requirement — a screen
 * that let an operator write themselves a live grant would be the self-authorisation `SUPPORT-004`
 * exists to end — and the test asserts it by asking the gate, not by reading the column.
 *
 * `store_id` IS TAKEN FROM THE REQUEST, AND THAT IS CORRECT HERE RATHER THAN AN EXCEPTION TO
 * CLAUDE.md'S RULE. The rule is that *a tenant predicate built from caller-supplied input is not a
 * tenant check*; this is not a predicate, it is the operator naming which store they are asking
 * about, and `SupportAccessGrants::request()` derives `merchant_id` FROM THE STORE's `created_by`
 * and never from a parameter. So naming another store gains no access: it writes a request that
 * that store's own merchant must answer. The requester clause inside `request()` — operator, or the
 * store's own merchant — is what stops an unconstrained writer filling a merchant's grant list with
 * phishing rows, and it was closed there in 2026-11-26 precisely so that this controller could not
 * be the place where "the caller will check" went wrong.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE GATE IS ON THE ROUTE *AND* IN EVERY HANDLER, AND THE SECOND IS NOT REDUNDANT
 * -------------------------------------------------------------------------------------------------
 *
 * The five routes carry `PlatformOperatorOnly`. That middleware `abort()`s, so CLAUDE.md's
 * `GAP-307` applies in full: **a handler-level check behind an `abort()`ing middleware is invisible
 * to an HTTP test** — the route answers 403 whether or not the handler checks anything, which is
 * how `PlanController::planDisable` admitted a `Customer` typed `super admin` behind a gate whose
 * HTTP tests were green. `SuperAdminIncidentsController` repeats the test in all five of its
 * actions for the same reason, and its tests call the handler directly; so do these.
 *
 * AND "SO DO THESE" WAS AN OVERCLAIM UNTIL 2026-12-01, which is worth leaving in rather than
 * quietly correcting: an independent authorization review of this slice found the direct-call
 * coverage reached the READER only. The three writers each called the gate and no test put a
 * merchant, or a `web`-guard `Customer`, in front of one with the route gate out of the way --
 * `GAP-307`'s own shape, in the direction the author had not thought of. No escalation was
 * available even with a handler gate deleted, because this middleware aborts first and each writer
 * has a second independent refusal inside `SupportAccessGrants`; the cost was that the battery
 * could not SEE those clauses go. All five handlers are now driven directly, by
 * `SupportAccessOperatorQueueTest::test_every_writer_refuses_a_non_operator_with_the_route_gate_removed`,
 * and three mutations prove each one can fail.
 *
 * `instanceof User` FIRST. `UserPolicy::isOperator()` is untyped and `customers` HAS a `type`
 * column with `'type'` in `Customer::$fillable`, so a `Customer` row typed `super admin` satisfies
 * `isOperator()` alone — measured at 200 on `plan.disable`. `SupportAccessQueue::permits()` holds
 * that pair in one place and every handler asks it.
 *
 * `Auth::guard('web')` EXPLICITLY, never `auth()->user()`: `CustomAuth` can leave the default guard
 * set to `customers` or `deliveryboy`, and reading the right guard is what makes the refusal about
 * the right person rather than about a null.
 *
 * -------------------------------------------------------------------------------------------------
 *  EVERY WRITE REFUSES WITH A TRANSLATED SENTENCE, NEVER WITH THE WRITER'S OWN MESSAGE
 * -------------------------------------------------------------------------------------------------
 *
 * `SupportAccessGrants` refuses by throwing `InvalidArgumentException` with a developer-English
 * message naming the clause. Those are right for a log and wrong for a screen: they are
 * untranslated, so an Arabic-reading operator would get an English sentence. The consent controller
 * records the same decision. So each handler asks `SupportAccessQueue`'s predicate first — the same
 * one the view drew the control from — and the `catch` is the race and the forged control.
 *
 * NO HTTP 500 FOR A MALFORMED ID OR AN UNKNOWN ROW, which is `SAAS-001`'s measured shape four times
 * over on the plan doors: a handler that dereferences a row it did not find answers 500, and a 500
 * is indistinguishable from a crash to anyone probing it. A grant segment that is not a run of
 * digits is `0` and `0` is never a key; an unknown store id is a validation error, not a throw.
 */
class SupportAccessOperatorController extends Controller
{
    /**
     * THE QUEUE. Waiting first, then live, then finished.
     *
     * Ordered that way because a queue an operator has to scan for the rows that need them is a
     * queue that stalls — `SuperAdminMenuListener` places this screen beside the other two work
     * queues for the same reason.
     */
    public function index(Request $request)
    {
        $operator = $this->refuseAnyoneButTheOperator();

        $grants = SupportAccessQueue::grants();

        return view('superadmin.support_access_queue', [
            'operator' => $operator,
            'awaiting' => $grants->filter(fn (SupportAccessGrant $g) => SupportAccessQueue::isAwaiting($g))->values(),
            'live' => $grants->filter(fn (SupportAccessGrant $g) => SupportAccessQueue::isLive($g))->values(),
            'ended' => $grants->filter(
                fn (SupportAccessGrant $g) => ! SupportAccessQueue::isAwaiting($g)
                    && ! SupportAccessQueue::isLive($g)
            )->values(),
            'storeNames' => SupportAccessQueue::storeNames($grants),
            'scopes' => SupportAccessScope::all(),
            'kinds' => AccessKind::all(),
            'supportCeiling' => AccessKind::maxDurationMinutes(AccessKind::SUPPORT),
            'emergencyCeiling' => AccessKind::maxDurationMinutes(AccessKind::EMERGENCY),
        ]);
    }

    /**
     * ASK FOR ACCESS. The row this writes authorises nothing — see the class docblock.
     *
     * EVERY FIELD IS VALIDATED AGAINST A DECLARED SET OR A MEASURED BOUND, and the sets come from
     * the vocabularies rather than from literals typed here, so a scope added to
     * `config('support_access.scopes')` is accepted without editing this file and one removed stops
     * being accepted. `Rule::in` and not a `catch` around the writer's own throw: an uncaught
     * `InvalidArgumentException` is an HTTP 500, and a 500 is a refusal nobody can read.
     *
     * THE CEILING IS VALIDATED PER KIND, because emergency's is separate and shorter (240 against
     * 1440) and validating against the longer one would let an emergency request through the form
     * only to be thrown out by the writer — a 500 where the field should have said so.
     */
    public function store(Request $request)
    {
        $operator = $this->refuseAnyoneButTheOperator();

        /*
         * READ AS A STRING OR NOT AT ALL, AND THE `is_string` IS THE WHOLE POINT.
         *
         * This read happens BEFORE the validator, because the duration ceiling to validate against
         * depends on which kind is being asked for -- emergency's is separate and shorter. A bare
         * `(string) $request->input('kind')` therefore ran over whatever the client sent, and
         * `kind[]=support` made it an array-to-string conversion, which Laravel rethrows as
         * `ErrorException`: **HTTP 500** out of a method whose own rule is "NO HTTP 500 FOR A
         * MALFORMED ID OR AN UNKNOWN ROW". Found by an independent authorization review of this
         * slice; only an authenticated operator can reach it and nothing leaks, so it was
         * self-inflicted rather than a hole, and it missed the standard every other input here is
         * held to.
         *
         * An empty string is not a known kind, so the ceiling falls back to SUPPORT's exactly as it
         * already did for any unknown word -- and `Rule::in(AccessKind::all())` below then produces
         * the readable field error, which is what the caller should have got in the first place.
         */
        $posted = $request->input('kind');
        $kind = is_string($posted) ? $posted : '';
        $ceiling = AccessKind::isKnown($kind)
            ? AccessKind::maxDurationMinutes($kind)
            : AccessKind::maxDurationMinutes(AccessKind::SUPPORT);

        $validated = $request->validate([
            /*
             * `exists` AND NOT A LOOKUP IN THE HANDLER. The writer refuses an unknown store by
             * throwing, which would be a 500; asked here it is a field error the operator can read.
             * `integer` first so a non-numeric value never reaches the query.
             */
            'store_id' => ['required', 'integer', 'min:1', Rule::exists('stores', 'id')],
            'kind' => ['required', 'string', Rule::in(AccessKind::all())],
            'scope' => ['required', 'string', Rule::in(SupportAccessScope::all())],
            /*
             * A REASON IS REQUIRED BY THE COLUMN AND BY THE REQUIREMENT. The writer's own clause
             * says why: *"A consent prompt with no reason is not informed consent, and an approver
             * with no reason is rubber-stamping."* `max:1000` matches nothing in the schema and is
             * a form bound; the column is text.
             */
            'reason' => ['required', 'string', 'min:4', 'max:1000'],
            'duration_minutes' => ['required', 'integer', 'min:1', 'max:' . max(1, $ceiling)],
        ]);

        try {
            SupportAccessGrants::request(
                $operator,
                (int) $validated['store_id'],
                (string) $validated['kind'],
                (string) $validated['scope'],
                (string) $validated['reason'],
                (int) $validated['duration_minutes']
            );
        } catch (InvalidArgumentException $refusal) {
            return $this->back(__('That request could not be recorded. Please check the details and try again.'), false);
        }

        return $this->back(__('The request has been recorded. It allows nothing until it is answered.'));
    }

    /** An approval on an emergency request. `SUPPORT-005`'s «موافقات». */
    public function approve(Request $request, string $grant)
    {
        return $this->record($grant, SupportAccessApproval::APPROVED);
    }

    /** A decline. ONE IS FATAL, however many approvals sit beside it. */
    public function decline(Request $request, string $grant)
    {
        return $this->record($grant, SupportAccessApproval::DECLINED);
    }

    /**
     * End a grant now.
     *
     * The operator may close one they are finished with rather than waiting for the expiry — a
     * grant left open is a live authorisation. The merchant may always end it too, from their own
     * screen; that is the counterpart of consent and is not affected by anything here.
     */
    public function revoke(Request $request, string $grant)
    {
        $operator = $this->refuseAnyoneButTheOperator();

        $found = SupportAccessQueue::grantFor($this->numericId($grant));

        if ($found === null) {
            abort(404);
        }

        if (! SupportAccessQueue::isRevocableBy($found, $operator)) {
            return $this->back(__('That access has already ended.'), false);
        }

        try {
            SupportAccessGrants::revoke($found, $operator);
        } catch (InvalidArgumentException $refusal) {
            return $this->back(__('That access could not be ended. Please reload this page and try again.'), false);
        }

        return $this->back(__('That access has been ended.'));
    }

    /**
     * ONE BODY FOR BOTH DECISIONS, because the gate, the lookup and the refusal are identical and
     * only the recorded word differs — two copies would be two places for the predicate to drift.
     *
     * NAMED `record()` AND NOT `decide()`, DELIBERATELY, AND THE REASON IS SOMEBODY ELSE'S CENSUS.
     * `ConsentLedgerCensusTest::test_the_gate_is_called_only_from_the_listed_seams` greps `app/` for
     * `->decide()` as its proxy for "a caller of `MarketingSendGate::decide()`", and a string census
     * cannot tell that call from `$this->decide()` on an unrelated class. The merchant's consent
     * controller was reported as a third marketing send seam in the REQUIRED Unit gate for exactly
     * this, and its docblock records the renaming as the honest fix. `SupportAccessGrants::decide()`
     * is called statically below and so never matches that census.
     */
    private function record(string $grant, string $decision)
    {
        $operator = $this->refuseAnyoneButTheOperator();

        $found = SupportAccessQueue::grantFor($this->numericId($grant));

        if ($found === null) {
            abort(404);
        }

        /*
         * THE SAME PREDICATE THE VIEW DREW THE CONTROL FROM. Reached when the state changed between
         * the page rendering and the button being pressed — or when the control was forged, which
         * is the case that matters: an ordinary support grant has no approval control, and this
         * refusal is what stops a posted form collapsing `SUPPORT-005`'s two paths into one. The
         * grantee's own approval is refused here as well as by the writer and ignored by the gate.
         */
        if (! SupportAccessQueue::isApprovableBy($found, $operator)) {
            return $this->back(__('That request is not yours to approve, or has already been settled.'), false);
        }

        try {
            SupportAccessGrants::decide($found, $operator, $decision);
        } catch (InvalidArgumentException $refusal) {
            return $this->back(__('That decision could not be recorded. Please reload this page and try again.'), false);
        }

        return $this->back(
            $decision === SupportAccessApproval::APPROVED
                ? __('Your approval has been recorded.')
                : __('Your refusal has been recorded. This request cannot now be approved.')
        );
    }

    /** One redirect target for every answer, so no handler invents a second one. */
    private function back(string $message, bool $success = true)
    {
        return redirect()
            ->route('platform.support_access.index')
            ->with($success ? 'success' : 'error', $message);
    }

    /**
     * THE HANDLER'S OWN GATE, and it is not redundant with the route's — see the class docblock.
     *
     * Returns the operator so no handler reads the guard twice and they cannot disagree about who
     * is acting.
     */
    private function refuseAnyoneButTheOperator(): User
    {
        $user = Auth::guard('web')->user();

        if (! SupportAccessQueue::permits($user)) {
            abort(403);
        }

        /** @var User $user */
        return $user;
    }

    /**
     * A route segment read as an id, or `0`.
     *
     * `0` AND NOT THE RAW STRING, for `KycVerificationController::numericId()`'s measured reason:
     * `whereKey('abc')` on SQLite matches a row whose id is 0, and MySQL compares a string to an
     * integer with the engine's own coercion. An id that is not a run of digits is not an id, and
     * `SupportAccessQueue::grantFor()` refuses anything below 1 outright.
     */
    private function numericId(string $id): int
    {
        return ctype_digit($id) ? (int) $id : 0;
    }
}
