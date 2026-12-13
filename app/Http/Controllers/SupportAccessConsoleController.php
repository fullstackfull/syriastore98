<?php

namespace App\Http\Controllers;

use App\Models\SupportAccessGrant;
use App\Models\User;
use App\Support\SupportAccess\SupportAccessConsole;
use App\Support\SupportAccess\SupportAccessGate;
use App\Support\SupportAccess\SupportAccessGrants;
use App\Support\SupportAccess\SupportAccessQueue;
use App\Support\SupportAccess\SupportAccessScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * `SUPPORT-004`'s FOURTH CLAUSE — THE SCOPED SUPPORT CONSOLE.
 * =================================================================================================
 *
 * `SUPPORT-004` is *"temporary, scoped support access with merchant consent and an audit log"*, and
 * its row has recorded three of four clauses as built since 2026-11-30. The fourth is the SCOPE
 * actually opening something: `PHASE-06-SUPPORT-ACCESS-OWNER-QUESTIONS.md`, item 4 of "what is NOT
 * built" — *"Read surfaces that honour a narrow scope. The narrow scopes are expressible,
 * consentable and refused at the impersonation door, but no surface yet SERVES a scoped grant."*
 *
 * So a merchant could consent to support seeing their ORDERS and support could do nothing with it.
 * The practical damage was the opposite of a missing feature: with nothing served by a narrow grant,
 * every real support interaction had to be requested as `full`, which is impersonation — the widest
 * setting the mechanism offers, reached because the narrow ones led nowhere. This controller is the
 * narrow ones leading somewhere. {@see SupportAccessConsole} holds what each slice shows and the
 * recorded reason `settings` is served by none of them.
 *
 * -------------------------------------------------------------------------------------------------
 *  AUTHORISATION — FOUR CLAUSES, AND NOT ONE OF THEM READS AN ID FROM THE REQUEST
 * -------------------------------------------------------------------------------------------------
 *
 * {@see show()} re-derives everything from the authenticated principal and the grant row:
 *
 *   1. THE PRINCIPAL IS THE PLATFORM OPERATOR — `refuseAnyoneButTheOperator()`, which is
 *      {@see SupportAccessQueue::permits()}, which is `instanceof User && UserPolicy::isOperator()`.
 *      The `instanceof User` is FIRST and is load-bearing: `type` is in `Customer::$fillable`, so a
 *      `Customer` row typed `super admin` satisfies a bare string comparison (`GAP-307`).
 *   2. THE GRANT IS THIS OPERATOR'S OWN — `grantee_id === $operator->id`. A grant is personal, so
 *      this is the predicate that stops one operator opening a grant issued to another. It is the
 *      principal's own id against a column, never a store id taken from the URL or the body.
 *   3. THE SLICE IS ONE THIS SURFACE SERVES — a `settings` or unknown slice is refused by name.
 *   4. THE GRANT IS LIVE AND COVERS THE SLICE — {@see SupportAccessGate::grantIsActive()}, the one
 *      place where revocation, expiry, the kind ceiling, the emergency-approval rule and
 *      {@see SupportAccessScope::covers()} all live. Re-asked on EVERY read, so a revocation or an
 *      expiry ends access at the next click rather than at the next login.
 *
 * **THE STORE ID IS TAKEN OFF THE GRANT ROW, WHICH IS THE WHOLE POINT OF THE SURFACE.** CLAUDE.md:
 * *"a tenant predicate built from caller-supplied input is not a tenant check — it only compares the
 * caller's own two values"*, four defects. Here the operator never names a store: they name a grant
 * they hold, and the store comes from the row the merchant consented to. There is no request input
 * in this controller at all beyond the two route segments, and both are matched against sets.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY THE GRANT IS CHECKED DIRECTLY RATHER THAN THROUGH `activeGrant()`
 * -------------------------------------------------------------------------------------------------
 *
 * {@see SupportAccessGate::activeGrant()} answers *"does this operator hold ANY live grant covering
 * this scope for this store"* and returns the newest that does. That is the right question at the
 * impersonation door, which is about the access. It is the wrong question here, because this screen
 * is opened FROM a named grant and every read writes a use against it: with `activeGrant()` an
 * operator holding both a narrow grant and a later `full` one for the same store would open the
 * narrow grant's page and have the use recorded on the `full` one — the merchant's trail would then
 * attribute the read to a consent that was not the one being exercised. So the named grant must
 * itself be live and itself cover the slice, which is `grantIsActive()` — the same predicate
 * `activeGrant()` loops over, so there is no second opinion anywhere.
 *
 * -------------------------------------------------------------------------------------------------
 *  NO WRITES, AND NO `enforce` READ
 * -------------------------------------------------------------------------------------------------
 *
 * Every door here is a GET and every query a read. `config('support_access.enforce')` is not read by
 * this file — `J30` is *"measure first, then enforce"*, and that flag governs whether the
 * IMPERSONATION door refuses without a grant. This surface has the opposite default: it serves
 * nothing at all without a live grant, in either mode, because there is no pre-existing behaviour
 * here to preserve. `SupportAccessScopedConsoleTest` asserts that absence over comment-stripped
 * source, comment-stripped because this very paragraph would otherwise satisfy the search.
 */
class SupportAccessConsoleController extends Controller
{
    /**
     * THE OPERATOR'S OWN LIVE GRANTS, each with the slices it opens.
     *
     * Only the signed-in operator's own, because a grant is personal and this is the working
     * surface rather than the platform queue — {@see SupportAccessOperatorController::index()} is
     * the queue, and it is cross-tenant by design. An operator who wants to see everyone's requests
     * goes there; this page answers *"what may I actually open right now"*.
     */
    public function index(Request $request)
    {
        $operator = $this->refuseAnyoneButTheOperator();

        $grants = SupportAccessConsole::openableGrants($operator);

        $slicesByGrant = [];
        $unservedByGrant = [];

        foreach ($grants as $grant) {
            $slicesByGrant[(int) $grant->id] = SupportAccessConsole::slicesFor((string) $grant->scope);
            $unservedByGrant[(int) $grant->id] = SupportAccessConsole::isKnownButUnserved((string) $grant->scope);
        }

        return view('superadmin.support_access_console', [
            'operator' => $operator,
            'grants' => $grants,
            'storeNames' => SupportAccessConsole::storeNames($grants),
            'slicesByGrant' => $slicesByGrant,
            'unservedByGrant' => $unservedByGrant,
            'sliceLabels' => self::sliceLabels(),
            'rowLimit' => SupportAccessConsole::ROW_LIMIT,
        ]);
    }

    /**
     * ONE SLICE OF ONE STORE, read through one named grant.
     *
     * EVERY REFUSAL CARRIES ITS OWN REASON AND THEY ARE ALL DIFFERENT SENTENCES. CLAUDE.md:
     * *"key a refusal assertion on the REASON — a 302 from a missing row and a 302 from a gate are
     * the same status and opposite facts"*. A test that could only see the status could not tell
     * "this grant is not yours" from "this grant has expired", and those are the two the whole
     * mechanism turns on.
     */
    public function show(Request $request, string $grant, string $slice)
    {
        $operator = $this->refuseAnyoneButTheOperator();

        $row = SupportAccessQueue::grantFor($this->numericId($grant));

        if (! $row instanceof SupportAccessGrant) {
            return redirect()->route('platform.support_access_console.index')
                ->with('error', __('That support access grant no longer exists.'));
        }

        /*
         * CLAUSE 2 — THE GRANT IS THIS OPERATOR'S OWN.
         *
         * Before liveness, deliberately: an operator must not learn from the wording of a refusal
         * whether somebody else's grant is live. Both answers are the same sentence, and it is
         * about ownership rather than about the grant's state.
         */
        if ((int) $row->grantee_id !== (int) $operator->id) {
            return redirect()->route('platform.support_access_console.index')
                ->with('error', __('That support access grant was issued to somebody else.'));
        }

        if (! SupportAccessConsole::servesSlice($slice)) {
            return redirect()->route('platform.support_access_console.index')
                ->with('error', SupportAccessConsole::isKnownButUnserved($slice)
                    ? __('Store settings are not shown here. A settings grant opens nothing in the support console.')
                    : __('That is not a part of a store the support console shows.'));
        }

        /*
         * CLAUSE 4 — IS THIS GRANT LIVE, AND DOES IT COVER THIS SLICE? One predicate for both,
         * because a grant that has expired and a grant that covers only the catalogue are both
         * "no" and the gate is the one place that knows why.
         *
         * THE REFUSAL DOES NOT SAY WHICH, and that is a product decision rather than an oversight:
         * the two are told apart on the grant's own card on the index, which the operator is sent
         * back to, and which shows the scope and the expiry it read from the same row.
         */
        if (! SupportAccessGate::grantIsActive($row, $slice)) {
            return redirect()->route('platform.support_access_console.index')
                ->with('error', __('That grant does not open this part of the store, or it is no longer live.'));
        }

        $storeId = (int) $row->store_id;

        /*
         * THE USE IS RECORDED BEFORE THE DATA IS READ, so a read that then fails is still on the
         * merchant's trail. The promise `recordUse()` carries is "one row per use" — a trail that
         * recorded only successful renders would under-report exactly the access a merchant would
         * most want to see, and over-reporting is the harmless direction.
         */
        SupportAccessGrants::recordUse($row, $operator, [
            'door' => SupportAccessConsole::DOORS[$slice],
        ]);

        $data = SupportAccessConsole::slice($slice, $storeId);

        return view('superadmin.support_access_console_slice', [
            'operator' => $operator,
            'grant' => $row,
            'slice' => $slice,
            'sliceLabel' => self::sliceLabels()[$slice] ?? $slice,
            'storeName' => SupportAccessConsole::storeNames(collect([$row]))[$storeId] ?? null,
            'rows' => $data['rows'],
            'total' => $data['total'],
            'truncated' => $data['truncated'],
            'rowLimit' => SupportAccessConsole::ROW_LIMIT,
        ]);
    }

    /**
     * A SLICE'S NAME IN A SUPPORT PERSON'S WORDS.
     *
     * Built from {@see SupportAccessConsole::slices()} rather than typed, so a slice added there
     * without a sentence here renders its machine name and `SupportAccessScopedConsoleTest` fails —
     * the same ratchet shape as {@see \App\Support\SupportAccess\SupportAccessTrail::detailValue()},
     * which exists because a closed vocabulary that grows silently is how a screen ends up showing
     * `console_catalogue` to a human.
     *
     * @return array<string, string>
     */
    public static function sliceLabels(): array
    {
        $labels = [];

        foreach (SupportAccessConsole::slices() as $slice) {
            $labels[$slice] = match ($slice) {
                SupportAccessConsole::SLICE_ORDERS => __('Orders'),
                SupportAccessConsole::SLICE_CATALOGUE => __('Products'),
                SupportAccessConsole::SLICE_CUSTOMERS => __('Customers'),
                default => $slice,
            };
        }

        return $labels;
    }

    /**
     * @return User the platform operator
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
     * Copied from {@see SupportAccessOperatorController::numericId()} with its reason:
     * `whereKey('abc')` on SQLite matches a row whose id is 0, and MySQL coerces a string to an
     * integer silently. {@see SupportAccessQueue::grantFor()} refuses anything below 1 outright, so
     * `0` becomes this controller's own readable "no such grant" rather than an HTTP 500.
     */
    private function numericId(string $id): int
    {
        return ctype_digit($id) ? (int) $id : 0;
    }
}
