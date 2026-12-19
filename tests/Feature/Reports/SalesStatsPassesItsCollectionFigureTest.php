<?php

namespace Tests\Feature\Reports;

use App\Http\Controllers\ReportController;
use App\Support\Metrics\MetricWindow;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * THE SEVENTH TILE REACHES BOTH ORDER-REPORT BODIES, AND COVERS THE PERIOD THEY DO. ANA-005.
 * =================================================================================================
 *
 * `reports/_sales_stats.blade.php` is ONE copy of six figures rendered by TWO handlers, and the
 * labelling proposal's own warning about adding a seventh was that "two converted together or the
 * partial takes resolved figures" -- i.e. a handler that forgets to pass it drops the tile in
 * silence, on a screen nobody has a test for. This file is the three things that can go wrong:
 *
 *   1. ONE HANDLER PASSES IT AND THE OTHER DOES NOT. A source census over both `view(...)` calls,
 *      because neither handler is reachable from the suite at all -- `order_reports_chart` holds
 *      five `MONTH(` and one `YEAR(` and `order_reports_chart_data` twelve and four, none of which
 *      SQLite has, so a Feature request to either answers HTTP 500. The census is read off the
 *      source WITH COMMENTS STRIPPED: a docblock that merely MENTIONS `'collection'` would satisfy
 *      a naive grep, which has happened four times in this repository in one day.
 *   2. THE PARTIAL RENDERS THE TILE WHEN THERE IS NOTHING TO RENDER, or drops the other six when
 *      there is. Both directions are rendered here.
 *   3. THE WINDOW DOES NOT MATCH THE ONE THE HANDLER QUERIES. `chartPeriodWindow` is private and is
 *      exercised through reflection, against bounds read off the handler's own `whereDate` calls --
 *      not off `chartPeriodLabels`'s prose, which is a different claim and has already been measured
 *      to disagree with the SQL for an unparseable date.
 *
 * WHAT THIS FILE DOES NOT PROVE: that either handler returns HTTP 200 with the tile on it. That
 * needs MySQL, and the evidence is `tests/Support/Security/bin/verify-ana005-sales-collection-on-mysql.php`.
 */
class SalesStatsPassesItsCollectionFigureTest extends TestCase
{
    use StripsSourceComments;

    private const CONTROLLER = 'app/Http/Controllers/ReportController.php';

    private const PARTIAL = 'resources/views/reports/_sales_stats.blade.php';

    /** The six figures the partial has always rendered, as the handlers spell them. */
    private function sixFigures(): array
    {
        return [
            'currency' => '$',
            'TotalgrossSale' => '1000.00',
            'TotalNetSale' => '900.00',
            'TotalOrder' => 4,
            'PurchasedProductItemTotal' => 9,
            'TotalShippingCharge' => '50.00',
            'TotalCouponAmount' => '25.00',
            'periodLabel' => 'This month (November 2026)',
        ];
    }

    private function window(Request $request): ?MetricWindow
    {
        $method = new \ReflectionMethod(ReportController::class, 'chartPeriodWindow');
        $method->setAccessible(true);

        return $method->invoke(new ReportController(), $request);
    }

    private function bounds(?MetricWindow $window): ?array
    {
        return $window === null ? null : [
            $window->from()?->toDateString(),
            $window->to()?->toDateString(),
        ];
    }

    public function test_both_order_report_bodies_are_handed_a_collection_figure(): void
    {
        $source = $this->sourceWithoutComments(self::CONTROLLER);

        foreach (['reports.order_chart_data', 'reports.order_bar_chart_data'] as $view) {
            $at = strpos($source, "view('" . $view . "'");

            $this->assertNotFalse($at, "no handler renders {$view}");

            // The view data of that one call: from the `view(` to the `])->render()` that closes it.
            $end = strpos($source, "])->render()", $at);
            $this->assertNotFalse($end, "could not find the end of the {$view} call");

            $call = substr($source, $at, $end - $at);

            $this->assertStringContainsString(
                "'collection' =>",
                $call,
                "{$view} is rendered without a collection figure, so its Payments received tile is silently absent"
            );
        }
    }

    public function test_the_partial_renders_the_collection_tile_it_is_given(): void
    {
        $html = view('reports._sales_stats', $this->sixFigures() + [
            'collection' => [
                'value' => '123.45 USD',
                'period' => 'from 2 November 2026',
                'hint' => 'Money customers actually paid.',
            ],
        ])->render();

        $this->assertStringContainsString('Payments received', $html);
        $this->assertStringContainsString('123.45 USD', $html);
        $this->assertStringContainsString('from 2 November 2026', $html, "the tile must carry its OWN period, not the card's");
        $this->assertStringContainsString('Money customers actually paid.', $html);

        // And the six it has always rendered are still there.
        foreach (['Order value', 'Orders', 'Items ordered', 'Shipping charged', 'Coupon value applied'] as $label) {
            $this->assertStringContainsString($label, $html, "adding the seventh tile dropped {$label}");
        }
    }

    public function test_the_partial_renders_six_tiles_when_no_collection_figure_was_resolved(): void
    {
        $html = view('reports._sales_stats', $this->sixFigures() + ['collection' => null])->render();

        $this->assertStringNotContainsString('Payments received', $html, 'a tile with nothing behind it must not be rendered');
        $this->assertStringContainsString('Shipping charged', $html);
    }

    public function test_the_partial_does_not_fail_when_the_variable_is_absent_altogether(): void
    {
        // A third includer, or a stale compiled view from before this slice, must not 500 the report.
        $html = view('reports._sales_stats', $this->sixFigures())->render();

        $this->assertStringNotContainsString('Payments received', $html);
        $this->assertStringContainsString('Shipping charged', $html);
    }

    /**
     * THE BOUNDS, DERIVED INDEPENDENTLY OF THE HANDLER AND OF ANY MOCK CLOCK.
     *
     * THE FIRST VERSION OF THIS TEST WAS A TIME BOMB AND LOOKED PINNED, which is worse than looking
     * wrong. It called `Carbon::setTestNow('2026-11-21 13:00:00')` and then asserted literal dates --
     * but `chartPeriodWindow()` reads the NATIVE clock (`date()` / `strtotime()`, deliberately, so it
     * mirrors the handler's own expressions), and `Carbon::setTestNow()` governs `Carbon::now()` ONLY.
     * Measured: after `setTestNow('2030-06-15')`, `Carbon::now()` moves and `date('Y-m-d')` does not.
     * So all four assertions were real-clock dependent and the seven-day one was true on exactly ONE
     * day. It was green when written because that day was the day it was written; the next day it
     * would have been an undeclared Feature failure, which fails the known-outcome gate in both
     * directions. Found by the authorization review of this slice, not by running it.
     *
     * The repair is NOT to make `chartPeriodWindow()` use Carbon -- that would stop it mirroring the
     * handler on exactly the edge cases the mirror exists for. It is to spell each expected bound a
     * DIFFERENT way from the handler, so the assertion still discriminates:
     *
     *   handler                                  this test
     *   strtotime('-1 week +1 day') + 6 days     strtotime('-6 days') .. today
     *   date('Y-m-01') / date('Y-m-t')           Carbon::now()->startOfMonth() / ->endOfMonth()
     *   date('Y-m-01'|'Y-m-t', strtotime(Y-01|Y-12))   Carbon::now()->startOfYear() / ->endOfYear()
     *
     * `last-month` WAS DELIBERATELY ASSERTED STRUCTURALLY, AND NO LONGER IS, because the defect it
     * accommodated is fixed. The handler used to derive the window with `strtotime('-1 month')`,
     * which on the 29th-31st of a month following a shorter one lands in the CURRENT month
     * (31 March - 1 month = 3 March, so `date('Y-m-01')` of it is 1 MARCH -- the whole current
     * month), while `chartPeriodLabels()` used the correct `'first day of last month'` for the
     * LABEL. On 33 days in every five years the card read "Last month (February 2026)" over March's
     * figures, for all seven tiles. That was `GAP-223(a)`.
     *
     * Both now come from `App\Support\Reports\CalendarPeriod`, so the expectation here is
     * unconditional and the overflow-detecting branch is gone. Its removal is the regression pin:
     * an expectation that follows the implementation onto the buggy answer cannot disagree with it.
     */
    public function test_the_window_matches_the_bounds_each_preset_actually_queries(): void
    {
        $now = Carbon::now();

        $this->assertSame(
            [$now->copy()->startOfMonth()->toDateString(), $now->copy()->endOfMonth()->toDateString()],
            $this->bounds($this->window(Request::create('/', 'GET', ['chart_data' => 'this-month']))),
            'this-month is the whole current calendar month',
        );

        $this->assertSame(
            [Carbon::now()->subDays(6)->toDateString(), Carbon::now()->toDateString()],
            $this->bounds($this->window(Request::create('/', 'GET', ['chart_data' => 'seven-day']))),
            'seven-day is the seven days ENDING today',
        );

        $this->assertSame(
            [$now->copy()->startOfYear()->toDateString(), $now->copy()->endOfYear()->toDateString()],
            $this->bounds($this->window(Request::create('/', 'GET', ['chart_data' => 'year']))),
            'year is 1 January to 31 December of the current year',
        );

        // ---- last-month, and the overflow the handler's own expression has ----

        [$from, $to] = $this->bounds($this->window(Request::create('/', 'GET', ['chart_data' => 'last-month'])));

        $this->assertSame('01', substr((string) $from, 8, 2), 'the window must start on the first of a month');
        $this->assertSame(
            date('Y-m-t', strtotime((string) $from)),
            $to,
            'the window must end on the last day of the SAME month it starts in',
        );

        /*
         * GAP-223(a) IS FIXED, SO THIS IS NOW UNCONDITIONAL -- and the conditional it replaces is
         * worth describing, because its removal is the regression pin.
         *
         * This block used to DETECT the overflow day and follow it: `$overflows` was true when
         * today's day-of-month did not exist in the previous month, and on those days the test
         * asserted the CURRENT month, because that is what the handler really produced. That was the
         * honest thing to do while the defect stood -- asserting the calendar month unconditionally
         * would have made this test red on 33 days in five years for something it was not measuring.
         *
         * It is also exactly the shape that hides a bug in plain sight. An expectation that follows
         * the implementation cannot disagree with it. Now that the handler derives its window from
         * `CalendarPeriod`, there is no overflow day left to detect, and the assertion says so: the
         * window is the previous calendar month on EVERY day, and if it ever is not, this test fails
         * rather than accommodating it.
         *
         * `CalendarPeriod::lastMonth()` is the expectation deliberately -- one definition, proved
         * across all 1,827 days by `CalendarPeriodTest` with expectations spelled from year-and-month
         * arithmetic rather than from date functions. This test's job is the narrower one: that the
         * handler's mirror USES that definition.
         */
        $period = \App\Support\Reports\CalendarPeriod::lastMonth();

        $this->assertSame([$period['from'], $period['to']], [$from, $to],
            'last-month must be the previous calendar month on every day of the year, with no overflow branch');

        $this->assertNotSame($now->copy()->startOfMonth()->toDateString(), $from,
            'the window starts in the CURRENT month, which is GAP-223(a) returning');

        $this->assertSame(
            date('Y-m', strtotime('first day of last month')),
            substr((string) $from, 0, 7),
            'and it is the same month `chartPeriodLabels()` names, which is the whole point of the fix',
        );
    }

    public function test_the_date_picker_window_is_the_single_day_or_the_range_it_sends(): void
    {
        $this->assertSame(
            ['2026-03-12', '2026-03-12'],
            $this->bounds($this->window(Request::create('/', 'GET', ['Date' => '2026-03-12']))),
        );

        $this->assertSame(
            ['2026-03-01', '2026-03-31'],
            $this->bounds($this->window(Request::create('/', 'GET', ['Date' => '2026-03-01 to 2026-03-31']))),
        );
    }

    public function test_a_range_the_picker_sends_backwards_yields_no_window_rather_than_an_exception(): void
    {
        // MetricWindow throws when `from` is after `to`. Swapping the bounds would invent a window the
        // six tiles beside it are not answering, so the tile is omitted instead.
        $this->assertNull(
            $this->window(Request::create('/', 'GET', ['Date' => '2026-03-31 to 2026-03-01'])),
        );
    }

    /**
     * GAP-1431 CORRECTED THE SOURCE, SO THE MIRROR FOLLOWED -- AND THE CASE IS KEPT RATHER THAN
     * DELETED BECAUSE THE DIRECTION OF THE CHANGE IS THE EVIDENCE.
     *
     * This case previously asserted `['1970-01-01', '1970-01-01']`, deliberately, with the reason
     * written beside it: `strtotime('')` is `false` and `date('Y-m-d', false)` is the epoch, so the
     * handler queried a single day in 1970 while its label said "Today", and this tile MIRRORED that
     * window so the ledger figure would refuse it with a stated reason where the six demand tiles
     * beside it printed silent zeros. Mirroring a defect was the right call while the defect stood:
     * a tile that silently disagreed with the chart beside it would have been a second defect.
     *
     * GAP-1431 then fixed the handlers -- all six arms, both label helpers and this window helper go
     * through `CalendarPeriod::pickedDays()`, which degrades an unusable `Date` to TODAY -- so the
     * mirror's subject moved and the mirror moved with it. The tile and the chart still agree, which
     * is what this case has always been for; they now agree on the day the card is labelled with.
     *
     * The backwards-range case above is NOT affected and must stay `null`: a window whose `from` is
     * after its `to` is a window the caller really did ask for and the six tiles really cannot
     * answer, so omitting the tile is still right. Only the DEGENERATE window was a defect.
     */
    public function test_an_unusable_date_now_mirrors_the_handlers_corrected_today_window(): void
    {
        $this->assertSame(
            [now()->toDateString(), now()->toDateString()],
            $this->bounds($this->window(Request::create('/', 'GET', ['Date' => '']))),
            'an empty `Date` must now mirror the handler\'s corrected window -- TODAY, the day the '
            .'card beside it is labelled with -- not the 1 January 1970 this case used to pin.'
        );

        /* The same for the other two unusable shapes, which the old mirror never covered: a value
           that is not a string at all, and one that is a string but names no date. All three must
           land on the same day, because `pickedDays()` has one fallback and not three. */
        foreach ([['Date' => ['x']], ['Date' => 'not a date'], []] as $query) {
            $this->assertSame(
                [now()->toDateString(), now()->toDateString()],
                $this->bounds($this->window(Request::create('/', 'GET', $query))),
                'unusable `Date` shape '.json_encode($query).' did not land on today'
            );
        }
    }

    public function test_the_partial_guards_the_tile_rather_than_assuming_the_variable(): void
    {
        $blade = $this->sourceWithoutComments(self::PARTIAL);

        $this->assertStringContainsString('@if (!empty($collection))', $blade);
        $this->assertSame(
            1,
            substr_count($blade, "__('Payments received')"),
            'the label must appear exactly once in the one shared copy'
        );
    }
}
