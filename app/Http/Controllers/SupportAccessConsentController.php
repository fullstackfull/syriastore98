<?php

namespace App\Http\Controllers;

use App\Models\Store;
use App\Models\User;
use App\Support\SupportAccess\SupportAccessConsent;
use App\Support\SupportAccess\SupportAccessGrants;
use App\Support\SupportAccess\SupportAccessTrail;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

/**
 * `SUPPORT-004` / `J30` — THE MERCHANT'S CONSENT SCREEN. "بموافقة التاجر", MADE REACHABLE.
 * =================================================================================================
 *
 * The owner answered `J30` on 2026-11-30: **"Measure first, then enforce."** This controller is the
 * consent half. The mechanism has had `consent()` since 2026-11-26 and no page on which a merchant
 * could use it, which `PHASE-06-SUPPORT-ACCESS-OWNER-QUESTIONS.md` named first under *What is NOT
 * built*: *"there is no page on which a merchant sees a pending request, its reason, its scope and
 * its expiry, and grants or refuses it."*
 *
 * ENFORCEMENT IS NOT TOUCHED. `config('support_access.enforce')` stays `false`, this file never
 * reads it, and no branch here behaves as though it were true. Consent recorded through this screen
 * makes a grant LIVE for the gate that already consults it — that is the mechanism working, not
 * enforcement switched on, and the difference is that an operator with no consent is still admitted
 * (with a `support_access_ungranted` row, which is what the measurement counts).
 *
 * -------------------------------------------------------------------------------------------------
 *  EVERY HANDLER DERIVES ITS TENANT FROM THE PRINCIPAL. THERE IS NO `$request->store_id` HERE.
 * -------------------------------------------------------------------------------------------------
 *
 * `SupportAccessConsent` resolves the store set from `UserPolicy::merchantTenantRoot()` and the
 * grant from that set — so the one value this controller takes from the request is the grant's id,
 * and it is read as an integer and FILTERED by a predicate derived from the signed-in user. A
 * predicate built from caller-supplied input is not a tenant check (CLAUDE.md: four separate
 * defects directly, and thirty-one more in the `custom.auth` variant).
 *
 * `Auth::guard('web')` EXPLICITLY, never `auth()->user()`. The default guard is what `CustomAuth`
 * can leave set to `customers` or `deliveryboy`, and a `Customer` is not a `User`: the predicate
 * refuses a non-`User` principal, but reading the right guard is what makes the refusal about the
 * right person rather than about a null.
 *
 * -------------------------------------------------------------------------------------------------
 *  403 FOR THE WRONG PERSON, 404 FOR THE WRONG GRANT, AND THE DISTINCTION IS DELIBERATE
 * -------------------------------------------------------------------------------------------------
 *
 *   403   the principal may not use this screen at all — the operator, a staff member, a demoted
 *         merchant. It is a statement about them and discloses nothing about any grant.
 *   404   the grant is not theirs. A 403 would confirm that a grant with that id exists and that
 *         somebody has asked for access to somebody's store, which is itself a disclosure.
 *
 * 403 AND NEVER 401 for a signed-in principal who may not: repo B's `lib/network/network.dart` maps
 * any 401 to a forced logout that clears stored preferences.
 *
 * NO ROUTE-MODEL BINDING, deliberately. `SupportAccessGrant` carries no `StoreScope` (see the
 * model — the usual reader is the platform operator, for whom a scope would be wrong), so a binding
 * would resolve EVERY tenant's grants and the authorization would be a separate statement somebody
 * could forget. The lookup is the authorization here, in one call.
 *
 * WHAT THIS CONTROLLER DOES NOT HAVE: a way to REQUEST access. `SupportAccessGrants::request()`
 * admits the store's own merchant as well as the operator, so a merchant-initiated request is a
 * real flow — but the operator-facing request and approval screens are not built either
 * (`PHASE-06-SUPPORT-ACCESS-OWNER-QUESTIONS.md`, *What is NOT built*, items 2 and 3), and a
 * merchant who can request their own access with nobody to answer it would be a door to nowhere.
 */
class SupportAccessConsentController extends Controller
{
    /**
     * THE MERCHANT'S OWN SCREEN: who has asked for access to my store, and what did I answer?
     */
    public function index(Request $request)
    {
        $user = Auth::guard('web')->user();

        if (! SupportAccessConsent::permits($user)) {
            abort(403);
        }

        $grants = SupportAccessConsent::grantsFor($user);

        /*
         * `SUPPORT-004` — THE TRAIL, PER GRANT, BUILT HERE AND KEYED ON THE GRANT'S OWN ID.
         *
         * Built in the controller rather than in the view because a view that read it would be a
         * database read per card with no predicate anybody reviews. Every grant in `$grants` has
         * already been confined to this principal's own stores by
         * `SupportAccessConsent::grantsFor()`, and {@see SupportAccessTrail::forGrant()} takes the
         * ROW rather than an id, so the trail cannot be pointed at a grant the merchant does not
         * own — not even by a later edit that passed an id from somewhere else.
         *
         * WHY IT IS HERE AT ALL: the rows existed and nothing read them to the merchant.
         * `SupportAccessGrants::recordUse()` records one row per use so that *"a merchant asking
         * 'what did support do with the access I gave them' gets a list rather than a yes"*, and
         * until now this screen answered with a tally and a date under a sentence promising a
         * record. The only reader of those rows in `app/` was an operator-facing console report.
         */
        $trails = [];

        foreach ($grants as $grant) {
            $trails[(int) $grant->id] = SupportAccessTrail::forGrant($grant);
        }

        return view('support_access.consent', [
            'grants' => $grants,
            'trails' => $trails,
            /*
             * The store NAMES, for a merchant who owns more than one. Read over the principal's own
             * store ids rather than over the grants' `store_id` values, so a grant naming a store
             * this principal does not own could not pull that store's name onto the page — the
             * predicate is already in `storeIdsFor()`, and this read does not widen it.
             */
            'storeNames' => Store::withoutGlobalScopes()
                ->whereIn('id', SupportAccessConsent::storeIdsFor($user))
                ->pluck('name', 'id'),
        ]);
    }

    /** The merchant consents. `SUPPORT-004`'s "بموافقة التاجر". */
    public function consent(Request $request, string $grant)
    {
        return $this->answer($request, $grant, true);
    }

    /** The merchant withholds, or withdraws. The counterpart, and as reachable as consenting. */
    public function revoke(Request $request, string $grant)
    {
        return $this->answer($request, $grant, false);
    }

    /**
     * ONE BODY FOR BOTH ANSWERS, because the gate, the lookup and the refusal are identical and
     * only the write differs. Two copies of this would be two places for the predicate to drift.
     *
     * `answer()` AND NOT `decide()`, WHICH IT WAS CALLED FIRST AND WHICH BROKE SOMEBODY ELSE'S
     * CENSUS. `ConsentLedgerCensusTest::test_the_gate_is_called_only_from_the_listed_seams` greps
     * `app/` for `->decide()` as the proxy for "a caller of `MarketingSendGate::decide()`", and a
     * string census cannot tell that call from `$this->decide()` on an unrelated class — so this
     * controller was reported as a third marketing send seam, in the REQUIRED Unit gate. The
     * census is right to be conservative and is not this feature's to amend; renaming is the
     * honest fix, and `answer` is the better word anyway: the merchant is answering a request.
     * (`SupportAccessGrants::decide()`, the emergency-approval writer, is called statically and so
     * never matched.)
     */
    private function answer(Request $request, string $grant, bool $consenting)
    {
        $user = Auth::guard('web')->user();

        if (! SupportAccessConsent::permits($user)) {
            abort(403);
        }

        $found = SupportAccessConsent::grantFor($user, $this->numericId($grant));

        if ($found === null) {
            abort(404);
        }

        /** @var User $user */
        $allowed = $consenting
            ? SupportAccessConsent::isConsentable($found)
            : SupportAccessConsent::isWithdrawable($found);

        /*
         * THE SAME PREDICATE THE VIEW DREW THE CONTROL FROM. Reached when the state changed between
         * the page being rendered and the button being pressed — or when the control was forged,
         * which for the emergency path is the case that matters: `SUPPORT-005` authorises emergency
         * access by approvals INSTEAD of consent, and this refusal is what keeps a posted form from
         * collapsing the two paths.
         */
        if (! $allowed) {
            return redirect()->route('support-access.index')->with(
                'error',
                $consenting
                    ? __('That request can no longer be consented to.')
                    : __('That access has already ended.')
            );
        }

        try {
            if ($consenting) {
                SupportAccessGrants::consent($found, $user);
            } else {
                SupportAccessGrants::revoke($found, $user);
            }
        } catch (InvalidArgumentException $refusal) {
            /*
             * THE WRITER'S OWN MESSAGES ARE DEVELOPER ENGLISH AND ARE NOT SHOWN. They name the
             * clause that refused, which is right for a log and wrong for a merchant's screen: they
             * are untranslated, so an Arabic reader would get an English sentence with no error and
             * no log line — the quietest failure this project records. The pre-checks above are the
             * paths a merchant can actually be on; this is the race and the forged control.
             */
            return redirect()->route('support-access.index')->with(
                'error',
                __('That answer could not be recorded. Please reload this page and try again.')
            );
        }

        return redirect()->route('support-access.index')->with(
            'success',
            $consenting
                ? __('Support access is allowed until the time shown.')
                : __('Support access has been ended.')
        );
    }

    /**
     * A route segment read as an id, or 0.
     *
     * `0` AND NOT THE RAW STRING, for `KycVerificationController::numericId()`'s measured reason:
     * `whereKey('abc')` on SQLite matches a row whose id is 0, and on MySQL compares a string to an
     * integer with the engine's own coercion. An id that is not a run of digits is not an id, and
     * `0` is never a primary key here — `SupportAccessConsent::grantFor()` refuses it outright.
     */
    private function numericId(string $id): int
    {
        return ctype_digit($id) ? (int) $id : 0;
    }
}
