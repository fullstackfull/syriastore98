<?php

namespace Tests\Feature\Analytics;

use App\Models\Store;
use App\Support\Metrics\CollectedCustomerPayments;
use App\Support\Metrics\FinanceLedgerFigures;
use App\Support\Metrics\MetricScope;
use App\Support\Metrics\MetricWindow;
use App\Support\Reports\DimensionPeriodRevenue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * P05-05 — THE BEFORE/AFTER FIGURE RECORD THE REQUIREMENT ASKS FOR, AS AN EXECUTABLE MEASUREMENT.
 * =================================================================================================
 *
 * The owner's wording for slice P5-3, quoted in `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`: "Point
 * the existing report surfaces at the P5-2 metric layer, one surface at a time, **with a
 * before/after figure recorded for each**. This changes numbers merchants currently see — every
 * surface needs its delta stated, not just its code changed." The row's gap, re-measured
 * 2026-11-24, is precisely that record: "The before/after figure record per surface, which the
 * requirement asks for explicitly and which no surface has."
 *
 * WHY THIS IS A TEST AND NOT A PARAGRAPH. A delta written in prose is a figure duplicated with
 * nothing checking it, which is the failure mode CLAUDE.md §4 names in terms -- "a duplicated
 * figure is only safe if something checks it" -- and which this repository has now hit on the
 * model-caching census, the per-phase requirement counts and eleven stale docblocks. Worse, a
 * prose delta cannot fail: a surface silently re-pointed BACK to an unfiltered sum would leave
 * every written number intact. Here the BEFORE is recomputed from the legacy formula on every run
 * and the AFTER is read off the live surface, so the record either holds or the build says so.
 *
 * WHERE THE "BEFORE" COMES FROM, AND IT IS NOT THE GIT LOG. Each legacy formula below is still
 * LIVE in this tree, in the same file, computing the tile printed next to the re-pointed one -- so
 * the comparison is a measurement of the current product and not an archaeology of a commit. That
 * is also what makes the delta meaningful to a merchant: on `reports/_sales_stats` the old figure
 * and the new figure are rendered on the SAME CARD, a few pixels apart, and a merchant who adds
 * them up or expects them to agree is reading the screen the way the delta says not to.
 *
 * THE FIXTURE IS THE SAME ONE FOR EVERY SURFACE and is deliberately the shape that separates the
 * two definitions: money DEMANDED and money COLLECTED differ exactly when an order is unpaid,
 * cancelled, or paid in a period other than the one it was placed in. A fixture of paid orders
 * only would record a delta of zero for every surface and prove nothing in either direction.
 *
 * NO INCLUSION RULE IS DECIDED HERE. The recorded deltas are a consequence of definitions the
 * owner already approved (D1 Option A, D2's four labels); nothing in this file adds a
 * `payment_status` predicate to a surface that has none, which remains `D1`/`D2`'s to settle for
 * the 53 inventoried surfaces that still lack one.
 *
 * THE TENANT IS NEVER STORE 1, for the reason `SalesReportCollectionFigureTest` gives: store 1 is
 * the id `getCurrentStore()` falls back to for a storeless operator, so a figure that silently
 * read it would pass against a fixture built on store 1.
 */
final class RepointedSurfaceDeltaRecordTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const ISOLATES = ["\u{2066}", "\u{2069}"];

    /** Inside the window every assertion below asks for. */
    private const IN_WINDOW = '2026-06-15 10:00:00';

    /** Outside it, and that is the whole point of the period-filter surface. */
    private const BEFORE_WINDOW = '2025-02-02 10:00:00';

    private function plain(?string $value): string
    {
        return str_replace(self::ISOLATES, '', (string) $value);
    }

    private function window(): MetricWindow
    {
        return MetricWindow::between(
            Carbon::parse('2026-06-01 00:00:00')->toImmutable(),
            Carbon::parse('2026-06-30 23:59:59')->toImmutable(),
        );
    }

    /**
     * A tenant that is not store 1, behind a decoy whose figures differ from every number here --
     * so a surface that read the wrong store would produce a wrong number rather than an empty one.
     */
    private function tenantBehindADecoy(): Store
    {
        [, $decoy] = $this->makeTenant();
        $this->order($decoy, self::IN_WINDOW, 777.77, 0.0, 0.0, ['payment_status' => 'paid', 'paid_amount' => '777.77', 'paid_at' => self::IN_WINDOW, 'currency_code' => 'USD']);

        [, $store] = $this->makeTenant();
        $this->assertGreaterThan(1, $store->id, 'premise: the tenant under test is not store 1');

        return $store;
    }

    /**
     * One order, with its ledger row set to whatever the case needs.
     *
     * The ledger row is written by `OrderObserver::created()`, so this UPDATES it rather than
     * inserting one -- and asserts the update landed, because a fixture whose ledger write silently
     * matched nothing would measure the absence of a row instead of its contents.
     */
    private function order(
        Store $store,
        string $orderDate,
        float $finalPrice,
        float $deliveryPrice,
        float $taxPrice,
        array $ledger = [],
        string $productJson = '[]',
    ): int {
        $order = $this->makeOrder($store, [
            'order_date' => $orderDate,
            'final_price' => $finalPrice,
            'delivery_price' => $deliveryPrice,
            'tax_price' => $taxPrice,
            'product_json' => $productJson,
        ]);

        if ($ledger !== []) {
            $updated = DB::table('store_order_financials')
                ->where('order_id', $order->id)
                ->where('store_id', $store->id)
                ->update($ledger + ['updated_at' => now()]);

            $this->assertSame(1, $updated, 'OrderObserver::created() wrote no ledger row, so this fixture measures nothing');
        }

        return $order->id;
    }

    /**
     * THE FIXTURE, and every number in this file is derived from it:
     *
     *   paid       final 100.00  delivery 10.00  tax  5.00   ledger paid 100.00 inside the window
     *   unpaid     final 200.00  delivery 20.00  tax 10.00   ledger pending
     *   cancelled  final 300.00  delivery  0.00  tax  0.00   ledger cancelled, nothing captured
     *   earlier    final 400.00  delivery  0.00  tax  0.00   paid, but placed and paid in 2025
     *
     * So inside the window: order value including shipping and tax = 600.00, order value excluding
     * them = 555.00, money actually collected = 100.00.
     */
    private function fixture(Store $store): void
    {
        $this->order($store, self::IN_WINDOW, 100.0, 10.0, 5.0, [
            'payment_status' => 'paid', 'paid_amount' => '100.00', 'paid_at' => self::IN_WINDOW,
            'currency_code' => 'USD', 'product_cost' => '40.00', 'gross_profit' => '60.00',
        ]);

        $this->order($store, self::IN_WINDOW, 200.0, 20.0, 10.0, [
            'payment_status' => 'pending', 'paid_amount' => '0.00', 'currency_code' => 'USD',
        ]);

        $this->order($store, self::IN_WINDOW, 300.0, 0.0, 0.0, [
            'payment_status' => 'cancelled', 'paid_amount' => '0.00', 'currency_code' => 'USD',
        ]);

        $this->order($store, self::BEFORE_WINDOW, 400.0, 0.0, 0.0, [
            'payment_status' => 'paid', 'paid_amount' => '400.00', 'paid_at' => self::BEFORE_WINDOW,
            'currency_code' => 'USD',
        ]);
    }

    /**
     * THE LEGACY FORMULA, REPRODUCED FROM THE COPY THAT IS STILL LIVE IN THIS TREE.
     *
     * `ReportController::order_reports_chart()` and `::order_reports_chart_data()` accumulate the
     * demand tiles of `reports/_sales_stats` as, verbatim:
     *
     *     $TotalgrossSale  += (float) $order->final_price;
     *     $TotalNetSale    += (float) ($order->final_price - $order->delivery_price - $order->tax_price);
     *
     * -- over every order the window selected, whatever its payment state. Thirty-two such
     * accumulations survive in those two handlers (measured 2026-11-30 with comments stripped by
     * PHP's own tokenizer; a raw grep reads 33, the extra one being a comment ABOUT this formula in
     * `order_category_reports`, which is CLAUDE.md §3's census-reads-comments trap).
     *
     * @return array{gross: float, net: float}
     */
    private function legacyDemand(Store $store, MetricWindow $window): array
    {
        $orders = DB::table('orders')
            ->where('store_id', $store->id)
            ->whereBetween('order_date', [$window->from(), $window->to()])
            ->get();

        $gross = 0.0;
        $net = 0.0;

        foreach ($orders as $order) {
            $gross += (float) $order->final_price;
            $net += (float) ($order->final_price - $order->delivery_price - $order->tax_price);
        }

        return ['gross' => round($gross, 2), 'net' => round($net, 2)];
    }

    /**
     * PREMISE. The fixture really does separate demand from collection -- if it did not, every
     * delta below would be zero and every assertion would pass against a surface that changed
     * nothing.
     */
    public function test_premise_the_fixture_separates_money_demanded_from_money_collected(): void
    {
        $store = $this->tenantBehindADecoy();
        $this->fixture($store);

        $demand = $this->legacyDemand($store, $this->window());

        $this->assertSame(600.0, $demand['gross'], 'premise: order value including shipping and tax');
        $this->assertSame(555.0, $demand['net'], 'premise: order value excluding shipping and tax');

        $collected = (new CollectedCustomerPayments())
            ->for(MetricScope::store($store->id), $this->window())
            ->totalIn('USD');

        $this->assertSame(100.0, round($collected, 2), 'premise: money actually collected in the window');
        $this->assertNotSame($demand['gross'], round($collected, 2), 'premise: the two definitions must disagree');
    }

    /**
     * SURFACE 1 — `Payments received` on the sales report (ANA-005), the tile the slice added to
     * `reports/_sales_stats` beside the six demand tiles that were already there.
     *
     * RECORDED DELTA, on the fixture above and over the same window the demand tiles answer:
     *
     *     before (Order value, including shipping and tax)   600.00 USD
     *     before (Order value)                               555.00 USD
     *     after  (Payments received)                         100.00 USD
     *     delta                                            -500.00 / -455.00 USD
     *
     * The direction is always downward and never upward: `CollectedCustomerPayments` reads the
     * entitlement ledger for captured money, which is a subset of the orders the demand tiles sum.
     * A delta of zero would mean every order in the window had been paid in full within it.
     */
    public function test_surface_1_payments_received_on_the_sales_report(): void
    {
        $store = $this->tenantBehindADecoy();
        $this->fixture($store);

        $window = $this->window();
        $before = $this->legacyDemand($store, $window);

        $after = FinanceLedgerFigures::forStore($store->id, 'USD', $window, 'June 2026')['payments'];

        $collected = (new CollectedCustomerPayments())
            ->for(MetricScope::store($store->id), $window)
            ->totalIn('USD');

        $this->assertSame(600.0, $before['gross']);
        $this->assertSame(555.0, $before['net']);
        $this->assertSame(100.0, round($collected, 2));

        // The recorded delta, asserted as arithmetic rather than written down.
        $this->assertSame(-500.0, round($collected - $before['gross'], 2));
        $this->assertSame(-455.0, round($collected - $before['net'], 2));

        // And the figure a merchant actually reads carries that number, not the demand total.
        $rendered = $this->plain($after->value());
        $this->assertStringContainsString('100.00', $rendered);
        $this->assertStringNotContainsString('600.00', $rendered);
        $this->assertStringNotContainsString('555.00', $rendered);

        // The tile is qualified, not bare: a changed number with no disclosure beside it is the
        // half of this slice P05-04 owns.
        $this->assertNotSame('', trim($after->hint()), 'the re-pointed figure must still say what it counts');
    }

    /**
     * SURFACE 2 — the same figure over a window the LEDGER CANNOT VOUCH FOR, which is D1 Option A's
     * second half and the case where the delta is not a number at all.
     *
     * RECORDED DELTA, on the fixture above with the 2025 order's ledger row removed so the record
     * genuinely begins in June 2026:
     *
     *     before (Order value, a January 2025 window)   400.00 USD   -- a figure, off `orders`
     *     after  (Payments received)                    a refusal naming the date it can answer from
     *
     * "A merchant asking for last year gets a refusal with a reason instead of a figure" -- so the
     * delta is the replacement of a number by a stated absence. A `0.00` here would be a claim about
     * the business; the refusal is a claim about the record.
     *
     * AND THE OTHER DIRECTION IS MEASURED, because it is the one that surprised this test's first
     * draft: with a COMPLETE ledger, `FinanceLedgerFigures` answers that same January 2025 window
     * with `0.00 USD` and is RIGHT to -- every order has a row, so the record can speak for the
     * period and the honest answer is that nothing was collected. The refusal is a property of
     * BOUNDED coverage, not of an empty window, and a test that drove only the complete-ledger case
     * would have recorded the opposite rule.
     */
    public function test_surface_2_a_window_the_ledger_cannot_answer_loses_its_figure_rather_than_reading_zero(): void
    {
        $store = $this->tenantBehindADecoy();
        $this->fixture($store);

        $january2025 = MetricWindow::between(
            Carbon::parse('2025-01-01 00:00:00')->toImmutable(),
            Carbon::parse('2025-01-31 23:59:59')->toImmutable(),
        );

        $february2025 = MetricWindow::between(
            Carbon::parse('2025-02-01 00:00:00')->toImmutable(),
            Carbon::parse('2025-02-28 23:59:59')->toImmutable(),
        );

        $this->assertSame(400.0, $this->legacyDemand($store, $february2025)['gross'],
            'premise: the demand formula answers a 2025 window with a number');

        // THE COMPLETE-LEDGER DIRECTION FIRST, so the refusal below is shown to come from the
        // coverage bound and not merely from an empty window.
        $complete = FinanceLedgerFigures::forStore($store->id, 'USD', $january2025, 'January 2025')['payments'];
        $this->assertStringContainsString('0.00', $this->plain($complete->value()),
            'premise: a COMPLETE ledger can speak for an empty window, and zero is the honest answer');

        // Now bound the coverage: the 2025 order loses its ledger row, so the record begins in 2026.
        $preLedger = DB::table('orders')
            ->where('store_id', $store->id)
            ->where('order_date', self::BEFORE_WINDOW)
            ->value('id');

        $this->assertNotNull($preLedger, 'premise: the 2025 order exists');
        $this->assertSame(1, DB::table('store_order_financials')->where('order_id', $preLedger)->delete(),
            'premise: the ledger row was there to remove');

        $after = FinanceLedgerFigures::forStore($store->id, 'USD', $january2025, 'January 2025')['payments'];

        $this->assertNull($after->value(),
            'a window the ledger cannot vouch for must not be answered with a figure');
        $this->assertNotSame('', trim($after->hint()), 'and it must say why');
        $this->assertStringNotContainsString('0.00', $this->plain((string) $after->hint()),
            'a zero is a statement about the business, not about the record');
    }

    /**
     * SURFACE 3 — Top Category and Top Brand (ANA-TOP) and the per-product report (P5-R7-A): the
     * re-point that stopped ADDING CURRENCIES TOGETHER.
     *
     * The accumulator those eight period branches held was `+= (float) ($product['final_price'])`
     * with no reference to `orders.currency_code`, so a store that had taken 25 EUR and 90 USD was
     * shown `115.00` behind one symbol -- which `DimensionPeriodRevenue`'s own docblock calls "not
     * a quantity of anything".
     *
     * RECORDED DELTA, on a two-currency fixture:
     *
     *     before   115.00 behind the store's single configured symbol
     *     after     90.00 in USD, with 25.00 EUR listed separately and never added
     *     delta    -25.00 on the printed total, plus one amount that was previously invisible
     *
     * So the delta is DOWNWARD on the figure and UPWARD on what the merchant is told, which is the
     * shape of this whole slice. `CategoryBrandReportCurrencyTest` already drives the real routes
     * for the AFTER half through all five period branches; what is added here is the BEFORE
     * figure, computed rather than remembered, so the record states the number a merchant used to
     * read.
     */
    public function test_surface_3_category_revenue_no_longer_adds_two_currencies_into_one_number(): void
    {
        $store = $this->tenantBehindADecoy();

        DB::table('settings')->insert([
            'store_id' => $store->id, 'name' => 'defult_currancy', 'value' => 'USD',
            'created_by' => $store->created_by, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $categoryId = \App\Models\Category::create([
            'name' => 'Lamps-' . $store->id,
            'slug' => 'lamps-' . $store->id,
            'parent_id' => 0, 'trending' => 0, 'status' => 1, 'store_id' => $store->id,
        ])->id;

        /* `forceCreate` and every NOT NULL column named, for the reason
           `CategoryBrandReportCurrencyTest` records: `products` requires `track_stock`, and
           `products` has no `sub_category_id` at all. */
        $product = \App\Models\Product::forceCreate([
            'name' => 'Desk lamp ' . $store->id,
            'slug' => 'desk-lamp-' . $store->id,
            'category_id' => $categoryId,
            'product_stock' => 100, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 10, 'sale_price' => 10, 'stock_status' => 'in_stock',
            'status' => 1, 'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        $line = static fn (float $price): string => (string) json_encode([[
            'product_id' => $product->id, 'name' => $product->name, 'qty' => 1,
            'price' => $price, 'final_price' => $price,
        ]]);

        $usd = $this->order($store, self::IN_WINDOW, 90.0, 0.0, 0.0, [], $line(90.0));
        $eur = $this->order($store, self::IN_WINDOW, 25.0, 0.0, 0.0, [], $line(25.0));

        DB::table('orders')->where('id', $usd)->update(['currency_code' => 'USD']);
        DB::table('orders')->where('id', $eur)->update(['currency_code' => 'EUR']);

        $orders = DB::table('orders')->where('store_id', $store->id)->get()->all();

        /*
         * THE LEGACY FORMULA, reproduced from `DimensionPeriodRevenue`'s own record of the eight
         * branches it replaced: every line's stated price into one total, currency ignored.
         */
        $legacy = 0.0;

        foreach ($orders as $order) {
            foreach ((array) json_decode((string) $order->product_json, true) as $row) {
                $legacy += (float) ($row['final_price'] ?? 0);
            }
        }

        $this->assertSame(115.0, round($legacy, 2),
            'premise: the legacy accumulator produces one number out of two currencies');

        $after = DimensionPeriodRevenue::forOrders(
            $store->id,
            DimensionPeriodRevenue::CATEGORY,
            $orders,
            1,
            static fn ($order): int => 0,
        );

        $this->assertSame('USD', $after->primaryCurrency(), 'premise: the store currency resolved');
        $this->assertSame(90.0, $after->total($categoryId),
            'the configured currency is totalled on its own');
        $this->assertSame(['EUR' => 25.0], $after->others($categoryId),
            'and the second currency is listed rather than added');
        $this->assertNotSame(115.0, $after->total($categoryId),
            'the recorded delta: the merchant no longer reads 115.00');
        $this->assertNotSame('', trim($after->caveat($categoryId)),
            'and the figure says that the two are not to be added');
    }
}
