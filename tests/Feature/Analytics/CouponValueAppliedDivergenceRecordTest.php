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
 * P05-10 (5) / P4-F120 — TWO SURFACES ANSWER "HOW MUCH DID COUPONS TAKE OFF" AND THEY DISAGREE.
 * =================================================================================================
 *
 * THIS FILE CHANGES NO FIGURE AND NO SENTENCE. It records a divergence that is live in the product
 * today, as a measurement, because the correction belongs to the owner and is lodged on
 * `P04-P2-03`: the reports screen's tile is not merely computed from a different column, it carries
 * a HINT asserting the reading that `P4-F120` disputes. Changing the number would change what a
 * merchant's reports screen says about money; changing the sentence would settle `P4-F120`'s
 * reading by editing a string. Neither is engineering's to do, so what engineering can do — and
 * what this file is — is make the disagreement impossible to lose.
 *
 * WHAT THE TWO SURFACES ARE:
 *
 *   1. `reports/_sales_stats`'s `Coupon value applied` tile, rendered by
 *      `ReportController::order_reports_chart()` (and by its four sibling period arms), whose
 *      `$TotalCouponAmount` is a running sum of `orders.coupon_price`.
 *   2. `/analytics`'s `Coupon discounts given`, which is `App\Support\Metrics\CouponRedemption` and
 *      sums `COALESCE(order_coupon_details.applied_discount_amount,
 *      order_coupon_details.coupon_discount_amount)` — the owner's 2026-12-13 ruling that the
 *      authoritative financial meaning of an applied discount is the MONEY DEDUCTED.
 *
 * WHY THEY DISAGREE, AND IT IS NOT A ROUNDING DIFFERENCE. `P4-F120` measured `orders.coupon_price`
 * to be a LINE-LEVEL COMPONENT rather than the applied total, so on an order whose discount spans
 * more than one line the tile reports a fraction of the money the customer actually saved. The
 * fixture below is that order: one order, one redemption, `coupon_price` 10.00 against an applied
 * discount of 22.00 — and the tile reads 10.00 where the analytics screen reads 22.00.
 *
 * WHY A TEST AND NOT A PARAGRAPH, which is `RepointedSurfaceDeltaRecordTest`'s argument and applies
 * here with one addition. A prose delta is a duplicated figure with nothing checking it
 * (CLAUDE.md §4). The addition is that this divergence is expected to be RESOLVED: when the owner
 * rules — either by re-pointing the tile or by correcting its sentence — this file goes RED and
 * names what must be updated, which a paragraph would not. So the ratchet is deliberately keyed on
 * BEHAVIOUR (the rendered tile value, and the hint sentence as the merchant reads it) and not on a
 * line number or a source fragment: a re-point and a re-wording each redden it, and an insertion
 * above either does not.
 *
 * THE PREMISE CASE IS LOAD-BEARING. If the fixture wrote the same number into both columns the
 * divergence would be vacuous and every later case would pass by accident, which is this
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

    /** The recorded divergence. Stated, not derived, so a change to either side names itself. */
    private const DIVERGENCE = 12.00;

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
     * reads 0.00 and a divergence measured there would be measured against an empty window rather
     * than against the two definitions. No product caller reaches that arm (the screen always sends
     * `chart_data`), so this is stated as a measurement and not as a defect.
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
     * narrowed away — a narrowed order would make the tile read 0.00 and the divergence would be
     * measured against the wrong cause.
     */
    private function orderWithACouponOn(Store $store): Order
    {
        $order = Order::create([
            'product_order_id' => 'CPN-'.strtoupper($this->uniqueFixtureRef()),
            /* `order_date`, not `created_at`: every series on this screen windows `order_date`. */
            'order_date' => now()->toDateTimeString(),
            'customer_id' => 0,
            'is_guest' => 0,
            'product_json' => json_encode([['id' => 1, 'qty' => 1, 'price' => 100.0]]),
            'product_id' => '1',
            'product_price' => 100.0,
            'coupon_price' => self::LINE_LEVEL_COMPONENT,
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
            'coupon_discount_amount' => 20.0,
            'applied_discount_amount' => self::MONEY_ACTUALLY_DEDUCTED,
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

    private function analyticsFigure(int $storeId): float
    {
        return (new CouponRedemption())->for(
            MetricScope::store($storeId),
            MetricWindow::allTime()
        )->total();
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
            'The divergence this file records would be vacuous if the fixture wrote one number twice.'
        );
    }

    // ------------------------------------------------------------------ surface 1: the tile

    public function test_the_reports_tile_reports_the_line_level_component(): void
    {
        [$merchant, $store] = $this->merchantWhoMayReadReports();
        $this->orderWithACouponOn($store);

        $response = $this->actingAs($merchant->fresh())
            ->get('/order-reports-chart?'.http_build_query(self::PERIOD_ARM));
        $response->assertOk();

        $value = $this->tileValue($response, 'Coupon value applied');

        $this->assertNotNull($value, 'The `Coupon value applied` tile is not on the screen at all.');
        $this->assertSame(
            self::LINE_LEVEL_COMPONENT,
            (float) preg_replace('/[^0-9.\-]/', '', $value),
            'The reports tile is expected to still sum `orders.coupon_price`. If this is red because '
            .'the tile was re-pointed at the authoritative figure, that is the owner ruling lodged '
            .'on `P04-P2-03` arriving: update this record rather than this assertion.'
        );
    }

    // ------------------------------------------------------------------ surface 2: /analytics

    public function test_the_analytics_figure_reports_the_money_actually_deducted(): void
    {
        [, $store] = $this->merchantWhoMayReadReports();
        $this->orderWithACouponOn($store);

        $this->assertSame(self::MONEY_ACTUALLY_DEDUCTED, $this->analyticsFigure($store->id));
    }

    // ------------------------------------------------------------------ the record itself

    public function test_the_divergence_between_the_two_surfaces_is_the_recorded_amount(): void
    {
        [$merchant, $store] = $this->merchantWhoMayReadReports();
        $this->orderWithACouponOn($store);

        $tile = (float) preg_replace(
            '/[^0-9.\-]/',
            '',
            (string) $this->tileValue(
                $this->actingAs($merchant->fresh())
                    ->get('/order-reports-chart?'.http_build_query(self::PERIOD_ARM)),
                'Coupon value applied'
            )
        );

        $this->assertSame(
            self::DIVERGENCE,
            round($this->analyticsFigure($store->id) - $tile, 2),
            'One order, one coupon, two screens, two answers — this is the number a merchant who '
            .'compares the reports screen with the analytics screen is left to explain.'
        );
    }

    // ------------------------------------------------------------------ what the tile CLAIMS

    public function test_the_reports_tile_still_claims_to_be_the_applied_total(): void
    {
        /*
         * THIS IS WHY THE DIVERGENCE IS A DEFECT AND NOT TWO DIFFERENT FIGURES WITH TWO NAMES. A
         * tile reading a line-level component under a label a reader takes to mean the applied
         * total would be ambiguous; one that SAYS "already deducted from order value" states the
         * reading `P4-F120` disputes, in the product's own voice, beside the smaller number.
         */
        $hint = ReportFigureNote::couponValueApplied();

        $this->assertStringContainsString('already deducted from order value', $hint);

        [$merchant, $store] = $this->merchantWhoMayReadReports();
        $this->orderWithACouponOn($store);

        /* And the sentence really reaches the screen, so this is a claim about the product rather
           than about a method nothing calls. */
        $this->actingAs($merchant->fresh())
            ->get('/order-reports-chart?'.http_build_query(self::PERIOD_ARM))
            ->assertOk()
            ->assertSee('already deducted from order value', false);
    }
}
