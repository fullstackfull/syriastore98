<?php

namespace Tests\Feature\Analytics;

use App\Support\Analytics\AnalyticsExportRows;
use App\Support\Metrics\MerchantAnalyticsFigures;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Shetabit\Visitor\Models\Visit;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ANA-004` (f) — THE CROSS-TAB. DEVICE *BY* REFERRING PAGE, AND WHY IT IS NOT CONVERSION BY EITHER.
 * =================================================================================================
 *
 * THE REQUIREMENT. `ANA-004` is "conversion, device and channel analysis", and its traceability
 * row's (f) states precisely what keeps it partial: *"the three named analyses each exist as a
 * store-wide figure and none exists as a CROSS-TAB"*. A merchant could read a device list and a
 * referring-page list and could not read one against the other — which visitors from Google are
 * on a handset, whether the traffic from one referrer is a different mix from another's.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT COULD NOT BE BUILT, MEASURED RATHER THAN INHERITED
 * -------------------------------------------------------------------------------------------------
 *
 * The brief for this slice asked for conversion BY device and BY channel. That is not buildable
 * on this schema and the first test below is the measurement, not an opinion: no column anywhere
 * joins a page view to an order. `shetabit_visits` carries `visitable_*` and `visitor_*` morphs
 * and no order reference; `orders` carries `order_source` — the sales CHANNEL, three values, not
 * the identity of a visit — and no device, referrer, visit id or session id. `GAP-227`(c) records
 * the same measurement and `D-N33` is the owner decision that would change it; the register
 * explicitly refuses to infer attribution by time or address proximity because that *"would be a
 * guess presented as a measurement"*.
 *
 * So conversion cannot be a cross-tab's measure, and the cross-tab that CAN be built is of the two
 * dimensions that live on the same row: device and referring page. It is a real joint
 * distribution over page views, it needs no schema change, and it does not touch `D-N32` (what
 * conversion counts), which this slice is forbidden to answer.
 *
 * THE HINT HAS TO SAY SO. Three tables of counts on one screen invite a division; the
 * `sources()` breakdown already states that its orders cannot be divided by the page-view
 * breakdowns beside it, and this one states the same thing about itself, because a reader who
 * sees "Devices by referring page" will look for a rate.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE SHAPE IS ONE ROW PER PAIR
 * -------------------------------------------------------------------------------------------------
 *
 * A grid with a column per referring host is unbounded in width — a visitor authors the host —
 * and would be unreadable at the first long tail. One row per observed pair IS the joint
 * distribution, it is bounded by the same cap the referrer list already uses, and it renders in
 * the table shape the screen already has. Each row therefore carries `device`, `channel` and
 * `count`, plus a composite `label` so `FigureCsv::breakdownRows()` writes it to the file with no
 * second definition of what a pair is called.
 */
final class DeviceByChannelCrossTabTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * FREEZE THE CLOCK TO THE FIXTURE'S OWN `now()`. The figure helper injects `$this->now()`,
         * but `/analytics` resolves its window from `CarbonImmutable::now()`, so the visit seeded
         * two days before a FIXED 2026-11-20 drifts out of "last 30 days" as the real wall clock
         * advances -- the ANA-005 date-rot hazard CLAUDE.md §3 records, which reads as a missing
         * cross-tab row on a correct product. Pinning the global clock makes both paths share one
         * "now".
         */
        $this->travelTo($this->now());
    }

    protected function tearDown(): void
    {
        $this->travelBack();

        parent::tearDown();
    }

    private function now(): CarbonImmutable
    {
        return CarbonImmutable::parse('2026-11-20 09:00:00');
    }

    private function visit(int $storeId, ?string $device, ?string $referer, int $daysAgo = 2): void
    {
        $visit = new Visit();
        $visit->timestamps = false;
        $visit->store_id = $storeId;
        $visit->device = $device;
        $visit->referer = $referer;
        $visit->created_at = $this->now()->subDays($daysAgo);
        $visit->updated_at = $this->now()->subDays($daysAgo);
        $visit->save();
    }

    /** @return array<string, mixed> */
    private function crossTab(int $storeId): array
    {
        return MerchantAnalyticsFigures::forStore($storeId, 'USD', $this->now())['deviceChannels'];
    }

    /** The pairs as `device|channel => count`, so a case can assert the joint distribution directly. */
    private function pairs(int $storeId): array
    {
        $out = [];

        foreach ($this->crossTab($storeId)['rows'] as $row) {
            $out[$row['device'].'|'.$row['channel']] = preg_replace('/[\x{2066}-\x{2069}]/u', '', (string) $row['count']);
        }

        return $out;
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Why conversion is not the measure
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * THE PREMISE FOR THE WHOLE SLICE, AND IT IS A SCHEMA FACT. If this ever fails, a visit and an
     * order have become joinable and conversion by device becomes buildable — at which point this
     * cross-tab's hint, which says it is impossible, is a false statement on a merchant's screen
     * and must be re-read. That is why the claim is asserted and not written in a comment.
     */
    public function test_premise_no_column_joins_a_page_view_to_an_order(): void
    {
        $visitColumns = Schema::getColumnListing('shetabit_visits');
        $orderColumns = Schema::getColumnListing('orders');

        $this->assertContains('device', $visitColumns, 'premise: the device dimension is on the visit row');
        $this->assertContains('referer', $visitColumns, 'premise: the channel dimension is on the visit row');

        foreach (['order_id', 'order', 'product_order_id'] as $wouldBeLink) {
            $this->assertNotContains($wouldBeLink, $visitColumns,
                "shetabit_visits.{$wouldBeLink} exists: a visit can now name an order, so conversion by device is buildable and this slice's hint is stale");
        }

        foreach (['visit_id', 'device', 'referer', 'referrer', 'session_id'] as $wouldBeLink) {
            $this->assertNotContains($wouldBeLink, $orderColumns,
                "orders.{$wouldBeLink} exists: an order now carries the identity or dimension of a visit, so conversion by device is buildable and this slice's hint is stale");
        }

        // And the one column that looks like a link is the sales channel, not a visit.
        $this->assertContains('order_source', $orderColumns, 'premise: order_source is the only channel-shaped column on an order');
    }

    public function test_the_cross_tab_says_in_words_that_it_is_not_a_conversion_rate(): void
    {
        [, $store] = $this->makeTenant();

        $this->visit((int) $store->id, 'iPhone', 'https://www.google.com/search?q=x');

        $hint = $this->crossTab((int) $store->id)['hint'];

        $this->assertStringContainsString(
            __('There is no link in this product between a page view and an order, so no row here can be turned into a conversion rate.'),
            $hint,
            'the cross-tab does not say that its rows cannot be divided into a rate'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The joint distribution
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * THE ONE THING NEITHER EXISTING BREAKDOWN CAN SAY. The device list reports iPhone 3, the
     * referrer list reports google.com 2 and bing.com 2 — and neither says that every Bing
     * visitor was on a Macintosh. The fixture is built so the margins alone cannot imply the
     * cells: a test whose margins determine the joint distribution measures nothing new.
     */
    public function test_it_reports_the_pair_counts_the_two_separate_breakdowns_cannot_imply(): void
    {
        [, $store] = $this->makeTenant();

        $this->visit((int) $store->id, 'iPhone', 'https://www.google.com/a');
        $this->visit((int) $store->id, 'iPhone', 'https://www.google.com/b');
        $this->visit((int) $store->id, 'iPhone', 'https://news.example.test/x');
        $this->visit((int) $store->id, 'Macintosh', 'https://news.example.test/y');
        $this->visit((int) $store->id, 'Macintosh', 'https://news.example.test/z');

        $pairs = $this->pairs((int) $store->id);

        $this->assertSame('2', $pairs['iPhone|www.google.com'] ?? null, 'the iPhone/Google cell is wrong');
        $this->assertSame('1', $pairs['iPhone|news.example.test'] ?? null, 'the iPhone/news cell is wrong');
        $this->assertSame('2', $pairs['Macintosh|news.example.test'] ?? null, 'the Macintosh/news cell is wrong');
        $this->assertArrayNotHasKey('Macintosh|www.google.com', $pairs, 'a pair with no visits was invented');

        // And the cells really do sum to the margins the two existing breakdowns report, so this
        // is the SAME data cross-tabulated and not a second measurement that could disagree.
        $figures = MerchantAnalyticsFigures::forStore((int) $store->id, 'USD', $this->now());

        $plain = static fn (string $v): string => (string) preg_replace('/[\x{2066}-\x{2069}]/u', '', $v);

        $deviceMargin = [];
        foreach ($figures['devices']['rows'] as $row) {
            $deviceMargin[$row['label']] = $plain($row['count']);
        }

        $this->assertSame('3', $deviceMargin['iPhone'] ?? null, 'premise: the device breakdown reports the margin this cross-tab must sum to');
        $this->assertSame(
            3,
            (int) ($pairs['iPhone|www.google.com'] ?? 0) + (int) ($pairs['iPhone|news.example.test'] ?? 0),
            'the iPhone cells do not sum to the iPhone margin, so the two breakdowns disagree about the same visits'
        );
    }

    /** The folding rules are the existing ones, not a second vocabulary: absence is an absence. */
    public function test_an_unrecorded_device_and_a_missing_referer_keep_their_existing_names(): void
    {
        [, $store] = $this->makeTenant();

        $this->visit((int) $store->id, null, null);
        $this->visit((int) $store->id, '', null);

        $pairs = $this->pairs((int) $store->id);

        $this->assertSame(
            ['⟨absence⟩' => '2'],
            ['⟨absence⟩' => $pairs[__('Device not recorded').'|'.__('No referring page recorded')] ?? null],
            'NULL and the empty device were not folded into one absence, or the absence was named something else'
        );
    }

    public function test_an_unparseable_referer_is_not_printed_as_a_host(): void
    {
        [, $store] = $this->makeTenant();

        $this->visit((int) $store->id, 'iPhone', 'not a url at all');

        $pairs = $this->pairs((int) $store->id);

        $this->assertSame('1', $pairs['iPhone|'.__('Referring page could not be read')] ?? null,
            'an unparseable referer was printed as a host');
    }

    /** The store predicate is explicit: `Visit` adds none for any principal. */
    public function test_it_is_windowed_and_store_scoped(): void
    {
        [, $mine] = $this->makeTenant();
        [, $theirs] = $this->makeTenant();

        $this->visit((int) $mine->id, 'iPhone', 'https://www.google.com/a', 2);
        $this->visit((int) $mine->id, 'iPhone', 'https://www.google.com/b', 400);
        $this->visit((int) $theirs->id, 'Macintosh', 'https://www.bing.com/c', 2);

        $pairs = $this->pairs((int) $mine->id);

        $this->assertSame('1', $pairs['iPhone|www.google.com'] ?? null, 'a visit outside the window was counted');
        $this->assertArrayNotHasKey('Macintosh|www.bing.com', $pairs, 'another store\'s visits appeared in this store\'s cross-tab');
    }

    public function test_an_empty_period_says_so_and_estimates_nothing(): void
    {
        [, $store] = $this->makeTenant();

        $crossTab = $this->crossTab((int) $store->id);

        $this->assertSame([], $crossTab['rows'], 'a store with no visits produced cross-tab rows');
        $this->assertStringContainsString(
            __('No visits were recorded in this period, so there is no breakdown by device and referring page. Nothing is estimated.'),
            $crossTab['hint'],
            'an empty cross-tab does not say it is empty'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The screen and the file
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * ON THE SCREEN AS THREE COLUMNS. The requirement's point is reading one dimension against the
     * other, which a composite single column does not give a reader scanning for a device.
     */
    public function test_the_screen_renders_the_pairs_as_two_dimensions_and_a_count(): void
    {
        config(['app.debug' => false]);

        [$merchant, $store] = $this->makeTenant();

        $this->visit((int) $store->id, 'iPhone', 'https://www.google.com/a', 2);

        $body = (string) preg_replace(
            '/\s+/',
            ' ',
            (string) $this->actingAs($merchant->fresh())->get('/analytics')->getContent()
        );

        $this->assertStringContainsString(__('Devices by referring page'), $body, 'the cross-tab is not on the screen');
        $this->assertStringContainsString(__('Referring page'), $body, 'premise: the referring-page column exists');

        $this->assertMatchesRegularExpression(
            '#<th scope="row">\s*iPhone\s*</th>\s*<td>\s*www\.google\.com\s*</td>#u',
            $body,
            'the cross-tab does not render the device and the referring page as two cells of one row'
        );
    }

    /**
     * AND IN THE FILE. This requirement's own register records a breakdown shipping to the SCREEN
     * and not to the FILE three separate times, and names the test that can see it: one that
     * drives `AnalyticsExportRows::build()` rather than `FigureCsv::breakdownRows()` directly.
     */
    public function test_the_export_carries_the_cross_tab(): void
    {
        [, $store] = $this->makeTenant();

        $this->visit((int) $store->id, 'iPhone', 'https://www.google.com/a');

        $figures = MerchantAnalyticsFigures::forStore((int) $store->id, 'USD', $this->now());

        $this->assertArrayHasKey('deviceChannels', AnalyticsExportRows::breakdownLabels(),
            'the cross-tab is not in the export\'s breakdown list, so build() drops it in silence');

        $flat = '';
        foreach (AnalyticsExportRows::build($figures) as $row) {
            $flat .= implode('|', $row)."\n";
        }

        $this->assertStringContainsString(__('Devices by referring page').' — iPhone', $flat,
            'the downloaded file does not carry the cross-tab');
        $this->assertStringContainsString('www.google.com', $flat, 'the file carries the device without its referring page');
    }

    public function test_the_cross_tabs_words_exist_in_arabic(): void
    {
        $english = json_decode((string) file_get_contents(base_path('resources/lang/en.json')), true);
        $arabic = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        foreach ([
            'Devices by referring page',
            'There is no link in this product between a page view and an order, so no row here can be turned into a conversion rate.',
            'No visits were recorded in this period, so there is no breakdown by device and referring page. Nothing is estimated.',
            'Each row is one device paired with one referring page, so a device appears once per referring page it arrived from.',
        ] as $key) {
            $this->assertArrayHasKey($key, $english, "the English file has no key for: {$key}");
            $this->assertArrayHasKey($key, $arabic, "an Arabic merchant would be shown English for: {$key}");
            $this->assertNotSame('', trim((string) $arabic[$key]), "the Arabic key is empty for: {$key}");
            $this->assertNotSame($english[$key], $arabic[$key], "the Arabic key is the English string for: {$key}");
        }
    }
}
