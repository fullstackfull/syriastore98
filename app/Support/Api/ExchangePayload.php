<?php

namespace App\Support\Api;

/**
 * ONE EXCHANGE ROW, SERIALISED ONE WAY FOR EVERY `api/admin` CALLER THAT RETURNS IT.
 * =================================================================================================
 *
 * `RET-003` / `RET-004`. Both halves of the admin-API exchange door hand an exchange row back:
 * {@see \App\Http\Controllers\Api\OrderExchangeApiController::store()} reports the one it just
 * recorded, and `::index()` lists the ones already on an order. They must serialise a row the same
 * way, or the screen that records an exchange and the screen that lists it show a merchant two
 * shapes for one figure — so the mapping lives here once rather than in each handler.
 *
 * **ACCEPTS EITHER A MODEL OR A `DB::table()` ROW.** `store()` holds the stored object
 * {@see \App\Services\OrderExchange::record()} returns; `index()` holds the `stdClass` rows
 * {@see \App\Services\OrderExchange::forOrder()} reads raw. Every field is read through `??`, so a
 * column a later migration added nullably (the four `J332` shipping components, added the day after
 * the base table) serialises as its default rather than throwing on a row written before it existed.
 *
 * **MONEY IS `number_format(..., 2, '.', '')` AND NOT `(string)`**, which is the exact reason the web
 * success response gives: the columns are `decimal(15,2)`, MySQL returns the string `"200.00"` and
 * SQLite's type affinity returns the number `200`, so a `(string)` cast hands a client two shapes
 * for one figure depending on the engine. The explicit format pins it, and with `'.'`/`''` the
 * answer does not move with the application locale either.
 *
 * It states figures and identifiers only. It computes nothing: every number here was written by the
 * engine inside {@see \App\Services\OrderExchange::record()}'s transaction and is read back verbatim.
 */
final class ExchangePayload
{
    /**
     * @param  object  $exchange  a stored exchange model or a raw `order_exchanges` row
     * @return array<string, mixed>
     */
    public static function row(object $exchange): array
    {
        return [
            'exchange_id' => (int) ($exchange->id ?? 0),
            'product_id' => (int) ($exchange->product_id ?? 0),
            'variant_id' => (int) ($exchange->variant_id ?? 0),
            'replacement_product_id' => (int) ($exchange->replacement_product_id ?? 0),
            'replacement_variant_id' => (int) ($exchange->replacement_variant_id ?? 0),
            'units' => (int) ($exchange->units ?? 0),
            /*
             * `J332` — THE FOUR COMPONENTS KEPT APART, exactly as the web success response keeps
             * them, so no client reconstructs one from the difference. `original_shipping_source`
             * says WHY the shipping component is what it is, so a 0.00 can be told from "another
             * exchange on this order already carries the delivery charge".
             */
            'original_refundable' => self::money($exchange->original_refundable ?? 0),
            'original_shipping_refundable' => self::money($exchange->original_shipping_refundable ?? 0),
            'original_shipping_source' => (string) ($exchange->original_shipping_source ?? ''),
            'replacement_price' => self::money($exchange->replacement_price ?? 0),
            'replacement_shipping_charge' => self::money($exchange->replacement_shipping_charge ?? 0),
            'shipping_policy_confirmed' => (bool) ($exchange->shipping_policy_confirmed ?? false),
            'difference' => self::money($exchange->difference ?? 0),
            'direction' => (string) ($exchange->direction ?? ''),
            'settlement_state' => (string) ($exchange->settlement_state ?? ''),
            /* Nullable on the row and reported as null, never coerced to '' — a missing rail and a
               named one are different facts a client branches on. */
            'settlement_rail' => $exchange->settlement_rail ?? null,
            'currency_code' => $exchange->currency_code ?? null,
        ];
    }

    private static function money($value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
