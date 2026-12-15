<?php

namespace App\Support\Reports;

use App\Support\Metrics\MoneyText;
use App\Support\Money\CurrencySymbol;
use App\Support\Money\OrderCurrencyStamp;

/**
 * `P05-05` — WHICH ORDERS A SALES-REPORT MONEY FIGURE MAY BE ACCUMULATED FROM, AND WHAT IT MUST
 * THEN DISCLOSE.
 * =================================================================================================
 *
 * THE RULE IS SETTLED THREE TIMES OVER AND THIS CLASS INVENTS NOTHING. `P5-R7-C` ruled on the
 * dashboard's order-value tile, `ANA-TOP` on Top Category and Top Brand, `P5-R7-A` on the sales-by
 * -product, -category and -brand reports -- each after measuring the same arithmetic: money in two
 * currencies added together and printed behind one symbol. There is no approved conversion basis in
 * this product, so the only honest answers are separate buckets or a withheld aggregate. The
 * decision taken each time, and taken again here: **denominate in the store's own currency, fold in
 * the orders that recorded none, count and name the rest, convert nothing.** The four sentences are
 * `DimensionPeriodRevenue`'s own four translation keys, so a merchant meets one wording.
 *
 * A FOURTH SURFACE USES IT AS OF `P05-04` (2026-12-06), AND IT FEEDS IT ONE ROW PER CURRENCY
 * RATHER THAN ONE PER ORDER. `App\Support\Customers\CustomerOrderValue` denominates a customer's
 * order value and the average built on it, and it asks from a `GROUP BY currency_code` -- so
 * `accepts()` is called once per currency with that currency's SUM. That is within this class's
 * contract rather than a stretch of it: `accepts()` is a predicate over an (amount, code) pair with
 * a tally behind it, and *"call it once per order"* is the caller's obligation not to count the
 * same money twice, which a grouped sum satisfies by construction. One consequence worth knowing
 * if you change `accepts()`: it must stay free of any per-ROW assumption, because one of its three
 * callers has no rows.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS MEASURED, 2026-12-06, COMMENTS STRIPPED WITH `token_get_all()`
 * -------------------------------------------------------------------------------------------------
 *
 * `ReportController` held **zero** occurrences of `currency_code`, `CurrencySymbol`, `MoneyText` or
 * `MixedCurrency` across its whole 4,831 lines. `ReportController::order_reports_chart()` and
 * `::order_reports_chart_data()` held **16 `+= (float)` money accumulations each** -- over
 * `final_price`, `delivery_price`, `tax_price` and `coupon_price` -- with no reference to the
 * order's currency anywhere, and `reports/_sales_stats.blade.php` glues
 * `Utility::GetValueByName('CURRENCY')`, the store's single configured SYMBOL, onto four of them.
 * So a store that had taken 100 USD and 5,000 EUR was shown `5100` behind its dollar sign.
 *
 * **AND THE REASON THIS SURVIVED IS A PREMISE THAT WENT STALE, WHICH IS WORTH CARRYING.**
 * `PHASE-05-P5-3-SURFACE-DELTA-RECORD.md` §6 recorded that those two handlers "hold 5 and 12
 * MySQL-only constructs respectively, so under SQLite they answer HTTP 500 and the suite cannot
 * reach them... re-pointing those 32 sites cannot be done test-first in this suite." Both hold
 * **zero** at this head -- they were rewritten on 2026-12-01 -- so the premise was true when
 * written and false when relied on. `tests/Feature/Reports/OrderReportChartsCurrencyTest` is the
 * test-first drive it said was impossible.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS IS A SEPARATE CLASS AND NOT A CALL TO `DimensionPeriodRevenue`
 * -------------------------------------------------------------------------------------------------
 *
 * That class answers "one figure per DIMENSION per bucket" and owns the bucketing: it is handed the
 * orders, a bucket count and a bucket function, and it returns series. These two chart handlers
 * have **five period arms each**, each with its own bucket key (day of month, month number, a
 * `y-n-j` string, a date), each feeding NINE series of which only four are money -- and one arm
 * (`seven-day`) accumulates per date rather than from one collection. Routing all of that through
 * `DimensionPeriodRevenue` would mean rewriting ten arms' bucketing, which is what the eighteen
 * existing (handler, arm) pins in `tests/Feature/Reports` hold still.
 *
 * So the BUCKETING is left exactly as it is and only the currency DECISION is shared. This class is
 * a predicate and a sentence: `accepts()` says whether an order's money may go into a figure
 * denominated in the store's currency, and tallies what it refuses so `note()` can name it.
 *
 * -------------------------------------------------------------------------------------------------
 * A COUNT IS NOT DENOMINATED, AND THAT IS THE SUBTLE HALF
 * -------------------------------------------------------------------------------------------------
 *
 * `Orders`, `Items ordered`, the per-day order series and the per-day item series must keep
 * counting EVERY order in the window. A count of things sold means the same whatever was paid for
 * them, so narrowing it would under-report how much the store sold -- a different and worse defect
 * than the one being fixed, and one no money assertion can detect. `DimensionPeriodRevenue` reached
 * the same conclusion for its `$quantities`, in the same words. The callers therefore guard the
 * four money lines and leave `$OrderTotalArray` and the product-quantity loop outside the guard;
 * `OrderReportChartsCurrencyTest` holds the two halves apart in separate cases, because one
 * combined assertion would be satisfied by a fix that narrowed both.
 *
 * THE AVERAGES DIVIDE BY THE DENOMINATED COUNT, not by every order of the bucket. In the four
 * collection arms that is automatic -- the average is taken over the per-order amounts in the
 * bucket's own array, which now holds only the orders that were accepted. In `seven-day` it is
 * explicit. Dividing a USD total by a count that includes EUR orders is a per-order figure for
 * neither currency; for a single-currency store the two counts are equal and nothing changes.
 *
 * -------------------------------------------------------------------------------------------------
 * THE UNCONFIGURED STORE, AND WHY THE FALLBACK IS MEASURED RATHER THAN GUESSED
 * -------------------------------------------------------------------------------------------------
 *
 * `OrderCurrencyStamp::codeFor()` -- the chain every one of the five order writers stamps
 * `orders.currency_code` from -- is `defult_currancy ?? currency ?? 'USD'`. So for a store with
 * neither setting row, the rows in the table really are stamped `USD`, and `DEFAULT_CODE` is the
 * currency its own orders were recorded in rather than an assumption about its business. That is
 * also `DimensionPeriodRevenue`'s fallback for an empty bucket set.
 *
 * `isConfigured()` is false in that case and the DENOMINATION SENTENCE IS WITHHELD, which is
 * `DimensionPeriodRevenue`'s rule as well: "Amounts are counted in USD." is a claim about what the
 * merchant chose, and a figure drawn with the store's symbol while denominated in an inferred
 * currency says two different things at once. The exclusion sentences are still shown -- those are
 * claims about the data, and they are true either way.
 *
 * THE UNRECORDED BUCKET IS FOLDED IN AND SAID SO. `orders.currency_code` is nullable and its
 * migration deliberately did not backfill, and `P5-R14` measured the two storefront-API writers
 * putting a SYMBOL there, so `CurrencySymbol::code()` answers `''` for a real population of rows
 * (`D-N34` leaves them untouched). Dropping them would lose real money from a figure the merchant
 * reconciles against; the established decision is to count them in the store's currency and
 * disclose the amount.
 */
final class ReportCurrencyNarrowing
{
    private string $primary;

    private bool $configured;

    /** Whether a store was named at all -- see the constructor; `false` keeps `note()` silent. */
    private bool $storeKnown = true;

    /** @var array<string, float> code => gross amount refused, never added to anything */
    private array $others = [];

    private float $unrecorded = 0.0;

    /**
     * `$storeKnown` SEPARATES `0` FROM BLANK, AND THEY NEED OPPOSITE ANSWERS (`D-L-CUR-1`).
     *
     * "No store resolved" and "a store that has chosen no currency" both reach this class as
     * `$configured === false`, and a single flag cannot tell them apart -- but a sentence beginning
     * *"Your store currency is not set"* is a statement ABOUT A STORE, and for a non-positive id
     * there is none. `CustomerOrderValue::forOrders()` really passes `0` (a customer whose
     * `store_id` is null), so this is a live path rather than a defensive one.
     */
    private function __construct(string $primary, bool $configured, bool $storeKnown = true)
    {
        $this->primary = $primary;
        $this->configured = $configured;
        $this->storeKnown = $storeKnown;
    }

    /**
     * The narrowing one named store's report figures take.
     *
     * `configuredCodeFor()` AND NOT `Utility::GetValueByName()`, which is the whole reason that
     * method exists: the helper falls through on a MISS to `Utility::Setting()`, which ignores its
     * store-id argument whenever `Auth::check()` is true and reads `getCurrentStore()` -- so a
     * reported store with no settings row of its own would be denominated in the VIEWER's currency.
     * The same defect has been measured on an order document's logo and on a storefront price.
     */
    public static function forStore(int $storeId): self
    {
        $configured = CurrencySymbol::code(
            (string) (OrderCurrencyStamp::configuredCodeFor($storeId) ?? '')
        );

        /* `$storeId > 0` RATHER THAN "the code came back empty", because those are two different
           facts that this method used to collapse. `configuredCodeFor()` answers null for a
           non-positive id AND for a store with no row, so a caller that passes `0` would otherwise
           be told that its store's currency is unset. */
        return $configured === ''
            ? new self(OrderCurrencyStamp::DEFAULT_CODE, false, $storeId > 0)
            : new self($configured, true, true);
    }

    /**
     * MAY THIS ORDER'S MONEY GO INTO A FIGURE DENOMINATED IN THE STORE'S CURRENCY -- and, when it
     * may not, record what was left out.
     *
     * CALL IT ONCE PER ORDER. It is a predicate with a tally behind it, so a second call on the
     * same row counts the same money twice in `note()`. Every caller assigns the answer to a local
     * and reads that local, which is also why the four money lines and the four accumulator lines
     * in one loop body share one decision rather than asking twice.
     *
     * `final_price` IS WHAT THE TALLY NAMES, and the choice is deliberate: it is the figure the
     * merchant recognises as "what this order came to", and it is the one the two headline tiles
     * are built from. A tally of all four money columns would be four numbers nobody asked for,
     * and summing them would be arithmetic across quantities that are not additive (coupon value
     * is already deducted from `final_price`).
     *
     * @param  object|array  $order  a row carrying `currency_code` and `final_price`
     */
    public function accepts($order): bool
    {
        $code = CurrencySymbol::code((string) ($this->attribute($order, 'currency_code') ?? ''));
        $amount = (float) ($this->attribute($order, 'final_price') ?? 0);

        if ($code === '') {
            $this->unrecorded += $amount;

            return true;
        }

        if ($code === $this->primary) {
            return true;
        }

        $this->others[$code] = ($this->others[$code] ?? 0.0) + $amount;

        return false;
    }

    /** The code every money figure the callers built is denominated in. */
    public function code(): string
    {
        return $this->primary;
    }

    /** Whether the merchant CHOSE that denomination or it was inferred from the writers' own chain. */
    public function isConfigured(): bool
    {
        return $this->configured;
    }

    /**
     * Amounts in every other currency, listed and never added in.
     *
     * @return array<string, float>
     */
    public function others(): array
    {
        $others = array_filter(
            array_map(static fn ($amount) => round((float) $amount, 2), $this->others),
            static fn ($amount) => $amount > 0
        );

        /* Ordered, so the same figure reads the same way twice -- `DimensionPeriodRevenue::others()`
           has the same `ksort` for the same reason. */
        ksort($others);

        return $others;
    }

    /** Money on orders that recorded no currency at all, counted in the store's currency. */
    public function unrecorded(): float
    {
        return round($this->unrecorded, 2);
    }

    /**
     * THE DISCLOSURE THESE FIGURES NEED, AS ONE LINE, OR '' WHEN THERE IS NOTHING TO SAY.
     *
     * THE SENTENCES ARE `DimensionPeriodRevenue`'s OWN KEYS, verbatim, so the two surfaces cannot
     * drift and nothing new is translated. Read in the order a merchant needs them: what the
     * figures are in, then what is missing from them, then what was folded into them.
     *
     * EACH SENTENCE IS GUARDED ON THE FACT IT CLAIMS, which is `F4`'s finding on the sibling and
     * the half that keeps a disclosure honest: a single-currency store told "money taken in another
     * currency is not added in" is being told about trade that never happened, and a merchant whose
     * quiet week shows nothing is being told about a limitation that is not why.
     */
    public function note(): string
    {
        $notes = [];

        /*
         * `D-L-CUR-1`. ONE CALL, THREE ANSWERS, AND NOT A BRANCH OF ITS OWN.
         *
         * Before this slice the configured case was stated here and the unconfigured case was
         * SILENCE -- while the figures were denominated all the same, in
         * `OrderCurrencyStamp::DEFAULT_CODE`, which is what the five order writers really stamped.
         * The merchant read a labelled total with nothing saying what the label was or where it
         * came from.
         *
         * `ReportFigureNote::denominationSentence()` owns the choice, including the third answer
         * this class must give: `$storeKnown` is false for a non-positive store id and the sentence
         * is then EMPTY, because "your store currency is not set" is a claim about a store. The
         * decision lived in this method and twice more in `DimensionPeriodRevenue`, with the
         * configured sentence's key written out in two of them; a hand-matched copy of a sentence
         * is the duplicated-figure hazard applied to prose.
         */
        $denomination = ReportFigureNote::denominationSentence(
            $this->primary,
            $this->configured,
            $this->storeKnown
        );

        if ($denomination !== '') {
            $notes[] = $denomination;
        }

        $others = $this->others();

        if ($others !== []) {
            $amounts = [];

            foreach ($others as $code => $amount) {
                $amounts[] = MoneyText::amount($amount, $code);
            }

            $notes[] = __('Also earned in another currency, which is not added in and not converted: :amounts.', [
                'amounts' => implode(', ', $amounts),
            ]);
        }

        if ($this->unrecorded() > 0) {
            $notes[] = __('Includes :amount from orders that carry no currency, counted in your store currency.', [
                'amount' => MoneyText::amount($this->unrecorded(), $this->primary),
            ]);
        }

        return implode(' ', $notes);
    }

    /**
     * One attribute off a row that may be a model, an array or a plain object.
     *
     * The chart handlers read the same order as `$order->final_price` AND as
     * `$order['coupon_price']` within three lines of each other, so neither access style can be
     * assumed; `DimensionPeriodRevenue` takes `object` and gets models only, which is why this is
     * not shared with it.
     *
     * @param  object|array  $order
     * @return mixed
     */
    private function attribute($order, string $name)
    {
        if (is_array($order)) {
            return $order[$name] ?? null;
        }

        if (is_object($order)) {
            return $order->{$name} ?? null;
        }

        return null;
    }
}
