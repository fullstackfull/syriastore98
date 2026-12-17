<?php

namespace App\Support\Reports;

/**
 * GAP-1438 residual (ii) -- THE ITEM-COUNT SERIES TALLIES THE ORDERS IT COULD NOT READ, THE WAY THE
 * MONEY SERIES TALLIES THE ORDERS IT REFUSED.
 * =================================================================================================
 *
 * GAP-1438 stopped one order with an unreadable `product_json` taking a whole report page down:
 * `OrderProductLines::of()` now answers `[]` for a null, an empty string, malformed JSON or a
 * non-array scalar instead of walking a `foreach` into it. But an order in that set now contributes
 * ZERO to the "Items ordered" tile and the per-day item series with nothing on the screen saying
 * so -- and zero is not the honest answer there, it is an undefined one. The order was placed; what
 * it held cannot be read; counting it as zero items understates what the store sold exactly as
 * adding two currencies together overstated it.
 *
 * `OrderChartMoneySeries` already has the right shape for this: `ReportCurrencyNarrowing::accepts()`
 * tallies the orders it leaves out of the money figures so `note()` can name the amount. This class
 * is the same predicate-with-a-tally for the COUNT figures -- it does not change any count, it
 * records how many of the orders behind a count could not be read, so the caller can disclose it.
 *
 * WHAT COUNTS AS UNREADABLE is {@see OrderProductLines::readable()}, which is false only for the set
 * that GAP-1438 made safe -- a value that did not decode to an array. An order whose list decoded
 * to an array is readable even when that array is empty or holds no line-shaped entries: its item
 * contribution is then DEFINED (zero, or the handler's `?? 1`/`?? 0` default), so it is not
 * disclosed here. That default disagreement between the two chart arms is residual (i), a product
 * decision for the owner, and it is deliberately NOT what this class measures.
 *
 * CALL {@see self::observe()} ONCE PER ORDER, the way the money series' `accumulate()` is called
 * once per order, so a disclosure of "excludes N orders" counts each order at most once.
 */
final class OrderItemCountIntegrity
{
    private int $examined = 0;

    private int $unreadable = 0;

    public static function make(): self
    {
        return new self();
    }

    /**
     * Take one order into the tally: count it, and count it again if its product list cannot be
     * read. Pass the same row the item loop reads, so "could not be read" here means exactly "the
     * item loop got no lines from it".
     *
     * @param  mixed  $order  anything {@see OrderProductLines::readable()} accepts -- a model, a
     *                        raw row or an array carrying `product_json`
     */
    public function observe($order): void
    {
        $this->examined++;

        if (! OrderProductLines::readable($order)) {
            $this->unreadable++;
        }
    }

    /** How many orders were taken into the tally. */
    public function examined(): int
    {
        return $this->examined;
    }

    /** How many of those orders had a product list the item count could not read. */
    public function unreadable(): int
    {
        return $this->unreadable;
    }

    /**
     * THE DISCLOSURE THE ITEM COUNT NEEDS, AS ONE LINE, OR '' WHEN THERE IS NOTHING TO SAY.
     *
     * Silent when every order read -- a merchant whose data is clean is not told about a limitation
     * that did not apply, which is the same rule `ReportCurrencyNarrowing::note()` keeps for a
     * single-currency store. The sentence is a first-party key declared in `en.json` and `ar.json`.
     */
    public function note(): string
    {
        if ($this->unreadable < 1) {
            return '';
        }

        return __('Item counts exclude :count order(s) whose product list could not be read.', [
            'count' => $this->unreadable,
        ]);
    }
}
