<?php

namespace App\Support\Metrics;

/**
 * `D-N35` — THE FIVE §1–§10 METRICS THAT REACHED NO SURFACE, ON THE MERCHANT'S OWN SCREEN.
 * =================================================================================================
 *
 * `P05-02`(2), `P05-03`(d) and `P05-04` all carried the same residual, measured and re-measured:
 * five of the ten metrics `PHASE-05-METRIC-DEFINITIONS.md` defines are *"computed by a class
 * nothing instantiates"* — {@see UnpaidOrders} (§3), {@see CancelledOrders} (§4),
 * {@see CompletedRefunds} (§5), {@see NetFinancialReceipts} (§6) and {@see ShippingAndTax} (§10).
 * Each had a passing verification test and appeared on no screen, export or alert.
 *
 * THAT IS NOT A COSMETIC GAP, AND `P05-03`(d) SAYS WHY IN ONE SENTENCE: *"their definitions have
 * been verified against a class and never against the product."* A metric nothing renders is also
 * a metric nothing has had to be honest on — no period label, no currency bucket, no caveat
 * sentence and no translation has ever been exercised by a reader.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE LABELS ARE THIS FILE'S ONE PRODUCT DECISION, AND THEY ARE RECORDED RATHER THAN ASSUMED
 * -------------------------------------------------------------------------------------------------
 * `D-N35` asked *"are the five figures nothing renders to be shown, and under which labels?"* and
 * offered three options: (a) show them all under approved labels, (b) show the counts and withhold
 * the two money figures, (c) leave them unrendered and say so. Option **(a)**, under the owner's
 * standing delegation of routine product and design decisions (2026-12-13). The labels chosen, and
 * the reason each is worded the way it is:
 *
 *   §3  *Orders still awaiting payment*   — a PANEL of three rows, never one number.
 *                                           `UnpaidOrders`' own docblock: *"Collapsing them is how
 *                                           a COD book looks like bad debt."* So the three reasons
 *                                           are three rows and the panel prints no total.
 *   §4  *Value of cancelled orders*       — "cancelled orders" alone reads as a COUNT; the metric
 *                                           sums `customer_total`, so the label names the value.
 *   §5  *Refunds paid to customers*       — "paid", because §5's sharpest exclusion is that an
 *                                           AGREED refund is not a paid one.
 *   §6  *Net money received*              — not "net revenue" and not "profit": §6 is the movement
 *                                           record's own net, nothing is deducted for cost.
 *   §10 *Shipping and tax collected*      — a panel of two rows, because tax is remitted and
 *                                           shipping is paid to a carrier, and §10 keeps them apart
 *                                           for the reason §3 keeps its three apart.
 *
 * NOTHING ELSE IS DECIDED HERE. No inclusion rule is added, removed or narrowed: each figure is
 * exactly what its metric computes, which is what `D-N36` (the §9/§10 inclusion rules) remains open
 * about and what this class must not pre-empt. §10's open question — whether "collected" should
 * exclude rows whose payment never arrived — is DISCLOSED in the panel's own words rather than
 * answered, which is the precedent §13 and §28 set for a shipped figure whose basis is an open
 * owner question.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE WINDOW, AND WHY IT IS THE CALLER'S
 * -------------------------------------------------------------------------------------------------
 * `FinanceLedgerFigures` narrows its two tiles to the period the LEDGER can vouch for, and narrows
 * further to the merchant's chosen period only when one was asked for (`P5-R15`). These five do not
 * all read that record: §3, §4 and §10 read `store_order_financials`, but §5 and §6 read
 * `store_wallet_transactions`, whose first row has nothing to do with `LedgerCoverage`. Clamping a
 * MOVEMENT figure to the entitlement record's verified start would silently drop real refunds.
 *
 * So the window is the caller's, and the one thing `LedgerCoverage` really does answer for the
 * three entitlement figures — how many orders have no financial row at all — travels with them as a
 * sentence. That is strictly more honest than a clamp: the clamp hides the orders, the sentence
 * counts them.
 *
 * -------------------------------------------------------------------------------------------------
 *  TENANCY
 * -------------------------------------------------------------------------------------------------
 * Every metric takes a REQUIRED {@see MetricScope}, built here from `$storeId` alone, and
 * `MerchantAnalyticsController` resolves that from `getCurrentStore()` — never from request input,
 * which CLAUDE.md records as this codebase's most productive defect class. A non-positive id yields
 * `MetricScope::store(0)`, which no row can match, rather than an unpredicated read: fail closed,
 * the same arm `CouponRedemptionsByCoupon::forStore()` carries for the same reason.
 *
 * NOTHING HERE QUERIES DIRECTLY AND NOTHING HERE WRITES. The metrics do the reading; this class
 * composes labels, periods and disclosures, and {@see MoneyTile} owns the currency rule.
 */
final class OrderSettlementFigures
{
    private const FALLBACK_CURRENCY = 'USD';

    /**
     * @param  ?MetricWindow  $window  the window the merchant chose, or null for all time
     * @param  string  $period  how that window is named on the surface
     * @return array<string, mixed>
     */
    public static function forStore(
        int $storeId,
        string $storeCurrency,
        ?MetricWindow $window = null,
        ?string $period = null,
    ): array {
        $storeCurrency = strtoupper(trim($storeCurrency));
        $storeCurrency = $storeCurrency === '' ? self::FALLBACK_CURRENCY : $storeCurrency;

        $window = $window ?? MetricWindow::allTime();
        $period = ($period === null || trim($period) === '') ? __('all time') : $period;

        $scope = MetricScope::store(max(0, $storeId));

        /*
         * READ ONCE FOR THE WHOLE GROUP. Three of the five figures read
         * `store_order_financials`, and an order with no row there is invisible to all three. One
         * coverage read, one sentence, three figures — rather than three reads that could disagree.
         */
        $coverage = LedgerCoverage::forStore(max(0, $storeId));

        return [
            'unpaidOrders' => self::unpaidOrders($scope, $window, $storeCurrency, $period, $coverage),
            'cancellations' => self::cancellations($scope, $window, $storeCurrency, $period, $coverage),
            'refundsPaid' => self::refundsPaid($scope, $window, $storeCurrency, $period),
            'netReceipts' => self::netReceipts($scope, $window, $storeCurrency, $period),
            'shippingAndTax' => self::shippingAndTax($scope, $window, $storeCurrency, $period, $coverage),
        ];
    }

    /**
     * §3 — THREE ROWS, NO TOTAL, AND TWO COUNTS THE THREE PREDICATES DO NOT REACH.
     *
     * The metric's docblock is explicit that the three sub-metrics do not PARTITION the outstanding
     * money: a row at `partially_paid` and a row at `pending` whose payment type is neither a COD
     * spelling nor `bank_transfer` match none of them, and both are real money. The metric counts
     * them in `notes()`; this panel prints those counts, because a three-row panel that silently
     * omitted a fourth and fifth kind of receivable would be the "collapsing" defect in reverse.
     *
     * @return array{rows: list<array{label: string, count: string}>, period: string, hint: string}
     */
    private static function unpaidOrders(
        MetricScope $scope,
        MetricWindow $window,
        string $storeCurrency,
        string $period,
        LedgerCoverage $coverage,
    ): array {
        $metric = new UnpaidOrders();
        $results = $metric->all($scope, $window);

        $labels = [
            UnpaidOrders::AWAITING_COD_COLLECTION => __('Cash on delivery still to collect'),
            UnpaidOrders::AWAITING_MANUAL_SETTLEMENT => __('Bank transfers awaiting settlement'),
            UnpaidOrders::GENUINELY_UNPAID => __('Unpaid'),
        ];

        $rows = [];
        $caveats = [];
        $notes = [__('What these orders still owe, read from each order\'s financial record and split by WHY it is outstanding. The three are never added together: cash a courier is carrying, a bank transfer waiting on a person, and an order nobody has paid for are three different facts.')];

        foreach ($labels as $subMetric => $label) {
            $result = MoneyTile::normalise($results[$subMetric], $storeCurrency);
            $figure = MoneyTile::from($result, $storeCurrency, $period);

            $rows[] = [
                'label' => $label,
                'count' => $figure->value() ?? __('Not available'),
            ];

            $caveats = array_merge($caveats, $figure->caveats());
        }

        /*
         * THE TWO KINDS OF OUTSTANDING MONEY IN NO ROW ABOVE. Both counts are the metric's own
         * (`notes()`), read off the first sub-metric because all three carry the same pair — they
         * are facts about the store's rows in the window, not about the bucket. Printed only when
         * non-zero: "0 orders are in neither" is wallpaper, and the vocabulary's own argument
         * against a permanent caution applies.
         */
        $first = $results[UnpaidOrders::AWAITING_COD_COLLECTION]->notes();

        $partially = (int) ($first['partially_paid_outside_all_three'] ?? 0);
        $unclassified = (int) ($first['pending_with_unclassified_payment_type'] ?? 0);

        if ($partially > 0) {
            $notes[] = __('Orders that are partly paid and still owe the rest are in none of the three rows: :count.', [
                'count' => MoneyText::isolate(number_format($partially)),
            ]);
        }

        if ($unclassified > 0) {
            $notes[] = __('Orders awaiting payment whose payment method is neither cash on delivery nor a bank transfer are in none of the three rows: :count.', [
                'count' => MoneyText::isolate(number_format($unclassified)),
            ]);
        }

        $notes[] = __('Orders that have been cancelled are not counted here at all.');

        $notes = array_merge($notes, self::missingRecordNotes($coverage));

        return self::panel($rows, $period, $caveats, $notes);
    }

    /** §4 — the value of what was cancelled, dated by the cancellation and not by the order. */
    private static function cancellations(
        MetricScope $scope,
        MetricWindow $window,
        string $storeCurrency,
        string $period,
        LedgerCoverage $coverage,
    ): CaveatedFigure {
        $result = MoneyTile::normalise((new CancelledOrders())->for($scope, $window), $storeCurrency);

        $notes = [__('What customers would have paid for the orders cancelled in this period, read from each order\'s financial record. It is not money lost: an order cancelled before payment was never collected.')];
        $statedAs = [];

        /*
         * `CANCEL_DATE_INCOMPLETE` IS ANSWERED WITH THE NUMBER BEHIND IT. One cancellation door
         * stamps no `cancel_date`, so those rows are dated by the ledger row's own `updated_at`
         * instead; the metric counts how many needed that fallback and attaches the caveat exactly
         * when the count is non-zero, so the sentence and the caveat cannot come apart.
         */
        $fallback = (int) ($result->notes()['dated_by_fallback'] ?? 0);

        if ($result->hasCaveat(MetricCaveat::CANCEL_DATE_INCOMPLETE) && $fallback > 0) {
            $statedAs[MetricCaveat::CANCEL_DATE_INCOMPLETE] = __('Cancellations recorded without a cancellation date — :count of them — are placed by the day their financial record changed instead, so they may fall a little either side of this period.', [
                'count' => MoneyText::isolate(number_format($fallback)),
            ]);
        }

        foreach (self::missingRecordNotes($coverage) as $note) {
            $notes[] = $note;
        }

        return MoneyTile::from($result, $storeCurrency, $period, $notes, $statedAs);
    }

    /** §5 — money that really went back, which is not the same as a refund that was agreed. */
    private static function refundsPaid(
        MetricScope $scope,
        MetricWindow $window,
        string $storeCurrency,
        string $period,
    ): CaveatedFigure {
        $result = MoneyTile::normalise((new CompletedRefunds())->for($scope, $window), $storeCurrency);

        $notes = [__('Money that actually went back to customers, counted on the day it moved. A refund you have agreed to but not yet paid is not counted here.')];

        /*
         * `PARTIAL_REFUNDS_EXCLUDED` IS ANSWERED IN THIS SURFACE'S OWN WORDS, and the vocabulary's
         * generic sentence would do here too — this one says what a merchant can act on, which is
         * that the figure is a floor and not an estimate.
         */
        $statedAs = $result->hasCaveat(MetricCaveat::PARTIAL_REFUNDS_EXCLUDED)
            ? [MetricCaveat::PARTIAL_REFUNDS_EXCLUDED => __('Part refunds are not counted at all, because this product cannot record one safely. So this is the least that went back, never more.')]
            : [];

        return MoneyTile::from($result, $storeCurrency, $period, $notes, $statedAs);
    }

    /**
     * §6 — the movement record's own net, with the cross-check's verdict carried as words.
     *
     * The metric computes the figure TWICE — once from wallet movements, once from order payment
     * statuses — and §6 is unambiguous that a disagreement is a reconciliation defect rather than
     * something to average. `for()` returns the movement figure and attaches one of two caveats;
     * both are qualifying rather than blocking, so the number is shown and the verdict is said.
     */
    private static function netReceipts(
        MetricScope $scope,
        MetricWindow $window,
        string $storeCurrency,
        string $period,
    ): CaveatedFigure {
        $result = MoneyTile::normalise((new NetFinancialReceipts())->for($scope, $window), $storeCurrency);

        $notes = [__('Money in minus money out across this store\'s wallet for order payments and refunds, counted on the day each movement was recorded. Nothing is deducted for the cost of the goods, so it is not profit.')];
        $statedAs = [];

        if ($result->hasCaveat(MetricCaveat::RECONCILIATION_DIVERGENCE)) {
            $statedAs[MetricCaveat::RECONCILIATION_DIVERGENCE] = __('This store\'s wallet movements and its order payment records do not agree for this period, so one of the two is wrong. The figure shown is the wallet\'s. Please report this.');
        }

        if ($result->hasCaveat(MetricCaveat::RECONCILIATION_NOT_COMPARABLE)) {
            $statedAs[MetricCaveat::RECONCILIATION_NOT_COMPARABLE] = __('This store\'s wallet movements and its order payment records are recorded in different currencies for this period, so the two cannot be compared. Neither is wrong; nothing is converted.');
        }

        return MoneyTile::from($result, $storeCurrency, $period, $notes, $statedAs);
    }

    /**
     * §10 — two rows, because tax is remitted and shipping is paid to a carrier.
     *
     * @return array{rows: list<array{label: string, count: string}>, period: string, hint: string}
     */
    private static function shippingAndTax(
        MetricScope $scope,
        MetricWindow $window,
        string $storeCurrency,
        string $period,
        LedgerCoverage $coverage,
    ): array {
        $metric = new ShippingAndTax();
        $results = $metric->all($scope, $window);

        $labels = [
            /* `__('Shipping')` IS DECLARED AND MISTRANSLATED, so the obvious label would have
               printed the wrong word on the Arabic page while every ratchet read clean. Measured
               2026-12-13: `ar.json` renders the bare key as "النقل البحري" -- SEA FREIGHT -- a
               vendored artefact (`Shipping Class` is "فئة السفن", ship class, from the same hand).
               A declared key is not a correct key, and the localisation census can only see the
               first. `Shipping charged` is this project's own key for exactly this figure, on
               `reports/_sales_stats.blade.php`, and it is declared correctly in both files; the
               ratchet's own message says to reuse such a key rather than add a near duplicate, so
               this row does, and `Tax charged` is its symmetric partner. The bare `Shipping` entry
               is left for whoever owns that surface: re-wording a key 70 vendored modules print is
               not this lane's to make. */
            ShippingAndTax::SHIPPING => __('Shipping charged'),
            ShippingAndTax::TAX => __('Tax charged'),
        ];

        $rows = [];
        $caveats = [];

        foreach ($labels as $subMetric => $label) {
            $result = MoneyTile::normalise($results[$subMetric], $storeCurrency);
            $figure = MoneyTile::from($result, $storeCurrency, $period);

            $rows[] = [
                'label' => $label,
                'count' => $figure->value() ?? __('Not available'),
            ];

            $caveats = array_merge($caveats, $figure->caveats());
        }

        $notes = [
            __('What customers were charged for delivery and for tax on the orders in this period, read from each order\'s financial record rather than from the order\'s own columns, which a refund request can change. These are mostly passed on: tax is remitted and delivery is paid to a carrier, so neither is yours to keep.'),
            /*
             * `D-N36` IS DISCLOSED, NOT ANSWERED. §10 defines these as amounts COLLECTED and the
             * query carries no payment-status predicate, so an order that was never paid for is
             * included. Which reading is right is a finance rule and the owner's; saying so is this
             * surface's job, and narrowing the figure here would be engineering inventing the rule.
             */
            __('Every order with a financial record in this period is counted, whether or not it has been paid for.'),
        ];

        $notes = array_merge($notes, self::missingRecordNotes($coverage));

        return self::panel($rows, $period, $caveats, $notes);
    }

    /**
     * WHAT THE ENTITLEMENT RECORD CANNOT SEE, as a sentence rather than as a clamp.
     *
     * `FinanceLedgerFigures::tile()` prints the same two counts for the same reason. They are facts
     * about the store, not about a window, so they qualify every figure read from
     * `store_order_financials` — and they are the whole of what `LedgerCoverage` has to say to a
     * figure this class does not clamp.
     *
     * @return list<string>
     */
    private static function missingRecordNotes(LedgerCoverage $coverage): array
    {
        $notes = [];

        if ($coverage->datedOrdersWithoutRow() > 0 && $coverage->verifiedFrom() !== null) {
            $notes[] = __('Orders placed before :date with no financial record are not counted: :count.', [
                'date' => $coverage->verifiedFrom()->locale(app()->getLocale())->translatedFormat('j F Y'),
                'count' => MoneyText::isolate(number_format($coverage->datedOrdersWithoutRow())),
            ]);
        }

        if ($coverage->undatedOrdersWithoutRow() > 0) {
            $notes[] = __('Orders with no date and no financial record cannot be placed in any period: :count.', [
                'count' => MoneyText::isolate(number_format($coverage->undatedOrdersWithoutRow())),
            ]);
        }

        return $notes;
    }

    /**
     * A ROWS BLOCK WHOSE DISCLOSURE IS STILL A CARRIER, which is the point of building it this way.
     *
     * A panel has no single value, so it cannot be a `<x-ss.figure>`; {@see CaveatedFigure
     * ::forFigures} is the shape for exactly that — several figures, one caveat list, no value —
     * and `StoreInventoryValuation` already uses it for its seven. Composing the hint FROM the
     * union of the rows' caveats is what stops a panel quietly dropping a caveat one of its rows
     * carries, which is the per-view omission the carrier exists to prevent.
     *
     * The three keys are exactly what `FigureCsv::breakdownRows()` reads, so the download and the
     * screen cannot disagree about a row.
     *
     * @param  list<array{label: string, count: string}>  $rows
     * @param  list<string>  $caveats
     * @param  list<string>  $notes
     * @return array{rows: list<array{label: string, count: string}>, period: string, hint: string}
     */
    private static function panel(array $rows, string $period, array $caveats, array $notes): array
    {
        $disclosure = CaveatedFigure::forFigures($period, array_values(array_unique($caveats)), $notes);

        return [
            'rows' => $rows,
            'period' => $period,
            'hint' => $disclosure->hint(),
        ];
    }
}
