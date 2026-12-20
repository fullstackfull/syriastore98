<?php

namespace App\Support\Api;

use App\Services\OrderExchange;

/**
 * ONE HOME FOR THE SENTENCE AN EXCHANGE OUTCOME IS REPORTED WITH.
 * =================================================================================================
 *
 * `RET-003` / `RET-004`. The merchant web handler {@see \App\Http\Controllers\OrderController::order_exchange()}
 * and the admin-API door {@see \App\Http\Controllers\Api\OrderExchangeApiController} both have to
 * turn an {@see OrderExchange} state into a sentence a merchant reads. Until this class they could
 * only do it by each carrying its OWN `match` over the same seventeen states — the duplicated-map
 * hazard `CLAUDE.md` records in eleven other places, and the one that bites a money path hardest,
 * because the two copies drift and one screen then tells a merchant something the other does not.
 *
 * So the MAP lives here, once, and both callers read it:
 *
 *   - the WEB handler wraps it in `__()`, which resolves against the `web` locale `SetLocate` sets;
 *   - the API door re-translates it with {@see AdminApiStore::locale()}, because `__()` on an
 *     `api/admin` controller resolves against `config('app.locale')` — `SetLocate` is appended to
 *     the `web` middleware group only, so an Arabic merchant's phone would otherwise be answered in
 *     English (measured on the warehouse doors the day they shipped).
 *
 * **EVERY KEY HERE ALREADY EXISTS IN BOTH `en.json` AND `ar.json`.** They are the exact strings the
 * web handler has used since `RET-003`, so this class introduces no localisation key and moves no
 * translation ratchet — it only stops the two surfaces owning separate copies of them.
 *
 * **NO `default` ARM, DELIBERATELY.** `keyFor()` is exhaustive over the states {@see OrderExchange::record()}
 * can refuse with, and an unmapped state is a programming error that should surface as one rather
 * than as a silent empty sentence. {@see OrderExchange::EXCHANGED} is a success and never reaches
 * here, which is why it is absent rather than mapped to a refusal.
 */
final class ExchangeOutcomes
{
    /** The success sentence. A key present in both language files since `RET-003`. */
    public const RECORDED_KEY = 'Exchange recorded against this order.';

    /**
     * The English sentence key for one refusal state.
     *
     * The caller translates it; this returns only the key, so the web and the API cannot disagree
     * about WHICH sentence a state carries even when they resolve the locale differently.
     */
    public static function keyFor(string $state): string
    {
        return match ($state) {
            OrderExchange::REFUSED_NOT_AUTHORISED => 'Permission denied.',
            OrderExchange::REFUSED_TABLE_ABSENT => 'Exchanges are not available on this installation.',
            OrderExchange::REFUSED_NOT_DELIVERED => 'An exchange can only be recorded for a delivered order.',
            OrderExchange::REFUSED_UNREADABLE_LINES => 'This order\'s items could not be read.',
            OrderExchange::REFUSED_LINE_NOT_ON_ORDER => 'That item is not on this order.',
            OrderExchange::REFUSED_LINE_NOT_RETURNED => 'Mark the item returned first; there is nothing to exchange yet.',
            OrderExchange::REFUSED_ALREADY_EXCHANGED => 'This item has already been exchanged.',
            OrderExchange::REFUSED_NO_QUOTED_PRICE => 'Enter the price of the replacement item.',
            /* `J332`: the replacement carriage charge is quoted, never inferred. Absent means none,
               so this sentence is only ever reached by a value that is not a usable amount. */
            OrderExchange::REFUSED_NO_QUOTED_SHIPPING => 'Enter the delivery charge for the replacement as an amount, or leave it empty if there is none.',
            OrderExchange::REFUSED_REPLACEMENT_FOREIGN => 'That replacement item does not belong to this store.',
            OrderExchange::REFUSED_REPLACEMENT_MISSING => 'That replacement item could not be found.',
            OrderExchange::REFUSED_REPLACEMENT_UNAVAILABLE => 'There is not enough stock of the replacement item.',
            OrderExchange::REFUSED_ENTITLEMENT_UNREADABLE => 'What this order has already paid back could not be read. Nothing was changed.',
            OrderExchange::REFUSED_REFUND_IN_FLIGHT => 'A refund on this order is approved and not yet paid. Settle or cancel it first.',
            OrderExchange::REFUSED_UNREADABLE_LINE_SHAPE => 'This order\'s items could not be read.',
            OrderExchange::REFUSED_UNITS_EXCEED_RETURN => 'You have asked for more units than this item records as returned. The replacement price is the total for the units being sent.',
            OrderExchange::REFUSED_WRITE_FAILED => 'The exchange could not be recorded. Nothing was changed.',
        };
    }
}
