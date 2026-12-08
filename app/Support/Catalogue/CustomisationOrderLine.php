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
 * `PRD-004` asks for TWO things and this class is the first. The PRICE is `PRICE-003`'s object and
 * is owned by the pricing lane: not one of the eleven customisation and option tables carries a
 * price column, `PrdCustomisationAndCollectionsTest` asserts that absence deliberately, and nothing
 * here reads or computes an amount.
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
            ];
        }

        return $entries;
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
            $parts[] = $entry['value'] !== ''
                ? $entry['label'] . ': ' . $entry['value']
                : $entry['label'] . ': ' . __('a file you uploaded');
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
