<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\OrderPickListController;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Support\Orders\ReturnInspectionQueue;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * `RET-002` — THE RETURN-INSPECTION WORKLIST ON A PHONE. EVERY RETURNED LINE OF THIS STORE.
 * =================================================================================================
 *
 * The merchant web panel has had the return-inspection queue since `RET-002`
 * ({@see \App\Http\Controllers\OrderReturnQueueController}) — the one screen that lists every
 * returned line across orders and whether each has been inspected yet. The admin API had NO door and
 * the admin app NO screen: a merchant standing at the counter with a returned parcel could open one
 * order at a time but could not see the store's worklist. This is that door, and it reuses the
 * existing builder entirely — {@see ReturnInspectionQueue::forStore()} — inventing nothing.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DATA, NOT THE DOCUMENT — AND IT IS THE SAME BUILDER THE WEB TWIN RENDERS
 * -------------------------------------------------------------------------------------------------
 *
 * The web twin renders `order.return-queue`, a Blade worklist. This returns the SAME
 * `ReturnInspectionQueue::forStore()` array as JSON, so the app lays the worklist out natively and
 * the two surfaces cannot disagree about what is in the queue, because they call one builder. The
 * builder's five documented properties carry over unchanged — crucially its property (2): **NO
 * ORDER-LEVEL FIGURE IS DERIVED PER ROW.** No refund total, no credit, no entitlement; a line
 * carries only `product_id`, `variant_id`, `quantity`, a name, `verdict` and `condition`.
 * `RefundIntegrityService` owns every money question and a second answer to one is `ARCH-002`'s
 * parallel engine. So NO MONEY TRAVELS ON THIS DOOR, by construction of the builder it calls.
 *
 * -------------------------------------------------------------------------------------------------
 * THE AUTHORIZATION, LIMB FOR LIMB FROM THE WEB TWIN
 * -------------------------------------------------------------------------------------------------
 *
 *   1. **OPERATOR FIRST.** `permissions_as_gates => false`, so `@can()` and `$user->can()` are
 *      ALWAYS false here and `isAbleTo()` ALONE REFUSES THE PLATFORM OPERATOR. {@see UserPolicy::isOperator()}
 *      decides the operator by the `users.type` string, exactly as the order policy does.
 *   2. **THEN `Manage Order`**, the SAME permission the web twin's `permits()` requires — not a
 *      narrower read name, because this worklist exists to drive inspection (a write through
 *      `order.return.inspection`), and the builder's property (5) is that the screen's gate is never
 *      wider than the gate of the door whose controls it offers. It is a seeded name, so no new row
 *      is introduced.
 *   3. **THEN THE STORE, FROM THE PRINCIPAL AND NEVER FROM THE REQUEST.** {@see AdminApiStore::forPrincipal()}
 *      resolves the merchant's own store (and, for an operator, only a store the operator has
 *      selected — never store 1 by a hard-coded literal, GAP-223(b)). CLAUDE.md: a predicate built
 *      from caller-supplied input is not a tenant check. The builder then store-scopes its own
 *      Eloquent read, which is the whole tenancy control because `Order` carries no `StoreScope`.
 *
 * **`custom.auth` IS NOT THE GATE.** It logs a token's owner into the guard matching the TOKENABLE
 * CLASS, so a `Customer`'s and a `DeliveryBoy`'s token both PASS it while `auth('web')` stays null —
 * and a `Customer` token takes the SAFE branch of the shape that produced thirty-one measured
 * defects here, so all three kinds are driven by `Tests\Feature\Commerce\OrderReturnQueueApiDoorTest`.
 *
 * -------------------------------------------------------------------------------------------------
 * READ ONLY, AND EVERY REFUSAL IS HTTP 200 + `status: 0`
 * -------------------------------------------------------------------------------------------------
 *
 * It writes nothing. Recording a verdict stays with `order.return.inspection` and its own gate; this
 * door only reads the worklist. **NEVER A 401 ON ANY PATH**, because the shipped app force-clears its
 * session on one. The two refusal sentences are the pick-list web twin's own read refusals, imported
 * rather than re-typed, and translated into the MERCHANT's language through
 * {@see StockHoldPayload::phraseFor()} with {@see AdminApiStore::locale()} — `__()` here would answer
 * `config('app.locale')` because `SetLocate` runs on the `web` group only.
 *
 * @see \App\Http\Controllers\OrderReturnQueueController  the web twin this mirrors
 * @see \App\Support\Orders\ReturnInspectionQueue         the one builder both doors call
 */
class OrderReturnQueueApiController extends Controller
{
    use ApiResponser;

    /** The permission the web twin's worklist requires. No new name is introduced. */
    public const PERMISSION = 'Manage Order';

    /** A caller who is not an authorised merchant/operator for this store. */
    private const OUTCOME_NOT_AUTHORISED = 'not_authorised';

    /** An operator who has selected no store, or a principal that resolves to none. */
    private const OUTCOME_NO_STORE = 'no_store';

    /**
     * `GET api/admin/order-returns` — the return-inspection worklist for the merchant's store.
     *
     *     return_state   optional; narrow to one state (1 = requested, 2 = approved). Anything
     *                    outside {@see ReturnInspectionQueue::STATES} is DROPPED by the builder, not
     *                    refused, so a stale bookmark shows the unfiltered worklist.
     *     page           optional; 1-based, clamped by the builder.
     *     per_page       optional; clamped to 1..100 by the builder.
     *     store_id       optional; selects among the PRINCIPAL's own stores only {@see AdminApiStore}.
     *     lang           optional; the language the refusal sentences come back in.
     *
     * READ ONLY.
     */
    public function index(Request $request): JsonResponse
    {
        $principal = auth('web')->user();

        if (! $principal instanceof User) {
            return $this->refuse($request, null, self::OUTCOME_NOT_AUTHORISED, OrderPickListController::REFUSED_NOT_AUTHORISED);
        }

        if (! UserPolicy::isOperator($principal) && ! $principal->isAbleTo(self::PERMISSION)) {
            return $this->refuse($request, $principal, self::OUTCOME_NOT_AUTHORISED, OrderPickListController::REFUSED_NOT_AUTHORISED);
        }

        $storeId = AdminApiStore::forPrincipal($request, $principal);

        if ($storeId === null) {
            return $this->refuse($request, $principal, self::OUTCOME_NO_STORE, OrderPickListController::REFUSED_NO_STORE);
        }

        $perPage = AdminApiStore::integer($request->query('per_page'));

        $queue = app(ReturnInspectionQueue::class)->forStore(
            $storeId,
            $request->query('return_state'),
            $perPage ?? 25,
            (int) $request->query('page', 1)
        );

        return $this->success($queue, 'order_returns');
    }

    /**
     * A refusal naming its reason in a field as well as in a sentence.
     *
     * The `outcome` constant travels because a client must not branch on translated prose — a
     * `status: 0` for "you may not" and one for "no store selected" are the same envelope and
     * different facts. The phrase is the pick-list web twin's own constant — a generic order-read
     * refusal — translated into the reader's locale, so the phone and the browser describe the same
     * refusal with the same words. A non-`User` principal is passed as null here so no locale is
     * read from it.
     */
    private function refuse(Request $request, ?User $principal, string $outcome, string $phrase): JsonResponse
    {
        return $this->error(
            ['outcome' => $outcome],
            StockHoldPayload::phraseFor($phrase, AdminApiStore::locale($request, $principal))
        );
    }
}
