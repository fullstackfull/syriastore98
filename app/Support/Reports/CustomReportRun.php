<?php

namespace App\Support\Reports;

use App\Models\Order;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Money\CurrencySymbol;
use Illuminate\Support\Facades\DB;

/**
 * `ANA-003`(b) — RUNNING A MERCHANT-DEFINED REPORT. ONE QUERY, ARITHMETIC IN PHP, TWO ENGINES.
 * =================================================================================================
 *
 * ---------------------------------------------------------------------------------------------
 * WHY THE GROUPING IS DONE IN PHP AND NOT IN SQL. THIS IS THE WHOLE REASON THE CLASS LOOKS LIKE
 * THIS, AND IT IS A MEASURED HAZARD IN THIS REPOSITORY RATHER THAN A PREFERENCE.
 * ---------------------------------------------------------------------------------------------
 *
 * `CLAUDE.md` §1 records what `MONTH(`/`YEAR(`/`DATE_FORMAT(` in `selectRaw` cost here: those
 * constructs do not exist in SQLite, the suite runs on SQLite `:memory:`, and every handler using
 * them answered **HTTP 500 in a Feature test**. That is how 3,660 lines of `ReportController` with
 * zero payment-status predicates and an 18-site date-boundary bug survived 9,112 tests. The
 * constructs were removed from that file on 2026-12-01 and this class must not reintroduce the
 * class of defect: a report whose arithmetic cannot be driven by a test is a report whose figures
 * nobody has checked, which is the opposite of what `P05-04` asks of this phase.
 *
 * So the SQL does exactly two things the engines agree on — a `store_id` predicate and a
 * `BETWEEN` on `order_date` — and the day, week and month buckets are computed from the returned
 * timestamps with Carbon. The same code therefore produces the same figures on SQLite and on
 * MariaDB, and `CustomReportArithmeticTest` can assert them against windows whose expected values
 * were worked out by hand.
 *
 * THE COST, STATED: one row per in-window order is loaded into memory. `AnalyticsPeriod` caps a
 * window at `MAX_SPAN_DAYS` (731) and `product_json` is selected ONLY when the items measure was
 * asked for — it is a TEXT column and is the expensive part of the row — so the bound is a
 * merchant's own two years of orders. That is the same bound the analytics screen already accepts,
 * and it is the thing to revisit if a store's order table makes it hurt.
 *
 * ---------------------------------------------------------------------------------------------
 * TENANCY. THE PREDICATE IS NAMED, NEVER INHERITED.
 * ---------------------------------------------------------------------------------------------
 *
 * `Order` is NOT in `config/tenancy.php`'s `scoped_models`, so `StoreScope::isActiveFor()`
 * short-circuits and **no global scope adds `store_id` to an order query for any principal**; and
 * `null_tenant => 'open'` means an unresolved tenant adds no predicate either. A report that
 * forgot its `store_id` would not fail and would not come back empty — it would sum every tenant
 * on the platform and present the figure as this merchant's own. `$storeId` is therefore a
 * constructor argument resolved by the caller from `getCurrentStore()`, and it is the FIRST clause
 * of the query. Nothing here reads request input at all: the definition is a value object the
 * caller has already resolved through the store's own stored document, and the window is an
 * `AnalyticsPeriod`.
 *
 * ---------------------------------------------------------------------------------------------
 * THE POPULATION, ONCE: `Order::onlyNewSales()`.
 * ---------------------------------------------------------------------------------------------
 *
 * Decision `DATA-007`. A reissued order is a DUPLICATE ROW and counting it twice is never right;
 * an imported historical order is real money but must not read as a new sale. Both are dropped by
 * the one shared predicate the dashboard's sales chart and the metric layer use, rather than by a
 * second copy of the rule — and {@see CustomReportDefinition::populationNote()} states it on the
 * screen, because a figure whose population was narrowed and does not declare it is how two
 * surfaces come to disagree with neither able to say why.
 *
 * ---------------------------------------------------------------------------------------------
 * CURRENCY: ONE DENOMINATION, AND EVERYTHING LEFT OUT IS COUNTED ON SCREEN.
 * ---------------------------------------------------------------------------------------------
 *
 * There is no approved conversion basis in this product, so amounts in different currencies must
 * never be added — `DimensionPeriodRevenue` exists because eight report branches did exactly that
 * and showed `25 EUR + 90 USD` as `115.00` behind one symbol. A grouped table has nowhere to put a
 * per-currency breakdown per row, so the rule here is narrower and is stated rather than implied:
 *
 *   - orders denominated in the store's configured currency are added;
 *   - orders carrying NO currency are folded into it and disclosed (`CURRENCY_UNRECORDED`) — the
 *     column is nullable and predates currency recording;
 *   - orders in ANY other currency are left out of every money column, counted, and their codes
 *     named (`MIXED_CURRENCY`).
 *
 * The count measures are unaffected and say so: a count of orders means the same whatever was paid
 * for them, so `orders` and `items` include every row the window selected.
 *
 * **`MetricCaveat::FLOAT_PRECISION` IS DELIBERATELY NOT ATTACHED, and this is a decision rather
 * than an omission.** `orders.final_price` is declared `$table->float()`, and `GrossMerchandiseValue`
 * attaches that caveat on the stated basis of "about seven significant digits". `CLAUDE.md` §1
 * records that basis as REFUTED by measurement — `$table->float()` emits a MySQL `double`, and
 * `2500000.49` round-trips exactly on MariaDB 10.11 — and records a caveat attached and withdrawn
 * on exactly that ground (`GAP-287` / `J24`). `P05-04`'s own requirement is that "a caveat that
 * overstates is its own trustworthiness defect", so a NEW figure does not inherit a sentence whose
 * premise is known to be wrong. The existing metric's caveat is not touched here: withdrawing it is
 * the owner's and is already registered.
 */
final class CustomReportRun
{
    /** @var list<array{key: string, label: string, partial: bool, values: array<string, float|int|null>}> */
    private array $rows;

    /** @var array<string, float|int|null> */
    private array $totals;

    /** @var list<string> */
    private array $caveats;

    /** @var list<string> */
    private array $notes;

    private function __construct(
        private readonly CustomReportDefinition $definition,
        private readonly AnalyticsPeriod $period,
        private readonly string $currency,
        array $rows,
        array $totals,
        array $caveats,
        array $notes,
    ) {
        $this->rows = $rows;
        $this->totals = $totals;
        $this->caveats = $caveats;
        $this->notes = $notes;
    }

    /**
     * Run one definition over one window for one store.
     *
     * @param  int  $storeId  resolved by the caller from `getCurrentStore()`, NEVER from a request
     */
    public static function compute(
        int $storeId,
        string $currencyCode,
        CustomReportDefinition $definition,
        AnalyticsPeriod $period,
    ): self {
        $configured = CurrencySymbol::code($currencyCode);
        $configured = $configured === '' ? 'USD' : $configured;

        $wantsValue = $definition->hasMeasure(CustomReportDefinition::MEASURE_ORDER_VALUE)
            || $definition->hasMeasure(CustomReportDefinition::MEASURE_AOV);
        $wantsItems = $definition->hasMeasure(CustomReportDefinition::MEASURE_ITEMS);
        $wantsCustomers = $definition->hasMeasure(CustomReportDefinition::MEASURE_CUSTOMERS);

        $columns = [
            'orders.order_date',
            'orders.currency_code',
            'orders.final_price',
            'orders.customer_id',
            'orders.delivered_status',
            'orders.payment_type',
            'orders.order_source',
        ];

        if ($wantsItems) {
            // A TEXT column, so it travels only when a measure needs it.
            $columns[] = 'orders.product_json';
        }

        $query = DB::table('orders')->where('orders.store_id', $storeId);

        Order::onlyNewSales($query);

        $period->window()->applyTo($query, 'orders.order_date');

        if ($definition->orderState() !== null) {
            $query->where('orders.delivered_status', $definition->orderState());
        }

        $accumulator = new CustomReportAccumulator(
            $definition,
            $period,
            $configured,
            $wantsValue,
            $wantsItems,
            $wantsCustomers,
        );

        /*
         * CHUNKED, so a two-year window on a busy store is bounded memory rather than one array of
         * every order. `orderBy('orders.id')` is required by `chunk()` and is also what makes the
         * walk deterministic: without a stable order a chunked read can skip or repeat rows.
         */
        $query->select($columns)
            ->orderBy('orders.id')
            ->chunk(500, function ($orders) use ($accumulator): void {
                foreach ($orders as $order) {
                    $accumulator->add($order);
                }
            });

        return new self(
            $definition,
            $period,
            $configured,
            $accumulator->rows(),
            $accumulator->totals(),
            $accumulator->caveats(),
            $accumulator->notes(),
        );
    }

    public function definition(): CustomReportDefinition
    {
        return $this->definition;
    }

    public function period(): AnalyticsPeriod
    {
        return $this->period;
    }

    public function currency(): string
    {
        return $this->currency;
    }

    /** @return list<array{key: string, label: string, partial: bool, values: array<string, float|int|null>}> */
    public function rows(): array
    {
        return $this->rows;
    }

    /** @return array<string, float|int|null> */
    public function totals(): array
    {
        return $this->totals;
    }

    /** @return list<string> */
    public function caveats(): array
    {
        return $this->caveats;
    }

    /** The sentences that say what was left out, already worded for a merchant. @return list<string> */
    public function notes(): array
    {
        return $this->notes;
    }

    /** Is a measure denominated in money? Drives the currency column header and the formatting. */
    public static function isMoney(string $measure): bool
    {
        return in_array($measure, [
            CustomReportDefinition::MEASURE_ORDER_VALUE,
            CustomReportDefinition::MEASURE_AOV,
        ], true);
    }

    /**
     * WHAT THE FOOT OF EACH COLUMN MEANS, which is NOT "the column added up" for two of the five.
     *
     * This is the misreading this method exists to prevent, and it is the one a merchant is most
     * likely to make unaided:
     *
     *   - `customers` is a DISTINCT count per row. One shopper who ordered in March and again in
     *     April is 1 in each month's row and 1 — not 2 — for the period. So the total is computed
     *     over the whole window and is deliberately LESS than the column adds up to.
     *   - `average_order_value` is the period's value over the period's valued orders, NOT the mean
     *     of the rows' averages. Averaging averages weights a day with two orders the same as a day
     *     with two hundred, which is simply a different and wrong number.
     *
     * The other three are sums and say so, because "this is a sum" is also information when two of
     * its neighbours are not.
     */
    public static function totalMeaning(string $measure): string
    {
        return match ($measure) {
            CustomReportDefinition::MEASURE_CUSTOMERS => __('Different customers across the whole period. Lower than the rows added up, because a customer who ordered in more than one row is one customer.'),
            CustomReportDefinition::MEASURE_AOV => __('The period\'s order value divided by the period\'s orders — not the average of the rows above, which would weight a quiet row the same as a busy one.'),
            default => __('The rows above, added up.'),
        };
    }
}
