<?php

namespace App\Support\Reports;

/**
 * The one place that turns an order's stored `product_json` into lines a report loop may walk.
 *
 * WHY THIS EXISTS, MEASURED: `verify-report-chart-bodies-on-mysql` went red in CI on `614e9c235`
 * with four of fifteen checks failing, and the two handlers it named raised
 * `ErrorException: foreach() argument must be of type array|object, null given` on BOTH engines --
 * MariaDB in the roster, SQLite in a local repro -- so it was never a dialect fault.
 *
 * `orders.product_json` is declared `->nullable()`, so SQL NULL is a value the schema sanctions,
 * and `json_decode()` answers `null` for NULL, for an empty string and for malformed JSON. Eight
 * sites in `ReportController` did a bare `json_decode($order['product_json'], true)` straight into
 * a `foreach`, which `HandleExceptions` turns into HTTP 500 -- so ONE order row with an unreadable
 * product list took the whole report page down, carrying every other order in the window with it.
 *
 * A SHAPE A `json_last_error()` CHECK WOULD HAVE LET THROUGH, and it is valid JSON: a non-iterable
 * scalar (`null`, `5`, `"[]"`) decodes without error and `foreach` raises on it exactly as on NULL.
 * So the guard is `is_array()` on the DECODED value, not an error check on the decode.
 *
 * THE ITEM FILTER BELOW IS A TYPE CONTRACT, NOT A CRASH FIX, AND SAYING OTHERWISE WAS WRONG: this
 * docblock first claimed that an iterable of scalars (`[1,2,3]`) was "a second 500 one line later",
 * on the reasoning that `$product['qty']` would read an array offset on an int. It was asserted
 * without being measured and a mutation run refuted it -- `??` and `isset()` are both
 * null-coalescing reads that SUPPRESS that warning, and every read at all eight call sites is one
 * of the two, so a scalar line yields the default quantity and no error. Dropping the filter left
 * the route green.
 *
 * It is kept because it is what makes this method's declared return type TRUE for the next caller,
 * which may read a line without `??`. `OrderProductLinesTest` asserts the filter directly for that
 * reason, rather than through a route status that cannot see it.
 *
 * WHAT IT DELIBERATELY DOES NOT DO: it does not repair or default a quantity. `order_reports_chart`
 * reads `intval($product['qty'] ?? 1)` and `order_reports_chart_data` reads `?? 0` -- two different
 * answers for a line with no quantity, in two handlers that chart the same orders. That difference
 * is older than this class and harmonising it here would silently move a published figure, which is
 * a product decision rather than a crash fix. It is recorded in the gap register instead.
 *
 * `PosController::store()` encodes the till's cart KEYED BY PRODUCT ID, so a legitimate
 * `product_json` may be a JSON object rather than a list -- see `OrderFinancialService`'s own note,
 * which records a measured defect from refusing exactly that. `json_decode(..., true)` makes both a
 * list and an object an array and `foreach` walks both, so the till's shape passes through here
 * unchanged; `array_values()` is NOT applied, because the loops ignore the keys either way and
 * re-indexing would be a change with no reader.
 *
 * NOT FOR A READ-MODIFY-WRITE LOOP, AND THIS IS THE ONE WAY THIS HELPER CAN DESTROY DATA.
 * Measured 2026-12-17 while sweeping the remaining decode sites. The item filter above DROPS any
 * line that is not an array. That is correct for an accumulation loop, which only reads: a line it
 * cannot index contributes nothing either way. It is WRONG for a loop that mutates the decoded
 * array and saves it back, because the dropped lines never reach the re-encoded value -- so
 * swapping this helper into such a loop silently deletes order lines.
 *
 * `Order::<the return/restock loops at the two `!empty($Order->product_json)` guards>` are exactly
 * that shape: they set `$product_json[$key]['return'] = 1` and write the array back. They are
 * deliberately LEFT on their own `json_decode`, and they are not a gap in this sweep. Their
 * `!empty()` guard already covers the reachable input -- a NULL or empty column -- and the residue
 * is a non-empty string that decodes to something non-iterable, which on this schema requires a
 * write from outside the application. If that residue is ever closed, close it with a guard that
 * PRESERVES unparseable lines, not with this helper.
 */
final class OrderProductLines
{
    /**
     * @param  mixed  $order  anything array-accessible that carries a `product_json` key -- the
     *                        report loops hand this an `Order` model, which is `ArrayAccess`.
     * @return array<int|string, array<string, mixed>>
     */
    public static function of($order): array
    {
        $raw = is_array($order) || $order instanceof \ArrayAccess
            ? ($order['product_json'] ?? null)
            : (is_object($order) ? ($order->product_json ?? null) : null);

        if (! is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return [];
        }

        $lines = [];

        foreach ($decoded as $key => $line) {
            if (is_array($line)) {
                $lines[$key] = $line;
            }
        }

        return $lines;
    }
}
