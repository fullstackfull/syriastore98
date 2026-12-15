<?php

namespace App\Support\Api;

use App\Support\Orders\ShipmentState;

/**
 * `INV-008` — THE ONE SHAPE THE ADMIN API REPORTS SHIPMENTS IN, FOR THE READ AND BOTH WRITES.
 * =================================================================================================
 *
 * Three handlers put shipments on the wire: `DashboardController::ViewOrder` (the read),
 * `::recordOrderShipment` and `::updateOrderShipmentState` (the two writes). **They go through this
 * class so there is one shape and not three.**
 *
 * `ORD-008` states the reason in its own success envelope — *"the keys are `ViewOrder`'s own
 * spellings, so a client parses one shape for both the read and the write"* — and this slice has
 * three sites rather than two, which is where a hand-copied array stops being a style question. A
 * Dart `fromJson` is written once against whichever shape the developer happened to look at; the
 * other two then differ in a key nobody notices until a merchant's screen is empty after a
 * successful write.
 *
 * -------------------------------------------------------------------------------------------------
 * THE STABLE-KEY / LABEL SPLIT, AND WHY THE LOCALE IS PASSED IN
 * -------------------------------------------------------------------------------------------------
 *
 * `OrderStatusContract` established it and `ORD-008` repeated it: a `*_state` / `*_fulfilment` key is
 * the STABLE machine value and is never translated, and a `*_label` is the display string **in the
 * merchant's own language**. This API never runs `SetLocate`, so a bare `__()` would answer in the
 * application default language rather than theirs — which is why every label here takes the locale
 * from {@see OrderStatusContract::localeForRequest()} and `trans(..., $locale)` rather than `__()`.
 *
 * -------------------------------------------------------------------------------------------------
 * NOTHING HERE DECIDES ANYTHING
 * -------------------------------------------------------------------------------------------------
 *
 * No bound, no state rule, no tenancy predicate and no derivation lives in this class. The figures
 * arrive from `OrderShipments::remainingFor()` / `::forOrder()`, which are the only readers of the
 * two tables, and the phrases from `ShipmentState`, which is the only vocabulary. A second copy of
 * either would be the drift CLAUDE.md records eleven instances of.
 *
 * **AND THE ORDER-LEVEL FULFILMENT IS NOT STORED ANYWHERE, HERE INCLUDED.** It is a pure function of
 * two integers, computed on every read, so the rows and the reported status cannot disagree. Putting
 * it in a column — or memoising it — is the one change that would break that property, which
 * `Inv008OrderShipmentRecordTest::test_the_order_level_status_cannot_be_made_to_disagree_with_the_shipment_rows`
 * asserts by writing the rows behind the service's back.
 */
final class ShipmentPayload
{
    /**
     * The six keys that describe an order's shipping position. Present and honest when nothing is
     * recorded and when the migrations are not installed, so a client needs no branch.
     *
     * @param  array<string, mixed>  $answer  what `OrderShipments::remainingFor()` returned
     * @param  list<object>  $parcels  what `OrderShipments::forOrder()` returned
     * @return array<string, mixed>
     */
    public static function forOrder(array $answer, array $parcels, ?string $locale = null): array
    {
        $locale = $locale ?: OrderStatusContract::localeForRequest();

        $fulfilment = is_string($answer['fulfilment'] ?? null)
            ? $answer['fulfilment']
            : ShipmentState::ORDER_UNREADABLE;

        $reconciliation = is_string($answer['reconciliation'] ?? null)
            ? $answer['reconciliation']
            : ShipmentState::RECONCILED_UNREADABLE;

        return [
            'shipments' => array_values(array_map(
                fn ($parcel) => self::parcel($parcel, $locale),
                $parcels
            )),
            'shipment_fulfilment' => $fulfilment,
            'shipment_fulfilment_label' => self::phrase(ShipmentState::fulfilmentPhrase($fulfilment), $locale),
            'shipment_remaining' => (int) ($answer['remaining'] ?? 0),
            /*
             * THE PER-LINE FIGURES, RE-KEYED AS A LIST. `remainingFor()` keys them by the order's own
             * `product_json` key, which may be the string `'0'` — and `json_encode` of an array whose
             * keys are `'0'`, `'1'` emits a JSON ARRAY while one keyed `'0'`, `'2'` emits an OBJECT,
             * so a client would receive two different JSON types for the same endpoint depending on
             * which lines a merchant had returned. The key travels as `line_key` INSIDE each entry,
             * which is what a write must send back.
             */
            'shipment_lines' => array_values(array_map(
                fn (array $line) => [
                    'line_key' => (string) ($line['line_key'] ?? ''),
                    'product_id' => (int) ($line['product_id'] ?? 0),
                    'variant_id' => (int) ($line['variant_id'] ?? 0),
                    'name' => (string) ($line['name'] ?? ''),
                    'ordered' => (int) ($line['ordered'] ?? 0),
                    'withdrawn' => (int) ($line['withdrawn'] ?? 0),
                    'shipped' => (int) ($line['shipped'] ?? 0),
                    'remaining' => (int) ($line['remaining'] ?? 0),
                ],
                (array) ($answer['lines'] ?? [])
            )),
            /*
             * THE RECONCILIATION VERDICT IS REPORTED AND NOTHING IS REPAIRED. `orders.delivered_status`
             * is written by nine other doors and what it should MEAN once parcels exist is open
             * question `H4` — the owner's. So the two are compared, classified and said out loud;
             * the API never writes `orders`.
             */
            'shipment_reconciliation' => $reconciliation,
            'shipment_reconciliation_label' => self::phrase(
                ShipmentState::reconciliationPhrase($reconciliation),
                $locale
            ),
        ];
    }

    /**
     * One parcel, with its lines.
     *
     * @param  object  $parcel  a row from `OrderShipments::forOrder()` / `::shipmentFor()`
     * @return array<string, mixed>
     */
    public static function parcel($parcel, ?string $locale = null): array
    {
        $locale = $locale ?: OrderStatusContract::localeForRequest();

        $state = is_string($parcel->state ?? null) ? $parcel->state : '';

        return [
            'id' => (int) ($parcel->id ?? 0),
            'reference' => (string) ($parcel->reference ?? ''),
            'carrier' => $parcel->carrier ?? null,
            'tracking_number' => $parcel->tracking_number ?? null,
            'state' => $state,
            'state_label' => self::phrase(ShipmentState::phraseOf($state), $locale),
            'warehouse_id' => $parcel->warehouse_id === null ? null : (int) $parcel->warehouse_id,
            'dispatched_at' => $parcel->dispatched_at ?? null,
            'delivered_at' => $parcel->delivered_at ?? null,
            'cancelled_at' => $parcel->cancelled_at ?? null,
            'notes' => $parcel->notes ?? null,
            'created_at' => $parcel->created_at ?? null,
            'lines' => array_values(array_map(
                fn ($line) => [
                    'line_key' => (string) ($line->line_key ?? ''),
                    'product_id' => (int) ($line->product_id ?? 0),
                    'variant_id' => (int) ($line->variant_id ?? 0),
                    'quantity' => (int) ($line->quantity ?? 0),
                ],
                (array) ($parcel->lines ?? [])
            )),
        ];
    }

    /** `trans()` and not `__()`, for the locale reason in the header. */
    private static function phrase(string $phrase, string $locale): string
    {
        $translated = trans($phrase, [], $locale);

        return is_string($translated) ? $translated : $phrase;
    }
}
