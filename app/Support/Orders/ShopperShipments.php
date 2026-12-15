<?php

namespace App\Support\Orders;

use App\Services\OrderShipments;

/**
 * `INV-008` — WHAT THE SHOPPER IS TOLD ABOUT THEIR OWN PARCELS, AND IT IS NOT THE MERCHANT'S CARD.
 * =================================================================================================
 *
 * The owner's ruling of 2026-12-05 approved *"proper recorded shipments with an independent shipment
 * data model"* and *"Support order-line quantities and partial fulfilment"*. The plan's clause is
 * §04-B's «توزيع التنفيذ على عدة مستودعات وشحنات جزئية», repeated in §04-D as «شحنات جزئية
 * ومستودعات متعددة».
 *
 * `INV-008` built the merchant's half: {@see \App\Services\OrderShipments} records the parcels,
 * `resources/views/order/partials/shipments.blade.php` is the dispatch card, and
 * {@see \App\Support\Api\ShipmentPayload} puts them on the admin API for the shipped Flutter admin
 * app. **MEASURED on this head before this class existed: the word `shipment` occurred ZERO times in
 * `resources/views/front_end`, ZERO times in `themes/`, and ZERO times in
 * `Api\ApiController` — the storefront API.** So a merchant could ship two of three items and the
 * person waiting for the box was told only the one old `orders.delivered_status` label, which cannot
 * express "part of it is on its way". That is the journey leg this class closes.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THREE THINGS THE SHOPPER IS NOT SHOWN, EACH FOR ITS OWN REASON
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 *   1. **A `draft` parcel.** `draft` is "recorded and not yet handed over" — a merchant's working
 *      state while they pack. It commits its units *inside the platform* so that two staff cannot
 *      both ship the same two units ({@see ShipmentState::commitsUnits()}), and that bound is a
 *      merchant-facing control, not a promise to the customer. Printing "1 of 3 items shipped" for a
 *      box still on the packing bench is a statement about the world that is not true yet, and the
 *      shopper has no way to tell it from a box in a van. So a draft is invisible here and its units
 *      count as still to come.
 *   2. **The reconciliation verdict.** {@see ShipmentState::reconcile()} classifies the ways this
 *      record and `orders.delivered_status` can disagree — nine other doors write that column and
 *      what it should mean once parcels exist is the owner's open question `H4`. It is a signal for
 *      the merchant and for an operator reading a log; on the shopper's page it would be the
 *      platform telling a customer its own two records disagree.
 *   3. **`warehouse_id`, `notes` and `recorded_by`.** Which shelf the units came off, what the
 *      packer wrote on the record, and which member of staff did it. None of it is the customer's,
 *      and `notes` is free text a merchant wrote for themselves.
 *
 * A parcel **cancelled after it had departed** IS shown, with its own sentence. The shopper has
 * already seen that tracking number; removing the row silently is the worse answer, and the honest
 * one is that it is not coming and the units are back on the order.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * THE ARITHMETIC, STATED BECAUSE IT DIFFERS FROM THE MERCHANT'S ON PURPOSE
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * Both sides start from the same `shippable` figure — `OrderShipments::remainingFor()`'s per-line
 * `ordered − withdrawn`, which is the one place returns, exchanges and a cancelled order are
 * subtracted. Nothing is recomputed here.
 *
 * They then count "shipped" over DIFFERENT SETS OF PARCELS:
 *
 *     merchant:  states that COMMIT units        = draft + dispatched + delivered
 *     shopper:   states that have DEPARTED       =         dispatched + delivered
 *
 * `ShipmentState::DEPARTED` and `::commitsUnits()` are the project's own two published sets and this
 * class reuses them rather than listing states; `ShipmentState`'s own header records that they
 * answer different questions.
 *
 * WORKED EXAMPLE, which is the one pinned by
 * `Inv008ShopperShipmentsTest::test_a_draft_parcel_is_invisible_and_its_units_are_still_to_come`:
 * an order of one line, 3 units. One parcel of 1 unit `dispatched`, one parcel of 1 unit `draft`.
 *
 *     shippable                 3        3
 *     shipped        merchant   2   (the draft holds one)
 *                    shopper    1   (one has actually left)
 *     remaining      merchant   1
 *                    shopper    2
 *     fulfilment     both       partially_shipped
 *
 * So the merchant's card correctly refuses a third unit on a new parcel while the shopper is
 * correctly told that two items are still to come. **THE TWO FIGURES ARE NOT A DISAGREEMENT AND
 * MUST NOT BE "RECONCILED" INTO ONE**: they are answers to two different questions, and the only
 * bound that may ever be computed from this class is zero — it is a read, and
 * `OrderShipments::record()` remains the sole writer and the sole place the over-ship bound lives.
 *
 * `fulfilment` is `ShipmentState::fulfilmentOf()` applied to the shopper's pair, so the vocabulary
 * is the published one and a new order-level value cannot appear on the storefront without
 * `ShipmentState::ORDER_FULFILMENTS` growing — which its own ratchet already guards.
 *
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 * TENANCY AND OWNERSHIP: BOTH IDS COME OFF THE ORDER ROW
 * ═════════════════════════════════════════════════════════════════════════════════════════════════
 *
 * `$order->store_id` and `$order->id`, never a request value — CLAUDE.md: *"A tenant predicate built
 * from caller-supplied input is not a tenant check — it only compares the caller's own two values."*
 * `OrderShipments` then writes a `store_id` predicate on every statement, which is the whole
 * tenancy control for these two tables: neither has a model and neither is in
 * `config/tenancy.php`'s `scoped_models`.
 *
 * **IT ASKS NO OWNERSHIP QUESTION OF ITS OWN AND MUST NOT BE GIVEN ONE.** Whether the caller may see
 * THIS order is settled before this class is reached, by the surface:
 * `AccountProfileController::customerorder()` is behind
 * {@see \App\Http\Middleware\OrderDocumentAccessGuard}, whose `TARGETS` map carries
 * `{storeSlug?}/customerorder/{id}` with the shopper limb *"the order's `customer_id` equals their
 * id, is non-zero, and the order's store matches theirs"*; `Api\ApiController::order_detail()`
 * refuses on `resolveViewableOrder()` before building its payload; and the order list is built from
 * `Order::where('customer_id', …)->where('store_id', …)`. A second copy of that rule here would be a
 * control that cannot be isolated by a test and a second place to drift — the argument
 * `AccountProfileController::order_refund()` already records at its own guarded branch.
 *
 * NO MODEL, NO MIGRATION, NO RAW QUERY. It adds nothing to `app/Models/` (which
 * `tests/Unit/Tenancy/ClaudeMdCachableModelClaimTest` counts against a CLAUDE.md paragraph) and no
 * row to `ResidualTenancyExposureTest`'s raw-query inventory, because every statement it causes is
 * `OrderShipments`' own.
 */
final class ShopperShipments
{
    /**
     * The empty answer: honest when the migrations are absent, when the order has no readable lines,
     * and when nothing has been recorded.
     *
     * **`visible => false` IS THE KEY EVERY SURFACE BRANCHES ON**, and it is false whenever there is
     * nothing true to say. A storefront that branched on `parcels === []` instead would print an
     * empty "Shipments" heading on every order ever placed before this feature existed.
     *
     * @return array<string, mixed>
     */
    private const NOTHING = [
        'available' => false,
        'visible' => false,
        'readable' => false,
        'parcels' => [],
        'parcel_count' => 0,
        'shippable' => 0,
        'shipped' => 0,
        'remaining' => 0,
        'fulfilment' => ShipmentState::ORDER_NOTHING_TO_SHIP,
        'fulfilment_phrase' => '',
        'lines' => [],
    ];

    /**
     * Everything a storefront surface needs about one order's parcels.
     *
     * @param  \App\Models\Order|object|null  $order  the order row, already proved to be the
     *                                               caller's by the surface. Both ids are read off
     *                                               it; nothing is read from the request.
     * @return array<string, mixed>
     */
    public static function forOrder($order): array
    {
        if (! is_object($order)) {
            return self::NOTHING;
        }

        $storeId = filter_var($order->store_id ?? null, FILTER_VALIDATE_INT);
        $orderId = filter_var($order->id ?? null, FILTER_VALIDATE_INT);

        if ($storeId === false || $storeId <= 0 || $orderId === false || $orderId <= 0) {
            return self::NOTHING;
        }

        if (! OrderShipments::available()) {
            return self::NOTHING;
        }

        $shipments = app(OrderShipments::class);

        $answer = $shipments->remainingFor($storeId, $orderId);

        if (! ($answer['readable'] ?? false)) {
            /*
             * UNREADABLE IS SILENT ON THE STOREFRONT, and that is the opposite posture from the
             * merchant's card on purpose. `OrderShipments` fails CLOSED for the merchant — it
             * reports `unreadable` and refuses to hand back headroom — because a wrong answer there
             * lets units ship twice. Here the only consequence of an unreadable record is what the
             * customer is told, and *"we cannot read your shipments"* is a worse answer for them
             * than the order status line they already have. The merchant's screen and the log still
             * say so.
             */
            return ['available' => true] + self::NOTHING;
        }

        $parcels = $shipments->forOrder($storeId, $orderId);

        $visible = [];
        $departedByLine = [];

        foreach ($parcels as $parcel) {
            $state = is_string($parcel->state ?? null) ? $parcel->state : '';

            $departed = in_array($state, ShipmentState::DEPARTED, true);

            /*
             * SHOWN: a parcel that has departed, or one cancelled AFTER it had departed — which is
             * exactly what a `cancelled_at` beside a `dispatched_at` records. A parcel cancelled
             * from `draft` has both a `cancelled_at` and no `dispatched_at`, and the shopper never
             * saw it.
             */
            $cancelledInFlight = $state === ShipmentState::CANCELLED
                && ! empty($parcel->dispatched_at);

            if (! $departed && ! $cancelledInFlight) {
                continue;
            }

            $visible[] = self::parcel($parcel, $state);

            if (! $departed) {
                // A cancelled parcel's units are back on the order: `commitsUnits()` says so for the
                // merchant's bound and the shopper's count must agree with it, or a cancelled parcel
                // would leave the customer permanently short.
                continue;
            }

            foreach ((array) ($parcel->lines ?? []) as $line) {
                $key = (string) ($line->line_key ?? '');
                $departedByLine[$key] = ($departedByLine[$key] ?? 0) + max(0, (int) ($line->quantity ?? 0));
            }
        }

        $shippable = 0;
        $shipped = 0;
        $lines = [];

        foreach ((array) ($answer['lines'] ?? []) as $slot => $line) {
            $onLine = (int) ($line['shippable'] ?? 0);
            $gone = min($onLine, (int) ($departedByLine[(string) $slot] ?? 0));

            $shippable += $onLine;
            $shipped += $gone;

            $lines[] = [
                'line_key' => (string) ($line['line_key'] ?? $slot),
                'name' => is_string($line['name'] ?? null) ? $line['name'] : '',
                'ordered' => (int) ($line['ordered'] ?? 0),
                'shippable' => $onLine,
                'shipped' => $gone,
                'remaining' => max(0, $onLine - $gone),
            ];
        }

        $fulfilment = ShipmentState::fulfilmentOf($shippable, $shipped);

        return [
            'available' => true,
            /*
             * NOTHING TO SAY, SO NOTHING IS SAID. An order with no departed parcel is every order
             * placed before this feature and every order a merchant has not packed yet; its status
             * line already covers it. The one exception a reader might expect — an order whose only
             * parcel is a draft — is deliberately here too, for reason (1) in the header.
             */
            'visible' => $visible !== [],
            'readable' => true,
            'parcels' => $visible,
            'parcel_count' => count($visible),
            'shippable' => $shippable,
            'shipped' => $shipped,
            'remaining' => max(0, $shippable - $shipped),
            'fulfilment' => $fulfilment,
            'fulfilment_phrase' => ShipmentState::fulfilmentPhrase($fulfilment),
            'lines' => $lines,
        ];
    }

    /**
     * THE SAME ANSWER AS SEVEN ADDITIVE KEYS FOR `Order::order_detail()`.
     *
     * Every key is prefixed `customer_shipment` so that nothing can collide with
     * {@see \App\Support\Api\ShipmentPayload}'s `shipment*` keys — and that is not tidiness.
     * `Api\DashboardController::ViewOrder()` does
     * `array_merge((array) $order, ShipmentPayload::forOrder(...))`, so a key of the same name in
     * `order_detail()` would be SILENTLY OVERWRITTEN by the merchant's figure on the merchant's own
     * endpoint — the shopper's departed-basis count replaced by the committed-basis one with no
     * error anywhere. The prefix also says out loud which audience each figure is computed for,
     * which is the whole point of there being two (see the header's worked example).
     *
     * **ADDITIVE AND NULL-SAFE, the standard `P04-RET-02` set on this method.** Seven new keys, no key
     * removed, no key's type changed: `customer_shipments` is always a JSON array (`array_values`,
     * the re-keying trap `ShipmentPayload` records), the counts are always integers, and the two
     * labels are always strings. The shipped Flutter admin app ignores a key it does not declare.
     *
     * **`customer_shipment_remaining` IS NOT ZERO ON AN ORDER NOBODY HAS PACKED, and a client must
     * branch on the EMPTINESS rather than on the remainder.** Nothing has shipped, so every unit
     * really is still to come, and zeroing it would be a false statement about the order. The
     * figures are all zero in exactly one state — a record that could not be read — and the list
     * being empty is what says "there is nothing to show".
     * `Inv008ShopperShipmentsTest::test_the_payload_is_typed_and_honest_when_nothing_has_been_recorded`
     * pins it, after the first run of that case caught me asserting the opposite.
     *
     * LABELS COME FROM `trans(..., $locale)` AND NOT `__()`, the rule
     * `ShipmentPayload`'s header established: neither API surface runs `SetLocate`, so `__()` would
     * answer in the APPLICATION default language rather than the caller's.
     *
     * @param  \App\Models\Order|object|null  $order
     * @return array<string, mixed>
     */
    public static function payloadFor($order, ?string $locale = null): array
    {
        $answer = self::forOrder($order);
        $locale = $locale ?: \App\Support\Api\OrderStatusContract::localeForRequest();

        return [
            'customer_shipments' => array_values(array_map(
                function (array $parcel) use ($locale) {
                    $parcel['state_label'] = self::phrase($parcel['state_phrase'], $locale);
                    unset($parcel['state_phrase']);

                    return $parcel;
                },
                $answer['parcels']
            )),
            'customer_shipment_count' => (int) $answer['parcel_count'],
            'customer_shipment_fulfilment' => (string) $answer['fulfilment'],
            'customer_shipment_fulfilment_label' => $answer['fulfilment_phrase'] === ''
                ? ''
                : self::phrase($answer['fulfilment_phrase'], $locale),
            'customer_shipment_shipped' => (int) $answer['shipped'],
            'customer_shipment_remaining' => (int) $answer['remaining'],
            /*
             * THE PER-LINE FIGURES, A LIST AND NEVER AN OBJECT. `remainingFor()` keys its lines by
             * the order's own `product_json` key, which may be the string `'0'`, and `json_encode`
             * of an array keyed `'0'`,`'1'` emits a JSON ARRAY while one keyed `'0'`,`'2'` emits an
             * OBJECT -- so a client would get two different JSON types from the same endpoint
             * depending on which lines a shopper had returned. `forOrder()` already builds this as a
             * list and the key travels as `line_key` inside each entry; `array_values` here says so
             * at the boundary as well, which is the trap `ShipmentPayload` records.
             */
            'customer_shipment_lines' => array_values($answer['lines']),
        ];
    }

    /** `trans()` and not `__()`, for the locale reason in `payloadFor()`. */
    private static function phrase(string $phrase, string $locale): string
    {
        $translated = trans($phrase, [], $locale);

        return is_string($translated) ? $translated : $phrase;
    }

    /**
     * One parcel as the shopper sees it.
     *
     * The key spellings are {@see \App\Support\Api\ShipmentPayload::parcel()}'s wherever the same
     * fact is carried, so a client that already parses the admin shape needs no second reader —
     * MINUS `warehouse_id`, `notes` and the internal row id, and PLUS `cancelled_in_flight`, which
     * is the one thing a shopper needs that a merchant does not (their card shows the state in a
     * column of its own).
     *
     * **THE ROW ID IS WITHHELD AND THE REFERENCE IS NOT.** `order_shipments.id` is a global
     * auto-increment and therefore enumerable, which is the property `OrderShippingMethod`'s log
     * line exists to watch for on a neighbouring table. `reference` is unique per STORE, is what the
     * merchant quotes in a conversation, and is the thing the shopper needs to say back. No
     * storefront surface takes a shipment id, so nothing is lost.
     *
     * @param  object  $parcel
     * @return array<string, mixed>
     */
    private static function parcel(object $parcel, string $state): array
    {
        return [
            'reference' => (string) ($parcel->reference ?? ''),
            'carrier' => $parcel->carrier ?? null,
            'tracking_number' => $parcel->tracking_number ?? null,
            'state' => $state,
            'state_phrase' => ShipmentState::phraseOf($state),
            'cancelled_in_flight' => $state === ShipmentState::CANCELLED,
            'dispatched_at' => $parcel->dispatched_at ?? null,
            'delivered_at' => $parcel->delivered_at ?? null,
            'cancelled_at' => $parcel->cancelled_at ?? null,
            'items' => array_values(array_map(
                fn ($line) => [
                    'line_key' => (string) ($line->line_key ?? ''),
                    'product_id' => (int) ($line->product_id ?? 0),
                    'variant_id' => (int) ($line->variant_id ?? 0),
                    'quantity' => max(0, (int) ($line->quantity ?? 0)),
                ],
                (array) ($parcel->lines ?? [])
            )),
        ];
    }
}
