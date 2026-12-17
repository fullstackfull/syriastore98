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
 * **AND AN OPERATOR WITH NO STORE OF THEIR OWN RESOLVES NONE, BECAUSE `getCurrentStore()` ANSWERS A
 * HARDCODED `1`.** For `type === 'super admin'` with no `current_store` the helper returns the
 * literal `1`, so this handler showed the platform operator STORE 1'S availability — a merchant's
 * tenant they do not own. `AnnouncementAudience::readerContext()` refuses to resolve a store for the
 * operator specifically over that literal, and `PlatformMaintenanceController` and
 * `PlatformReleaseNotesController` each record it in their own docblocks, so this was the one place
 * in the change that reasoned about the trap and then walked into it. Such an operator reads the
 * empty state, which is one of the three situations decision two below already covers: there is no
 * merchant account for an availability answer to be about.
 *
 * **AND THE CLAUSE IS NARROWED TO EXACTLY THAT OPERATOR, WHICH THE FIRST FORM WAS NOT.** It read
 * `isOperator($merchant) ? null : getCurrentStore(...)` — every operator, including one who had
 * deliberately switched into a store — while the paragraph above justifies only the one the helper
 * fabricates an answer for. Code wider than its stated reason outlives whoever wrote the reason,
 * and here the wider rule is also wrong on the product: `getCurrentStore()` reads
 * `users.current_store` FIRST and only falls through to the literal when it is empty, so an
 * operator who switched never reaches the fabrication. That switch is a first-class AUDITED action
 * — `StoreController` writes the column and records `operator_store_switched`, and its own docblock
 * says the effect is that *"the whole panel then answers for that tenant"* — so suppressing it here
 * would make this the one panel screen that disagrees with the trail saying the operator entered
 * that tenant. Nothing is disclosed either way: the operator AUTHORED the merchant-facing copy and
 * the targeting, and `J47` is about what a MERCHANT may infer.
 *
 * THE NARROWER CLAUSE IS NOT A SECOND COPY OF THE HELPER'S PRECEDENCE, which is the objection
 * `AnnouncementAudience::readerContext()` records against reading `current_store` beside the helper.
 * It asks ONE question — did this operator express a store — and does not reproduce the chain that
 * follows. And it cannot straddle a stale read: CLAUDE.md records that a RAW write leaves Eloquent
 * reads, the `Cachable` cache included, serving the pre-write row, and the switch writes through
 * Eloquent (`$user->update()`), which flushes.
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

        return view('features.index', [
            'features' => MerchantFeatureExplanations::forStore(
                self::availabilityStoreIdFor($merchant),
                $this->locale($merchant)
            ),
        ]);
    }

    /**
     * WHICH STORE AN AVAILABILITY ANSWER IS ABOUT, FOR THIS PRINCIPAL — or null when there is none.
     *
     * THE OPERATOR WHOSE ANSWER WOULD BE FABRICATED FIRST, AND THEN THE ID IS PASSED. All three
     * halves are in the class docblock: `getCurrentStore()` answers the literal `1` for a
     * `super admin` with NO `current_store`; it honours `current_store` before that, so an operator
     * who switched into a store is not this case and reads that store like every other panel
     * screen; and a BARE call reads the DEFAULT guard rather than the `web` principal just
     * resolved.
     *
     * -------------------------------------------------------------------------------------------
     * `public static` BECAUSE `GAP-1045` ADDED A SECOND CLIENT, AND THE ALTERNATIVE WAS A COPY.
     *
     * `Api\MerchantFeatureAvailabilityApiController` is the Flutter half of this same screen and has
     * to resolve the same store for the same principal. CLAUDE.md records the cost of the other
     * choice twice over — *"two correct copies drift"*, and `J45`'s audience built into one of three
     * readers of its table while the other two leaked for a commit. `StocktakeController::permits()`
     * is the local precedent: the web twin's own predicate, promoted so the limb ORDER lives in one
     * place rather than being re-derived beside it.
     *
     * IT TAKES THE PRINCIPAL AND NOTHING ELSE. There is no `$request` and no store parameter here
     * either, so promoting it cannot become a door for caller input —
     * `MerchantFeatureExplanationTest::test_the_handler_reads_no_request_input_at_all` scans this
     * whole file for `$request`, `->input(` and `->query(`, and that scan now covers both clients'
     * store derivation rather than one.
     */
    public static function availabilityStoreIdFor(User $merchant): ?int
    {
        $fabricated = UserPolicy::isOperator($merchant) && empty($merchant->current_store);

        $storeId = $fabricated ? null : getCurrentStore($merchant->id);

        return empty($storeId) ? null : (int) $storeId;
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
