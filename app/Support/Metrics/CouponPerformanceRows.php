<?php

namespace App\Support\Metrics;

/**
 * `P05-10` / `P5-5` — THE PER-COUPON ROWS, BUILT ONCE FOR THE MERCHANT AND THE OPERATOR.
 * =================================================================================================
 *
 * {@see CouponRedemption::byCoupon()} answers the question; this turns its answer into the rows a
 * `<x-ss.breakdown>` panel prints. It exists for the reason {@see MoneyTile} exists: `P05-14` is
 * *"the SAME metrics across tenants"*, so every coupon figure is built twice by construction, and
 * CLAUDE.md's standing argument is that a duplicated rule is only safe if something checks it. Four
 * decisions live here and each would otherwise have two readings.
 *
 *   1. **A CODE IS NOT GUARANTEED TO EXIST.** `order_coupon_details.coupon_code` is nullable and
 *      the pre-fix writers were not careful; a row with no code is real money that was really
 *      discounted. Dropping it would make the rows stop adding up to the total above them, which is
 *      the one thing `byCoupon()` is designed to prevent, so it gets a row with a label that says
 *      what it is.
 *   2. **TWO REAL CURRENCIES ARE LISTED, NEVER ADDED.** §11 rule 3 forbids converting inside a
 *      metric and there is no historical rate to convert with. `MoneyTile::from()` reaches the same
 *      conclusion for a tile and lists the amounts; a row does the same, in one cell, separated so
 *      a reader cannot mistake it for a sum.
 *   3. **A ZERO BUCKET IS DROPPED BEFORE THE CURRENCY COUNT** (`MoneyText::buckets($x, true)`), for
 *      `GAP-222`'s measured reason: one free order after a change of currency otherwise sends a
 *      correct single-currency figure down the two-currency path.
 *   4. **THE ORDER COUNT IS ISOLATED.** A Western-digit number beside Arabic text reorders around
 *      neighbouring punctuation without U+2066..U+2069, which `MoneyText::isolate()` applies and
 *      `FigureCsv::plain()` removes again for the download.
 *
 * WHAT IT DELIBERATELY DOES NOT DO. It composes no meaning, no coverage sentence and no period: what
 * a figure is, and what its records cannot vouch for, differ between one store and every store, and
 * belong to the facade that knows which it is building. It also decides nothing about whether the
 * figure may be shown -- `CaveatedFigure` refuses a value under a blocking caveat and the facade
 * applies that refusal, because the WORDS of the refusal are different for a merchant ("your
 * store") and an operator ("these stores").
 *
 * NOTHING HERE QUERIES, AND NOTHING HERE WRITES.
 */
final class CouponPerformanceRows
{
    /**
     * @param  list<array{coupon_id: int, code: string, orders: int, stores: int, result: MetricResult}>  $byCoupon
     *         exactly {@see CouponRedemption::byCoupon()}'s output
     * @param  bool  $withStoreCount  append how many stores are behind each row — `D-N42`'s rule for
     *         a cross-tenant row, and false for a merchant, where the answer is always one store
     * @return array{rows: list<array{label: string, detail: string, count: string}>, caveats: list<string>}
     */
    public static function build(array $byCoupon, bool $withStoreCount = false): array
    {
        $rows = [];
        $caveats = [];

        foreach ($byCoupon as $coupon) {
            $result = $coupon['result'];
            $caveats = array_merge($caveats, $result->caveats());

            $label = trim((string) $coupon['code']) === ''
                /* NOT "Unknown" and not blank: the money is real and the record simply does not say
                   which coupon took it off. A blank label in a table reads as a rendering fault. */
                ? __('Coupon code not recorded')
                : (string) $coupon['code'];

            if ($withStoreCount && (int) $coupon['stores'] > 1) {
                $label .= ' — ' . __('used by :count store(s)', [
                    'count' => MoneyText::isolate(number_format((int) $coupon['stores'])),
                ]);
            }

            $rows[] = [
                'label' => $label,
                'detail' => MoneyText::isolate(number_format((int) $coupon['orders'])),
                'count' => self::money($result),
            ];
        }

        return ['rows' => $rows, 'caveats' => array_values(array_unique($caveats))];
    }

    /**
     * One cell of money: a single currency formatted, or every currency listed and not added.
     *
     * `MoneyText::amount()` carries the isolation and the currency label, so a cell never produces
     * a bare number whose denomination the column header has to supply — the measured defect
     * `MerchantAnalyticsFigures::redemptions()` records in full, *"250 Syrian pounds reported as 250
     * US dollars"*.
     */
    private static function money(MetricResult $result): string
    {
        $buckets = MoneyText::buckets($result->byCurrency(), true);

        if ($buckets === []) {
            /* A coupon with a row and no surviving bucket really did discount nothing measurable --
               every amount rounded below half a cent. `0.00` in the store's own terms is not
               available here (this class knows no store currency), so the amount is stated in the
               only denomination the record offers: none. */
            return MoneyText::isolate(number_format(0, 2));
        }

        $listed = [];

        foreach ($buckets as $currency => $amount) {
            $listed[] = MoneyText::amount($amount, (string) $currency);
        }

        /* The separator is a middle dot rather than a comma: a comma between two amounts reads as a
           thousands separator in both languages, and these are NOT added together. */
        return implode(' · ', $listed);
    }
}
