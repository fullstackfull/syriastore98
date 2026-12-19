<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\OrderPickListController;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\User;
use App\Policies\UserPolicy;
use App\Services\ReturnInspection;
use App\Support\Api\AdminApiStore;
use App\Support\Api\StockHoldPayload;
use App\Support\Orders\ReturnInspectionQueue;
use App\Traits\ApiResponser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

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

    /** The write door's own refusals, each a fact a client branches on rather than a sentence. */
    private const OUTCOME_ORDER_NOT_FOUND = 'order_not_found';
    private const OUTCOME_INVALID_VERDICT = 'invalid_verdict';
    private const OUTCOME_LINE_NOT_ON_ORDER = 'line_not_on_order';
    private const OUTCOME_NOT_RECORDED = 'not_recorded';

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
     * `POST api/admin/order-return-inspection` — record one line's inspection verdict.
     *
     *     order_id    required; the order (`id` accepted as the web handler's alias).
     *     product_id  required; a line of the order.
     *     variant_id  optional; the line's variant, or absent/0 for a simple product.
     *     verdict     required; one of {@see ReturnInspection::VERDICTS}'s keys.
     *     units       optional; how many units the verdict covers.
     *     notes       optional.
     *     lang        optional; the language the sentence comes back in.
     *
     * THE WEB TWIN'S OPERATION, NOT ITS URI. This mirrors {@see \App\Http\Controllers\OrderController::order_return_inspection()}
     * exactly: the order is the anchor and {@see \App\Policies\OrderPolicy::updateStatus()} is the
     * gate (operator-first, then `Manage Order`, then `sameStore`) — `Order` is in no `scoped_models`
     * list, so `Order::find()` reaches every tenant and the POLICY is the control, not a scope. The
     * verdict vocabulary, the "that item is not on this order" refusal and the upsert are
     * {@see ReturnInspection}'s, unchanged. It INVENTS NO STOCK OR REFUND SEMANTICS: recording a
     * verdict is the only write, and `ReturnInspection::record()` owns it.
     *
     * The ONE difference from the web twin is the envelope: never a 401, never a thrown
     * `AuthorizationException` (the gate is checked with `allows()`, not `authorize()`), and every
     * refusal is HTTP 200 + `status: 0` keyed on `data.outcome` — because the shipped app force-clears
     * its session on a 401 and a `Customer`'s or `DeliveryBoy`'s token both pass `custom.auth` while
     * `auth('web')` stays null.
     */
    public function recordInspection(Request $request): JsonResponse
    {
        $principal = auth('web')->user();

        /* A non-`User` principal (a shopper's or driver's token through `custom.auth`) learns
           nothing: refused before the order is resolved. */
        if (! $principal instanceof User) {
            return $this->refuse($request, null, self::OUTCOME_NOT_AUTHORISED, OrderPickListController::REFUSED_NOT_AUTHORISED);
        }

        $id = AdminApiStore::integer($request->input('order_id') ?? $request->input('id'));
        $order = $id === null ? null : Order::query()->whereKey($id)->first();

        if ($order === null) {
            return $this->refuse($request, $principal, self::OUTCOME_ORDER_NOT_FOUND, 'Something was wrong.');
        }

        /* THE GATE, as the web twin authorises — but as a boolean, so a non-owner gets the refusal
           envelope rather than a thrown 403. A foreign order (exists, not owned) is `not_authorised`;
           a missing one was `order_not_found` above: the same two different answers the web gives. */
        if (! Gate::forUser($principal)->allows('updateStatus', $order)) {
            return $this->refuse($request, $principal, self::OUTCOME_NOT_AUTHORISED, OrderPickListController::REFUSED_NOT_AUTHORISED);
        }

        $verdict = (string) $request->input('verdict');

        if (! array_key_exists($verdict, ReturnInspection::VERDICTS)) {
            return $this->refuse($request, $principal, self::OUTCOME_INVALID_VERDICT, 'Choose a condition for the returned item.');
        }

        $productId = $request->input('product_id');
        $variantId = is_numeric($request->input('variant_id')) && (int) $request->input('variant_id') > 0
            ? (int) $request->input('variant_id')
            : 0;

        if (! $this->orderCarriesLine($order, $productId, $variantId)) {
            return $this->refuse($request, $principal, self::OUTCOME_LINE_NOT_ON_ORDER, 'That item is not on this order.');
        }

        $recorded = app(ReturnInspection::class)->record(
            $order->store_id,
            $order->id,
            $productId,
            $variantId,
            $verdict,
            $principal->id,
            $request->input('units'),
            $request->input('notes')
        );

        if (! $recorded) {
            /* `record()` has already logged why. The merchant is told nothing was stored rather than
               shown a verdict that does not exist — telling them it was recorded when it was not is
               how damaged goods reach a shopper. */
            return $this->refuse($request, $principal, self::OUTCOME_NOT_RECORDED, 'The condition could not be recorded. Nothing was changed.');
        }

        $resellable = ReturnInspection::VERDICTS[$verdict];

        try {
            AuditLog::record('order.return_inspection', $order, [], [
                'order_id' => (int) $order->id,
                'product_id' => $productId,
                'variant_id' => $variantId,
                'verdict' => $verdict,
                'resellable' => $resellable,
                'via' => 'admin_api',
            ]);
        } catch (\Throwable $e) {
            Log::error('A return inspection could not be attributed; the verdict itself stands', [
                'order_id' => $order->id ?? null,
                'error' => $e->getMessage(),
            ]);
        }

        return $this->success([
            'order_id' => (int) $order->id,
            'product_id' => (int) $productId,
            'variant_id' => $variantId,
            'verdict' => $verdict,
            'resellable' => $resellable,
            'condition' => $resellable
                ? ReturnInspectionQueue::LINE_RESELLABLE
                : ReturnInspectionQueue::LINE_WITHHELD,
            'message' => StockHoldPayload::phraseFor(
                $resellable
                    ? 'Condition recorded. This item can go back on sale.'
                    : 'Condition recorded. This item will not be returned to sale.',
                AdminApiStore::locale($request, $principal)
            ),
        ], 'order_return_inspection');
    }

    /**
     * Whether a line is on the order. Mirrors {@see \App\Http\Controllers\OrderController::orderCarriesLine()}
     * — a pure scan of `product_json`, replicated here rather than shared only because the web method
     * is `private`.
     *
     * THIS IS THE SOLE LINE-MEMBERSHIP GUARD; do not weaken it on the belief that the service also
     * checks. {@see ReturnInspection::record()} rejects only a non-positive/non-numeric id
     * ({@see ReturnInspection::lineKey()}) — it does NOT verify the product is a line of THIS order.
     * A verdict recorded against a product not on the order would still stay inside the order's own
     * tenant (the row is keyed on `$order->store_id`) and could only ever WITHHOLD stock, never credit
     * it, so a gap here is not a cross-tenant or oversell hazard — but it would record a verdict for
     * a line that does not exist, which this guard exists to refuse with the precise
     * `line_not_on_order` outcome.
     */
    private function orderCarriesLine(Order $order, $productId, int $variantId): bool
    {
        if (! is_numeric($productId) || (int) $productId <= 0) {
            return false;
        }

        $lines = json_decode((string) $order->product_json, true);

        foreach (is_array($lines) ? $lines : [] as $line) {
            if (! is_array($line) || ! isset($line['product_id'])) {
                continue;
            }

            $lineVariant = isset($line['variant_id']) && is_numeric($line['variant_id'])
                ? (int) $line['variant_id']
                : 0;

            if ((int) $line['product_id'] === (int) $productId && $lineVariant === $variantId) {
                return true;
            }
        }

        return false;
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
