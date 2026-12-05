<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\OrderShipments;
use App\Support\Orders\ShipmentSentences;
use App\Support\Orders\ShipmentState;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * `INV-008` — THE MERCHANT'S DISPATCH DOOR. RECORD A PARCEL, AND MOVE ITS STATE.
 * =================================================================================================
 *
 * The owner's ruling of 2026-12-05 asks for *"the intended merchant-facing workflow"*: a merchant
 * creates a shipment from an order, chooses lines and quantities, sees what remains unshipped, and
 * sees the order's fulfilment state follow. The screen is `order/partials/shipments.blade.php`,
 * on the order detail page where the merchant is already standing; this is its two writes.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A CONTROLLER OF ITS OWN AND NOT A METHOD ON `OrderController`
 * -------------------------------------------------------------------------------------------------
 *
 * The `ORD-005` precedent, and the same two reasons.
 * `Ord004Ord005OrderEditContractTest::test_there_is_no_order_edit_or_update_handler_or_route()`
 * asserts that `OrderController` declares no `edit` and no `update` and that
 * `Route::resource('order', ...)` keeps excluding both verbs, because an order edit endpoint *"is
 * exactly what `ORD-004` and `EX-006` forbid"*. **And a second, measured one:
 * `Feature\Merchant\OrderActionPermissionCensusTest`'s completeness check enumerates every route
 * whose action starts with `OrderController@` and fails for any that is neither censused nor
 * declared as guarded elsewhere** — so a handler added there is a census edit, and this slice is not
 * authorised to make one. A separate controller named for its one job keeps the narrowness readable
 * from the route list rather than from a docblock, and leaves that census measuring what it
 * measured.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FOUR THINGS BOTH HANDLERS DO IN ORDER, EACH BECAUSE OF A MEASURED DEFECT
 * -------------------------------------------------------------------------------------------------
 *
 *  1. **THE ID COMES FROM THE ROUTE SEGMENT, NEVER FROM THE BODY.** `Request::__get` reads `all()`
 *     before the route parameters, so a posted `id` WINS over the URL segment — measured on
 *     `order_status_change`, where *"a POST to /order-status-change/<own id> carrying
 *     `id=<victim id>` acted on the victim"* (`P1-ORD-04`). `$request->route('id')`.
 *
 *  2. **THE LOOKUP CARRIES NO STORE PREDICATE AND THE POLICY DECIDES TENANCY**, so the refusal is
 *     the same for *"this order is not yours"* and *"there is no such order"* — otherwise the door
 *     is an oracle telling a caller which order ids exist in other stores.
 *     `OrderDeliveryDetailController::update()` and `OrderNoteController::store()` take the same
 *     posture, and `Order` is in neither `config/tenancy.php`'s `scoped_models` nor under any
 *     global scope, so there is no implicit predicate to rely on either way.
 *
 *  3. **`OrderPolicy::updateStatus`, AND NOT A NEW PERMISSION NAME.** The same ability as the
 *     status door and `ORD-008`'s stage door, for the reason `Api\DashboardController::updateFulfilmentStage`
 *     gives: recording that a parcel left is part of the same job as moving the order's state, and
 *     a NEW permission name would be one no role seeds — `Utility::addNewData()` is the seeder, and
 *     a permission absent from it is a permission nobody has, so the feature would ship refused for
 *     every merchant. The policy's own ordering is operator-first
 *     (`strtolower(trim($actor->type)) === 'super admin'` before `isAbleTo`), which `OrderPolicy::allow()`
 *     records as having locked the platform operator out of four abilities when it ran the other way.
 *
 *  4. **THE SERVICE DECIDES EVERYTHING ELSE.** No bound, no state rule and no tenancy predicate is
 *     re-expressed here. `OrderController::order_view()`'s `$ssCanReplaceOrder` comment carries the
 *     argument: an inline copy of a service's conditions goes stale when the service grows one, and
 *     `E13`/`D-15` measured exactly that — four conditions copied inline, three more added to the
 *     service, and the control then offered for orders the service refuses.
 *
 * -------------------------------------------------------------------------------------------------
 * REDIRECT-BACK WITH A FLASH, AND THE REFUSALS ARE KEYED ON THEIR REASON
 * -------------------------------------------------------------------------------------------------
 *
 * Matching every other control on `order/view.blade.php`. CLAUDE.md's rule: *key a refusal
 * assertion on the REASON — a gateless handler's own "not found" branch is also a 302, so a 302
 * from a missing row and a 302 from a gate are the same status and opposite facts.* Every refusal
 * below flashes a distinct sentence, both languages, and `Inv008ShipmentDoorTest` drives each.
 */
class OrderShipmentController extends Controller
{
    /**
     * RECORD A PARCEL against this order: which lines, and how many units of each.
     *
     * The posted shape is `shipment_lines[<line key>] = <units>`, which is what the screen's
     * number inputs are named. A line left blank or at zero is **dropped rather than refused** —
     * the form posts every line of the order and a merchant shipping one of five would otherwise
     * have to clear four fields to avoid a refusal. A line they typed a NEGATIVE or a fractional
     * number into IS refused, by the service, because that is a mistake and not an omission.
     */
    public function store(Request $request)
    {
        /* (1) The segment, never `$request->id`. */
        $order = Order::find($request->route('id'));

        if (empty($order)) {
            return redirect()->back()->with('error', __('Order Not Found.'));
        }

        /* (3) The policy. `Auth::user()` may be null on a guard this route does not expect. */
        $actor = Auth::user();

        if ($actor === null || ! $actor->can('updateStatus', $order)) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        if (! OrderShipments::available()) {
            return redirect()->back()->with('error', __('Shipments are not available on this installation yet.'));
        }

        /*
         * THE SELECTED LINES. Zero and blank are dropped here, in the SCREEN's vocabulary, so the
         * service keeps its own rule that a zero is a refusal — the two questions are different
         * ("the merchant did not pick this line" against "the merchant asked for zero units") and
         * the service is also driven by the API door, where every posted key IS a selection.
         */
        $selected = [];

        foreach ((array) $request->input('shipment_lines', []) as $lineKey => $units) {
            if ($units === null || $units === '' || $units === '0' || $units === 0) {
                continue;
            }

            $selected[(string) $lineKey] = $units;
        }

        $outcome = app(OrderShipments::class)->record(
            /* THE STORE COMES FROM THE ORDER ROW, never from `getCurrentStore()` and never from a
               request key: the platform operator legitimately opens another store's order (the
               operator limb is first in both `mayUseOrderScreen()` and `OrderDocumentAccessGuard`),
               so the caller's own store would be the wrong tenant for exactly the principal the
               policy admits. The same argument `OrderController::order_view()` records twice. */
            $order->store_id,
            $order->id,
            [
                'lines' => $selected,
                'reference' => $request->input('reference'),
                'carrier' => $request->input('carrier'),
                'tracking_number' => $request->input('tracking_number'),
                'warehouse_id' => $request->input('warehouse_id'),
                'notes' => $request->input('notes'),
            ],
            $actor->id
        );

        if ($outcome['outcome'] !== OrderShipments::RECORDED) {
            return redirect()->back()->with('error', $this->sentenceFor($outcome));
        }

        return redirect()->back()->with('success', __('Shipment :reference recorded.', [
            'reference' => $outcome['reference'],
        ]));
    }

    /**
     * MOVE A PARCEL'S STATE one legal step: dispatch it, deliver it, or cancel it.
     *
     * The shipment id is a ROUTE SEGMENT and the target state is the only thing read from the body,
     * for reason (1) above — and the service resolves the shipment under the ORDER's store, so a
     * segment naming another tenant's parcel answers "not found" rather than moving it.
     */
    public function transition(Request $request)
    {
        $order = Order::find($request->route('id'));

        if (empty($order)) {
            return redirect()->back()->with('error', __('Order Not Found.'));
        }

        $actor = Auth::user();

        if ($actor === null || ! $actor->can('updateStatus', $order)) {
            return redirect()->back()->with('error', __('Permission denied.'));
        }

        if (! OrderShipments::available()) {
            return redirect()->back()->with('error', __('Shipments are not available on this installation yet.'));
        }

        $shipments = app(OrderShipments::class);
        $shipment = $shipments->shipmentFor($order->store_id, $request->route('shipment'));

        /*
         * **AND THE PARCEL MUST BELONG TO *THIS* ORDER, not merely to this store.** Found by
         * reading the handler rather than by a failing test: `shipmentFor()` is scoped to the store,
         * which is the tenancy control and is not the whole question — within one store a merchant
         * could otherwise post order A's id with order B's shipment id, pass the policy on A, and
         * move B's parcel. Both parcels are theirs, so nothing leaks; what breaks is the audit
         * trail, which would name the wrong order. The same shape as
         * `OrderRefundController`'s refund-to-order check.
         */
        if ($shipment === null || (int) $shipment->order_id !== (int) $order->id) {
            return redirect()->back()->with('error', __('That shipment was not found on this order.'));
        }

        $outcome = $shipments->transition(
            $order->store_id,
            $shipment->id,
            $request->input('state'),
            $actor->id
        );

        if ($outcome['outcome'] !== OrderShipments::MOVED) {
            return redirect()->back()->with('error', $this->sentenceFor($outcome));
        }

        return redirect()->back()->with('success', __('Shipment :reference is now :state.', [
            'reference' => $shipment->reference,
            'state' => __(ShipmentState::phraseOf($outcome['state'])),
        ]));
    }

    /**
     * THE MERCHANT-FACING SENTENCE FOR A REFUSAL, one per outcome.
     *
     * **THE TABLE ITSELF LIVES IN `ShipmentSentences` AND IS SHARED WITH THE ADMIN API's TWO
     * HANDLERS**, because a second copy of a refusal vocabulary is how a screen starts saying
     * something the door does not — and the day the web copy is corrected is the day the app is
     * wrong, in Arabic, where nobody reading the English diff would see it. CLAUDE.md records
     * eleven docblocks that carried a stale copy of one figure.
     *
     * KEPT AS A METHOD HERE rather than inlined at the two call sites: it is what
     * `Inv008ShipmentDoorTest::test_every_outcome_the_service_can_return_has_a_merchant_facing_sentence`
     * reaches by reflection, asserting the set in both directions against the service's own
     * `REFUSED_*` constants.
     *
     * @param  array<string, mixed>  $outcome
     */
    private function sentenceFor(array $outcome): string
    {
        return ShipmentSentences::for($outcome);
    }
}
