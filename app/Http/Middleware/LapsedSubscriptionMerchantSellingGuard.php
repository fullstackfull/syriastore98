<?php

namespace App\Http\Middleware;

use App\Models\Plan;
use App\Models\User;
use App\Support\Saas\SubscriptionLifecycle;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * SAAS-004 — NO NEW SALE FROM THE MERCHANT'S OWN SIDE EITHER, ONCE THE GRACE PERIOD HAS PASSED.
 * =================================================================================================
 *
 * THE DECISION THIS CLASS IMPLEMENTS, AND IT IS A DECISION RATHER THAN A DERIVATION.
 *
 * `docs/development/phase-6/PHASE-06-SAAS-004-SELLING-POLICY-QUESTION.md` stated the question for
 * nine days: after the grace period, should a merchant still be able to create an order from the
 * merchant panel, the admin app, the POS till, or the exchange/replacement path? It listed three
 * candidate answers and named the third — *gate new sales, not obligations* — as "the option
 * engineering would propose if asked".
 *
 * **DECIDED (Phase 06, 2026-12-06): gate the three NEW-SALE writers; leave the one that completes
 * an obligation already incurred.** In the project's tie-break order:
 *
 *  1. *Master Plan completeness.* `SAAS-004` is «تقييد البيع الجديد بعد انتهاء فترة السماح» —
 *     restrict NEW SELLING. Gating only the storefront reduces the requirement to a storefront
 *     inconvenience, which the owner-facing document says in as many words: *"a merchant can then
 *     keep trading indefinitely by taking orders through the panel or the till"*. Leaving it
 *     ungated therefore leaves an approved requirement substantially unbuilt.
 *  2. *Customer and merchant interests.* The exchange path is the one where refusing hurts a
 *     SHOPPER rather than the merchant: `OrderReplacement::cancelAndReplace()` runs after the
 *     customer has handed goods back, so a refusal strands somebody while the platform holds both
 *     the money and the goods. It stays open, and it creates no new revenue, so nothing is lost by
 *     leaving it open.
 *  3. *Financial correctness.* A panel, app or POS order is a sale the merchant collects money for
 *     on a subscription they have not paid for — fourteen days past expiry, after the owner's own
 *     `J27` period. The POS counter case the document raises is real and is answered by what the
 *     merchant sees: this refusal names the lapse and links to renewal, so the merchant can clear
 *     it from the till in the time it takes to pay. The shopper-facing storefront refusal
 *     deliberately says nothing about billing; this one deliberately says everything, because the
 *     merchant is the party who can fix it. That asymmetry is requirement 2 of the document's
 *     "what a decision needs to say".
 *
 * The fourth question the document asks — the vendored
 * `LotteryPrizes/LotteryResultController::store` — is **out of scope**, not deferred:
 * `packages/workdo/` is not edited here, and a guard added to a route this repository does not
 * declare would be an edit to a vendored module.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A SECOND MIDDLEWARE AND NOT THE STOREFRONT ONE.
 * -------------------------------------------------------------------------------------------------
 *
 * `LapsedSubscriptionSellingGuard` resolves the store **from the route segment**, because a
 * storefront request carries no merchant principal: CLAUDE.md records that `auth()->user()` reads
 * the `web` guard and is null for a shopper. These four doors are the opposite shape — they carry
 * an authenticated merchant or staff principal and, in two cases, a **caller-supplied
 * `store_id`**. `Api\DashboardController::createOrderViaApi()` reads `$request->query('store_id')`
 * and validates only that the row exists, so the storefront guard's slug resolution has no
 * analogue here and a predicate built from that input would be no tenant check at all — the shape
 * CLAUDE.md records producing four separate defects.
 *
 * So this guard derives the subscription from the **authenticated principal**, resolved to its
 * tenant root through `User::creatorId()`: a staff member's selling right is their merchant's.
 * Nothing the caller supplies is read.
 *
 * -------------------------------------------------------------------------------------------------
 * THE REFUSAL ENVELOPE IS THE ONE THE PRODUCT ALREADY HAS, DELIBERATELY.
 * -------------------------------------------------------------------------------------------------
 *
 * An API door gets `{status: false, message, data: []}` at HTTP **403**, byte-identical to
 * `LapsedSubscriptionSellingGuard`'s. That is not an endorsement of the envelope: §4a of the owner
 * document records that it differs from `ApiResponser::error()`'s `{status: 0}` at 200 and leaves
 * the choice to the owner as a public-API question. Emitting a *different* shape here would make
 * that one question into two, so a subscription refusal has one shape across the product and the
 * owner's §4a decision moves both doors at once.
 *
 * **NEVER 401.** The shipped Flutter client force-clears its session on any 401
 * (`lib/network/network.dart`'s `_handleUnauthorized`), so a billing refusal must not be one. 403
 * is not that signal, and `createOrderViaApi` already answers 422 on validation, so a non-200 from
 * this path is not a new class of answer for the app.
 *
 * -------------------------------------------------------------------------------------------------
 * THE MEDIUM IS DECIDED BY THE ROUTE, NEVER BY THE CALLER'S HEADER FIRST.
 * -------------------------------------------------------------------------------------------------
 *
 * The same rule `GAP-1403` (g) closed on the storefront guard, and the same reason: the `api`
 * middleware group has no `StartSession`, so `redirect()->back()` on an API door is a 302 to `/`
 * and a flash nobody can read. `isApiDoor()` asks the matched route.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY UNREADABLE CASE ADMITS THE SALE.
 * -------------------------------------------------------------------------------------------------
 *
 * No principal, a principal that is not a merchant tenant, an unreadable tenant root, an
 * unconfigured grace period: all answer "not restricted". `SubscriptionLifecycle`'s own docblock
 * gives the reason and it holds here — *"a wrongly-permitted sale is recoverable where a wrongly
 * refused one is lost"*. A platform operator is not a merchant tenant and is never refused by this
 * guard; `helper.php` grants a `super admin` every module regardless of any plan row, so there is
 * no operator subscription for this to be about.
 */
class LapsedSubscriptionMerchantSellingGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->restricts()) {
            return $next($request);
        }

        /*
         * THE MERCHANT IS THE PARTY WHO CAN FIX THIS, so unlike the shopper-facing refusal this one
         * names the cause. Requirement 2 of the owner document's "what a decision needs to say".
         */
        $message = __('Your subscription has ended and the grace period has passed, so new orders cannot be created. Renew your plan to start selling again.');

        if ($this->isApiDoor($request) || $request->expectsJson() || $request->ajax()) {
            return response()->json([
                'status' => false,
                'message' => $message,
                'data' => [],
            ], 403);
        }

        return redirect()->back()->with('error', $message);
    }

    /**
     * Does the acting principal's own subscription restrict new selling?
     *
     * Read from the authenticated principal only. `auth()->user()` is the `web` guard, which is
     * what both the panel session and `CustomAuth`'s `User`-tokenable branch populate — the admin
     * app's token logs its owner into `web`, so one read covers the panel, the POS and the app.
     */
    private function restricts(): bool
    {
        /*
         * SAAS-004 ACTIVATION IS THE OWNER'S, so enforcement is gated behind a flag that DEFAULTS
         * TO FALSE (config/saas.php, env `SAAS_MERCHANT_SELLING_GATE`). The guard is WIRED to the
         * new-sale doors but INERT in production until the owner activates it. This fails to inert,
         * the same direction as every other unreadable case below — a wrongly-permitted sale is
         * recoverable where a wrongly-refused one is lost — so a missing or malformed flag value
         * cannot start refusing sales. Dev/test flips it on (config(['saas.merchant_selling_gate_active' => true])).
         */
        if (! config('saas.merchant_selling_gate_active', false)) {
            return false;
        }

        $actor = auth()->user();

        if (! $actor instanceof User) {
            return false;
        }

        $owner = $this->tenantRoot($actor);

        if (! $owner instanceof User) {
            return false;
        }

        return SubscriptionLifecycle::restrictsNewSelling($owner, Plan::find($owner->plan_id));
    }

    /**
     * The account whose subscription governs this actor.
     *
     * `creatorId()` is `$this->id` for a type-`admin` or `super admin` row and `created_by`
     * otherwise. An unreadable root answers null, which admits the sale: see the class docblock.
     * `SubscriptionLifecycle::stateFor()` applies the `type == 'admin'` test itself, so an operator
     * or a row that is not a merchant tenant is answered `NOT_A_MERCHANT` there rather than here —
     * one spelling of that predicate, in the class that owns it.
     */
    private function tenantRoot(User $actor): ?User
    {
        $rootId = $actor->creatorId();

        if ((int) $rootId === (int) $actor->getKey()) {
            return $actor;
        }

        return User::find($rootId);
    }

    /**
     * Is the matched route an API door?
     *
     * THE SAME QUESTION, ASKED THE SAME WAY, as `LapsedSubscriptionSellingGuard::isApiDoor()` —
     * `gatherMiddleware()` naming `api`, with the decoded path only as the no-route fallback. Its
     * docblock records why the route key rather than `$request->is('api/*')`, including a predicted
     * bypass measured and REFUTED; a second, differently-spelled copy of the same predicate is the
     * divergence class that paragraph exists to remove, so this is not a new spelling of it.
     */
    private function isApiDoor(Request $request): bool
    {
        $route = $request->route();

        if ($route !== null) {
            return in_array('api', (array) $route->gatherMiddleware(), true);
        }

        return $request->is('api/*');
    }
}
