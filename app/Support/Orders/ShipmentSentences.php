<?php

namespace App\Support\Orders;

use App\Services\OrderShipments;
use Illuminate\Support\Facades\Log;

/**
 * `INV-008` — THE MERCHANT-FACING SENTENCE FOR A SHIPMENT OUTCOME. ONE TABLE, TWO DOORS.
 * =================================================================================================
 *
 * `OrderShipments` answers every write with an `outcome` code from its own vocabulary. Two doors
 * turn that code into something a merchant reads: `OrderShipmentController` (the order screen) and
 * `Api\DashboardController::recordOrderShipment` / `::updateOrderShipmentState` (the shipped admin
 * app). **THIS CLASS EXISTS SO THERE IS ONE TABLE AND NOT TWO.**
 *
 * CLAUDE.md records the hazard eleven times over and once with a measured cost: a figure or a table
 * copied into a second place *"is only safe if something checks it"*, and eleven docblocks carried a
 * model-caching figure that had gone stale in all eleven. A refusal vocabulary copied into an API
 * handler is the same shape with a worse failure: the web screen and the app would start saying
 * different things about the same refusal, and the day the web copy is corrected is the day the app
 * is wrong — in Arabic, where nobody reading the English diff would see it.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SERVICE'S OWN `message` WINS, AND THAT IS NOT A FALLBACK
 * -------------------------------------------------------------------------------------------------
 *
 * `ShipmentState::refusalFor()` already words the four transition refusals through `__()`, naming
 * the two states ("A shipment cannot go from Draft to Delivered."). Restating them here would be a
 * second vocabulary that drifts, so a set `message` is returned as-is.
 *
 * -------------------------------------------------------------------------------------------------
 * AN UNMAPPED OUTCOME IS LOGGED AND NOT SWALLOWED
 * -------------------------------------------------------------------------------------------------
 *
 * An outcome with no sentence is a gap between this table and the service. The merchant gets the
 * honest generic line and the log says which outcome it was — the posture `FulfilmentStage` takes for
 * an unrecognised stage. `Inv008ShipmentDoorTest::test_every_outcome_the_service_can_return_has_a_merchant_facing_sentence`
 * asserts the set in both directions, by reflection over the service's own `REFUSED_*` constants, so
 * a new outcome cannot reach a merchant as "Something was wrong." without a test saying so.
 */
final class ShipmentSentences
{
    /**
     * The sentence for an outcome, already translated.
     *
     * @param  array<string, mixed>  $outcome  the array a write on `OrderShipments` returned
     */
    public static function for(array $outcome): string
    {
        if (! empty($outcome['message']) && is_string($outcome['message'])) {
            return $outcome['message'];
        }

        $sentences = [
            OrderShipments::REFUSED_TABLE_ABSENT => 'Shipments are not available on this installation yet.',
            OrderShipments::REFUSED_NOT_FOUND => 'Order Not Found.',
            OrderShipments::REFUSED_UNREADABLE_LINES => 'This order\'s lines cannot be shipped item by item.',
            OrderShipments::REFUSED_NO_LINES => 'Choose at least one line and how many units of it are in the parcel.',
            OrderShipments::REFUSED_LINE_NOT_ON_ORDER => 'One of the lines you chose is not on this order.',
            OrderShipments::REFUSED_QUANTITY_NOT_POSITIVE => 'A parcel\'s quantity must be a whole number of one or more.',
            OrderShipments::REFUSED_EXCEEDS_REMAINING => 'That is more than this order has left to ship. Nothing was recorded.',
            OrderShipments::REFUSED_ORDER_CLOSED => 'This order is closed, so nothing of it can be shipped.',
            OrderShipments::REFUSED_DUPLICATE_REFERENCE => 'A shipment with that reference already exists in this store.',
            OrderShipments::REFUSED_ILLEGAL_MOVE => 'That is not a move this shipment can make.',
            OrderShipments::REFUSED_CONCURRENT_MOVE => 'That shipment was changed by somebody else. Reload the order and try again.',
            OrderShipments::REFUSED_UNREADABLE_REMAINING => 'What this order has left to ship could not be read, so nothing was recorded.',
            OrderShipments::REFUSED_WRITE_FAILED => 'The shipment could not be recorded. Nothing was changed.',
        ];

        $outcomeKey = is_string($outcome['outcome'] ?? null) ? $outcome['outcome'] : '';

        if (! isset($sentences[$outcomeKey])) {
            Log::warning('A shipment refusal had no merchant-facing sentence', [
                'outcome' => $outcomeKey,
                'decision' => 'INV-008',
            ]);

            return __('Something was wrong.');
        }

        return __($sentences[$outcomeKey]);
    }
}
