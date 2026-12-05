<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderNote;
use App\Support\Orders\DeliveryDataEdit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * `ORD-005` — THE MERCHANT MAY CORRECT AN ORDER'S DELIVERY DATA. `ORD-004` — AND NOTHING ELSE.
 * =================================================================================================
 *
 * WHAT A MERCHANT COULD NOT DO BEFORE THIS FILE. Measured across `app/`: every write to
 * `orders.delivery_comment` was at ORDER CREATION — fifteen payment-gateway callbacks, each
 * `!empty($requests_data['delivery_comment']) ? ... : ''` — with two exceptions, both outside the
 * web panel (`Api\DashboardController::updateStatus()`, which the admin Flutter app drives, and
 * `Api\DeliverySyriaOrderController`, the courier's). Every write to `delivery_date` was `now()`
 * at a status transition. **So on the merchant web panel a mistyped delivery instruction stayed
 * mistyped for the life of the order**, and the only recourse was `ORD-006`'s cancel-and-replace —
 * a new order, a new number, a refund and a re-charge, to fix a typo.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS IS NOT A METHOD ON `OrderController`
 * -------------------------------------------------------------------------------------------------
 *
 * `Ord004Ord005OrderEditContractTest::test_there_is_no_order_edit_or_update_handler_or_route()`
 * asserts that `OrderController` declares NO method named `edit` and none named `update` — both
 * are absent, deliberately, and this sentence is about that absence, so neither is written in the
 * `Class::method()` citation shape (`CitedMethodsExistTest` is right to refuse a citation that
 * names nothing: a reader greps it, finds nothing, and cannot tell "removed" from "mis-remembered").
 * It further asserts that
 * `Route::resource('order', OrderController::class)->except(['edit', 'update'])` keeps excluding
 * both verbs — because an order edit endpoint *"is exactly what `ORD-004` and `EX-006` forbid"*.
 * That ratchet is right, and this door does not weaken it: a separate controller named for its one
 * job cannot be reached by either excluded verb, and the narrowness is readable from the route
 * list rather than from a docblock.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FOUR THINGS THIS HANDLER DOES IN ORDER, EACH BECAUSE OF A MEASURED DEFECT ELSEWHERE
 * -------------------------------------------------------------------------------------------------
 *
 *  1. **THE ID COMES FROM THE ROUTE SEGMENT, NEVER FROM THE BODY.** `Request::__get` reads `all()`
 *     before the route parameters, so a posted `id` WINS over the URL segment — measured on
 *     `order_status_change`, where *"a POST to /order-status-change/<own id> carrying
 *     `id=<victim id>` acted on the victim"* (`P1-ORD-04`). `$request->route('id')`.
 *
 *  2. **THE LOOKUP CARRIES NO STORE PREDICATE, ON PURPOSE.** The tenancy decision belongs to the
 *     policy, which can then answer the same way for "this order is not yours" and "there is no
 *     such order" — otherwise the refusal distinguishes them and tells a caller which order ids
 *     exist in other stores. Same reasoning as `OrderNoteController::store()`. `Order` is in
 *     neither `config/tenancy.php`'s `scoped_models` nor under any global scope, so there is no
 *     implicit predicate to rely on either way.
 *
 *  3. **PERMISSIONS, THEN STATUS.** `OrderPolicy::editDeliveryData` (operator first, then the
 *     seeded `Manage Order`, then same-store) and then `DeliveryDataEdit::refusalFor()`. Both,
 *     because «ضمن الصلاحيات والحالة» names both and they are different questions.
 *
 *  4. **ONLY THE WHITELISTED FIELDS ARE ASSIGNED.** `DeliveryDataEdit::EDITABLE` is the complete
 *     set and `changesFrom()` reads the input through it, so no request key outside the set can
 *     reach the row even if the validator were loosened. That is `ORD-004` enforced by
 *     construction rather than by a list of forbidden keys — and a forbidden-key list is always
 *     short by the one nobody thought of.
 *
 * -------------------------------------------------------------------------------------------------
 * THE CHANGE IS RECORDED, BECAUSE AN EDIT NOBODY CAN SEE IS WORSE THAN NO EDIT
 * -------------------------------------------------------------------------------------------------
 *
 * A successful change writes an `OrderNote` naming which fields moved. Not the old values: the note
 * is readable by staff holding `Manage Order Note` and a delivery instruction can carry a shopper's
 * personal details, so repeating a corrected value would persist the mistake in a second place
 * that no correction reaches. `created_by` is left NULL for the same reason the generated notes
 * are — it describes an event, it is not somebody's words (`P2-04-6`).
 */
class OrderDeliveryDetailController extends Controller
{
    /**
     * Correct the delivery data of an order that already exists.
     *
     * Answers a redirect-back with a flash in both directions, matching every other control on
     * `order/view.blade.php`. The refusals are keyed on their REASON rather than on a status code:
     * a missing row and a refused caller are both a 302 back, and asserting the status alone would
     * make those two opposite facts indistinguishable.
     */
    public function update(Request $request)
    {
        /* (1) The segment, never `$request->id`. */
        $order = Order::find($request->route('id'));

        if (empty($order)) {
            return redirect()->back()->with('error', __('Order Not Found.'));
        }

        /* (3a) Permissions. `Auth::user()` may be null on a guard this route does not expect. */
        $actor = Auth::user();

        if ($actor === null || ! $actor->can('editDeliveryData', $order)) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        /* (3b) Status — the RAW column, because the cast would turn `null` and the literal `-`
           that `Api\ApiController` writes into `0` and answer for Pending. */
        $settled = DeliveryDataEdit::refusalFor($order->delivered_status ?? null);

        if ($settled !== null) {
            return redirect()->back()->with('error', $settled);
        }

        $validator = \Validator::make($request->all(), DeliveryDataEdit::rules());

        if ($validator->fails()) {
            return redirect()->back()->with('error', $validator->getMessageBag()->first());
        }

        /* (4) The whitelist decides what is read and what is written. */
        $moved = DeliveryDataEdit::apply(
            $order,
            DeliveryDataEdit::changesFrom($validator->validated())
        );

        if ($moved === []) {
            return redirect()->back()->with('success', __('Nothing was changed.'));
        }

        $this->recordTheCorrection($order, $moved);

        return redirect()->back()->with('success', __('Delivery details updated.'));
    }

    /**
     * WRITE THE AUDIT NOTE, naming the fields and not their values.
     *
     * `store_id` is THE ORDER's, not `getCurrentStore()`: for a merchant the policy has already
     * proved the two are equal, and for the platform operator using the cross-store escape hatch
     * `getCurrentStore()` would stamp the note with the OPERATOR's store and orphan it from the
     * order it annotates — `OrderController::order_view()` lists notes with
     * `where('store_id', getCurrentStore())`, so the merchant would never see it. The same
     * measurement `OrderNoteController::store()` records.
     *
     * `private_note` because it is internal bookkeeping; `to_customer` would e-mail the shopper
     * a list of column names.
     *
     * @param  list<string>  $moved
     */
    private function recordTheCorrection(Order $order, array $moved): void
    {
        $labels = [
            'delivery_comment' => __('Delivery instructions'),
            'additional_note' => __('Additional note'),
        ];

        $named = array_map(
            static fn (string $field): string => (string) ($labels[$field] ?? $field),
            $moved
        );

        $note = new OrderNote;
        $note->order_id = $order->id;
        $note->notes = __('Delivery details corrected: :fields', [
            'fields' => implode(', ', $named),
        ]);
        $note->note_type = 'private_note';
        $note->store_id = $order->store_id;
        $note->save();
    }
}
