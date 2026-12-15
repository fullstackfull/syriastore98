<?php

namespace App\Support\Reports;

use App\Models\Utility;
use App\Support\Analytics\AnalyticsPeriod;
use App\Support\Metrics\MetricCaveat;
use App\Support\Money\CurrencySymbol;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * `ANA-003`(b) — THE ARITHMETIC OF A CUSTOM REPORT, SEPARATED FROM ITS QUERY.
 * =================================================================================================
 *
 * {@see CustomReportRun} selects the rows; this adds them up. The split is what makes the figures
 * testable without a database at all: every rule below can be driven by handing this class order
 * objects, which is how `CustomReportArithmeticTest` pins the three cases a grouped report gets
 * wrong — a partly-covered bucket at the edge of a window, a customer who appears in two rows, and
 * an order in a currency the store does not keep its books in.
 *
 * -------------------------------------------------------------------------------------------------
 * EMPTY DATE BUCKETS ARE SEEDED, AND THAT IS A HONESTY RULE RATHER THAN A CONVENIENCE.
 * -------------------------------------------------------------------------------------------------
 *
 * A day with no orders is a FACT about the store. If the report listed only the days that have
 * rows, a quiet week would be invisible — the table would simply skip from Monday to Friday and a
 * merchant scanning it would read continuous trading. So every calendar bucket inside the window is
 * created up front and shows zero, and the only rows that can be absent are ones outside the
 * period. `CLAUDE.md`'s rule for a chart applies to a table of figures just as much: a figure a
 * merchant can misread is a defect.
 *
 * The categorical groupings are the opposite and for the same reason: there is no closed set of
 * payment methods or channels a store "should" have, so a row is created only for a value that
 * really occurs, plus one "not recorded" row when the column is empty on some orders. Inventing a
 * zero row for a payment method the store has never offered would state something false.
 *
 * -------------------------------------------------------------------------------------------------
 * A PARTLY-COVERED BUCKET SAYS SO. THIS IS THE DATE-BOUNDARY DEFECT, IN ITS GROUPED FORM.
 * -------------------------------------------------------------------------------------------------
 *
 * `CLAUDE.md` records an 18-site date-boundary bug in the old report code that survived 9,112
 * tests. Its grouped relative is subtler and just as misleading: group "last 30 days" by month and
 * the first and last rows are PARTIAL MONTHS, which a merchant reads as whole ones and then
 * compares against each other. Nothing is arithmetically wrong and the conclusion drawn is.
 *
 * So every seeded bucket carries `partial`, true when the bucket's own calendar span is not
 * entirely inside the window, and the screen and the exported file both print it on the row. A week
 * bucket at either end of almost any window is partial; so is the current month in any window
 * ending today.
 */
final class CustomReportAccumulator
{
    /**
     * @var array<string, array{
     *     label: string, partial: bool, orders: int, value: float, valued: int, items: int,
     *     customers: array<int, true>
     * }>
     */
    private array $buckets = [];

    /** Orders whose money was added, period-wide — the denominator of the period's average. */
    private int $valuedOrders = 0;

    private float $periodValue = 0.0;

    /** @var array<int, true> every identified customer in the window, for the period-wide distinct count. */
    private array $periodCustomers = [];

    private int $foreignCurrencyOrders = 0;

    /** @var array<string, true> */
    private array $foreignCurrencies = [];

    private int $unrecordedCurrencyOrders = 0;

    private int $unidentifiedOrders = 0;

    private int $unreadableLineLists = 0;

    private int $undatedOrders = 0;

    public function __construct(
        private readonly CustomReportDefinition $definition,
        private readonly AnalyticsPeriod $period,
        private readonly string $currency,
        private readonly bool $wantsValue,
        private readonly bool $wantsItems,
        private readonly bool $wantsCustomers,
    ) {
        $this->seedDateBuckets();
    }

    /**
     * Fold one order row into its bucket.
     *
     * @param  object  $order  a row carrying the columns `CustomReportRun::compute()` selected
     */
    public function add(object $order): void
    {
        $key = $this->bucketKeyFor($order);

        if ($key === null) {
            /*
             * UNDATED, AND COUNTED RATHER THAN DROPPED IN SILENCE. `orders.order_date` is nullable,
             * and a NULL cannot satisfy the window's `>=` so it should never arrive here — but a
             * value that will not parse can, and a report that quietly omits orders is the exact
             * class of defect this phase exists to close. The count is disclosed in `notes()`.
             */
            $this->undatedOrders++;

            return;
        }

        if (! array_key_exists($key, $this->buckets)) {
            // Categorical groupings create their rows on first sight; see the class docblock.
            $this->buckets[$key] = [
                'label' => $this->categoricalLabelFor($order, $key),
                'partial' => false,
                'orders' => 0,
                'value' => 0.0,
                'valued' => 0,
                'items' => 0,
                'customers' => [],
            ];
        }

        $this->buckets[$key]['orders']++;

        if ($this->wantsValue) {
            $this->addMoney($key, $order);
        }

        if ($this->wantsItems) {
            $this->buckets[$key]['items'] += $this->unitsOn($order);
        }

        if ($this->wantsCustomers) {
            $customerId = (int) ($order->customer_id ?? 0);

            if ($customerId > 0) {
                $this->buckets[$key]['customers'][$customerId] = true;
                $this->periodCustomers[$customerId] = true;
            } else {
                $this->unidentifiedOrders++;
            }
        }
    }

    /**
     * ONE DENOMINATION ONLY, with everything left out counted. See `CustomReportRun`'s docblock.
     *
     * The three branches are not symmetrical and must not be collapsed: a MISSING currency is
     * folded in (the column is nullable and predates currency recording, so those orders really are
     * in the store's own currency), while a DIFFERENT currency is left out, because adding it would
     * produce a number that is not a quantity of anything.
     */
    private function addMoney(string $key, object $order): void
    {
        $code = CurrencySymbol::code((string) ($order->currency_code ?? ''));

        if ($code === '') {
            $this->unrecordedCurrencyOrders++;
        } elseif ($code !== $this->currency) {
            $this->foreignCurrencyOrders++;
            $this->foreignCurrencies[$code] = true;

            return;
        }

        $amount = (float) ($order->final_price ?? 0);

        $this->buckets[$key]['value'] = round($this->buckets[$key]['value'] + $amount, 2);
        $this->buckets[$key]['valued']++;

        $this->periodValue = round($this->periodValue + $amount, 2);
        $this->valuedOrders++;
    }

    /**
     * How many things one order asked for.
     *
     * `qty` OR `quantity`, because the order JSON carries both spellings — the current writer emits
     * `qty` and a line written by the older one has only `quantity`. Defaulting to 1 rather than 0
     * is `DimensionPeriodRevenue`'s rule, for the same reason: a line with no readable quantity is
     * still a line somebody ordered, and counting it as nothing understates the figure.
     *
     * A LINE LIST THAT WILL NOT PARSE IS COUNTED, NOT FATAL. One unreadable order must not take the
     * whole report down — and must not vanish either, so `notes()` says how many there were.
     */
    private function unitsOn(object $order): int
    {
        $lines = json_decode((string) ($order->product_json ?? ''), true);

        if (! is_array($lines)) {
            $this->unreadableLineLists++;

            return 0;
        }

        $units = 0;

        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }

            $quantity = $line['qty'] ?? $line['quantity'] ?? 1;

            $units += is_numeric($quantity) ? max(0, (int) $quantity) : 1;
        }

        return $units;
    }

    /**
     * Which row this order belongs in, or null when it cannot be placed.
     *
     * THE DATE ARITHMETIC IS CARBON AND NEVER SQL — see `CustomReportRun`'s first docblock section
     * for the measured reason. `startOfWeek(MONDAY)` rather than Carbon's configurable default,
     * because a report's week must not depend on a locale setting: the same two years of orders
     * would group differently for an Arabic and an English merchant, and the two would then
     * disagree about a figure.
     */
    private function bucketKeyFor(object $order): ?string
    {
        $dimension = $this->definition->dimension();

        if (in_array($dimension, [
            CustomReportDefinition::DIM_DAY,
            CustomReportDefinition::DIM_WEEK,
            CustomReportDefinition::DIM_MONTH,
        ], true)) {
            $moment = $this->momentOf($order);

            if ($moment === null) {
                return null;
            }

            return match ($dimension) {
                CustomReportDefinition::DIM_DAY => $moment->toDateString(),
                CustomReportDefinition::DIM_WEEK => $moment->startOfWeek(CarbonInterface::MONDAY)->toDateString(),
                default => $moment->format('Y-m'),
            };
        }

        return match ($dimension) {
            CustomReportDefinition::DIM_STATUS => 'status:' . (int) ($order->delivered_status ?? 0),
            /*
             * NORMALISED FOR COMPARISON, exactly as `Metric::normalisedPaymentTypeSql()` does in
             * SQL: the stored values are not consistently cased, so `COD`, `cod` and `Cash On
             * Delivery ` would otherwise be three rows for one method. The DISPLAY keeps the first
             * spelling actually seen, which is the merchant's own wording.
             */
            CustomReportDefinition::DIM_PAYMENT => 'pay:' . strtolower(trim((string) ($order->payment_type ?? ''))),
            default => 'src:' . strtolower(trim((string) ($order->order_source ?? ''))),
        };
    }

    private function momentOf(object $order): ?CarbonImmutable
    {
        $raw = trim((string) ($order->order_date ?? ''));

        if ($raw === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    /** The words for a categorical row, taken from the first order that created it. */
    private function categoricalLabelFor(object $order, string $key): string
    {
        return match ($this->definition->dimension()) {
            CustomReportDefinition::DIM_STATUS => CustomReportDefinition::orderStates()[(int) ($order->delivered_status ?? 0)]
                ?? __('Not recorded'),
            CustomReportDefinition::DIM_PAYMENT => trim((string) ($order->payment_type ?? '')) === ''
                ? __('Not recorded')
                : trim((string) $order->payment_type),
            default => trim((string) ($order->order_source ?? '')) === ''
                ? __('Not recorded')
                : trim((string) $order->order_source),
        };
    }

    /**
     * Create one row per calendar bucket in the window, in order, each flagged if partly covered.
     *
     * THE LABEL FALLS BACK TO AN ISO DATE WHEN THE STORE HAS NO DATE FORMAT, and that limb is not
     * defensive padding: `Utility::dateFormat()` answers `''` for a store with no
     * `site_date_format` row — which is every store created before the setting existed — so without
     * it the first column of every row would be BLANK. A row a merchant cannot name is a row they
     * cannot act on, and a blank label is indistinguishable from a rendering fault.
     */
    private function seedDateBuckets(): void
    {
        $dimension = $this->definition->dimension();

        $from = CarbonImmutable::instance($this->period->from())->startOfDay();
        $to = CarbonImmutable::instance($this->period->to())->endOfDay();

        if ($dimension === CustomReportDefinition::DIM_DAY) {
            for ($day = $from; $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
                $this->buckets[$day->toDateString()] = $this->emptyBucket(self::dayLabel($day), false);
            }

            return;
        }

        if ($dimension === CustomReportDefinition::DIM_WEEK) {
            $week = $from->startOfWeek(CarbonInterface::MONDAY);

            while ($week->lessThanOrEqualTo($to)) {
                $end = $week->endOfWeek(CarbonInterface::SUNDAY);

                $this->buckets[$week->toDateString()] = $this->emptyBucket(
                    __(':from to :to', ['from' => self::dayLabel($week), 'to' => self::dayLabel($end)]),
                    $week->lessThan($from) || $end->greaterThan($to),
                );

                $week = $week->addWeek();
            }

            return;
        }

        if ($dimension === CustomReportDefinition::DIM_MONTH) {
            $month = $from->startOfMonth();

            while ($month->lessThanOrEqualTo($to)) {
                $end = $month->endOfMonth();

                $this->buckets[$month->format('Y-m')] = $this->emptyBucket(
                    self::monthLabel($month),
                    $month->lessThan($from) || $end->greaterThan($to),
                );

                $month = $month->addMonth()->startOfMonth();
            }
        }
    }

    /** @return array{label: string, partial: bool, orders: int, value: float, valued: int, items: int, customers: array<int, true>} */
    private function emptyBucket(string $label, bool $partial): array
    {
        return [
            'label' => $label,
            'partial' => $partial,
            'orders' => 0,
            'value' => 0.0,
            'valued' => 0,
            'items' => 0,
            'customers' => [],
        ];
    }

    private static function dayLabel(CarbonImmutable $day): string
    {
        $formatted = trim((string) Utility::dateFormat($day->toDateString()));

        return $formatted === '' ? $day->toDateString() : $formatted;
    }

    private static function monthLabel(CarbonImmutable $month): string
    {
        $formatted = trim((string) Utility::formatMomentForLocale($month->toDateString(), 'F Y'));

        return $formatted === '' ? $month->format('Y-m') : $formatted;
    }

    /**
     * The rows, ordered.
     *
     * DATE ROWS STAY IN TIME ORDER and categorical rows are ordered by the report's FIRST measure,
     * largest first, with the label as the tie-break. A breakdown is read to find the big ones, and
     * a stable tie-break is what stops two runs of the same report presenting their rows in
     * different orders — which looks like the figures moved.
     *
     * @return list<array{key: string, label: string, partial: bool, values: array<string, float|int|null>}>
     */
    public function rows(): array
    {
        $isDate = in_array($this->definition->dimension(), [
            CustomReportDefinition::DIM_DAY,
            CustomReportDefinition::DIM_WEEK,
            CustomReportDefinition::DIM_MONTH,
        ], true);

        $buckets = $this->buckets;

        if (! $isDate) {
            $first = $this->definition->measureKeys()[0];

            uasort($buckets, function (array $a, array $b) use ($first): int {
                $left = $this->valueOf($b, $first) ?? -1;
                $right = $this->valueOf($a, $first) ?? -1;

                return $left <=> $right ?: strcmp($a['label'], $b['label']);
            });
        }

        $rows = [];

        foreach ($buckets as $key => $bucket) {
            $values = [];

            foreach ($this->definition->measureKeys() as $measure) {
                $values[$measure] = $this->valueOf($bucket, $measure);
            }

            $rows[] = [
                'key' => (string) $key,
                'label' => $bucket['label'],
                'partial' => $bucket['partial'],
                'values' => $values,
            ];
        }

        return $rows;
    }

    /**
     * One measure of one bucket.
     *
     * THE AVERAGE'S DENOMINATOR IS `valued`, NOT `orders`, and the difference is the whole point:
     * an order left out of the value (another currency) must be left out of the average too, or the
     * report divides this store's money by a count that includes money it refused to add. Null —
     * not zero — when nothing contributed, because "no orders carried a value" and "the average was
     * nothing" are different statements and the screen prints them differently.
     *
     * @param  array{orders: int, value: float, valued: int, items: int, customers: array<int, true>}  $bucket
     */
    private function valueOf(array $bucket, string $measure): float|int|null
    {
        return match ($measure) {
            CustomReportDefinition::MEASURE_ORDERS => $bucket['orders'],
            CustomReportDefinition::MEASURE_ORDER_VALUE => $bucket['value'],
            CustomReportDefinition::MEASURE_ITEMS => $bucket['items'],
            CustomReportDefinition::MEASURE_CUSTOMERS => count($bucket['customers']),
            CustomReportDefinition::MEASURE_AOV => $bucket['valued'] > 0
                ? round($bucket['value'] / $bucket['valued'], 2)
                : null,
            default => null,
        };
    }

    /**
     * The foot of the table. TWO OF THE FIVE ARE NOT THE COLUMN ADDED UP.
     *
     * See `CustomReportRun::totalMeaning()`, which is the sentence a merchant reads for each one.
     * Both exceptions are computed here over the WHOLE window rather than from the rows: distinct
     * customers, because a shopper in two rows is one shopper; and the average, because the mean of
     * per-row averages weights a quiet row like a busy one.
     *
     * @return array<string, float|int|null>
     */
    public function totals(): array
    {
        $totals = [];

        foreach ($this->definition->measureKeys() as $measure) {
            $totals[$measure] = match ($measure) {
                CustomReportDefinition::MEASURE_CUSTOMERS => count($this->periodCustomers),
                CustomReportDefinition::MEASURE_ORDER_VALUE => $this->periodValue,
                CustomReportDefinition::MEASURE_AOV => $this->valuedOrders > 0
                    ? round($this->periodValue / $this->valuedOrders, 2)
                    : null,
                default => array_sum(array_map(
                    fn (array $bucket): int => $measure === CustomReportDefinition::MEASURE_ORDERS
                        ? $bucket['orders']
                        : $bucket['items'],
                    $this->buckets
                )),
            };
        }

        return $totals;
    }

    /**
     * The caveat keys this run earned, from the shared `MetricCaveat` vocabulary and nowhere else.
     *
     * REUSED RATHER THAN RE-WORDED, which is the point of that class: the sentence a merchant reads
     * about unconverted currencies is the same sentence on the analytics tiles and in the finance
     * export, so two surfaces cannot describe the same limitation differently. A caveat invented
     * here would also be invisible to `ReportExportsCarryTheScreensCaveatTest`'s machinery.
     *
     * @return list<string>
     */
    public function caveats(): array
    {
        $caveats = [];

        if ($this->wantsValue && $this->foreignCurrencyOrders > 0) {
            $caveats[] = MetricCaveat::MIXED_CURRENCY;
        }

        if ($this->wantsValue && $this->unrecordedCurrencyOrders > 0) {
            $caveats[] = MetricCaveat::CURRENCY_UNRECORDED;
        }

        if ($this->wantsCustomers && $this->unidentifiedOrders > 0) {
            $caveats[] = MetricCaveat::UNIDENTIFIED_CUSTOMERS_EXCLUDED;
        }

        return $caveats;
    }

    /**
     * EXACTLY WHAT WAS LEFT OUT, WITH ITS COUNT — which a caveat sentence alone does not give.
     *
     * A caveat says a kind of thing is missing; these say how much. `P05-04`'s requirement is that
     * "a metric with a known gap displays the gap", and "some orders are in another currency" is a
     * weaker statement than "11 orders, in EUR and GBP". The clamp note is included here too so the
     * screen and the exported file carry one list rather than each assembling its own.
     *
     * @return list<string>
     */
    public function notes(): array
    {
        $notes = [];

        $clamp = $this->period->clampNote();

        if ($clamp !== null) {
            $notes[] = $clamp;
        }

        if ($this->wantsValue && $this->foreignCurrencyOrders > 0) {
            $codes = array_keys($this->foreignCurrencies);
            sort($codes);

            $notes[] = __('Orders in another currency (:codes), left out of every money column: :count. Nothing has been converted.', [
                'count' => $this->foreignCurrencyOrders,
                'codes' => implode(', ', $codes),
            ]);
        }

        if ($this->wantsValue && $this->unrecordedCurrencyOrders > 0) {
            $notes[] = __('Orders with no currency recorded, counted in :currency: :count.', [
                'count' => $this->unrecordedCurrencyOrders,
                'currency' => $this->currency,
            ]);
        }

        if ($this->wantsCustomers && $this->unidentifiedOrders > 0) {
            $notes[] = __('Orders with no customer account attached, left out of the customer counts: :count.', [
                'count' => $this->unidentifiedOrders,
            ]);
        }

        if ($this->wantsItems && $this->unreadableLineLists > 0) {
            $notes[] = __('Orders with an unreadable item list, contributing no items: :count.', [
                'count' => $this->unreadableLineLists,
            ]);
        }

        if ($this->undatedOrders > 0) {
            $notes[] = __('Orders that could not be placed on the calendar and are in no row: :count.', [
                'count' => $this->undatedOrders,
            ]);
        }

        return $notes;
    }
}
