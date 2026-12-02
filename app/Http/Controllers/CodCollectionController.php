<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Services\CodCollectionService;
use App\Services\CodSettlementRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * THE COLLECTION-RECORDING SURFACE. `J57`.
 * =================================================================================================
 *
 * OWNER RULING `J57`: *"Complete the approved collection and settlement workflow rather than
 * declaring the functionality complete through a disabled door alone."* The owner refused the
 * engineering recommendation to leave COD settlement unavailable and say so at the door.
 *
 * A requirement with no way to satisfy it is the locked door the ruling refuses, so this is the
 * other end of {@see \App\Services\CodSettlementRule}: the one place a merchant records that cash
 * was collected, in the shape the owner's decision of 2026-10-24 defines.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS DOOR DOES *NOT* DECIDE
 * -------------------------------------------------------------------------------------------------
 * Every rule about what makes an event verifiable lives in {@see CodCollectionService::refusalFor()}
 * and is the owner's 2026-10-24 wording. This handler authorises, finds the order and reports; it
 * invents no field, no vocabulary and no threshold. The one thing it adds is the *reason* reaching
 * the merchant, because `record()` answered a bare `false` for five different refusals.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE ORDER COMES FROM THE PRINCIPAL'S TENANT AND NOT FROM REQUEST INPUT
 * -------------------------------------------------------------------------------------------------
 * `Order` is **not** in `config/tenancy.php`'s `scoped_models`, so `Order::find()` reaches every
 * tenant's orders and the global scope is no part of this check — and `null_tenant => 'open'` means
 * it would add no predicate anyway. `OrderPolicy::recordCashCollection()` is the check, and it is
 * operator-first (`isAbleTo()` alone refuses the platform operator) and compares the order's
 * `store_id` against `getCurrentStore()`, i.e. against the authenticated principal's own store —
 * **never against a `store_id` the caller also supplies**, which would only compare the caller's
 * two values with each other. Four separate defects in this codebase came from that shape.
 *
 * A posted `store_id` is therefore accepted by the request and *ignored*: the write takes the
 * store from `$order->store_id`, which the policy has already vouched for.
 * `CodSettlementWorkflowTest::test_a_merchant_cannot_record_a_collection_against_another_stores_order`
 * posts one and asserts the refusal.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHY `findOrFail` AND NOT `find`
 * -------------------------------------------------------------------------------------------------
 * The sibling door `OrderController::order_payment_status()` uses it for the stated reason that a
 * bad id should be a 404 rather than a null dereference 500, and the same answer for a
 * NON-EXISTENT order and for ANOTHER STORE's order is what stops this endpoint being an existence
 * oracle over every store's order ids.
 *
 * @see \App\Services\CodCollectionService  the four approved fields and their rules
 * @see \App\Services\CodSettlementRule     what a recorded event then permits
 * @see \App\Policies\OrderPolicy::recordCashCollection()
 */
class CodCollectionController extends Controller
{
    public function store(Request $request, CodCollectionService $collections): JsonResponse
    {
        /*
         * `$id` IS TAKEN FROM THE BODY BECAUSE THIS ROUTE HAS NO `{id}` SEGMENT, which is the
         * sibling's shape too (`order-payment-status`). It is read ONCE, into a local, and that
         * same local is what the policy is asked about and what the write uses — so there is no
         * second read of `$request->order_id` that could answer differently. `Request::__get` reads
         * `all()` before route parameters, and a guard that authorises one row while the handler
         * mutates another is not a guard.
         */
        /*
         * SHAPE ONLY. EVERY RULE ABOUT THE EVENT IS THE SERVICE'S, AND THAT IS NOT A STYLE CHOICE.
         *
         * A first version of this validator carried `Rule::in(COLLECTOR_TYPES)`, `min:1`, `numeric`
         * and `date` -- a SECOND COPY of the owner's 2026-10-24 rules, sitting in front of
         * `CodCollectionService::refusalFor()`, which is the first copy. Two consequences, both
         * measured by driving it:
         *
         *   1. The merchant got "The selected collector type is invalid" instead of the service's
         *      sentence naming the field and the permitted set, so a refusal could not be told from
         *      its neighbour -- and a mutant that changes WHICH rule refuses rather than whether is
         *      invisible to a test that reads only the status.
         *   2. The two copies can disagree. `SettledOrderRule` exists because exactly that happened
         *      to the settled-order predicate, and `J20` had to collapse it.
         *
         * So what stays here is what a validator can say that the service cannot: `order_id` drives
         * the LOOKUP and must exist before anything is authorised, and `present`/`string` keep a
         * posted array out of a `(string)` cast. `collector_id` and `amount` take no `string` rule
         * because the service judges them with `filter_var(..., FILTER_VALIDATE_INT)` and
         * `is_numeric()`, both of which answer false for an array rather than warning.
         *
         * `nullable` IS LOAD-BEARING AND WAS FOUND BY A RED TEST, not reasoned to. The framework's
         * `ConvertEmptyStringsToNull` middleware turns a posted `''` into `null`, so `present` plus
         * `string` answered 422 "The collected at must be a string" for an EMPTY evidence or time
         * field -- a shape refusal standing in front of the service's named one, which is the very
         * duplication this block removes. With `nullable` the null reaches the service, whose
         * `is_scalar()`/`trim()` checks name the field.
         */
        $validated = $request->validate([
            'order_id' => ['required', 'integer', 'exists:orders,id'],
            'collector_type' => ['present', 'nullable', 'string'],
            'collector_id' => ['present'],
            'amount' => ['present'],
            'collected_at' => ['present', 'nullable', 'string'],
            'evidence' => ['present', 'nullable', 'string', 'max:65535'],
        ]);

        $order = Order::findOrFail((int) $validated['order_id']);

        $this->authorize('recordCashCollection', $order);

        /*
         * THE OPERATOR CONDITION FIRST, AND IT IS REPORTED RATHER THAN SWALLOWED.
         *
         * While `cod_collection_events` has no table — decision D-15 gates every production
         * migration on verified backups and a restoration rehearsal, and promoting the draft is a
         * persistent migration on a money path — there is nowhere to write. Answering "your event
         * is invalid" would be a lie, and answering success would be worse. The sentence names
         * GATE F so a merchant and an operator both read it as the one remaining owner act rather
         * than as a bug, and `CodSettlementWorkflowTest` asserts that it does.
         */
        if (! $collections->isAvailable()) {
            Log::warning('COD collection recording attempted while the mechanism is unavailable', [
                'order_id' => (int) $order->id,
                'store_id' => $order->store_id,
                'actor_id' => auth()->id(),
                'gate' => 'GATE F -- the collection-events migration is still a draft under _gate_f_pending/',
            ]);

            return response()->json([
                'status' => false,
                'message' => __(CodSettlementRule::MESSAGE_MECHANISM_UNAVAILABLE),
            ]);
        }

        $event = [
            'collector_type' => $validated['collector_type'],
            'collector_id' => (int) $validated['collector_id'],
            'amount' => $validated['amount'],
            'collected_at' => $validated['collected_at'],
            'evidence' => $validated['evidence'],
            /*
             * SEPARATE FROM `collector_id` ON PURPOSE, and taken from the session rather than the
             * request. The person who types an event in is often not the person who took the money,
             * and the owner's decision asks for the collector-liability trail to be kept; a
             * caller-supplied `recorded_by` would let a merchant attribute their own entry to
             * somebody else.
             */
            'recorded_by' => auth()->id(),
        ];

        $refusal = $collections->refusalFor($order, $event);

        if ($refusal !== null) {
            return response()->json([
                'status' => false,
                'message' => $refusal,
            ]);
        }

        if (! $collections->record($order, $event)) {
            /*
             * `record()` re-asks `refusalFor()` and the availability question, both of which have
             * already answered here, so reaching this is a write that failed for a reason neither
             * of them names -- a unique-index collision on `order_id` being the designed one, since
             * the draft schema permits exactly one event per order and partial collection is a
             * concept this product does not have.
             */
            Log::warning('COD collection could not be written although the event was verifiable', [
                'order_id' => (int) $order->id,
                'store_id' => $order->store_id,
                'actor_id' => auth()->id(),
            ]);

            return response()->json([
                'status' => false,
                'message' => __('This order already has a recorded cash collection.'),
            ]);
        }

        return response()->json([
            'status' => true,
            'message' => __('The cash collection has been recorded.'),
        ]);
    }
}
