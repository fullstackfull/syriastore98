<?php

namespace App\Support\Api;

use App\Services\StockHolds;

/**
 * `INV-002` — THE ONE SHAPE THE ADMIN API REPORTS HELD STOCK IN.
 * =================================================================================================
 *
 * `GET api/admin/stock-holds` is the only handler that uses it today, and it lives in its own class
 * for the reason {@see ShipmentPayload} states and this slice measured again: the merchant's web
 * screen and the app must describe one hold with one vocabulary, and a hand-copied array in a
 * controller is written once against whichever shape the developer happened to read.
 *
 * -------------------------------------------------------------------------------------------------
 * `available` CLAMPS AT ZERO AND IS THEREFORE SILENT, SO `over_committed` TRAVELS BESIDE IT
 * -------------------------------------------------------------------------------------------------
 *
 * {@see \App\Support\Commerce\InventoryQuantities::availableUnits()} answers `max(0, recorded -
 * held)`, so *"nothing is free"* and *"nothing is promised"* are the SAME READING — zero. A door
 * that published `available` alone would therefore be worse than no door: the shipped app prints
 * `product_stock`, and a merchant comparing a smaller figure on the phone with the bigger one in
 * the browser, with nothing in the payload able to explain the difference, concludes the smaller one
 * is broken.
 *
 * So `over_committed` is NOT OPTIONAL AND IS NOT A SEPARATE ENDPOINT. Every line in this payload
 * carries all nine figures, always, including on a store with no holds at all and on an
 * installation where the ledger table does not exist — where they are honestly zero and
 * `ledger_installed` says which of the two is true.
 *
 * -------------------------------------------------------------------------------------------------
 * NOTHING HERE COMPUTES A QUANTITY
 * -------------------------------------------------------------------------------------------------
 *
 * Every figure arrives from {@see \App\Support\Commerce\InventoryFigures::forLine()}, which is the
 * one engine; every phrase arrives from {@see StockHolds::holderPhrase()}, which is the one
 * vocabulary. There is no subtraction, no clamp and no tenancy predicate in this file. `INV-002`
 * asks for a single source for the three quantities and `StockHoldLedgerTest` asserts by source
 * census that the one subtraction in the codebase has no second copy — a derived figure assembled
 * in a payload class is exactly the second copy that census exists to find.
 *
 * -------------------------------------------------------------------------------------------------
 * THE STABLE-KEY / LABEL SPLIT, AND WHY THE LOCALE IS PASSED IN
 * -------------------------------------------------------------------------------------------------
 *
 * `OrderStatusContract` established it: a `*_type` / `*_key` value is the STABLE machine string and
 * is never translated; a `*_label` is the display string in the MERCHANT's own language. This API
 * never runs `SetLocate`, so a bare `__()` would answer in the application default language rather
 * than theirs — hence `trans(..., $locale)` and {@see OrderStatusContract::localeForRequest()}.
 *
 * @see \App\Http\Controllers\Api\StockHoldApiController
 * @see \Tests\Feature\Commerce\Inv002StockHoldApiDoorTest
 */
final class StockHoldPayload
{
    /**
     * ONE LINE: the nine figures, the two agreement booleans, and a sentence when it is promised
     * past the shelf.
     *
     * `line_key` TRAVELS INSIDE THE ENTRY and the list is a JSON ARRAY rather than an object keyed
     * by it — `ShipmentPayload::forOrder()`'s measured reason, in its own words: `json_encode` of a
     * PHP array whose keys are `'0'`, `'1'` emits an ARRAY while one keyed `'0'`, `'2'` emits an
     * OBJECT, so a client would receive two different JSON types from one endpoint depending on
     * which lines happened to be present.
     *
     * @param  array<string, mixed>  $figures  what `InventoryFigures::forLine()` returned
     * @return array<string, mixed>
     */
    public static function line(
        int $productId,
        int $variantId,
        string $name,
        array $figures,
        ?string $locale = null
    ): array {
        $locale = $locale ?: OrderStatusContract::localeForRequest();

        $over = (int) ($figures['over_committed'] ?? 0);

        return [
            'line_key' => StockHolds::lineKey($productId, $variantId),
            'product_id' => $productId,
            'variant_id' => $variantId,
            'name' => $name,
            /*
             * THE NINE, SPELLED OUT RATHER THAN SPREAD, so a key added to the engine cannot
             * silently widen this contract -- the app would receive a field no document describes
             * and no client parses.
             *
             * THE `??` DEFAULTS ARE A FALLBACK, NOT A GUARD, AND SAYING SO IS THE POINT: a figure
             * REMOVED from the engine arrives here as a zero, quietly, and nothing at runtime
             * complains. What catches that is a test, in two places and deliberately not one --
             * `Inv002StockHoldApiDoorTest::test_neither_new_file_computes_an_availability_of_its_own`
             * requires each of the nine to be read from `$figures` by name, and
             * `Inv002StockHoldsApiContractTest` pins the key set and the types the app parses. An
             * earlier draft of this comment claimed the absence "fails loudly here", which was
             * false of this code.
             */
            'recorded' => (int) ($figures['recorded'] ?? 0),
            'available' => (int) ($figures['available'] ?? 0),
            'held' => (int) ($figures['held'] ?? 0),
            'over_committed' => $over,
            'reserved' => (int) ($figures['reserved'] ?? 0),
            'on_hand' => (int) ($figures['on_hand'] ?? 0),
            'undetermined_orders' => (int) ($figures['undetermined_orders'] ?? 0),
            'tracked' => (bool) ($figures['tracked'] ?? false),
            'exists' => (bool) ($figures['exists'] ?? false),
            /*
             * THE TWO AGREEMENT CHECKS ARE PUBLISHED RATHER THAN SWALLOWED. A client that sees
             * `false` here is looking at a figure whose two readers disagree, and the honest thing
             * is for the app to be able to say so. {@see \App\Support\Commerce\InventoryFigures}
             *
             * **THE DEFAULT IS `false`, AND IT WAS `true` UNTIL THE MUTATION ROSTER REFUSED IT.**
             * With `?? true` a caller that bypassed `InventoryFigures::forLine()` and asked the
             * engine directly published `reserved_agrees: true` having checked nothing -- the
             * mutation that does exactly that SURVIVED, which is the vacuous-check shape CLAUDE.md
             * records: a check that reports success when it did not run is worse than no check.
             * "We did not verify" is not "they agree".
             */
            'reserved_agrees' => (bool) ($figures['reserved_agrees'] ?? false),
            'held_agrees' => (bool) ($figures['held_agrees'] ?? false),
            /*
             * THE SENTENCE THE CLAMP CANNOT SAY, in the merchant's own language and in the SAME
             * WORDS the web screen uses — `resources/views/stock_hold/index.blade.php` prints this
             * key, so the phone and the browser explain one situation identically. Null when
             * nothing is over-committed: an empty string would make a client print an empty banner.
             */
            'over_committed_sentence' => $over > 0
                ? self::phrase(
                    ':count more units are promised than you now have. Release a reservation or receive more stock.',
                    $locale,
                    ['count' => $over]
                )
                : null,
        ];
    }

    /**
     * ONE LIVE HOLD, as the merchant's screen lists it: what, how many, for whom, until when, why.
     *
     * THE PRODUCT NAME IS OPTIONAL AND THE LINE KEY IS THE FALLBACK, which is not tidiness: the
     * ledger joins nothing by design, so a hold whose product was deleted keeps its row and the
     * merchant must still be able to see it and release it. The web screen makes the same choice in
     * the same place.
     *
     * @param  object  $hold  a raw row from {@see StockHolds::live()}
     * @return array<string, mixed>
     */
    public static function hold($hold, ?string $name = null, ?string $locale = null): array
    {
        $locale = $locale ?: OrderStatusContract::localeForRequest();

        $type = (string) ($hold->holder_type ?? '');

        return [
            'id' => (int) ($hold->id ?? 0),
            'line_key' => (string) ($hold->line_key ?? ''),
            'product_id' => (int) ($hold->product_id ?? 0),
            'variant_id' => (int) ($hold->variant_id ?? 0),
            'name' => $name !== null && trim($name) !== ''
                ? $name
                : (string) ($hold->line_key ?? ''),
            'quantity' => (int) ($hold->quantity ?? 0),
            /* THE STABLE MACHINE VALUE, NEVER TRANSLATED -- it is what a release call must send
               back, and a client that round-tripped the LABEL would send a holder type that exists
               in no vocabulary. */
            'holder_type' => $type,
            'holder_type_label' => self::phrase(StockHolds::holderPhrase($type), $locale),
            'holder_id' => (string) ($hold->holder_id ?? ''),
            'expires_at' => $hold->expires_at === null ? null : (string) $hold->expires_at,
            'note' => $hold->note === null || trim((string) $hold->note) === ''
                ? null
                : (string) $hold->note,
        ];
    }

    /**
     * THE ENVELOPE'S OWN SENTENCE FOR A RELEASE, in the merchant's language.
     *
     * HERE RATHER THAN IN THE CONTROLLER so that every translated string this feature emits goes
     * through one method with one locale argument. A `trans()` in the handler would have been a
     * second place deciding how the merchant's language reaches a sentence, and the locale fallback
     * is exactly where this slice's roster already found a duplicated reader.
     *
     * **BOTH OUTCOMES ARE A SUCCESS.** A retried release is the ordinary case, not an error, so the
     * two differ in WORDS and not in `status` -- which is also why neither string may be reused for
     * a refusal.
     */
    public static function outcome(bool $released, string $locale): string
    {
        return $released
            ? self::phrase('Stock released.', $locale)
            : self::phrase('That reservation had already ended.', $locale);
    }

    /**
     * TRANSLATE ONE PHRASE WITH THE MERCHANT'S LOCALE — the public door onto {@see phrase()}.
     *
     * Exists so the refusal vocabulary of {@see StockHolds::refusalPhrase()} reaches the API in the
     * merchant's language through the SAME two lines every other string in this payload uses. The
     * alternative was a `trans()` in the controller, which would have been a second place deciding
     * how a locale reaches a sentence — and the locale fallback is exactly where this slice's
     * mutation roster already found a duplicated reader doing real harm.
     */
    public static function phraseFor(string $phrase, string $locale): string
    {
        return self::phrase($phrase, $locale);
    }

    /**
     * Translate with the merchant's locale, falling back to the key itself.
     *
     * {@see ShipmentPayload::phrase()} is the same three lines for the same reason; the parameters
     * are what `:count` needs.
     *
     * @param  array<string, mixed>  $replace
     */
    private static function phrase(string $phrase, string $locale, array $replace = []): string
    {
        $translated = trans($phrase, $replace, $locale);

        return is_string($translated) ? $translated : $phrase;
    }
}
