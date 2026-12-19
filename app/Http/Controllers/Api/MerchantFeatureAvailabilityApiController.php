<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\MerchantFeatureAvailabilityController;
use App\Models\User;
use App\Support\Control\MerchantFeatureExplanations;
use App\Support\Help\ContextualHelp;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `GAP-1045` / `CTRL-001` / OWNER RULING `J47` — WHAT THIS ACCOUNT HAS, ON THE PHONE.
 * =================================================================================================
 *
 * > `J47` — Keep internal pilot membership details private **unless explicitly intended for
 * > merchant disclosure**. Merchants should receive accurate explanations of their available
 * > features without exposing internal operational targeting.
 *
 * `my-features` shipped on the WEB only, and `GAP-1045` records the consequence: a merchant who
 * only uses the app notices their panel differs from a neighbour's and has nothing at all to read
 * about why. The ruling says *"merchants should receive accurate explanations"* — not "merchants
 * who use a browser" — so this door is the second half of the same sentence.
 *
 * `App\Support\Control\MerchantFeatureExplanations` carries the whole of the disclosure reasoning
 * and is the ONE thing that decides what may be said. This controller adds no vocabulary, no
 * sentence and no rule of its own; it owns the same two decisions its web twin owns, and it reaches
 * the first of them by CALLING the twin rather than restating it.
 *
 * -------------------------------------------------------------------------------------------------
 * DECISION ONE: THE STORE IS DERIVED FROM THE PRINCIPAL BY THE WEB TWIN'S OWN PREDICATE.
 *
 * `MerchantFeatureAvailabilityController::availabilityStoreIdFor()` is that predicate, promoted to
 * `public static` in the change that added this door for exactly this call. It has three limbs and
 * their ORDER is the control: `getCurrentStore()` answers the literal `1` for a `super admin` with
 * no `current_store` — which once showed the platform operator STORE 1'S availability, a merchant's
 * tenant they do not own — while an operator who DELIBERATELY switched into a store is not that
 * case and reads it like every other panel screen. Re-deriving those limbs here is the drift
 * CLAUDE.md records as *"two correct copies drift"*; calling the twin means the trap is reasoned
 * about once.
 *
 * **NOTHING IN THIS HANDLER READS AN IDENTIFIER FROM THE REQUEST.** There is no store id, no key and
 * no filter — only `lang`, which selects between two repository locales. CLAUDE.md records a tenant
 * predicate built from caller input as the cause of four separate defects, and
 * `MerchantFeatureExplanations` records what one would cost HERE specifically: a merchant who could
 * pass a store id would read another tenant's availability, which is a tenant breach and the
 * targeting disclosure `J47` forbids, in one request. `custom.auth` is not a check either — it logs
 * a token's owner into whichever guard matches the TOKENABLE CLASS, so a shopper's and a driver's
 * token both pass it while `auth('web')` stays null.
 *
 * THE AUTHORISATION IS THE WEB SCREEN'S, REUSED RATHER THAN RE-DECIDED: an authenticated `User`,
 * tested here with `instanceof` because CLAUDE.md records that a handler check behind an
 * `abort()`ing middleware is invisible to an HTTP test. **A PERMISSION WOULD BE A DIFFERENT GATE,
 * NOT A SAFER ONE** — a merchant mints their own roles through the product, and `isAbleTo()` alone
 * refuses the platform operator, who has no super-admin bypass. The web twin gates on identity, so
 * this does.
 *
 * -------------------------------------------------------------------------------------------------
 * DECISION TWO: AN EMPTY LIST IS A REAL ANSWER AND THE PAYLOAD DOES NOT SAY WHY.
 *
 * Three different situations produce no rows — the operator has disclosed no feature at all, this
 * store has no merchant-visible feature governed, or no store resolved — and **two of the three are
 * internal facts**, so the payload carries no discriminator between them. A key such as `has_store`
 * or `nothing_disclosed` would reintroduce at the API exactly the distinction the web screen was
 * built not to draw. The app shows one empty state, in the merchant's own terms.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THE PAYLOAD CARRIES, AND WHY `sentence` TRAVELS BESIDE `explanation`.
 *
 * `explanation` is one of exactly TWO stable identifiers, so the app can style "you have this" and
 * "you do not" differently without parsing prose. `sentence` is the same outcome rendered in the
 * language the app asked for, so a copy of the app that does not yet know a wording change still
 * shows the right words — and an installed copy that compiled the sentences in would otherwise show
 * stale ones for as long as the merchant never updates.
 *
 * **AND `key` IS ABSENT, WHICH IS THIS DOOR'S SHARE OF `J47` RATHER THAN AN OVERSIGHT.**
 * `MerchantFeatureExplanations` removed the operator's own flag `key` from the merchant payload
 * rather than guarding it at the view, and its docblock names the reason: keeping it and asserting
 * one sink *"licenses the string to travel through the next one — an `@json($features)` for a filter
 * box, or the Flutter endpoint `GAP-1045` records as missing"*. This IS that endpoint. The key is
 * validated only as `max:64|regex:/^[A-Za-z0-9._-]+$/`, so `early-access-checkout-ring-7` is a legal
 * key and discloses a ring exactly as an internal `label` would. The merchant identifies a feature
 * by the words the operator wrote for them.
 *
 * -------------------------------------------------------------------------------------------------
 * THE REFUSAL IS A 200 WITH `status: 0`, never a 401: CLAUDE.md records that the shipped app forces
 * a logout on any 401, so a driver's token touching this path would log a merchant out of the app.
 * GET only — availability is the operator's decision and a control implying otherwise would be a
 * worse answer than none.
 */
class MerchantFeatureAvailabilityApiController extends Controller
{
    use ApiResponser;

    public function index(Request $request): JsonResponse
    {
        $merchant = auth('web')->user();

        if (! $merchant instanceof User) {
            return $this->error([], __('You do not have permission to perform this action.'));
        }

        $locale = $this->locale($request, $merchant);

        return $this->success([
            'locale' => $locale,
            'features' => $this->rows($merchant, $locale),
        ], 'features');
    }

    // =============================================================================================
    // internals
    // =============================================================================================

    /**
     * The features this account has been TOLD ABOUT, each with whether it is available.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(User $merchant, string $locale): array
    {
        $features = MerchantFeatureExplanations::forStore(
            MerchantFeatureAvailabilityController::availabilityStoreIdFor($merchant),
            $locale
        );

        $out = [];

        foreach ($features as $feature) {
            $outcome = (string) $feature['explanation'];

            $out[] = [
                'name' => (string) $feature['name'],
                'description' => (string) $feature['description'],
                'available' => (bool) $feature['available'],
                'explanation' => $outcome,
                /*
                 * THE LOCALE IS PASSED TO `__()` EXPLICITLY, AND THAT IS NOT DECORATION.
                 *
                 * `__()` resolves against the APPLICATION locale, which on an API request is
                 * whatever `SetLocate` settled on for the principal -- not what the app asked for.
                 * Without the third argument an Arabic-set app whose merchant's `users.language`
                 * still says `en` would read an English sentence beside an Arabic feature name, in
                 * the same row. `sentenceFor()` rather than indexing the constant, so an unknown
                 * outcome cannot print as its own identifier: `__()` returns its argument when
                 * nothing is declared.
                 */
                'sentence' => __(MerchantFeatureExplanations::sentenceFor($outcome), [], $locale),
            ];
        }

        return $out;
    }

    /**
     * The reader's language: what the app asked for if the platform ships it, else their panel
     * setting. See `Api\MerchantReleaseNotesApiController::locale()` for the whole argument — the
     * app's language is a DEVICE choice the server cannot otherwise know, and this selects between
     * the two locales the merchant-facing columns exist for and nothing else.
     */
    private function locale(Request $request, User $merchant): string
    {
        $asked = $request->query('lang');
        $asked = is_string($asked) ? trim($asked) : '';

        if ($asked !== '') {
            return ContextualHelp::normaliseLocale($asked);
        }

        return ContextualHelp::normaliseLocale((string) ($merchant->language ?? ''));
    }
}
