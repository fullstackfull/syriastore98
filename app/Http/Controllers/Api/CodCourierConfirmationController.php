<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\CodCollectionService;
use App\Services\CodSettlementRule;
use App\Traits\ApiResponser;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * THE COURIER'S OWN CONFIRMATION THAT THEY TOOK THE CASH -- `J270`, owner ruling 2026-12-03.
 * =================================================================================================
 *
 * WHY THIS FILE EXISTS. The ruling approves **option D** of
 * `docs/development/phase-4/PHASE-04-J410-COD-COLLECTOR-SUBJECT.md`'s table for collector identity:
 *
 *     "Collector identity: approve option D as the target policy, using the actual assigned
 *      courier or delivery company as part of identity resolution; identity derived from
 *      authoritative order assignment, authenticated identity and authorized collection context.
 *      ... Where required, implement the missing authorized courier confirmation surface."
 *
 * That table recorded option D as *"the strongest, and the largest: it needs a driver-side
 * recording surface, which is a product increment rather than a rule."* This is that surface, and
 * it is the half of the ruling that could not be expressed as a predicate over the existing door:
 * `CodCollectionController`'s principal is always a `users` row, so no rule written there could
 * ever produce a courier's own confirmation.
 *
 * -------------------------------------------------------------------------------------------------
 *  NOTHING ABOUT THE EVENT'S IDENTITY COMES FROM THE REQUEST
 * -------------------------------------------------------------------------------------------------
 *
 * *"Never trust a caller-selected collector type as authority."* So this handler reads no
 * `collector_type` and no `collector_id` from its caller at all:
 *
 *   collector_type     the literal `'courier'`. This door has one meaning and cannot be asked for
 *                      another, so collector-type substitution is not refused here -- it is
 *                      unexpressible.
 *   collector_id       the AUTHENTICATED courier's own id, from `auth('deliveryboy')`.
 *   recorded_by        the same id, because here the courier is both collector and recorder. That
 *                      identity is what `CodSettlementRule::collectorAuthorityRefusal()` reads as
 *                      self-confirmation.
 *   recorded_by_type   the literal `'deliveryboy'`. See `CodCollectionService::RECORDER_TYPES` for
 *                      why a derived answer would be unsafe: the `users` and `delivery_boys` id
 *                      spaces collide, and they have already collided once in this codebase.
 *   store_id           `CodCollectionService::record()` takes it from the ORDER, never from a
 *                      request and never from an ambient `getCurrentStore()`.
 *
 * The caller supplies `amount`, `collected_at` and `evidence`, each of which the service judges by
 * name -- and `amount` must settle the order's own total, so a courier cannot under-report a
 * collection into a settlement.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE PRINCIPAL, AND WHY `auth('deliveryboy')` IS ASKED DIRECTLY
 * -------------------------------------------------------------------------------------------------
 *
 * `custom.auth` resolves a Sanctum token and logs its owner into the guard matching the TOKENABLE
 * CLASS: `Customer` -> `customers`, `User` -> `web`, `DeliveryBoy` -> `deliveryboy`. So a
 * merchant's and a shopper's token both PASS that middleware while `auth('deliveryboy')` stays
 * null -- CLAUDE.md records thirty-one handlers defeated by exactly this, each shaped
 * `if (! auth('x')->user()) { $id = $request->some_id; }`. **This handler therefore has no fallback
 * branch at all**: no courier, no confirmation, and nothing is read from input in its place.
 *
 * `OrderPolicy` IS NOT ASKED, AND THAT IS NOT AN OMISSION. Its methods are typed `User $actor`, a
 * `DeliveryBoy` is not a `User` and is not a Laratrust subject, so `MerchantPermissions` answers
 * `[]` for one -- a merchant permission on a driver door refuses every driver on the platform, a
 * failure mode this project has shipped twice (`Api\DashboardController::orderDetail()`'s docblock
 * records it). The predicate here is the one the driver family already uses on its own doors: the
 * order is this courier's assigned order.
 *
 * AND THE TENANT CHECK IS NOT THIS DOOR'S EITHER, WHICH IS WORTH SAYING BECAUSE `Order` IS NOT IN
 * `config/tenancy.php`'s `scoped_models` -- so `Order::find()` reaches every store's orders and no
 * global scope narrows it. Two things narrow it instead, and both read from rows rather than from
 * input: the assignment comparison below, and
 * `CodCollectionService::collectorDoesNotBelongToThisStore()`, which resolves this courier against
 * `delivery_boys` for the ORDER's own `store_id`. A courier assigned to another store's order --
 * which the assign door should prevent and this door does not assume -- is refused by the second
 * even if the first somehow passed. *"Prevent ... cross-tenant attribution."*
 *
 * -------------------------------------------------------------------------------------------------
 *  THE ENVELOPE
 * -------------------------------------------------------------------------------------------------
 *
 * `error()` answers **HTTP 200** with `{status: 0}` by design, and 401 is never used on any door in
 * this family because the shipped Flutter app force-clears its session on any 401. The sentence is
 * passed BOTH as the envelope's `message` and inside `data`, which is this family's convention at
 * 147 sites in `DashboardController` alone -- `error(['message' => $m])` alone would answer the
 * literal `'fail'` at the top level, where the app reads it.
 *
 * AN UNRESOLVABLE ORDER, A FOREIGN ORDER AND A NON-COURIER PRINCIPAL ALL GIVE THE SAME
 * `Order not found.` SENTENCE, so this door is not an order-id oracle -- the rule `statusChange()`
 * and `orderDetail()` already follow. That is deliberately UNLIKE the merchant door, whose
 * `exists:orders,id` validator distinguishes the three; that door's trade-off is recorded in its
 * own docblock and measured by a test, and this door has no reason to repeat it.
 *
 * @see \App\Services\CodSettlementRule::collectorAuthorityRefusal()  what makes this authoritative
 * @see \App\Http\Controllers\CodCollectionController  the merchant-side door
 */
class CodCourierConfirmationController extends Controller
{
    use ApiResponser;

    public function confirm(Request $request, CodCollectionService $collections)
    {
        /*
         * SHAPE ONLY, which is this workflow's settled division of labour: the SERVICE names the
         * field in its refusal (`CodCollectionService::rejectionReason()`), and a validator standing
         * in front of it would answer "the collected at must be a string" where the service would
         * have said what is actually wrong. `CodCollectionController` carries the full argument.
         *
         * `order_id` TAKES `integer` BECAUSE IT DRIVES THE LOOKUP -- without it `Order::find([])`
         * returns an empty *Collection*, which is truthy, and the handler would then be asking a
         * Collection for a `deliveryboy_id`. It takes no `exists:` rule: that would turn this door
         * into the order-id oracle the docblock says it is not.
         *
         * `evidence`'s LENGTH is the one other shape rule, and it bounds what a `text` column can
         * physically carry rather than restating a service rule -- Laravel's `max` counts
         * CHARACTERS and the column counts BYTES, so 16,000 characters cannot exceed 65,535 bytes
         * even at utf8mb4's worst case. The measurement is in `CodCollectionController`.
         */
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|integer',
            'amount' => 'present',
            'collected_at' => 'present|nullable|string',
            'evidence' => 'present|nullable|string|max:16000',
        ]);

        if ($validator->fails()) {
            $message = $validator->getMessageBag()->first();

            return $this->error(['message' => $message], $message);
        }

        $courier = auth('deliveryboy')->user();

        if (! $courier) {
            /*
             * NOT A 403 AND NOT A 401. A merchant's or a shopper's token reaches here having passed
             * `custom.auth`, and the honest answer is that this door is a courier's door -- the
             * same sentence a foreign order gets, so neither answer tells the caller anything about
             * which orders exist. A 401 would additionally force the shipped Flutter app to clear a
             * perfectly valid session.
             */
            return $this->error(['message' => __('Order not found.')], __('Order not found.'));
        }

        $order = Order::find((int) $request->order_id);

        /*
         * THE ASSIGNMENT IS THE RESOLVER, and it is read from the ORDER ROW rather than compared
         * against anything the caller sent. *"identity derived from authoritative order
         * assignment."* An order assigned to nobody (`deliveryboy_id` 0 or null) resolves for no
         * courier, which is correct: there is no assigned courier to confirm anything.
         */
        if (! $order
            || (int) ($order->deliveryboy_id ?? 0) <= 0
            || (int) $order->deliveryboy_id !== (int) $courier->id) {
            return $this->error(['message' => __('Order not found.')], __('Order not found.'));
        }

        if (! $collections->isAvailable()) {
            Log::warning('COD courier confirmation attempted while the mechanism is unavailable', [
                'order_id' => (int) $order->id,
                'store_id' => $order->store_id,
                'courier_id' => (int) $courier->id,
                /*
                 * NAMES THE ACT THAT IS ACTUALLY OUTSTANDING. It read "is still a draft under
                 * _gate_f_pending/" until `P04-COD-01` promoted the migration on 2026-12-04, so
                 * an operator hitting this during an incident was being sent to a now-superseded
                 * draft file. What is outstanding here is RUNNING the migration, which the owner
                 * has not authorised against production.
                 */
                'gate' => 'the cod_collection_events migration has not been run in this environment'
                    . ' -- database/migrations/2026_12_04_000100_create_cod_collection_events_table.php',
            ]);

            /*
             * THE DRIVER-FACING WORDING, NOT THE PANEL ONE. F7 of the 2026-12-03 review: the panel
             * sentence names GATE F, "the owner" and a pending migration, and this door answers a
             * courier's phone. See the constant's own docblock; the operator detail is in the
             * `Log::warning` directly above, which carries strictly more than the old sentence did.
             */
            $message = __(CodSettlementRule::MESSAGE_MECHANISM_UNAVAILABLE_FOR_A_COURIER);

            return $this->error(['message' => $message], $message);
        }

        $event = [
            'collector_type' => 'courier',
            'collector_id' => (int) $courier->id,
            'amount' => $request->amount,
            'collected_at' => $request->collected_at,
            'evidence' => $request->evidence,
            'recorded_by' => (int) $courier->id,
            'recorded_by_type' => 'deliveryboy',
        ];

        $refusal = $collections->refusalFor($order, $event);

        if ($refusal !== null) {
            return $this->error(['message' => $refusal], $refusal);
        }

        if (! $collections->record($order, $event)) {
            /*
             * `record()` re-asks everything that has already answered here, so reaching this is a
             * write that failed for a reason neither names -- the designed one being the draft
             * schema's unique index on `order_id`, which is also what makes a REPLAYED confirmation
             * a refusal rather than a second collection. *"Prevent replay, duplicate collection."*
             */
            Log::warning('COD courier confirmation could not be written although the event was verifiable', [
                'order_id' => (int) $order->id,
                'store_id' => $order->store_id,
                'courier_id' => (int) $courier->id,
            ]);

            /*
             * THE MESSAGE IS CHOSEN BY A READ, NOT ASSUMED. This said "already has a recorded cash
             * collection" for EVERY failed write until 2026-12-05; see
             * `CodCollectionService::writeFailureMessage()` for the cross-store case where that is
             * false, and `CodCollectionApiDoorTest` for both directions.
             */
            $message = __($collections->writeFailureMessage($order));

            return $this->error(['message' => $message], $message);
        }

        return $this->success([], __('The cash collection has been recorded.'));
    }
}
