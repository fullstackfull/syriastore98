<?php

namespace Tests\Feature\Reports;

use App\Models\Order;
use App\Models\Setting;
use App\Models\Store;
use App\Support\Metrics\GrossMerchandiseValue;
use App\Support\Metrics\MetricScope;
use App\Support\Metrics\MetricWindow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P05-02` (1) -- DOES THE SALES CHART'S OWN ARITHMETIC AGREE WITH THE METRIC LAYER?
 *
 * `ReportController::order_reports_chart()` and `::order_reports_chart_data()` accumulate their
 * money in PHP: thirty live `+= (float)` statements over a hydrated order collection, fifteen in
 * each. The metric layer computes the same quantity in SQL. The standing remediation note asks for
 * the arithmetic to be MOVED onto the metric layer, and this file exists because that is the one
 * thing that must not be done on a hunch.
 * =================================================================================================
 *
 * WHY THIS FILE IS A MEASUREMENT AND NOT A REFACTOR.
 *
 * `ReportMoneyDisclosesCancellationsTest`'s docblock carries a settled decision, in terms: *"THE
 * ARITHMETIC IS DELIBERATELY NOT CHANGED, AND THE REASON IS ON THE SCREEN ALREADY"*, and its second
 * consequence says the merchant dashboard's tile *"is a DIFFERENT figure with a different stated
 * basis (`GrossMerchandiseValue(includeCancelled: false)`), and these two are allowed to disagree
 * as long as both say which they are."* So swapping the chart's sum for the metric layer's default
 * would change a money screen's DECLARED BASIS -- which is material financial semantics, not
 * maintainability, whatever the diff looks like.
 *
 * Both of the settled rules the relocation would supposedly bring are ALREADY applied in those
 * handlers: `ReportCurrencyNarrowing` (`P05-05`) and `AppliedCouponDiscountPerOrder`
 * (`P04-P2-03`/`P4-F120`). So the correctness gain is zero and the regression surface is a screen
 * merchants reconcile against.
 *
 * WHAT IS LEFT WORTH KNOWING is whether the two paths, computing the same quantity two ways over
 * one order set, actually AGREE -- and where they are designed to differ, by how much and why. That
 * is this file. Four cases, no production line changed:
 *
 *   1. the chart's gross series equals `GrossMerchandiseValue(includeCancelled: true)` to the cent;
 *   2. the dashboard basis disagrees by EXACTLY the cancelled order and by nothing else;
 *   3. a reissue is one sale on both sides, not two;
 *   4. an imported history is absent from both.
 *
 * Case 2 is the one that earns its place. It turns the settled decision from prose in another
 * file's docblock into a figure: if somebody later "tidies" the chart onto the dashboard basis, the
 * expected difference collapses to zero and this case says what was traded away. A cleanup that
 * cannot be told from a basis change is how a money screen drifts.
 *
 * CASE 1 IS ALSO THE EVIDENCE A FUTURE RELOCATION NEEDS. If the two agree to the cent over the same
 * population, a reviewer deciding whether to approve the move is choosing between two computations
 * of one number rather than between two numbers. If they ever stop agreeing, that is a finding for
 * the independent financial reviewer and not a commit -- which is why nothing here is written as a
 * fix.
 *
 * THE WINDOW IS A FIXED CUSTOM RANGE AND EVERY FIXTURE SITS MID-MONTH, deliberately. CLAUDE.md
 * records a harness whose scenario was anchored on `startOfMonth()+3` and which read 22 checks / 4
 * failed on the 1st of the month against correct behaviour. A fixed range also keeps this file off
 * the boundary question: the chart's `Date=` parsing and `MetricWindow::between()` could differ at
 * an endpoint, and a boundary disagreement measured here would be reported as a basis disagreement,
 * which it is not. That question belongs to whoever asks it, with its own fixtures.
 */
final class ChartMoneyAgreesWithTheMetricLayerTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The cancellation marker the metric layer tests with `delivered_status != 2`. */
    private const CANCELLED = \App\Http\Controllers\HomeController::ORDER_STATUS_CANCEL;

    private const DELIVERED = 1;

    /** Both handlers, because the thirty accumulations are fifteen in each. */
    private const CHARTS = [
        'order_reports_chart' => '/order-reports-chart',
        'order_reports_chart_data' => '/order-reports-chart-data',
    ];

    private const RANGE = '2026-03-01 to 2026-03-31';

    /** @return array{0: \App\Models\User, 1: Store} */
    private function merchantWhoMayRead(): array
    {
        [$merchant, $store] = $this->makeTenant();

        /* `Manage Order Reports` is what `ReportPermission::ACTIONS` maps both handlers to.
           `Manage Reports` is the fail-closed FALLBACK and would be inert here. */
        $this->grantPermission($merchant, 'Manage Order Reports');

        /* `ReportCurrencyNarrowing` reads the store's configured currency and refuses orders taken
           in another one; without this row the narrowing has nothing to narrow TO. */
        Setting::create([
            'name' => 'defult_currancy',
            'value' => 'USD',
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ]);

        /* A 500 would otherwise render the debug bar instead of the exception, and these are money
           assertions: the message is how the next reader finds out why. */
        config(['app.debug' => false]);
        Cache::forget('admin_details');

        return [$merchant, $store];
    }

    private function orderOn(Store $store, string $when, float $final, int $deliveredStatus, array $extra = []): Order
    {
        return Order::create(array_merge([
            'product_order_id' => 'CMA-'.strtoupper($this->uniqueFixtureRef()),
            'order_date' => $when,
            'customer_id' => 0,
            'is_guest' => 0,
            'product_json' => json_encode([['id' => 1, 'qty' => 1, 'price' => $final]]),
            'product_id' => '1',
            'product_price' => $final,
            'coupon_price' => 0,
            'delivery_price' => 0,
            'tax_price' => 0,
            'final_price' => $final,
            'currency_code' => 'USD',
            'payment_type' => 'cod',
            'payment_status' => 'Paid',
            'delivered_status' => $deliveredStatus,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ], $extra));
    }

    /** The chart's own gross figure for the fixed range, per handler. */
    private function chartGross($merchant, string $path): float
    {
        $response = $this->actingAs($merchant->fresh())->get($path.'?Date='.self::RANGE);

        $this->assertSame(200, $response->status(), $path.' did not answer 200');

        $json = $response->json();

        $this->assertIsArray($json, $path.' did not answer JSON');
        $this->assertArrayHasKey('GrossSaleTotal', $json, $path.' carries no gross-sale series');

        return round((float) array_sum((array) $json['GrossSaleTotal']), 2);
    }

    private function gmv(Store $store, bool $includeCancelled): float
    {
        return round((new GrossMerchandiseValue($includeCancelled))->for(
            MetricScope::store((int) $store->id),
            MetricWindow::between(
                \Illuminate\Support\Carbon::parse('2026-03-01 00:00:00'),
                \Illuminate\Support\Carbon::parse('2026-03-31 23:59:59'),
            )
        )->total(), 2);
    }

    // ---------------------------------------------------------------- 1. do they agree at all?

    /**
     * THE CHART'S PHP SUM AND THE METRIC LAYER'S SQL SUM, OVER ONE ORDER SET.
     *
     * Four rows, chosen so the population questions and the arithmetic question are separable: an
     * ordinary sale, a cancelled sale (in both figures by the chart's declared basis), and a
     * reissue pair whose ORIGINAL counts once. 100 + 40 + 250 = 390.00.
     *
     * The expected total is stated as a literal as well as compared across the two paths, because
     * two computations that agree on the wrong number agree just as readily as on the right one --
     * and an empty store predicate or a silently empty window makes both of them 0.00.
     */
    public function test_the_charts_gross_money_equals_the_metric_layers_gmv(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();

        $this->orderOn($store, '2026-03-10 10:00:00', 100.00, self::DELIVERED);
        $this->orderOn($store, '2026-03-11 10:00:00', 40.00, self::CANCELLED);

        $original = $this->orderOn($store, '2026-03-14 12:00:00', 250.00, self::DELIVERED);
        $this->orderOn($store, '2026-03-14 12:00:00', 250.00, self::DELIVERED, [
            'replaced_order_id' => $original->id,
        ]);

        $metric = $this->gmv($store, includeCancelled: true);

        $this->assertSame(390.00, $metric,
            'the metric layer does not hold the fixture this case reasons about, so nothing below '
            .'it measures the two paths against each other');

        foreach (self::CHARTS as $name => $path) {
            $this->assertSame(390.00, $this->chartGross($merchant, $path),
                $name.' does not hold the fixture either');

            $this->assertSame($metric, $this->chartGross($merchant, $path),
                $name.'\'s PHP accumulation and GrossMerchandiseValue\'s SQL sum disagree over the '
                .'SAME order set. That is a material financial difference, not a refactoring '
                .'opportunity: it goes to the independent financial reviewer, and the thirty '
                .'`+= (float)` statements stay where they are until it is resolved.');
        }
    }

    // ------------------------------------------------- 2. where they are MEANT to disagree

    /**
     * THE SETTLED DIVERGENCE, AS A FIGURE RATHER THAN AS PROSE.
     *
     * `ReportMoneyDisclosesCancellationsTest` records that the chart and the dashboard tile are
     * allowed to disagree because each declares its basis. This states by how much: exactly the
     * cancelled order, 40.00, and nothing else.
     *
     * SO THE RELOCATION IS NOT NEUTRAL. Swapping the chart's sum for the metric layer's DEFAULT
     * dashboard basis would move the money on the card by this amount while the `Orders` count
     * beside it -- whose own definition says it counts cancelled orders -- did not move. One figure
     * over a smaller set than the count next to it is the `GAP-223`(a) shape, introduced on purpose.
     */
    public function test_the_dashboard_basis_disagrees_by_exactly_the_cancelled_order(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();

        $this->orderOn($store, '2026-03-10 10:00:00', 100.00, self::DELIVERED);
        $this->orderOn($store, '2026-03-11 10:00:00', 40.00, self::CANCELLED);

        $withCancelled = $this->gmv($store, includeCancelled: true);
        $withoutCancelled = $this->gmv($store, includeCancelled: false);

        $this->assertSame(140.00, $withCancelled);
        $this->assertSame(100.00, $withoutCancelled,
            'the cancellations flag changed nothing, so this case cannot tell the two bases apart '
            .'and the difference it reports below is not a difference of basis');

        $this->assertSame(40.00, round($withCancelled - $withoutCancelled, 2));

        foreach (self::CHARTS as $name => $path) {
            $this->assertSame($withCancelled, $this->chartGross($merchant, $path),
                $name.' no longer agrees with the include-cancelled basis. Either its basis moved '
                .'-- read ReportMoneyDisclosesCancellationsTest before changing it back -- or the '
                .'sentence on the screen no longer describes the figure beside it.');
        }
    }

    // --------------------------------------------------- 3 and 4. the two DATA-007 populations

    /**
     * A REISSUE IS ONE SALE ON BOTH SIDES.
     *
     * `OrderReplacement::cancelAndReplace()` copies every economic value onto a second row, so the
     * pair is one sale twice -- measured at 500.00 for a replaced 250.00 sale before
     * `Order::onlyNewSales()` existed. The chart narrows in PHP and the metric in SQL, so this is
     * the population question asked of two different implementations of the same rule.
     *
     * THE POSITIVE HALF IS ASSERTED TOO. A product that excluded BOTH rows would satisfy any
     * `assertNotSame(500.00, ...)` while reporting zero for a sale the customer really made, which
     * is what `onlyNewSales()`'s own docblock warns against.
     */
    public function test_a_reissue_is_one_sale_on_both_sides(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();

        $original = $this->orderOn($store, '2026-03-14 12:00:00', 250.00, self::DELIVERED);
        $this->orderOn($store, '2026-03-14 12:00:00', 250.00, self::DELIVERED, [
            'replaced_order_id' => $original->id,
        ]);

        $this->assertSame(250.00, $this->gmv($store, includeCancelled: true),
            'the metric layer counted the reissue pair as two sales, or as none');

        foreach (self::CHARTS as $name => $path) {
            $this->assertSame(250.00, $this->chartGross($merchant, $path),
                $name.' counted the reissue pair as two sales, or as none');
        }
    }

    /**
     * AN IMPORTED HISTORY IS A SALE THIS STORE DID NOT RECEIVE, on either side.
     *
     * «عدم احتساب الطلبات التاريخية كمبيعات جديدة.» -- the `DATA-007` requirement in the owner's own
     * words. The ordinary sale beside it is the positive half: without it, a store predicate
     * selecting nothing passes this case.
     */
    public function test_an_imported_history_is_absent_from_both(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();

        $this->orderOn($store, '2026-03-10 10:00:00', 100.00, self::DELIVERED);
        $this->orderOn($store, '2026-03-12 10:00:00', 70.00, self::DELIVERED, [
            'order_source' => Order::SOURCE_IMPORT,
        ]);

        $this->assertSame(100.00, $this->gmv($store, includeCancelled: true),
            'the metric layer counted the imported history as a new sale, or dropped the real one');

        foreach (self::CHARTS as $name => $path) {
            $this->assertSame(100.00, $this->chartGross($merchant, $path),
                $name.' counted the imported history as a new sale, or dropped the real one');
        }
    }
}
