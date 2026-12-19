<?php

namespace App\Support\Reports;

/**
 * `P05-02` (1) — THE SALES CHARTS' FOUR MONEY FIGURES, ACCUMULATED OUTSIDE THE CONTROLLER.
 * =================================================================================================
 *
 * `P05-02`'s fifth clause is *"No controller computes money inline"*. Until this class existed,
 * `ReportController::order_reports_chart()` and `::order_reports_chart_data()` were the last two
 * handlers that did: **thirty** `+= (float)` statements, fifteen in each, repeated almost verbatim
 * across five period arms apiece, each arm maintaining four per-bucket arrays and four running
 * scalars by hand.
 *
 * WHAT THIS CLASS IS, AND WHAT IT DELIBERATELY IS NOT.
 *
 * It is the one place those four additions happen. It is **not** a second metric layer and not a
 * second pricing engine — both are standing prohibitions — and it computes no figure of its own:
 * every rule it applies was already applied in the handlers and is owned elsewhere.
 *
 *   * WHICH ORDERS COUNT is the caller's, decided before an order reaches `accumulate()` by
 *     `Order::onlyNewSales()` and each query's own `store_id` predicate. This class never queries.
 *   * WHICH CURRENCY counts is {@see ReportCurrencyNarrowing::accepts()} (`P05-05`), called exactly
 *     ONCE per order here because it tallies what it refuses so the screen can name it.
 *   * WHAT THE COUPON FIGURE IS is {@see AppliedCouponDiscountPerOrder::of()} (`P04-P2-03` /
 *     `P4-F120`), the owner-ruled `COALESCE(applied_discount_amount, coupon_discount_amount)` basis
 *     — never `orders.coupon_price`, which is the line-level component.
 *
 * IT IS IN `App\Support\Reports` AND NOT IN `App\Support\Metrics`, ON PURPOSE. A `Metric` takes a
 * required `MetricScope`, resolves its own window and sums in SQL; this sums in PHP over rows the
 * caller has already hydrated, exactly as its two collaborators here do. Filing it among the
 * metrics would misdescribe it and would put it inside three censuses that glob
 * `app/Support/Metrics/*.php` expecting a `Metric`.
 *
 * THE BASIS IS UNCHANGED, WHICH IS THE WHOLE POINT OF THE MOVE.
 * =================================================================================================
 *
 * These charts count a CANCELLED order and a REFUNDED order in full. The merchant dashboard's tile
 * does not — it is `GrossMerchandiseValue(includeCancelled: false)` — and the `P05-02` row records
 * that the two *"are allowed to disagree as long as both say which they are"*, with the resulting
 * overstatement against the ledger tile beside it standing as owner decision `D1`/`D2`. So this
 * class reproduces the handlers' arithmetic to the cent rather than adopting the metric layer's
 * default basis: relocating onto that basis would move a money screen by the cancelled amount,
 * which is material financial semantics and is not engineering's to decide.
 * `tests/Feature/Reports/OrderChartMoneyCharacterisationTest` pins all ten (handler, arm) pairs to
 * the cent, written and proved green against the pre-move code and re-run unchanged against this.
 *
 * WHY THERE ARE TWO NAMED CONSTRUCTORS, AND WHY COLLAPSING THEM WOULD BE A MONEY CHANGE.
 * =================================================================================================
 *
 * Four of the five arms accumulate every order of the window into one running total. The
 * `seven-day` arm totals each DATE and then adds the seven subtotals. **Floating-point addition is
 * not associative, so those are two different numbers** — measured, on ordinary two-decimal money:
 * nine values across three buckets give `24772.079999999998108` order-by-order against
 * `24772.080000000001746` bucket-by-bucket. Sub-cent, invisible once rendered at PHP's default
 * precision, and still a difference this lane is not authorised to introduce. So each arm keeps the
 * association it already had, and says which at its call site:
 *
 *   * {@see self::summingOrders()} — one running total over every accumulated order.
 *   * {@see self::summingBuckets()} — each bucket totalled, then the buckets added up.
 *
 * Do not "simplify" the two into one without re-measuring those ten pinned (handler, arm) figures.
 *
 * AN ABSENT BUCKET ANSWERS `0`, A BUCKET HOLDING NOTHING BUT ZEROES ANSWERS `0.0`, and the
 * distinction is kept because the handlers kept it: their `array_key_exists($i, $a) ? array_sum($a[$i]) : 0`
 * returns an int for a day with no sale and a float for a day whose only sale was free. Both encode
 * as `0` on the wire, so no client can tell; a future reader comparing this class against the
 * pre-move handlers can.
 */
final class OrderChartMoneySeries
{
    /** @var array<array-key, list<float>> bucket => each accepted order's gross, in arrival order */
    private array $gross = [];

    /** @var array<array-key, list<float>> */
    private array $net = [];

    /** @var array<array-key, list<float>> */
    private array $coupon = [];

    /** @var array<array-key, list<float>> */
    private array $shipping = [];

    private float $runningGross = 0.0;

    private float $runningNet = 0.0;

    private float $runningCoupon = 0.0;

    private float $runningShipping = 0.0;

    private function __construct(
        private readonly ReportCurrencyNarrowing $currency,
        private readonly AppliedCouponDiscountPerOrder $appliedCoupon,
        /** Whether a total is one running sum over orders, or the sum of the bucket sums. */
        private readonly bool $totalPerOrder,
    ) {
    }

    /**
     * TOTALS SUMMED ORDER BY ORDER — `last-month`, `this-month`, `year` and a custom range.
     *
     * Each of those arms hydrates the whole window once and accumulates across it, so its total is
     * a single running sum in row order.
     */
    public static function summingOrders(
        ReportCurrencyNarrowing $currency,
        AppliedCouponDiscountPerOrder $appliedCoupon
    ): self {
        return new self($currency, $appliedCoupon, true);
    }

    /**
     * TOTALS SUMMED BUCKET BY BUCKET — the `seven-day` arm.
     *
     * That arm reads one date at a time, finishes that date's four figures, and adds them to the
     * totals before moving on. See the class docblock for the measurement that makes this a
     * different number from {@see self::summingOrders()} rather than a stylistic choice.
     */
    public static function summingBuckets(
        ReportCurrencyNarrowing $currency,
        AppliedCouponDiscountPerOrder $appliedCoupon
    ): self {
        return new self($currency, $appliedCoupon, false);
    }

    /**
     * Take one order into one bucket, and say whether its money was counted.
     *
     * The return value is what the caller needs for the figures that are NOT money: an order count
     * and an item tally have no denomination, so they are counted whatever currency the order was
     * taken in, and narrowing them would under-report how much the store sold — a different and
     * worse defect than adding two currencies together.
     *
     * @param  object  $order  a hydrated `Order`
     * @param  array-key  $bucket  the day, the month or the date this order belongs to
     * @return bool whether the order is denominated in the store's own currency
     */
    public function accumulate(object $order, int|string $bucket): bool
    {
        /* ONCE per order: `accepts()` tallies its refusals so `note()` can name them, so a second
           call would double-count the money this screen discloses it left out. */
        if (! $this->currency->accepts($order)) {
            return false;
        }

        $gross = (float) $order->final_price;
        $net = (float) ($order->final_price - $order->delivery_price - $order->tax_price);
        $coupon = $this->appliedCoupon->of((int) $order->id);
        $shipping = (float) $order->delivery_price;

        $this->gross[$bucket][] = $gross;
        $this->net[$bucket][] = $net;
        $this->coupon[$bucket][] = $coupon;
        $this->shipping[$bucket][] = $shipping;

        $this->runningGross += $gross;
        $this->runningNet += $net;
        $this->runningCoupon += $coupon;
        $this->runningShipping += $shipping;

        return true;
    }

    /** @param  array-key  $bucket */
    public function gross(int|string $bucket): int|float
    {
        return $this->sumOf($this->gross, $bucket);
    }

    /** @param  array-key  $bucket */
    public function net(int|string $bucket): int|float
    {
        return $this->sumOf($this->net, $bucket);
    }

    /** @param  array-key  $bucket */
    public function coupon(int|string $bucket): int|float
    {
        return $this->sumOf($this->coupon, $bucket);
    }

    /** @param  array-key  $bucket */
    public function shipping(int|string $bucket): int|float
    {
        return $this->sumOf($this->shipping, $bucket);
    }

    /**
     * The mean gross over the orders this bucket's total is DENOMINATED IN, not over every order of
     * the bucket. A USD total divided by a count that includes EUR orders is a per-order figure for
     * neither currency.
     *
     * @param  array-key  $bucket
     */
    public function averageGross(int|string $bucket): int|float
    {
        return $this->averageOf($this->gross, $bucket);
    }

    /** @param  array-key  $bucket */
    public function averageNet(int|string $bucket): int|float
    {
        return $this->averageOf($this->net, $bucket);
    }

    /**
     * How many orders this bucket counted — the denominator of the averages above, exposed because
     * the `seven-day` arm kept its own copy of it.
     *
     * @param  array-key  $bucket
     */
    public function denominatedOrders(int|string $bucket): int
    {
        return count($this->gross[$bucket] ?? []);
    }

    public function totalGross(): float
    {
        return $this->total($this->gross, $this->runningGross);
    }

    public function totalNet(): float
    {
        return $this->total($this->net, $this->runningNet);
    }

    public function totalCoupon(): float
    {
        return $this->total($this->coupon, $this->runningCoupon);
    }

    public function totalShipping(): float
    {
        return $this->total($this->shipping, $this->runningShipping);
    }

    /**
     * @param  array<array-key, list<float>>  $series
     * @param  array-key  $bucket
     */
    private function sumOf(array $series, int|string $bucket): int|float
    {
        return array_key_exists($bucket, $series) ? array_sum($series[$bucket]) : 0;
    }

    /**
     * @param  array<array-key, list<float>>  $series
     * @param  array-key  $bucket
     */
    private function averageOf(array $series, int|string $bucket): int|float
    {
        $values = $series[$bucket] ?? [];

        return count($values) > 0 ? (array_sum($values) / count($values)) : 0;
    }

    /** @param  array<array-key, list<float>>  $series */
    private function total(array $series, float $running): float
    {
        if ($this->totalPerOrder) {
            return $running;
        }

        $total = 0.0;

        foreach ($series as $values) {
            $total += array_sum($values);
        }

        return $total;
    }
}
