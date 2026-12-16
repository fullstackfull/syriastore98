<?php

namespace App\Support\Catalogue;

/**
 * `PRD-003` / `PRD-004` — WHAT THE SHOPPER CHOSE, READ BACK OFF ONE BASKET OR ORDER LINE.
 * =================================================================================================
 *
 *     PRD-003  متغيرات وخيارات وتخصيصات نصية وملفات وألوان.
 *     PRD-004  حفظ خيارات التخصيص والسعر في سجل الطلب.
 *              Store the customisation choice and its price in the order record
 *
 * `PRD-004` ASKS FOR TWO THINGS AND THIS CLASS NOW CARRIES BOTH. It said until 2026-12-15 that
 * *"the PRICE is `PRICE-003`'s object and is owned by the pricing lane: not one of the eleven
 * customisation and option tables carries a price column, `PrdCustomisationAndCollectionsTest`
 * asserts that absence deliberately, and nothing here reads or computes an amount"*. `PRICE-003`
 * built the price and that census now asserts the opposite in a stricter form — exactly two columns,
 * named exactly `surcharge`, and still none on the other seven tables.
 *
 * What is true of this class is narrower and worth stating precisely, because it is the property
 * that keeps a receipt honest: it READS the recorded amount and NEVER re-derives one.
 * {@see surchargeOn()} multiplies the snapshot by the line's quantity and
 * {@see \App\Support\Catalogue\CustomisationSurcharge} owns every other arithmetic step. The two
 * cart readers had already added the amount into the line's `final_price` before an order was
 * written, so a surface that added it again would double-charge the DISPLAY on every personalised
 * order while the bill stayed right — which is the harder half of that defect to notice.
 *
 * -------------------------------------------------------------------------------------------------
 * NOTHING WAS ADDED TO ANY ORDER WRITER, AND THAT IS THE POINT
 * -------------------------------------------------------------------------------------------------
 *
 * `orders.product_json` is `json_encode()` of the basket slice the two cart readers build
 * (`Api\ApiController::cart_list()` and `Cart::cart_list_cookie()`), copied verbatim by
 * `PaymentController`, `Api\ApiController::place_order()` and the seven gateway return handlers —
 * **nine near-copies of the same checkout block**. {@see CartCustomisationLine} writes one additive
 * `customisation` key per line on both readers, so every order placed afterwards records the
 * answers with no change to any of the nine. `availability` and `bundle` are the two precedents,
 * and `BundleOrderLine` is the class whose shape this one follows.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A SNAPSHOT ON THE LINE AND NOT A QUERY, GIVEN THAT THE ANSWER ROWS SURVIVE
 * -------------------------------------------------------------------------------------------------
 *
 * `ProductCustomisations::attachCartToOrder()` re-points the answer rows from the basket line to
 * the order, so `forOrder()` answers "everything this order needs made" — and that is the right
 * read for a picking list. It is the WRONG read for ONE LINE of an order, for a reason this slice
 * created: two differently-engraved copies of the same product are now two basket lines, and
 * `attachCartToOrder()` nulls `cart_id` as it sets `order_id` (one row can never answer to both),
 * so after checkout the rows no longer say WHICH line each answer came from. A per-line read from
 * the pivot would print both engravings under both lines.
 *
 * The line's own key cannot have that problem: it was written while the basket still existed, by
 * the reader that was looking at that line.
 *
 * AND AN ORDER IS A RECORD OF WHAT WAS BOUGHT. The label and type are snapshots taken when the
 * shopper answered — `ProductCustomisations::put()` stores them on the row for the same reason —
 * so renaming a field or retyping it does not rewrite a receipt. Reading the live definition back
 * would show a merchant today's wording over last month's order.
 *
 * -------------------------------------------------------------------------------------------------
 * NO QUERY AT ALL, WHICH IS A MEASURED SECURITY PROPERTY AND NOT A PERFORMANCE ONE
 * -------------------------------------------------------------------------------------------------
 *
 * `resources/views/order/view.blade.php` records the measurement: a catalogue lookup from an order
 * line — `Product::where('id', $item['product_id'])` — *"returned whichever product held that id…
 * store A's order naming store B's product id rendered store B's file path"*. `product_json` is
 * written at checkout from the cart and S19 established that a cart can carry a foreign product
 * id. So this class reads the array it was handed and issues no query; a test asserts that over
 * this file's source.
 *
 * -------------------------------------------------------------------------------------------------
 * ABSENT-SAFE IN THREE DIRECTIONS
 * -------------------------------------------------------------------------------------------------
 *
 * {@see on()} answers `[]` for a line with no `customisation` key (every order placed before this
 * feature, which is left UNMARKED rather than described as having no options), a line whose value
 * does not parse, and an entry that is not a `{label, value}` pair. An absence is never rendered
 * as a claim.
 */
final class CustomisationOrderLine
{
    /** The key the two cart readers write on each basket line, and therefore on each order line. */
    public const KEY = 'customisation';

    /**
     * The answers recorded on one line, each `{label, type, value, file_path}`.
     *
     * @param  mixed  $line  one entry of `product_json`, as an array or an object
     * @return list<array{label: string, type: string, value: string, file_path: string}>
     */
    public static function on(mixed $line): array
    {
        $raw = self::read($line, self::KEY);

        if (is_string($raw)) {
            // A `product_json` round-trip can leave a nested value as a JSON string. Decoded here
            // rather than refused, because the alternative is a merchant seeing nothing at all.
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : null;
        }

        if (! is_array($raw)) {
            return [];
        }

        $entries = [];

        foreach ($raw as $entry) {
            $label = trim((string) (self::read($entry, 'label') ?? ''));
            $value = trim((string) (self::read($entry, 'value') ?? ''));
            $path = trim((string) (self::read($entry, 'file_path') ?? ''));

            // A label with neither a value nor a file is not an answer — it is a field the shopper
            // left blank, and printing the label alone would read as "they chose nothing for this".
            if ($label === '' || ($value === '' && $path === '')) {
                continue;
            }

            $entries[] = [
                'label' => $label,
                'type' => trim((string) (self::read($entry, 'type') ?? '')),
                'value' => $value,
                'file_path' => $path,
                /* `PRICE-003`. The recorded per-UNIT amount, defaulted to `'0.00'` for a line
                   answered before the column existed. A missing key is "nothing extra" and never
                   an error -- the same rule this class applies to every other absence. */
                CustomisationSurcharge::KEY => CustomisationSurcharge::cleanAmount(
                    self::read($entry, CustomisationSurcharge::KEY)
                ) ?? CustomisationSurcharge::NONE,
            ];
        }

        return $entries;
    }

    /**
     * WHAT THE PERSONALISATION ADDED TO THIS LINE, as a 2-dp string.
     *
     * READ, NOT RE-DERIVED, AND NOT ADDED TO ANYTHING. The two cart readers already added this into
     * the line's `final_price` before the order was written, so a surface that added it again would
     * double-charge the display on every personalised order. This answers *"which part of the line
     * total is the extra"* for a merchant reading a receipt, and nothing else.
     *
     * The quantity comes from the line, because the recorded amount is per UNIT and two engraved
     * mugs cost two engravings.
     */
    public static function surchargeOn(mixed $line): string
    {
        $qty = self::read($line, 'qty') ?? self::read($line, 'quantity') ?? 1;

        return CustomisationSurcharge::forEntries(self::on($line), max(1, (int) $qty));
    }

    /** The per-UNIT extra on this line, for a surface that prints it beside the unit price. */
    public static function surchargePerUnitOn(mixed $line): string
    {
        return CustomisationSurcharge::perUnitForEntries(self::on($line));
    }

    /** Does this line record any personalisation at all? */
    public static function has(mixed $line): bool
    {
        return self::on($line) !== [];
    }

    /**
     * ONE SENTENCE FOR A SURFACE THAT HAS ROOM FOR ONE — a basket row, a receipt line.
     *
     * `«Engraving: For Dad» · «Glaze: Red»` rather than a table: the two basket views and the
     * checkout summary print inside a cell that already holds the product name, the variant and
     * two badges. The order screen has room for the pairs and renders them itself, which is why
     * this returns a string and {@see on()} returns the data.
     *
     * A FILE ANSWER IS NAMED AND ITS PATH IS NOT PRINTED. The path is an internal storage key; a
     * shopper reading their own basket learns nothing from it and a merchant reads the file from
     * the order screen's own link. Nothing shopper-facing has ever printed a stored path and this
     * is not the place to start.
     */
    public static function sentence(mixed $line, string $separator = ' · '): string
    {
        $parts = [];

        foreach (self::on($line) as $entry) {
            $said = $entry['value'] !== ''
                ? $entry['label'] . ': ' . $entry['value']
                : $entry['label'] . ': ' . __('a file you uploaded');

            /*
             * `PRICE-003`. THE CHARGE IS SAID BESIDE THE ANSWER IT BELONGS TO, not totalled at the
             * end of the sentence. A shopper with three personalisations, one of which costs money,
             * has to be able to tell WHICH -- a trailing total is a figure they then have to
             * attribute themselves, and on a basket line that already shows a price it reads as a
             * second, contradictory line total.
             *
             * `currency_format_with_sym()` with the STORE and no product id: the third argument
             * makes that helper re-read the product's own price and DISCARD the amount handed to
             * it, which would print the product's price in place of every surcharge on the page.
             * THE `store_id` READ IS A HOOK AND NOT A FACT, and this comment said it was a fact
             * until the independent review of this slice measured it, 2026-12-16. NO line carries
             * `store_id`: neither cart reader writes that key onto a `product_list` entry and
             * `Order::order_detail()`'s fixed key list does not either, so the argument is ALWAYS
             * null and the amount is formatted by `getAdminAllSetting()`'s ambient resolution --
             * which on a storefront route is `getRouteStoreId()`, i.e. the right store for the
             * shopper whose basket it is. The read is kept because adding `store_id` to a line
             * would be a change to a PUBLISHED payload (the Flutter manifest pins this surface's
             * keys), and because a line that one day carries one should win over the ambient
             * answer. Both of this sentence's live callers are storefront views; no panel screen
             * calls it, which is why the merchant case the old wording worried about does not
             * arise -- `order/view.blade.php` prints the pairs itself.
             */
            if (CustomisationSurcharge::isCharged((string) ($entry[CustomisationSurcharge::KEY] ?? '0'))) {
                $said .= ' ' . __('(+:amount)', [
                    'amount' => currency_format_with_sym(
                        $entry[CustomisationSurcharge::KEY],
                        self::read($line, 'store_id') ?: null
                    ),
                ]);
            }

            $parts[] = $said;
        }

        return implode($separator, $parts);
    }

    /**
     * One key off an array or an object, without caring which it is.
     *
     * `product_json` is decoded as an ARRAY by the merchant order screen and as OBJECTS by parts of
     * the checkout path (`json_decode(json_encode($response))`), and a reader that assumed one
     * shape would work on one screen and silently render nothing on the other — which is the
     * failure mode this whole class exists to avoid.
     */
    private static function read(mixed $carrier, string $key): mixed
    {
        if (is_array($carrier)) {
            return $carrier[$key] ?? null;
        }

        if (is_object($carrier)) {
            return $carrier->{$key} ?? null;
        }

        return null;
    }
}
