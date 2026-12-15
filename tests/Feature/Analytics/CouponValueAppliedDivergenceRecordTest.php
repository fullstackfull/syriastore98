<?php

namespace Tests\Feature\Analytics;

use App\Models\Order;
use App\Models\Store;
use App\Support\Metrics\CouponRedemption;
use App\Support\Metrics\MetricScope;
use App\Support\Metrics\MetricWindow;
use App\Support\Reports\ReportFigureNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * P05-10 (5) / P4-F120 / P04-P2-03 — THE TWO SURFACES THAT ANSWERED "HOW MUCH DID COUPONS TAKE OFF"
 * DIFFERENTLY NOW AGREE, AND THIS IS THE RECORD OF THE DELTA THAT CLOSED IT.
 * =================================================================================================
 *
 * THE FILE KEEPS ITS NAME ON PURPOSE. It was written as a record of a live divergence that
 * engineering was not authorised to correct, and `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`,
 * `MASTER-PLAN-GAP-REGISTER.md` (`GAP-542`), `PHASE-05-METRIC-DEFINITIONS.md` §9.3 and
 * `FINAL-FINANCIAL-REVIEW-EVIDENCE.md` all cite it by that name. Renaming it would make four
 * documentary citations stale to say nothing new — the key-rots-not-the-entry failure CLAUDE.md
 * records for line citations, arriving through a filename. So the name still names its subject:
 * this IS the record of that divergence, now carrying its resolution.
 *
 * THE OWNER RULING THAT CLOSED IT (`P04-P2-03`, on `P4-F118`/`P4-F120`), verbatim in two parts:
 *
 *   1. *"Actual server-calculated monetary discounts are authoritative across orders, reports and
 *      customer-facing surfaces."*
 *   2. *"Preserve legacy API compatibility and historical records."*
 *
 * WHAT THE TWO SURFACES ARE:
 *
 *   1. `reports/_sales_stats`'s `Coupon value applied` tile, rendered by
 *      `ReportController::order_reports_chart()` (and by its four sibling period arms and by
 *      `order_reports_chart_data()`'s five). Its `$TotalCouponAmount` WAS a running sum of
 *      `orders.coupon_price`; it is now the authoritative applied discount, resolved per order by
 *      `App\Support\Reports\AppliedCouponDiscountPerOrder`.
 *   2. `/analytics`'s `Coupon discounts given`, which is `App\Support\Metrics\CouponRedemption` and
 *      sums `COALESCE(order_coupon_details.applied_discount_amount,
 *      order_coupon_details.coupon_discount_amount)`.
 *
 * WHY THEY DISAGREED, AND IT WAS NOT A ROUNDING DIFFERENCE. `P4-F120` measured
 * `orders.coupon_price` to be a LINE-LEVEL COMPONENT rather than the applied total, so on an order
 * whose discount spans more than one line the tile reported a fraction of the money the customer
 * actually saved. The fixture below is that order: one order, one redemption, `coupon_price` 10.00
 * against an applied discount of 22.00 — the tile read 10.00 where the analytics screen read 22.00.
 *
 * THE RECORDED PAIR, WHICH THIS FILE STILL HOLDS AND WHICH IS NOW A BEFORE/AFTER RATHER THAN A
 * DISAGREEMENT:  before 10.00  ·  after 22.00  ·  delta 12.00.
 *
 * ------------------------------------------------------------------------------------------------
 *  HOW THIS STILL CATCHES A FUTURE DIVERGENCE, which is the whole reason it was not replaced by a
 *  paragraph when the ruling landed
 * ------------------------------------------------------------------------------------------------
 * A prose delta is a duplicated figure with nothing checking it (CLAUDE.md §4) and, worse, it
 * cannot fail: a surface re-pointed BACK to `orders.coupon_price` would leave every written number
 * intact. So the ratchet is keyed on BEHAVIOUR — the rendered tile value, the chart series beside
 * it, and the hint sentence as the merchant reads it — and it fails in each of these directions:
 *
 *   * either producer re-pointed off the authoritative basis        → the agreement case is red;
 *   * the tile re-pointed BACK to `orders.coupon_price`             → the delta case reads 0.00
 *                                                                     instead of 12.00 and is red;
 *   * the per-day chart series left behind by a change to the tile   → the series case is red;
 *   * the hint reworded away from what the figure now means          → the sentence case is red;
 *   * a historical row (NULL `applied_discount_amount`) stops
 *     falling back to the legacy column on either surface            → the history case is red.
 *
 * THE BEFORE FIGURE IS RECOMPUTED FROM THE LEGACY FORMULA ON EVERY RUN rather than written down,
 * which is `RepointedSurfaceDeltaRecordTest`'s discipline: `orders.coupon_price` is still a live
 * column on the fixture row, so the delta is a measurement of this tree and not an archaeology of
 * a commit.
 *
 * THE PREMISE CASE IS LOAD-BEARING. If the fixture wrote the same number into both columns the
 * agreement would be vacuous and every later case would pass by accident, which is this
 * repository's most frequent way for a test to be green and prove nothing.
 */
final class CouponValueAppliedDivergenceRecordTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const ISOLATES = ["\u{2066}", "\u{2069}"];

    /** What `orders.coupon_price` holds on the fixture order: ONE line's share of the discount. */
    private const LINE_LEVEL_COMPONENT = 10.00;

    /** What the customer's order was really reduced by, per `order_coupon_details`. */
    private const MONEY_ACTUALLY_DEDUCTED = 22.00;

    /** The delta the re-point moved the tile by. Stated, not derived, so a change names itself. */
    private const RECORDED_DELTA = 12.00;

    /**
     * A row written before `applied_discount_amount` existed: the legacy column is all there is,
     * and both surfaces must keep answering it. The owner's second clause as a number.
     */
    private const HISTORICAL_LEGACY_AMOUNT = 15.00;

    /**
     * THE PERIOD ARM THE SCREEN REALLY REQUESTS ON FIRST LOAD, named rather than left to the
     * handler's default.
     *
     * `reports/order_report.blade.php` calls the endpoint from
     * `fetchData($('.chart-data[aria-pressed="true"]').val(), ...)`, and `<x-ss.report-filter>`
     * presses whichever period its `selected` prop names -- `'year'` by default, which this screen
     * takes. So `year` is the arm a merchant lands on, and the arm this record is measured in.
     *
     * AND NAMING IT IS LOAD-BEARING, which is worth recording because it cost a red run. With NO
     * `chart_data` and no `Date` the handler falls to its custom-range arm and windows
     * `date('Y-m-d', strtotime($request->Date))` on both edges -- a null `Date` gives
     * `strtotime('')`, i.e. `false`, i.e. **1970-01-01 to 1970-01-01** -- so every money figure
     * reads 0.00 and an agreement measured there would be an agreement between two empty windows
     * rather than between two definitions. No product caller reaches that arm (the screen always
     * sends `chart_data`), so this is stated as a measurement and not as a defect.
     */
    private const PERIOD_ARM = ['chart_data' => 'year'];

    protected function setUp(): void
    {
        parent::setUp();

        /* A rendered exception page is also an HTTP 500 and reads the same to a status assertion;
           with debug off the failure message a later reader gets is the useful one. */
        config(['app.debug' => false]);
    }

    /** @return array{0: \App\Models\User, 1: Store} */
    private function merchantWhoMayReadReports(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Reports');
        Cache::forget('admin_details');

        return [$merchant, $store];
    }

    /**
     * ONE ORDER CARRYING BOTH READINGS OF ITS OWN DISCOUNT.
     *
     * `currency_code` is the default primary (`OrderCurrencyStamp::DEFAULT_CODE`), so
     * `ReportCurrencyNarrowing::accepts()` admits it on its primary branch and the tile is not
     * narrowed away — a narrowed order would make the tile read 0.00 and the agreement would be
     * an agreement about the wrong cause.
     *
     * @param  float|null  $applied  NULL writes a row of the shape every order placed before
     *                               `2026_12_04_000100_add_applied_discount_amount_to_order_coupon_details`
     *                               carries, which is how the historical case is built.
     */
    private function orderWithACouponOn(
        Store $store,
        float $couponPrice = self::LINE_LEVEL_COMPONENT,
        ?float $applied = self::MONEY_ACTUALLY_DEDUCTED,
        float $legacy = 20.0,
    ): Order {
        $order = Order::create([
            'product_order_id' => 'CPN-'.strtoupper($this->uniqueFixtureRef()),
            /* `order_date`, not `created_at`: every series on this screen windows `order_date`. */
            'order_date' => now()->toDateTimeString(),
            'customer_id' => 0,
            'is_guest' => 0,
            'product_json' => json_encode([['id' => 1, 'qty' => 1, 'price' => 100.0]]),
            'product_id' => '1',
            'product_price' => 100.0,
            'coupon_price' => $couponPrice,
            'delivery_price' => 0,
            'tax_price' => 0,
            'final_price' => 78.0,
            'currency_code' => 'USD',
            'payment_type' => 'cod',
            'payment_status' => 'Paid',
            'delivered_status' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);

        /* Written the way the gateway writers write one: the RATE in both legacy columns, the money
           in the column `GAP-1401` added for it. */
        DB::table('order_coupon_details')->insert([
            'order_id' => $order->id,
            'product_order_id' => $order->product_order_id,
            'coupon_id' => 1,
            'coupon_name' => 'SPLIT',
            'coupon_code' => 'SPLIT',
            'coupon_discount_type' => 'percentage',
            'coupon_discount_number' => 20.0,
            'coupon_discount_amount' => $legacy,
            'applied_discount_amount' => $applied,
            'coupon_final_amount' => 0.0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $order;
    }

    /**
     * The value the merchant reads in the named tile, isolates stripped.
     *
     * THE HANDLER ANSWERS JSON, NOT A PAGE. `order_reports_chart()` renders
     * `reports.order_chart_data` -- which `@include`s `_sales_stats` -- into a STRING and returns it
     * as the `html` key of a JSON body, which the reports screen's script writes into the document.
     * So a `getContent()` search finds the markup JSON-escaped and a DOM search finds nothing at
     * all: the tile has to be read out of that key, which is also the exact bytes the merchant's
     * browser is handed.
     */
    private function tileValue(\Illuminate\Testing\TestResponse $response, string $label): ?string
    {
        $html = (string) $response->json('html');

        /* The label and the value are siblings inside one `.ss-stat`, so the window between the
           label text and the next `ss-stat__value` is what a reader's eye pairs up. */
        $pattern = '/'.preg_quote($label, '/').'.*?ss-stat__value"[^>]*>(.*?)<\/span>/s';

        if (preg_match($pattern, $html, $m) !== 1) {
            return null;
        }

        return trim(str_replace(self::ISOLATES, '', strip_tags($m[1])));
    }

    private function chart(\App\Models\User $merchant): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($merchant->fresh())
            ->get('/order-reports-chart?'.http_build_query(self::PERIOD_ARM));
    }

    /** The `Coupon value applied` tile as a number, read off the rendered markup. */
    private function couponTile(\App\Models\User $merchant): float
    {
        $response = $this->chart($merchant);
        $response->assertOk();

        $value = $this->tileValue($response, 'Coupon value applied');

        $this->assertNotNull($value, 'The `Coupon value applied` tile is not on the screen at all.');

        return (float) preg_replace('/[^0-9.\-]/', '', $value);
    }

    private function analyticsFigure(int $storeId): float
    {
        return (new CouponRedemption())->for(
            MetricScope::store($storeId),
            MetricWindow::allTime()
        )->total();
    }

    /**
     * THE FIGURE THE TILE USED TO PRINT, RECOMPUTED FROM THE LEGACY FORMULA RATHER THAN WRITTEN
     * DOWN -- `SUM(orders.coupon_price)` over the rows the arm sums, which is still a live column.
     */
    private function legacyBasis(int $storeId): float
    {
        return round((float) DB::table('orders')->where('store_id', $storeId)->sum('coupon_price'), 2);
    }

    // ------------------------------------------------------------------ the premise

    public function test_premise_the_fixture_separates_the_line_component_from_the_money_deducted(): void
    {
        [, $store] = $this->merchantWhoMayReadReports();
        $order = $this->orderWithACouponOn($store);

        $couponPrice = (float) DB::table('orders')->where('id', $order->id)->value('coupon_price');
        $applied = (float) DB::table('order_coupon_details')
            ->where('order_id', $order->id)->value('applied_discount_amount');

        $this->assertSame(self::LINE_LEVEL_COMPONENT, $couponPrice);
        $this->assertSame(self::MONEY_ACTUALLY_DEDUCTED, $applied);
        $this->assertNotSame(
            $couponPrice,
            $applied,
            'The agreement this file records would be vacuous if the fixture wrote one number twice.'
        );
    }

    // ------------------------------------------------------------------ surface 1: the tile

    public function test_the_reports_tile_reports_the_money_actually_deducted(): void
    {
        [$merchant, $store] = $this->merchantWhoMayReadReports();
        $this->orderWithACouponOn($store);

        $this->assertSame(
            self::MONEY_ACTUALLY_DEDUCTED,
            $this->couponTile($merchant),
            'The reports tile is expected to sum the authoritative applied discount, which is the '
            .'owner ruling lodged on `P04-P2-03`. If this is red because the tile was re-pointed '
            .'back at `orders.coupon_price`, that is a regression and not a record to update.'
        );
    }

    // ------------------------------------------------------------------ surface 2: /analytics

    public function test_the_analytics_figure_reports_the_money_actually_deducted(): void
    {
        [, $store] = $this->merchantWhoMayReadReports();
        $this->orderWithACouponOn($store);

        $this->assertSame(self::MONEY_ACTUALLY_DEDUCTED, $this->analyticsFigure($store->id));
    }

    // ------------------------------------------------------------- the record itself: AGREEMENT

    public function test_the_two_surfaces_agree_on_the_same_fixture(): void
    {
        [$merchant, $store] = $this->merchantWhoMayReadReports();
        $this->orderWithACouponOn($store);

        $tile = $this->couponTile($merchant);
        $figure = $this->analyticsFigure($store->id);

        $this->assertSame(
            0.00,
            round($figure - $tile, 2),
            'One order, one coupon, two screens — and they no longer give two answers. A non-zero '
            .'difference here means one of the two producers has been re-pointed off the '
            .'authoritative basis, which is the defect `P04-P2-03` closed.'
        );

        /* AND NOT BY BOTH READING ZERO, which is the way an agreement assertion passes for the
           wrong reason: two empty windows agree perfectly. */
        $this->assertSame(self::MONEY_ACTUALLY_DEDUCTED, $tile);
        $this->assertSame(self::MONEY_ACTUALLY_DEDUCTED, $figure);
    }

    // ---------------------------------------------------- the before/after the requirement asks for

    public function test_the_recorded_delta_between_the_old_and_new_basis(): void
    {
        [$merchant, $store] = $this->merchantWhoMayReadReports();
        $this->orderWithACouponOn($store);

        $this->assertSame(
            self::LINE_LEVEL_COMPONENT,
            $this->legacyBasis($store->id),
            'PREMISE: the legacy basis is still computable from live data, so the delta below is a '
            .'measurement of this tree rather than a figure copied out of a commit message.'
        );

        $this->assertSame(
            self::RECORDED_DELTA,
            round($this->couponTile($merchant) - $this->legacyBasis($store->id), 2),
            'The `P5-3` requirement is a before/after figure recorded for each re-pointed surface. '
            .'A delta of 0.00 here means the tile is back on `orders.coupon_price`.'
        );
    }

    // ------------------------------------- the chart beside the tile was not left on the old basis

    public function test_the_per_day_coupon_series_agrees_with_the_tile(): void
    {
        /*
         * THE DEFECT THIS EXISTS TO PREVENT IS THE ONE `order_reports_chart()`'s OWN DOCBLOCK
         * DESCRIBES HAVING FIXED ONCE: "Money in the tile that no bar accounted for, in a screen a
         * merchant reconciles against." The tile and the per-period series are fed from one
         * per-order figure, and the CSV export writes that series as a column, so re-pointing the
         * tile alone would put a different number in the download from the one on the screen.
         */
        [$merchant, $store] = $this->merchantWhoMayReadReports();
        $this->orderWithACouponOn($store);

        $response = $this->chart($merchant);
        $response->assertOk();

        $series = (array) $response->json('CouponTotal');

        $this->assertNotSame([], $series, 'The chart no longer returns a coupon series at all.');
        $this->assertSame(
            self::MONEY_ACTUALLY_DEDUCTED,
            round((float) array_sum(array_map('floatval', array_values($series))), 2),
            'The per-period coupon series does not add up to the tile above it.'
        );
    }

    // ------------------------------------------------- the owner's second clause: history preserved

    public function test_a_historical_row_still_answers_from_the_legacy_column_on_both_surfaces(): void
    {
        /*
         * *"Preserve legacy API compatibility and historical records."* Every row written before
         * `applied_discount_amount` existed has NULL in it, no backfill is authorised, and the
         * authoritative basis is a COALESCE precisely so those rows keep answering what they have
         * always answered. If either surface stopped falling back, a store's whole pre-`GAP-1401`
         * history would silently read 0.00 -- which is a bigger money error than the one this
         * change fixed.
         */
        [$merchant, $store] = $this->merchantWhoMayReadReports();
        $this->orderWithACouponOn(
            $store,
            couponPrice: 4.00,
            applied: null,
            legacy: self::HISTORICAL_LEGACY_AMOUNT,
        );

        $this->assertNull(
            DB::table('order_coupon_details')->where('order_id', Order::withoutGlobalScopes()
                ->where('store_id', $store->id)->value('id'))->value('applied_discount_amount'),
            'PREMISE: the historical row really has no applied figure.'
        );

        $this->assertSame(self::HISTORICAL_LEGACY_AMOUNT, $this->couponTile($merchant));
        $this->assertSame(self::HISTORICAL_LEGACY_AMOUNT, $this->analyticsFigure($store->id));
    }

    // ------------------------------------------------------------------ what the tile CLAIMS

    public function test_the_reports_tile_states_what_its_figure_now_means(): void
    {
        /*
         * THE SENTENCE HAD TO MOVE WITH THE FIGURE. The old hint said only "The amount discounted
         * by coupons, already deducted from order value" -- true of the applied total and false of
         * the line-level component it sat beside, which is what made the divergence a defect rather
         * than two figures with two names. Now that the figure IS the applied total the sentence
         * must say which basis it is on, because the same card carries figures accumulated straight
         * off `orders` and a merchant reconciling them needs to know this one is not.
         *
         * `already deducted from order value` is KEPT and is still true: the whole applied discount
         * is reflected in `final_price` (245.00 charged without the coupon, 223.00 with it, per
         * `AppliedCouponDiscount`'s measured arithmetic), which is what the gross tile beside it
         * means by "after coupons". `SalesSummaryLabelTruthTest` holds the card to agreeing with
         * itself on exactly that pair.
         */
        $hint = ReportFigureNote::couponValueApplied();

        $this->assertStringContainsString('as the server calculated it', $hint);
        $this->assertStringContainsString('already deducted from order value', $hint);

        [$merchant, $store] = $this->merchantWhoMayReadReports();
        $this->orderWithACouponOn($store);

        /* And the sentence really reaches the screen, so this is a claim about the product rather
           than about a method nothing calls. */
        $this->chart($merchant)
            ->assertOk()
            ->assertSee('as the server calculated it', false);
    }
}
