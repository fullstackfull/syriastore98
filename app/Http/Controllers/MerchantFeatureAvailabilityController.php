<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Control\MerchantFeatureExplanations;
use App\Support\Help\ContextualHelp;

/**
 * PHASE 06 `CTRL-001` / OWNER RULING `J47` — THE MERCHANT READS WHAT THEIR OWN ACCOUNT HAS.
 * =================================================================================================
 *
 * > `J47` — Keep internal pilot membership details private **unless explicitly intended for
 * > merchant disclosure**. Merchants should receive accurate explanations of their available
 * > features without exposing internal operational targeting.
 *
 * `App\Support\Control\MerchantFeatureExplanations` carries the whole of the disclosure reasoning:
 * why the screen reads four new merchant-facing columns rather than the operator's own `label`, why
 * the explanation vocabulary is exactly two sentences, and what the design can and cannot hide.
 * This controller is the one thing that reads it, and it owns exactly two decisions.
 *
 * -------------------------------------------------------------------------------------------------
 * DECISION ONE: THE STORE IS DERIVED FROM THE PRINCIPAL, AND NOTHING ELSE IS READ FROM THE REQUEST.
 *
 * `index()` takes no arguments. There is no `$request`, no store id, no key and no filter — so
 * there is nothing a caller can supply that reaches the availability answer. CLAUDE.md records a
 * tenant predicate built from caller input as the cause of four separate defects, and
 * `MerchantFeatureExplanations` records what one would cost HERE specifically: a merchant who could
 * pass a store id would read another tenant's availability, which is a tenant breach and the
 * targeting disclosure `J47` forbids, in one request.
 *
 * THE PRINCIPAL IS READ FROM THE `web` GUARD BY NAME, **AND SO IS THE STORE, WHICH THIS PARAGRAPH
 * USED TO GET HALF RIGHT.** `auth()->user()` is the DEFAULT guard, which `CustomAuth` sets from a
 * token's TOKENABLE CLASS — so a defaulted read could hand this handler a `Customer`, and
 * `getCurrentStore()` would then look that customer's primary key up in `stores.created_by`.
 * CLAUDE.md records exactly that confusion storing a shopper's uploads in a folder no store's id is
 * part of. The first form of this handler named the guard for the principal and then called a BARE
 * `getCurrentStore()`, which reads the default guard — the very read this paragraph disclaims. The
 * id is passed now, so the helper reads no guard at all.
 *
 * **AND THE OPERATOR RESOLVES NO STORE, BECAUSE `getCurrentStore()` ANSWERS A HARDCODED `1`.** For
 * `type === 'super admin'` with no `current_store` the helper returns the literal `1`, so this
 * handler showed the platform operator STORE 1'S availability — a merchant's tenant they do not
 * own. `AnnouncementAudience::readerContext()` refuses to resolve a store for the operator
 * specifically over that literal, and `PlatformMaintenanceController` and
 * `PlatformReleaseNotesController` each record it in their own docblocks, so this was the one place
 * in the change that reasoned about the trap and then walked into it. The operator now reads the
 * empty state, which is one of the three situations decision two below already covers: there is no
 * merchant account for an availability answer to be about.
 *
 * AND THE PRINCIPAL IS TESTED HERE, NOT INFERRED FROM THE ROUTE GROUP, because CLAUDE.md records
 * that a handler check behind an `abort()`ing middleware is invisible to an HTTP test. A redirect
 * rather than `abort(403)`, keyed on a REASON rather than a status: there is no "not found" branch
 * here — the list is never missing — so the test asserts the LANDED PATH, the sign-in screen.
 * `MerchantAnnouncementController` records the identical choice.
 *
 * -------------------------------------------------------------------------------------------------
 * DECISION TWO: AN EMPTY LIST IS A REAL ANSWER AND THE VIEW SAYS SO WITHOUT GUESSING WHY.
 *
 * Three different situations produce no rows — the operator has disclosed no feature at all, this
 * store has no merchant-visible feature governed, or no store resolved — and the screen must not
 * try to distinguish them for the merchant, because two of the three are internal facts. One empty
 * state, in the merchant's own terms. The DISTINCTION still exists where it belongs: the operator's
 * own screen shows which flags carry merchant-facing copy.
 *
 * GET ONLY. Nothing here writes, and a merchant cannot opt into or out of a feature from this
 * screen: availability is the operator's decision and a control that implied otherwise would be a
 * worse answer than none.
 */
class MerchantFeatureAvailabilityController extends Controller
{
    public function index()
    {
        $merchant = auth('web')->user();

        if (! $merchant instanceof User) {
            return redirect()->route('login');
        }

        /*
         * THE OPERATOR FIRST, AND THEN THE ID IS PASSED. Both halves are in the class docblock:
         * `getCurrentStore()` answers the literal `1` for a `super admin` with no `current_store`,
         * and a BARE call reads the DEFAULT guard rather than the `web` principal just resolved.
         */
        $storeId = UserPolicy::isOperator($merchant) ? null : getCurrentStore($merchant->id);

        return view('features.index', [
            'features' => MerchantFeatureExplanations::forStore(
                empty($storeId) ? null : (int) $storeId,
                $this->locale($merchant)
            ),
        ]);
    }

    /**
     * The reader's language.
     *
     * `app()->getLocale()` is what `SetLocate` already resolved for this request — session, cookie,
     * then `users.language` — so the panel's own answer is reused rather than a second rule written
     * beside it. `ContextualHelp::normaliseLocale()` folds it to one of the two the columns exist
     * for, and accepts a regional tag.
     */
    private function locale(User $merchant): string
    {
        $locale = (string) app()->getLocale();

        return ContextualHelp::normaliseLocale(
            $locale !== '' ? $locale : (string) ($merchant->language ?? '')
        );
    }
}
