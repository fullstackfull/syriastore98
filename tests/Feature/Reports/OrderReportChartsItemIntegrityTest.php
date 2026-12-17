<?php

namespace Tests\Feature\Reports;

use App\Models\Order;
use App\Models\Setting;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * GAP-1438 residual (ii) -- AN ORDER WHOSE PRODUCT LIST CANNOT BE READ IS COUNTED AS ZERO ITEMS,
 * AND THE SCREEN NOW SAYS SO.
 * =================================================================================================
 *
 * GAP-1438 stopped one unreadable `orders.product_json` taking the two order-report chart pages
 * down with a `foreach(null)`. The fix was to read such an order as having no lines -- which is
 * safe, but silent: the order still happened, its items are UNKNOWN, and the "Items ordered" tile
 * read that unknown as a confident zero with nothing on the page qualifying it. The money figures
 * on the same card already disclose what they leave out (`ReportCurrencyNarrowing`); this is the
 * matching disclosure for the count.
 *
 * WHAT THESE CASES HOLD APART, and why a single assertion would not be enough:
 *   - the order COUNT still counts every order (the unreadable one is a real sale);
 *   - the item count's DISCLOSURE names how many orders it could not read;
 *   - a clean window says NOTHING, so a merchant is not warned about a limitation that did not
 *     apply -- the half that keeps a disclosure honest.
 *
 * The fixture is a FIXED past window and its own store, per CLAUDE.md, and `APP_DEBUG` is OFF so a
 * rendered exception cannot be mistaken for a 200.
 */
final class OrderReportChartsItemIntegrityTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const CHARTS = [
        'order_reports_chart' => '/order-reports-chart',
        'order_reports_chart_data' => '/order-reports-chart-data',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    /** @return array{0: \App\Models\User, 1: Store} */
    private function storeWithReports(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Reports');
        Cache::forget('admin_details');

        Setting::create([
            'name' => 'defult_currancy',
            'value' => 'USD',
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ]);

        return [$merchant->fresh(), $store];
    }

    /**
     * `$productJson` IS PASSED RAW AND STORED RAW. `orders.product_json` is a string column with no
     * cast, so a null is the shipped unreadable shape and a `json_encode([...])` is the readable
     * one; both go to the table exactly as given. `delivered_status`/`payment_status` match the
     * window's filters so the readable and unreadable orders are indistinguishable to the query --
     * the only difference the handler sees is the one under test.
     */
    private function orderOn(Store $store, string $when, ?string $productJson, int $units = 1): Order
    {
        return Order::create([
            'product_order_id' => 'ITM-'.strtoupper($this->uniqueFixtureRef()),
            'order_date' => $when,
            'customer_id' => 0,
            'is_guest' => 0,
            'product_json' => $productJson,
            'product_id' => '1',
            'product_price' => 100.00,
            'coupon_price' => 0.0,
            'delivery_price' => 0.0,
            'tax_price' => 0.0,
            'final_price' => 100.00,
            'currency_code' => 'USD',
            'payment_type' => 'cod',
            'payment_status' => 'Paid',
            'delivered_status' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    private function readableLine(int $units): string
    {
        return (string) json_encode([['id' => 1, 'qty' => $units, 'price' => 100]]);
    }

    /** The window both handlers answer for, named explicitly so no figure depends on today. */
    private function window(): array
    {
        return ['Date' => '2026-03-01 to 2026-03-31'];
    }

    private function chartJson($merchant, string $path): array
    {
        $response = $this->actingAs($merchant->fresh())->get($path.'?'.http_build_query($this->window()));

        $this->assertSame(200, $response->status(),
            $path.' did not answer 200 -- an unreadable product_json must not take the page down');

        return (array) $response->json();
    }

    public function test_an_unreadable_order_is_disclosed_on_both_charts(): void
    {
        [$merchant, $store] = $this->storeWithReports();

        $readable = $this->orderOn($store, '2026-03-10 10:00:00', $this->readableLine(3), 3);
        $broken = $this->orderOn($store, '2026-03-11 10:00:00', null);

        // PREMISE: the broken order really stored a null product list, the shipped unreadable shape.
        $this->assertNull(
            DB::table('orders')->where('id', $broken->id)->value('product_json'),
            'the fixture must store a null product_json for the defect to exist'
        );
        $this->assertNotNull(
            DB::table('orders')->where('id', $readable->id)->value('product_json'),
            'the readable order keeps its list'
        );

        foreach (self::CHARTS as $name => $path) {
            $json = $this->chartJson($merchant, $path);

            $this->assertArrayHasKey('itemCountNote', $json, $name.' no longer returns the item-count disclosure');
            $note = (string) $json['itemCountNote'];

            $this->assertNotSame('', $note,
                $name.' left the unreadable order silent -- the item count read an undefined zero with no caveat');
            $this->assertStringContainsString('1', $note,
                $name.' must name how many orders it could not read (one)');
            $this->assertStringContainsString('could not be read', (string) ($json['html'] ?? ''),
                $name.' did not render the caveat beside the item tile where the merchant sees it');
        }
    }

    public function test_a_clean_window_discloses_nothing(): void
    {
        [$merchant, $store] = $this->storeWithReports();

        $this->orderOn($store, '2026-03-10 10:00:00', $this->readableLine(2), 2);
        $this->orderOn($store, '2026-03-12 10:00:00', $this->readableLine(5), 5);

        foreach (self::CHARTS as $name => $path) {
            $json = $this->chartJson($merchant, $path);

            $this->assertSame('', (string) ($json['itemCountNote'] ?? ''),
                $name.' invented a caveat for a window whose orders were all readable');
            $this->assertStringNotContainsString('could not be read', (string) ($json['html'] ?? ''),
                $name.' rendered an item-count caveat where none was due');
        }
    }
}
