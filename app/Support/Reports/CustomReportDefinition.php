<?php

namespace App\Support\Reports;

/**
 * `ANA-003`(b) — WHAT A MERCHANT-DEFINED REPORT IS, AS A VALUE WITH NO I/O.
 * =================================================================================================
 *
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `ANA-003` cell records the gap in one sentence:
 * *"NOT IMPLEMENTED — custom reports. A merchant cannot define a report: choose columns, measures
 * or groupings, anywhere. The only schedulable artefact is the fixed analytics export."* That is
 * what this closes. A definition is three choices and a name:
 *
 *   - ONE GROUPING (a row per day, week, month, order state, payment method or sales channel),
 *   - ONE OR MORE MEASURES (the columns),
 *   - OPTIONALLY ONE ORDER-STATE FILTER.
 *
 * **THE PERIOD IS DELIBERATELY NOT PART OF THE DEFINITION.** A definition says what to count; the
 * window says which days. Storing the window in the definition would give a merchant a report that
 * silently ages — "September" saved in September and still reading September in March — and would
 * duplicate `AnalyticsPeriod`, which is already the one place a period is resolved and labelled.
 * So a definition is reusable across windows, which is the whole of "save a filtered view, reuse
 * it", and the window travels in the query string exactly as it does on `/analytics`.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY VOCABULARY IS A CLOSED SET, AND THAT IS THE SECURITY ARGUMENT AS WELL AS THE PRODUCT ONE.
 * -------------------------------------------------------------------------------------------------
 *
 * A grouping becomes a column name and a measure becomes an aggregation. If either could arrive
 * from request input as text, a custom report would be a merchant-facing query builder over this
 * store's `orders` table — and `CLAUDE.md` records a live cross-tenant SQL injection found among
 * fifteen dynamic raw-SQL sites. So {@see self::fromArray()} resolves both through `DIMENSIONS`
 * and `MEASURES` and drops anything else; nothing from a request reaches a builder as text, and
 * {@see CustomReportRun} never concatenates a value into SQL at all.
 *
 * VALIDATED ON READ AS WELL AS ON WRITE, which is `SavedView`'s lesson applied before rather than
 * after: the stored document outlives the code that wrote it, so a measure removed from this list
 * later — or a row written by an older version, or by hand — must not be able to reach a query
 * now. `fromArray()` is the only constructor and it is the one the reader uses.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DEFINITIONS THEMSELVES
 * -------------------------------------------------------------------------------------------------
 *
 * `ANA-008` ("document metric definitions and their sources") and `P05-03` ("every metric must have
 * an explicit definition, source, inclusion/exclusion rules and verification tests") both apply to
 * anything that puts a figure in front of a merchant, and a figure a merchant DEFINED is no
 * exception — if anything it needs it more, because nobody else has reviewed the combination. Each
 * measure's inclusion rule is stated on {@see self::measureDefinition()} and each is rendered on
 * the screen and in the exported file beside its own column, so there is no path by which a
 * merchant reads one of these numbers without its rule.
 */
final class CustomReportDefinition
{
    /** The widest report a merchant may define. More columns than this is a spreadsheet, not a report. */
    public const MAX_MEASURES = 5;

    /** `settings` holds the name as a JSON object key, and 60 is the column width of its siblings. */
    public const MAX_NAME = 60;

    /*
     * ---------------------------------------------------------------------------------------------
     * GROUPINGS. Each is a property of the ORDER, never of anything joined, and each is computed
     * from a column this schema really has — measured against `create_orders_table` plus the four
     * later `table('orders')` migrations, not assumed.
     * ---------------------------------------------------------------------------------------------
     */

    /** A row per calendar day of the window. */
    public const DIM_DAY = 'day';

    /** A row per ISO week (Monday–Sunday) of the window. */
    public const DIM_WEEK = 'week';

    /** A row per calendar month of the window. */
    public const DIM_MONTH = 'month';

    /** A row per `orders.delivered_status` — the order's own state. */
    public const DIM_STATUS = 'status';

    /** A row per `orders.payment_type` — how the customer chose to pay. */
    public const DIM_PAYMENT = 'payment_type';

    /** A row per `orders.order_source` — which channel the order arrived through. */
    public const DIM_CHANNEL = 'channel';

    /*
     * ---------------------------------------------------------------------------------------------
     * MEASURES.
     * ---------------------------------------------------------------------------------------------
     */

    /** How many orders. Currency-free, so never withheld. */
    public const MEASURE_ORDERS = 'orders';

    /** What those orders came to, in the store's own currency only. */
    public const MEASURE_ORDER_VALUE = 'order_value';

    /** How many individual items those orders asked for. Currency-free. */
    public const MEASURE_ITEMS = 'items';

    /** How many different identified customers. Distinct PER ROW — see the run's own note. */
    public const MEASURE_CUSTOMERS = 'customers';

    /** Order value divided by the orders that contributed to it. Derived, never stored. */
    public const MEASURE_AOV = 'average_order_value';

    /**
     * Every grouping a merchant may choose, as key => the words for it.
     *
     * Adding a key here is the only way to add a grouping: `fromArray()` consults this list and
     * nothing else, and {@see CustomReportRun} has a `match` over the same keys with no default
     * branch that could silently accept a seventh.
     *
     * @return array<string, string>
     */
    public static function dimensions(): array
    {
        return [
            self::DIM_DAY => __('One row per day'),
            self::DIM_WEEK => __('One row per week'),
            self::DIM_MONTH => __('One row per month'),
            self::DIM_STATUS => __('One row per order state'),
            self::DIM_PAYMENT => __('One row per payment method'),
            self::DIM_CHANNEL => __('One row per sales channel'),
        ];
    }

    /**
     * Every measure a merchant may choose, as key => the words for it.
     *
     * @return array<string, string>
     */
    public static function measures(): array
    {
        return [
            self::MEASURE_ORDERS => __('Orders'),
            self::MEASURE_ORDER_VALUE => __('Order value'),
            self::MEASURE_ITEMS => __('Items ordered'),
            self::MEASURE_CUSTOMERS => __('Customers'),
            self::MEASURE_AOV => __('Average order value'),
        ];
    }

    /**
     * WHAT EACH MEASURE COUNTS AND WHAT IT LEAVES OUT, in the merchant's own language.
     *
     * THE POPULATION IS THE SAME FOR ALL FIVE AND IS STATED ONCE, on {@see self::populationNote()}:
     * orders PLACED in the window, dated by `orders.order_date`, in this store, excluding reissued
     * duplicate rows and imported historical orders (`Order::onlyNewSales()` — decision `DATA-007`).
     * What differs between the measures is what is then done with those rows, and that is what
     * these sentences say.
     *
     * THREE OF THE FIVE ARE DEMAND, NOT MONEY RECEIVED, and each says so rather than leaving a
     * merchant to assume. `PHASE-05-METRIC-DEFINITIONS.md` §1 is explicit that
     * `SUM(orders.final_price)` is a legitimate computation for exactly one thing — the
     * customer-facing value of orders placed, before settlement, cancellation or refund — so that
     * is the only claim `order_value` makes, and the words say "asked for" and not "took".
     */
    public static function measureDefinition(string $measure): string
    {
        return match ($measure) {
            self::MEASURE_ORDERS => __('How many orders were placed. Counted whatever happened to them afterwards: cancelled and returned orders are included.'),
            self::MEASURE_ORDER_VALUE => __('What those orders asked the customer for, including delivery and tax. This is what was ordered, NOT what was collected: it does not look at whether the order was paid, cancelled or refunded. Only orders in your store currency are added; orders in another currency are left out and counted separately below.'),
            self::MEASURE_ITEMS => __('How many individual items those orders asked for, added up across every line of every order. Not affected by currency.'),
            self::MEASURE_CUSTOMERS => __('How many different customers placed those orders. Counted separately for each row, so the rows do not add up to the period total shown at the foot. Orders with no customer account attached cannot be told apart and are left out.'),
            self::MEASURE_AOV => __('Order value divided by the number of orders it came from — not by every order in the row, because orders left out of the value are left out of the average too. Blank when no order contributed a value.'),
            default => '',
        };
    }

    /** The population every measure shares, stated once. See {@see self::measureDefinition()}. */
    public static function populationNote(): string
    {
        return __('Every figure in this report counts orders by the date they were placed, in this store only. Reissued duplicate orders and imported historical orders are not counted as sales.');
    }

    /** What each grouping groups BY, so a merchant can tell a date bucket from a state bucket. */
    public static function dimensionDefinition(string $dimension): string
    {
        return match ($dimension) {
            self::DIM_DAY => __('Rows are calendar days, in your store time. Every day in the period is listed, so a day with no orders shows as zero rather than going missing.'),
            self::DIM_WEEK => __('Rows are weeks running Monday to Sunday. A week at either end of the period is usually only partly inside it, and such a row says so.'),
            self::DIM_MONTH => __('Rows are calendar months. A month at either end of the period is usually only partly inside it, and such a row says so.'),
            self::DIM_STATUS => __('Rows are the states your orders are in right now — not the state they were in during the period. An order cancelled yesterday appears as cancelled against the day it was placed.'),
            self::DIM_PAYMENT => __('Rows are the payment method chosen at checkout. Methods are matched ignoring capitals and spacing, so one method cannot appear twice.'),
            self::DIM_CHANNEL => __('Rows are the channel the order arrived through. Orders recorded before channels were tracked are grouped as not recorded.'),
        };
    }

    /**
     * THE ORDER STATES, AS THIS SCREEN WORDS THEM.
     *
     * The numbers come from `HomeController`'s own constants rather than from literals — that class
     * is where the nine values of `orders.delivered_status` are declared and a second spelling of
     * them here is the duplication this codebase has been bitten by. The WORDS are this screen's
     * own, deliberately: `OrderStatusTone`'s docblock records that the labels are NOT shared,
     * because the dashboard, the order list and the filter bar each word them differently on
     * purpose, and unifying the copy is a separate merchant-visible decision.
     *
     * @return array<int, string>
     */
    public static function orderStates(): array
    {
        return [
            \App\Http\Controllers\HomeController::ORDER_STATUS_PENDING => __('Pending'),
            \App\Http\Controllers\HomeController::ORDER_STATUS_DELIVERED => __('Delivered'),
            \App\Http\Controllers\HomeController::ORDER_STATUS_CANCEL => __('Cancelled'),
            \App\Http\Controllers\HomeController::ORDER_STATUS_RETURN => __('Returned'),
            \App\Http\Controllers\HomeController::ORDER_STATUS_CONFIRMED => __('Confirmed'),
            \App\Http\Controllers\HomeController::ORDER_STATUS_PICKED_UP => __('Picked up'),
            \App\Http\Controllers\HomeController::ORDER_STATUS_SHIPPED => __('Shipped'),
            \App\Http\Controllers\HomeController::ORDER_STATUS_PARTIALLY_PAID => __('Partly paid'),
            \App\Http\Controllers\HomeController::ORDER_STATUS_PRE_ORDER => __('Pre-order'),
        ];
    }

    private function __construct(
        private readonly string $name,
        private readonly string $dimension,
        /** @var list<string> */
        private readonly array $measures,
        private readonly ?int $orderState,
    ) {}

    /**
     * Build a definition from stored or posted data, or null when it is not one.
     *
     * NULL AND NOT AN EXCEPTION, because both callers want the same thing from a bad document: the
     * writer refuses in words, and the reader drops the row rather than 500ing a merchant's whole
     * report list because one stored entry went stale. That is `ProductBundleDefinitions`'s rule
     * for the same storage and the same reason.
     *
     * @param  array<array-key, mixed>  $input
     */
    public static function fromArray(array $input): ?self
    {
        $name = self::cleanName($input['name'] ?? null);

        if ($name === '') {
            return null;
        }

        $dimension = is_string($input['dimension'] ?? null) ? trim($input['dimension']) : '';

        if (! array_key_exists($dimension, self::dimensions())) {
            return null;
        }

        $measures = self::cleanMeasures($input['measures'] ?? null);

        if ($measures === []) {
            return null;
        }

        /*
         * THE STATE FILTER IS TRI-STATE AND THE THIRD STATE IS NOT ZERO.
         *
         * `0` is `Pending`, a real state a merchant may want to filter to, so "no filter" cannot be
         * written as 0 and cannot be read back with `(int)`: `(int) null`, `(int) ''` and
         * `(int) 'anything'` are all `0`, which would silently turn "every order" into "pending
         * orders only" — a report that looks right and counts a fraction of the rows. The absence
         * is `null` and an unrecognised value is ALSO `null`, i.e. no filter, which is the safe
         * direction: a filter nobody asked for narrows a figure in silence.
         */
        $state = null;

        $requested = $input['order_state'] ?? null;

        if (is_scalar($requested) && trim((string) $requested) !== '') {
            $candidate = filter_var($requested, FILTER_VALIDATE_INT);

            if ($candidate !== false && array_key_exists($candidate, self::orderStates())) {
                $state = $candidate;
            }
        }

        return new self($name, $dimension, $measures, $state);
    }

    /**
     * A name that can be a JSON object key, a URL parameter and a CSV filename stem.
     *
     * Control characters are stripped rather than refused — a name pasted from another application
     * routinely carries a stray newline, and refusing the save over a character the merchant cannot
     * see is a worse outcome than removing it. `preg_replace` with the `u` flag so an Arabic name
     * survives intact; the length is counted in CHARACTERS (`mb_substr`), because 60 bytes of
     * Arabic is 30 letters and a byte truncation can also cut a character in half.
     */
    public static function cleanName(mixed $value): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        $name = (string) preg_replace('/[\p{C}]+/u', ' ', (string) $value);
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));

        return mb_substr($name, 0, self::MAX_NAME);
    }

    /**
     * The measures from an input, in THIS CLASS'S ORDER and without repeats.
     *
     * THE ORDER IS THE VOCABULARY'S, NOT THE REQUEST'S, and that is a correctness choice rather
     * than tidiness: `average_order_value` is derived from `order_value`, so a report whose columns
     * followed the posted order could put the average before the figure it is an average of. One
     * canonical order means the screen, the export and the stored document cannot disagree about
     * which column is which either.
     *
     * @return list<string>
     */
    private static function cleanMeasures(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        $asked = [];

        foreach ($value as $entry) {
            if (is_string($entry)) {
                $asked[trim($entry)] = true;
            }
        }

        $out = [];

        foreach (array_keys(self::measures()) as $key) {
            if (array_key_exists($key, $asked)) {
                $out[] = $key;
            }
        }

        return array_slice($out, 0, self::MAX_MEASURES);
    }

    public function name(): string
    {
        return $this->name;
    }

    public function dimension(): string
    {
        return $this->dimension;
    }

    /** @return list<string> */
    public function measureKeys(): array
    {
        return $this->measures;
    }

    public function hasMeasure(string $measure): bool
    {
        return in_array($measure, $this->measures, true);
    }

    /** The order state this report is filtered to, or null for every state. */
    public function orderState(): ?int
    {
        return $this->orderState;
    }

    /** The sentence that says which orders this report looks at, including its filter. */
    public function filterNote(): string
    {
        if ($this->orderState === null) {
            return __('Every order, whatever state it is in.');
        }

        return __('Only orders now in the state :state.', [
            'state' => self::orderStates()[$this->orderState] ?? (string) $this->orderState,
        ]);
    }

    /**
     * The stored shape. Round-trips through `fromArray()` — asserted, because a document this
     * class cannot read back is a report a merchant saved and can never open.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'dimension' => $this->dimension,
            'measures' => $this->measures,
            'order_state' => $this->orderState,
        ];
    }
}
