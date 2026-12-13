<?php

namespace App\Support\Metrics;

/**
 * `D-N35` / `P05-02`(2) — THE MONEY-TILE RULE, IN ONE PLACE, BECAUSE IT NOW HAS TWO CALLERS.
 * =================================================================================================
 *
 * Turning a {@see MetricResult} into a tile a merchant reads is not formatting: it is four
 * decisions, and every one of them has a recorded defect behind it.
 *
 *   1. An `unknown` currency bucket is counted in the store's own currency and SAID SO -- the
 *      caveat exists because the amount is real and its denomination is not recorded.
 *   2. A bucket that rounds to 0.00 is dropped BEFORE the currency count, so one free order after a
 *      change of currency does not send a correct total to the mixed-currency refusal
 *      (`GAP-222`).
 *   3. Two REAL currencies means no number at all: the amounts are LISTED instead, because
 *      §11 rule 3 forbids converting inside a metric and there is no historical rate to convert
 *      with. Printing one bucket under the store's currency label is the measured defect
 *      `MerchantAnalyticsFigures::redemptions()` records -- "250 Syrian pounds reported as 250 US
 *      dollars".
 *   4. `MIXED_CURRENCY` must be ANSWERED when the result carries it and must NOT be answered when
 *      it does not: {@see CaveatedFigure} throws in both directions, and on a money screen that
 *      throw is an HTTP 500.
 *
 * `FinanceLedgerFigures::tile()` worked all four out and is the only place they lived. This class
 * is that tail, extracted verbatim, so the five figures `D-N35` releases onto the merchant screen
 * get the SAME rule rather than a second reading of it. CLAUDE.md's standing argument applies
 * exactly: a duplicated rule is only safe if something checks it, and a second copy of a brace walk
 * was "wrong AND passing".
 *
 * WHAT IT DELIBERATELY DOES NOT DO. It composes no MEANING and no coverage sentence: what a figure
 * is, and what its record cannot vouch for, differ per figure and belong to the facade that knows
 * which figure it is building. Only the currency arithmetic and the two caveats that arise FROM it
 * are here.
 *
 * NOTHING HERE QUERIES, AND NOTHING HERE WRITES.
 */
final class MoneyTile
{
    /**
     * The two transformations every money figure gets before it is read, in this order.
     *
     * SEPARATE FROM {@see self::from()} ON PURPOSE. A caller that inspects the result's caveats to
     * compose its own sentences -- `FinanceLedgerFigures::tile()` reads `COST_UNKNOWN` and
     * `EXCLUDES_SHIPPING_AND_TAX` -- must inspect the SAME result the carrier will be built from,
     * or it can answer a caveat the figure does not carry and `CaveatedFigure` will refuse it.
     * Calling this first and passing the answer to `from()` is what keeps the two in step, and is
     * why `from()` does not transform again: relying on these two being idempotent would be a
     * promise rather than a guarantee.
     */
    public static function normalise(MetricResult $result, string $storeCurrency): MetricResult
    {
        return $result->assumingUnknownCurrencyIs($storeCurrency)->withoutEmptyCurrencies();
    }

    /**
     * A carrier for one money figure, already normalised by {@see self::normalise()}.
     *
     * @param  list<string>  $meaning  what the figure is, and what its record leaves out — the facade's words
     * @param  array<string, string>  $statedAs  caveats this surface answers in better words than the vocabulary
     */
    public static function from(
        MetricResult $result,
        string $storeCurrency,
        string $period,
        array $meaning = [],
        array $statedAs = [],
    ): CaveatedFigure {
        if ($result->hasCaveat(MetricCaveat::CURRENCY_UNRECORDED)) {
            /* The vocabulary says "some of these orders predate currency recording"; this says how
               much money that is, which is what lets a merchant judge whether it matters. */
            $statedAs[MetricCaveat::CURRENCY_UNRECORDED] = __('Includes :amount from records that carry no currency, counted in your store currency.', [
                'amount' => MoneyText::amount((float) ($result->notes()['currency_assumed_amount'] ?? 0.0), $storeCurrency),
            ]);
        }

        /* `true`: a rounding artefact in a currency nothing was really paid in must not send a
           correct total to the mixed-currency refusal. The WALLET figure passes `false` for the
           opposite and equally deliberate reason -- `MoneyText::buckets()` writes both out. */
        $buckets = MoneyText::buckets($result->byCurrency(), true);

        if (count($buckets) > 1) {
            // Two real currencies. Nothing is converted and no number is invented; the amounts are
            // LISTED so the tile is not a dead end for a store that changed currency.
            $listed = [];

            foreach ($buckets as $currency => $amount) {
                $listed[] = MoneyText::amount($amount, $currency);
            }

            $listedNote = __('These amounts are in more than one currency and are not combined: :amounts.', [
                'amounts' => implode(', ', $listed),
            ]);

            $meaning[] = $listedNote;

            /*
             * DECLARED AS THE ANSWER TO `MIXED_CURRENCY` ONLY WHEN THE RESULT CARRIES IT -- which,
             * with two real buckets, `MetricResult::make()` always does, since it attaches that
             * caveat from the same data this branch counted. The guard is here because the carrier
             * REFUSES a statement for a caveat a figure does not carry (dead text that drifts), and
             * on a merchant money screen that refusal would be an HTTP 500. The sentence is in
             * `$meaning` either way, so the tile reads the same; `hint()` collapses the duplicate.
             */
            if ($result->hasCaveat(MetricCaveat::MIXED_CURRENCY)) {
                $statedAs[MetricCaveat::MIXED_CURRENCY] = $listedNote;
            }

            return CaveatedFigure::from($result, null, $period, $meaning, $statedAs);
        }

        $currency = array_key_first($buckets) ?? $storeCurrency;
        $amount = $buckets[$currency] ?? 0.0;

        return CaveatedFigure::from($result, MoneyText::amount($amount, $currency), $period, $meaning, $statedAs);
    }
}
