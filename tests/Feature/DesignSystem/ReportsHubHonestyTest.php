<?php

namespace Tests\Feature\DesignSystem;

use App\Models\Order;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * P2-05-6 / PRD-001 — the customer-report hub states the window every figure covers.
 * =============================================================================================
 *
 * WHAT WAS WRONG. `reports/chart_data.blade.php` rendered `{{ $totaluser }} {{ __('orders') }}`
 * — a bare number over three charts — while the selected period lived only in a CSS class on a
 * button at the top of the page. Switch from "This year" to "Last 7 days" and the number changes
 * with nothing beside it saying so. That is the exact reading PRD-001 exists to stop, and it is
 * worse here than on the dashboard because the whole point of this screen is comparing periods.
 *
 * A TEST THAT ONLY CHECKED "A PERIOD IS PRESENT" WOULD BE WORTHLESS. Hard-coding the string
 * "Last 7 days" into the partial would satisfy it, and would then be wrong for four of the five
 * windows. So the assertions are RELATIONAL: the period rendered must change with the requested
 * window and must name it. That is why each case drives the real route more than once.
 *
 * The charts are asserted the same way — not "a table exists" but "the table holds the numbers
 * the series holds", because a chart whose table is empty is exactly as unreadable as no table.
 *
 * EVERY WINDOW IS NOW DRIVEN END TO END, AND THE PARAGRAPH THIS REPLACES IS WHY THAT MATTERED.
 * It said `ReportController` built its buckets with raw `MONTH(...)` and `YEAR(...)` — "36 uses
 * of MySQL-only date functions across the controller" — so "four of the five windows ... cannot
 * be RENDERED here at all" and "only `seven-day` is driven end to end". That was true when it was
 * written and stopped being true on 2026-12-01, when the controller was rewritten to portable
 * builder calls. Re-measured 2026-12-17 by a brace walk over `reports_chart()`'s own body:
 * `MONTH(`, `YEAR(`, `DATE_FORMAT(`, `DAYNAME(` and `SUBSTRING_INDEX(` occur ZERO times in it.
 *
 * **THE STALE PARAGRAPH WAS WORSE THAN A WRONG NUMBER, BECAUSE IT READ AS A REASON NOT TO LOOK.**
 * A reader met a measured-sounding limit and a measured-sounding argument against working around
 * it, and concluded the coverage gap was a property of the engine. It was a property of a
 * sentence. The gap it described was real the whole time and nothing in this file had executed
 * the picked DATE or picked RANGE windows — the two a merchant actually reaches from the date
 * field — on any engine.
 *
 * It also disagreed with itself, which is the cheap tell: the paragraph said four of five windows
 * were unreachable while `test_the_period_names_the_window_that_was_asked_for` said "the three
 * windows SQLite can render" and "the other two are covered" in the unit test. Three statements,
 * three different counts, none of them the seven below.
 *
 * THERE ARE SEVEN REACHABLE SHAPES, NOT FIVE, and the count was wrong because the fall-through
 * arm is not one window. `chartPeriodLabels()` switches on four named windows and then reads
 * `Date`, which splits three ways: absent, a single date, and a ` to ` range. All seven are in
 * `windowsAndTheirPeriods()` and every case below iterates it.
 *
 * `tests/Unit/Ui/ReportPeriodLabelTest.php` still covers the labels as pure functions of the
 * request, with no database. That is not redundant with this file and neither replaces the
 * other: it proves the label function computes the right string, and this proves the route
 * reaches it, renders it, and puts it beside the figures it describes.
 */
class ReportsHubHonestyTest extends TestCase
{
    use RefreshDatabase;

    private User $merchant;
    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->merchant = User::factory()->create([
            'type' => 'admin', 'created_by' => 1, 'is_active' => 1, 'email_verified_at' => now(),
        ]);

        $this->store = Store::create([
            'name' => 'Report Store', 'email' => 'reports@example.test',
            'slug' => 'report-store-' . uniqid(), 'theme_id' => 'stylique',
            'created_by' => $this->merchant->id, 'is_active' => 1, 'default_language' => 'en',
        ]);

        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();
        $this->merchant = $this->merchant->fresh();
    }

    private function chart(string $window, string $date = ''): string
    {
        return $this->chartFor(['chart_data' => $window, 'Date' => $date]);
    }

    /**
     * The same route, driven from a raw query so a shape with NO `chart_data` and no `Date` can
     * be reached. `chart()` above always sends both keys, which is why the fall-through arm --
     * three of the seven shapes -- was unreachable from this file whatever the engine did.
     */
    private function chartFor(array $query): string
    {
        $response = $this->actingAs($this->merchant)
            ->get('/reports-chart' . ($query === [] ? '' : '?' . http_build_query($query)));

        $response->assertOk();

        return (string) $response->json('html');
    }

    /** Every `ss-stat__period` on the card, in order. */
    private function periods(string $html): array
    {
        preg_match_all('/<span class="ss-stat__period">\s*([^<]*?)\s*(?:<|$)/s', $html, $m);

        return array_values(array_filter(array_map('trim', $m[1] ?? [])));
    }

    /**
     * THE PREMISE: the screen renders figures at all. Without it every assertion below is
     * trivially satisfied by a blank response, which is what an unpermitted principal or a
     * broken query would produce.
     */
    public function test_the_hub_renders_its_figures(): void
    {
        $html = $this->chart('seven-day');

        $this->assertStringContainsString('ss-stat__value', $html,
            'Premise: the report body rendered no figures at all.');
        $this->assertGreaterThanOrEqual(4, substr_count($html, 'ss-stat__value'),
            'Premise: the four headline figures are not all there.');
    }

    public function test_every_figure_carries_a_period(): void
    {
        /* Every shape, not one: see `windowsAndTheirPeriods()`. The single-element loop this
           replaces carried a comment blaming MySQL-only functions that had already gone. */
        foreach (self::windowsAndTheirPeriods() as $window => [$query, , , ]) {
            $html = $this->chartFor($query);

            $values = substr_count($html, 'ss-stat__value');
            $periods = $this->periods($html);

            $this->assertSame($values, count($periods),
                "{$window}: " . ($values - count($periods)) . ' figure(s) are rendered with no '
                . 'period beside them. PRD-001: a number with no window is a number the reader '
                . 'cannot interpret.');
        }
    }

    /**
     * The `seven-day` case kept as it was, so the file still reads top to bottom for one window
     * before the table-driven cases generalise it. The all-seven version is below.
     */
    public function test_the_period_names_the_window_that_was_asked_for(): void
    {
        $periods = $this->periods($this->chart('seven-day'));

        $this->assertNotSame([], $periods, 'no period at all.');
        $this->assertStringContainsString('Last 7 days', $periods[0],
            "the figure is labelled '{$periods[0]}', which does not name the window that was "
            . 'requested.');
    }


    /**
     * THE CHARTS SHIP THEIR NUMBERS. Not "a table element exists" — the table must hold the
     * series, or a screen-reader user is no better off than with the three empty divs the
     * ApexCharts containers used to be.
     */
    public function test_each_chart_ships_a_table_holding_its_series(): void
    {
        $this->makeOrders(3);

        $html = $this->chart('seven-day');

        $this->assertSame(2, substr_count($html, '<table'),
            'both charts must ship a table of their own.');
        $this->assertStringContainsString('<caption', $html,
            'the table must name its series and period for a screen reader.');
        $this->assertStringContainsString('scope="row"', $html);
        $this->assertStringContainsString('scope="col"', $html);

        /* The orders exist, so the totals cannot all be zero — that is what distinguishes a
           table holding the data from a table of placeholders. */
        preg_match_all('/<td class="ss-table__num ss-num">([\d,]+)<\/td>/', $html, $m);
        $this->assertNotSame([], $m[1] ?? [], 'the tables rendered no numbers.');
        $this->assertGreaterThan(0, array_sum(array_map(
            static fn ($n) => (int) str_replace(',', '', $n), $m[1]
        )), 'three orders were placed in the window and every cell is zero.');
    }

    /** The bars are a picture of the table, so they must not be announced twice. */
    public function test_the_bars_are_hidden_from_assistive_technology(): void
    {
        $this->makeOrders(1);

        $html = $this->chart('seven-day');

        $this->assertStringContainsString('<div class="ss-chart" aria-hidden="true">', $html);
    }

    /**
     * The hub page's own controls. The period buttons used to be `<button class="nav-link">`
     * inside a `<ul role="tablist">` with no `role="tab"` and no `aria-selected`, so the
     * selection was a CSS class and nothing else — invisible to a screen reader. Two `<div>`s
     * sat as direct children of that `<ul>`, which is invalid.
     */
    public function test_the_period_controls_state_their_selection(): void
    {
        $page = $this->actingAs($this->merchant)->get('/reports')->assertOk()->getContent();

        /* Scoped to the toolbar. The host layout's sidebar carries an `aria-pressed` collapse
           button of its own, so a whole-page count would pass for the wrong reason — and would
           keep passing if every period button lost its state. */
        $this->assertSame(1, preg_match(
            '/<div class="ss-toolbar"[^>]*>(.*?)<\/div>\s*<\/div>/s', $page, $m
        ), 'Premise: the period toolbar is not in the page at all.');
        $html = $m[1];

        $this->assertSame(1, substr_count($html, 'aria-pressed="true"'),
            'exactly one period must be pressed on first load.');
        $this->assertSame(3, substr_count($html, 'aria-pressed="false"'),
            'the unselected periods must say so rather than merely lacking a class.');

        $this->assertStringContainsString('<label class="ss-label" for="report-date">', $html,
            'the date field had no label at all.');
        $this->assertStringContainsString('id="report-date"', $html);

        $this->assertStringNotContainsString('role="tablist"', $html,
            'these are not tabs — they refetch rather than reveal a panel already in the page — '
            . 'and promising tabs that do not behave like tabs is worse than not promising them.');
    }


    /**
     * THE SEVEN SHAPES `reports_chart` ANSWERS, each with the token its period must carry and
     * the column heading its chart must use. Measured against `chartPeriodLabels()`'s own
     * switch, then driven.
     *
     * The assertions keyed on this are RELATIONAL in both directions: a period must contain its
     * OWN token and must NOT contain any other shape's. That is what a hard-coded label fails —
     * `'Last 7 days'` written into the partial satisfies "a period is present" for all seven and
     * fails the exclusion for six of them.
     *
     * @return array<string, array{0: array<string, string>, 1: string, 2: string}>
     */
    public static function windowsAndTheirPeriods(): array
    {
        return [
            /* label => [query, token the period must carry, column heading, a day INSIDE it] */
            'last month'   => [['chart_data' => 'last-month'], 'Last month', 'Day', 'last-month-15th'],
            'this month'   => [['chart_data' => 'this-month'], 'This month', 'Day', 'today'],
            'last 7 days'  => [['chart_data' => 'seven-day'], 'Last 7 days', 'Day', 'today'],
            'this year'    => [['chart_data' => 'year'], 'This year', 'Month', 'today'],
            'no window'    => [[], 'Today', 'Day', 'today'],
            'picked date'  => [['Date' => '2026-03-15'], '15 Mar 2026', 'Day', '2026-03-15'],
            'picked range' => [['Date' => '2026-03-01 to 2026-03-10'], '01 Mar 2026', 'Day', '2026-03-05'],
        ];
    }

    /** Every token in the table, so a case can assert the six it must NOT contain. */
    private static function everyPeriodToken(): array
    {
        return array_map(static fn (array $row): string => $row[1], self::windowsAndTheirPeriods());
    }

    /**
     * THE PREMISE FOR ALL SEVEN. Before any label is believed, each shape must answer 200 and
     * render figures -- otherwise an exclusion assertion passes on an empty body, which is
     * exactly how the window this file could not reach would have looked if it had been driven.
     */
    public function test_every_window_renders_its_figures(): void
    {
        foreach (self::windowsAndTheirPeriods() as $name => [$query, , , ]) {
            $html = $this->chartFor($query);

            $this->assertGreaterThanOrEqual(4, substr_count($html, 'ss-stat__value'),
                "{$name}: the window answered 200 but rendered fewer than the four headline "
                . 'figures, so every label assertion below would pass on an empty card.');
        }
    }

    /**
     * THE ASSERTION A HARD-CODED LABEL FAILS, now for all seven shapes rather than one. Each
     * window's period must name ITSELF and must not name any other window.
     */
    public function test_the_period_names_the_window_that_was_asked_for_for_every_window(): void
    {
        $tokens = self::everyPeriodToken();

        foreach (self::windowsAndTheirPeriods() as $name => [$query, $token, , ]) {
            $periods = $this->periods($this->chartFor($query));

            $this->assertNotSame([], $periods, "{$name}: no period was rendered at all.");

            $this->assertStringContainsString($token, $periods[0],
                "{$name}: the figure is labelled '{$periods[0]}', which does not name the window "
                . "that was requested ('{$token}').");

            foreach ($tokens as $otherName => $other) {
                if ($other === $token || str_contains($token, $other) || str_contains($other, $token)) {
                    continue;
                }

                $this->assertStringNotContainsString($other, $periods[0],
                    "{$name}: the period reads '{$periods[0]}', which names the '{$otherName}' "
                    . 'window too. A label that names more than one window is a label that was '
                    . 'not derived from the request.');
            }
        }
    }

    /**
     * THE COLUMN HEADING IS PART OF THE SAME PROMISE and moves independently of the period: the
     * yearly window buckets by MONTH and every other window by DAY, so a table headed "Day" over
     * twelve monthly bars misdescribes its own rows. This is the one assertion in the file that
     * the `year` window alone can fail.
     */
    public function test_the_chart_column_heading_matches_the_bucket_the_window_uses(): void
    {
        /*
         * ONE ORDER INSIDE EVERY WINDOW, seeded before any of them is driven. Without this the
         * case read "no column heading at all" for four of the seven, and that was the TEST being
         * wrong rather than the product: a window whose bucket list is derived from the DATA
         * renders `<x-ss.bar-chart>`'s documented empty state when the window holds no orders, and
         * an empty state has no `<th>` by design. The four presets always have buckets, so the
         * case passed for them and failed for the data-derived ones -- which reads exactly like a
         * product defect until you seed.
         */
        foreach (self::windowsAndTheirPeriods() as [, , , $day]) {
            $this->makeOrderOn($this->dayFor($day));
        }

        foreach (self::windowsAndTheirPeriods() as $name => [$query, , $heading]) {
            $html = $this->chartFor($query);

            $this->assertSame(1, preg_match('/<th scope="col"[^>]*>\s*([^<]*?)\s*</', $html, $m),
                "{$name}: the chart table has no column heading at all.");

            $this->assertSame($heading, trim($m[1]),
                "{$name}: the chart's column heading is '" . trim($m[1]) . "' where this window "
                . "buckets by '{$heading}'.");
        }
    }

    /**
     * THE WINDOW REALLY SELECTS, rather than every shape answering the same body. Two windows
     * that cover different spans of a seeded order set must not render byte-identical cards --
     * which is the one thing a correct-looking label cannot tell you.
     */
    public function test_two_different_windows_do_not_render_the_same_card(): void
    {
        $this->makeOrders(3);

        $sevenDay = $this->chartFor(['chart_data' => 'seven-day']);
        $year = $this->chartFor(['chart_data' => 'year']);

        $this->assertNotSame($sevenDay, $year,
            'the seven-day and yearly windows rendered an identical card, so the window is not '
            . 'reaching the query even though both labels are right.');
    }

    /** A day name from the window table resolved against the clock the test is running under. */
    private function dayFor(string $name): string
    {
        return match ($name) {
            'today' => now()->setTime(12, 0)->toDateTimeString(),
            'last-month-15th' => now()->subMonthNoOverflow()->setDay(15)->setTime(12, 0)->toDateTimeString(),
            default => $name.' 12:00:00',
        };
    }

    private function makeOrderOn(string $when): void
    {
        Order::create([
            'order_id' => 'R'.uniqid(),
            'store_id' => $this->store->id,
            'is_guest' => 0,
            'order_date' => $when,
            'price' => 100,
            'customer_id' => 0,
            'product_json' => json_encode([['id' => 1, 'qty' => 1, 'price' => 100]]),
        ]);
    }

    private function makeOrders(int $n): void
    {
        for ($i = 0; $i < $n; $i++) {
            Order::create([
                'order_id' => 'R' . uniqid(),
                'store_id' => $this->store->id,
                'is_guest' => $i % 2,
                'order_date' => now()->subDay(),
                'price' => 100,
                'customer_id' => 0,
            ]);
        }
    }
}
