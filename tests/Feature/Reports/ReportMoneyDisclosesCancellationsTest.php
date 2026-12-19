<?php

namespace Tests\Feature\Reports;

use App\Models\Order;
use App\Models\Setting;
use App\Models\Store;
use App\Support\Reports\ReportFigureNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `P05-05`, THE SECOND THING DRIVING THE CHART HANDLERS REVEALED: THEIR MONEY INCLUDES CANCELLED
 * ORDERS AND ONLY THE *COUNT* TILE SAID SO.
 * =================================================================================================
 *
 * WHAT WAS MEASURED, 2026-12-06, COMMENTS STRIPPED BY PHP'S OWN TOKENIZER. `delivered_status`
 * occurs **three** times in the whole of `ReportController`, all three inside
 * `showOrderStatusReport()`. So not one money figure on any of these report screens -- the two
 * order-report charts, the product, category and brand reports, and the two sales exports -- carries
 * the `F257`/`J48` cancellation exclusion. A cancelled order's `final_price` is in every one of
 * them.
 *
 * THE ARITHMETIC IS DELIBERATELY NOT CHANGED, AND THE REASON IS ON THE SCREEN ALREADY.
 * `ReportFigureNote::ordersPlaced()` -- the `Orders` tile's own definition, shipped since
 * `ANA-007`(h) -- says in terms: *"Orders placed in this period, whatever their payment status. It
 * is not a money figure and does not exclude orders later cancelled or refunded."* That is this
 * report's declared basis: a record of what was ORDERED in a window. Three consequences, in order
 * of weight:
 *
 *   1. Narrowing the money to non-cancelled orders would make the money on the card disagree with
 *      the count beside it, on a card a merchant reconciles. One figure over a smaller set than the
 *      count it sits next to is the `GAP-223`(a) shape -- and here it would be introduced on
 *      purpose.
 *   2. The merchant dashboard's own order-value tile is a DIFFERENT figure with a different stated
 *      basis (`GrossMerchandiseValue(includeCancelled: false)`), and these two are allowed to
 *      disagree as long as both say which they are. `_sales_stats` already carries a tile that
 *      deliberately disagrees with its neighbours -- `Payments received`, dated by the day the
 *      money arrived -- so the card's own convention is to state the basis rather than force one.
 *   3. `Order::onlyNewSales()` ALREADY removes the two populations that would be double counting
 *      (a reissue and an imported history, `DATA-007`). A cancelled order is neither: it was really
 *      placed, once.
 *
 * SO WHAT WAS WRONG WAS THE SENTENCE, NOT THE SUM -- the `Orders` tile declared the basis and the
 * four MONEY tiles beside it did not, which is the same defect in the same card that
 * `ANA-007`(h) fixed for the count: the same quantity defined on one tile and not the one next to
 * it. The sentence is `ReportFigureNote`'s, so it reaches the screen and the file it downloads from
 * one source and cannot drift between them.
 *
 * BOTH DIRECTIONS ARE ASSERTED HERE. The sentence must appear, AND the cancelled order's money must
 * still be in the figure -- because a reader of the first case alone cannot tell a disclosure from a
 * fix, and the whole decision above is that this is a disclosure.
 */
final class ReportMoneyDisclosesCancellationsTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /** `HomeController::ORDER_STATUS_CANCEL`, named rather than written as a literal. */
    private const CANCELLED = \App\Http\Controllers\HomeController::ORDER_STATUS_CANCEL;

    private const CHARTS = [
        'order_reports_chart' => '/order-reports-chart',
        'order_reports_chart_data' => '/order-reports-chart-data',
    ];

    /** @return array{0: \App\Models\User, 1: Store} */
    private function merchantWithAStore(): array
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

    private function orderOn(Store $store, string $when, float $final, int $deliveredStatus): Order
    {
        return Order::create([
            'product_order_id' => 'CAN-'.strtoupper($this->uniqueFixtureRef()),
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
        ]);
    }

    /**
     * THE PREMISE THE WHOLE DECISION RESTS ON, measured here rather than quoted: no money figure in
     * `ReportController` carries a cancellation predicate, and the three sites that mention the
     * column are all in the order-STATUS report, whose subject it is.
     */
    public function test_the_report_handlers_really_carry_no_cancellation_predicate(): void
    {
        $source = $this->sourceWithoutComments('app/Http/Controllers/ReportController.php');

        // RE-READ 2026-12-19 (not re-pointed): the three references were all inside
        // showOrderStatusReport() and were EXTRACTED to `OrderStatusAnalytics::countsFor()` (the
        // P05-02 metric-layer move; showOrderStatusReport now delegates to it, as does the admin-API
        // door, so the panel and the app cannot disagree). ReportController therefore carries ZERO
        // `delivered_status` references now, which only STRENGTHENS this file's premise — no money
        // figure in the controller can carry a cancellation predicate because the column is not
        // named in it at all. The decision ("disclose the inclusion, do not narrow the money sum")
        // is unchanged; what moved is where the status grouping lives.
        $this->assertSame(0, substr_count($source, 'delivered_status'),
            'the number of `delivered_status` references in ReportController has moved. If a money '
            .'figure has acquired one, this file\'s decision -- disclose the inclusion rather than '
            .'narrow the sum -- has been overtaken and must be re-read, not re-pointed.');

        // The three moved here intact, and they are a count GROUPING (`selectRaw(... COUNT(*) ...)`
        // + `groupBy` + the `pluck` key) over the order-status report whose subject IS the status —
        // not a predicate narrowing a money figure. That is the disclosure invariant, asserted where
        // the logic now lives.
        $analytics = $this->sourceWithoutComments('app/Support/Analytics/OrderStatusAnalytics.php');

        $this->assertSame(3, substr_count($analytics, 'delivered_status'),
            'the order-status grouping that moved out of showOrderStatusReport() into '
            .'OrderStatusAnalytics::countsFor() has changed. Its subject IS the status; if a money '
            .'figure anywhere acquires a `delivered_status` predicate, re-read this decision.');
    }

    /** The body of one method, by brace walk over the already-stripped source. */
    private function methodBody(string $source, string $method): string
    {
        $at = strpos($source, 'function '.$method.'(');
        $this->assertNotFalse($at, 'ReportController has no '.$method.'()');

        $open = strpos($source, '{', $at);
        $depth = 0;

        for ($i = $open; $i < strlen($source); $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}') {
                $depth--;

                if ($depth === 0) {
                    return substr($source, $open, $i - $open + 1);
                }
            }
        }

        $this->fail('could not find the end of '.$method.'()');
    }

    /** Both chart screens state the inclusion beside their money, in both languages. */
    public function test_both_chart_screens_say_cancelled_orders_are_included(): void
    {
        [$merchant, $store] = $this->merchantWithAStore();

        $this->orderOn($store, '2026-03-10 10:00:00', 100.00, 1);
        $this->orderOn($store, '2026-03-11 10:00:00', 40.00, self::CANCELLED);

        foreach (['en', 'ar'] as $locale) {
            foreach (self::CHARTS as $name => $path) {
                $response = $this->actingAs($merchant->fresh())
                    ->withSession(['LANGUAGE' => $locale])
                    ->get($path.'?Date=2026-03-01 to 2026-03-31');

                $this->assertSame(200, $response->status(), $name.' did not answer 200');

                $html = (string) ($response->json()['html'] ?? '');
                $sentence = __('Orders cancelled after they were placed are still counted here.', [], $locale);

                /* THE PREMISE IS THE DECLARATION, NOT A DIFFERENCE. `__()` returns its KEY when
                   nothing is declared, and in `en.json` the key maps to ITSELF -- so "the
                   resolved string differs from the key" is false for English whether or not the
                   key is declared, and asserting it would fail on a correct catalogue. The
                   catalogue is read instead. */
                $this->assertArrayHasKey(
                    'Orders cancelled after they were placed are still counted here.',
                    json_decode((string) file_get_contents(base_path('resources/lang/'.$locale.'.json')), true),
                    'PREMISE for '.$locale.': the sentence is not declared in '.$locale.'.json, so '
                    .'`__()` returns the key and the '.$locale.' page reads in English'
                );

                $this->assertStringContainsString($sentence, $html,
                    $name.' does not state, in '.$locale.', that its money includes cancelled orders');
            }
        }
    }

    /**
     * AND THE MONEY IS UNCHANGED -- 140.00, not 100.00.
     *
     * This is the half that makes the case above a DISCLOSURE rather than a fix. A change that
     * narrowed the sum would satisfy the sentence assertion and fail this one.
     */
    public function test_the_cancelled_order_is_still_in_the_figure(): void
    {
        [$merchant, $store] = $this->merchantWithAStore();

        $this->orderOn($store, '2026-03-10 10:00:00', 100.00, 1);
        $this->orderOn($store, '2026-03-11 10:00:00', 40.00, self::CANCELLED);

        foreach (self::CHARTS as $name => $path) {
            $json = $this->actingAs($merchant->fresh())
                ->get($path.'?Date=2026-03-01 to 2026-03-31')
                ->json();

            $this->assertSame(140.00, round((float) array_sum((array) $json['GrossSaleTotal']), 2),
                $name.' narrowed its money to non-cancelled orders. That is a change of basis, not '
                .'a disclosure, and it would make the money disagree with the Orders count beside '
                .'it -- read this file\'s docblock before changing it.');

            $this->assertSame(2, (int) array_sum((array) $json['TotalOrderCount']),
                $name.' stopped counting the cancelled order, which its own Orders definition says '
                .'it does count');
        }
    }

    /**
     * THE FILE THE SCREEN DOWNLOADS CARRIES THE SAME SENTENCE. Phase 05's rule is that an export
     * carries the screen's caveats and that one dropping a caveat is a defect; `ReportFigureNote`
     * is the single source, so this asserts the plumbing reaches both exports rather than
     * re-stating the sentence.
     */
    public function test_both_sales_exports_carry_the_same_sentence(): void
    {
        [$merchant] = $this->merchantWithAStore();

        $sentence = __('Orders cancelled after they were placed are still counted here.');

        foreach (['/order-report-export' => '/order-reports-chart',
                  '/order-barchart-report-export' => '/order-reports-chart-data'] as $export => $seed) {
            $this->actingAs($merchant->fresh())->get($seed.'?Date=2026-03-01 to 2026-03-31');

            $note = (string) ($this->actingAs($merchant->fresh())->get($export)->json()['figureNote'] ?? '');

            $this->assertStringContainsString($sentence, $note,
                $export.' drops the cancellation disclosure the screen prints');
        }
    }

    /** And the sentence has ONE source, so the screen and the file cannot drift. */
    public function test_the_sentence_has_a_single_source(): void
    {
        $this->assertStringContainsString(
            __('Orders cancelled after they were placed are still counted here.'),
            ReportFigureNote::orderValueHint(),
            'the shared composite no longer carries the sentence, so a surface reading it is silent'
        );

        $literal = "'Orders cancelled after they were placed are still counted here.'";
        $sites = [];

        foreach ([
            'app/Support/Reports/ReportFigureNote.php',
            'app/Support/Reports/DimensionPeriodRevenue.php',
            'app/Support/TopSellersByRevenue.php',
            'app/Http/Controllers/ReportController.php',
            'resources/views/reports/_sales_stats.blade.php',
        ] as $path) {
            $count = substr_count($this->sourceWithoutComments($path), $literal);

            if ($count > 0) {
                $sites[$path] = $count;
            }
        }

        $this->assertSame(['app/Support/Reports/ReportFigureNote.php' => 1], $sites,
            'the sentence is written in more than one place, which is how one literal duplicated '
            .'across four blades let two of them diverge (ReportFigureNote\'s own docblock)');
    }
}
