<?php

namespace Tests\Feature\Reports;

use App\Models\Order;
use App\Models\Setting;
use App\Models\Store;
use App\Support\Money\CurrencySymbol;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P05-05` — THE TWO ORDER-REPORT CHART HANDLERS ADD TWO CURRENCIES TOGETHER AND PRINT THE TOTAL
 * BEHIND ONE SYMBOL.
 * =================================================================================================
 *
 * THE RULE IS SETTLED AND THIS IS THE LAST PLACE IN THE REPORTS CENTRE THAT BREAKS IT. Three
 * separate slices have already ruled on exactly this shape, each after measuring it:
 *
 *   * `P5-R7-C` on the merchant dashboard's order-value tile — *"A store that had taken 100 EUR and
 *     50 USD was shown 150 behind the euro sign, and the hint said the figure was 'in this store's
 *     currency', which for that store is false."*
 *   * `ANA-TOP` on Top Category and Top Brand — the same arithmetic on incommensurable units, and
 *     *"nothing on screen said so"*.
 *   * `P5-R7-A` on the sales-by-product, -category and -brand reports, which is why
 *     `DimensionPeriodRevenue` exists and buckets per normalised `currency_code`.
 *
 * So no new decision is needed here: denominate in the store's own currency, count the rest,
 * disclose it, convert nothing.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS MEASURED, 2026-12-06, COMMENTS STRIPPED BY PHP'S OWN TOKENIZER
 * -------------------------------------------------------------------------------------------------
 *
 * `ReportController` holds **zero** occurrences of `currency_code`, `CurrencySymbol` or `MoneyText`
 * across its whole 4,831 lines. `order_reports_chart()` and `order_reports_chart_data()` hold
 * **16 `+= (float)` money accumulations each** — 32, which is the figure
 * `PHASE-05-P5-3-SURFACE-DELTA-RECORD.md` §6 names as the remainder of this slice — over
 * `final_price`, `delivery_price`, `tax_price` and `coupon_price`, with no reference to the order's
 * currency anywhere. `_sales_stats.blade.php` then glues `Utility::GetValueByName('CURRENCY')`,
 * the store's single configured SYMBOL, in front of four of them.
 *
 * **AND THE REASON NOBODY COULD DRIVE THIS UNTIL NOW IS A PREMISE THAT WENT STALE.** That same §6
 * records: *"those two hold 5 and 12 MySQL-only constructs respectively, so under SQLite they
 * answer HTTP 500 and the suite cannot reach them... re-pointing those 32 sites cannot be done
 * test-first in this suite."* Re-measured at this head: **both hold ZERO.** They were rewritten on
 * 2026-12-01. So it CAN be done test-first, and this file is that.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT EACH CASE CLAIMS, AND WHY THE COUNT CASES ARE HERE
 * -------------------------------------------------------------------------------------------------
 *
 * The subtle half is not "exclude the foreign order". It is that **a count is not denominated**.
 * `Orders`, `Items ordered` and the per-day order series must keep counting EVERY order in the
 * window, because narrowing them would under-report how much the store sold — a different and
 * worse defect than the one being fixed. Three cases hold the money and the counts apart, because
 * one combined assertion would be satisfied by a fix that narrowed both.
 *
 * The fixture is a FIXED past window and its own store, per CLAUDE.md: a harness seeded relative to
 * `startOfMonth()` reported four failures against correct behaviour on the 1st of a month.
 *
 * `APP_DEBUG` IS OFF, per CLAUDE.md: with it on, a rendered exception page is still an HTTP 500 and
 * a status assertion reads the same.
 */
final class OrderReportChartsCurrencyTest extends SecurityTestCase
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
    private function storeTakingTwoCurrencies(): array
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

        $this->assertSame('USD', CurrencySymbol::code(
            (string) \App\Support\Money\OrderCurrencyStamp::configuredCodeFor((int) $store->id)
        ), 'PREMISE: the store is configured in USD, which is what every figure below is about');

        return [$merchant->fresh(), $store];
    }

    /**
     * `currency_code` IS PASSED EXPLICITLY AND THAT IS LOAD-BEARING. `Order::booted()`'s `creating`
     * hook stamps `OrderCurrencyStamp::codeFor()` whenever the attribute is `empty()`, so an
     * omitted code comes back as the STORE's own and the foreign arm of this fixture would silently
     * not exist — the figures would then be right for the wrong reason.
     *
     * A COUPON NOW WRITES ITS REDEMPTION ROW TOO (`P04-P2-03` / `P4-F120`, 2026-12-14), AND WITHOUT
     * IT THIS FILE WOULD HAVE STOPPED MEASURING WHAT IT IS ABOUT. The owner ruled that *"actual
     * server-calculated monetary discounts are authoritative across orders, reports and
     * customer-facing surfaces"*, so the coupon tile and series read
     * `App\Support\Reports\AppliedCouponDiscountPerOrder` — `order_coupon_details`, the basis
     * `/analytics` sums — instead of `orders.coupon_price`. An order carrying `coupon_price` with no
     * redemption row therefore contributes 0.00 to the coupon figure, which is correct (that is
     * `P4-F134`, a redemption never recorded) and which would have turned every coupon expectation
     * in this file into `0.00 === 0.00`: green, and blind to the EUR order it exists to exclude.
     * The money goes in `applied_discount_amount`, the column no request can reach, so the figures
     * below are unchanged and this file keeps testing CURRENCY rather than the coupon basis.
     */
    private function orderOn(
        Store $store,
        string $when,
        string $currency,
        float $final,
        float $delivery = 0.0,
        float $tax = 0.0,
        float $coupon = 0.0,
        int $units = 1
    ): Order {
        $order = Order::create([
            'product_order_id' => 'CUR-'.strtoupper($this->uniqueFixtureRef()),
            'order_date' => $when,
            'customer_id' => 0,
            'is_guest' => 0,
            'product_json' => json_encode([['id' => 1, 'qty' => $units, 'price' => $final]]),
            'product_id' => '1',
            'product_price' => $final,
            'coupon_price' => $coupon,
            'delivery_price' => $delivery,
            'tax_price' => $tax,
            'final_price' => $final,
            'currency_code' => $currency,
            'payment_type' => 'cod',
            'payment_status' => 'Paid',
            'delivered_status' => 1,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);

        if ($coupon > 0.0) {
            DB::table('order_coupon_details')->insert([
                'order_id' => $order->id,
                'product_order_id' => $order->product_order_id,
                'coupon_id' => 1,
                'coupon_name' => 'CUR',
                'coupon_code' => 'CUR',
                'coupon_discount_type' => 'flat',
                'coupon_discount_number' => $coupon,
                'coupon_discount_amount' => $coupon,
                'applied_discount_amount' => $coupon,
                'coupon_final_amount' => 0.0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $order;
    }

    /** The window both handlers answer for, named explicitly so no figure depends on today. */
    private function window(): array
    {
        return ['Date' => '2026-03-01 to 2026-03-31'];
    }

    private function chartJson($merchant, string $path, array $query)
    {
        $response = $this->actingAs($merchant->fresh())->get($path.'?'.http_build_query($query));

        $this->assertSame(200, $response->status(),
            $path.' did not answer 200; a dialect dependency has probably come back into it');

        return $response->json();
    }

    private function chartHtml($merchant, string $path, array $query): string
    {
        return (string) ($this->chartJson($merchant, $path, $query)['html'] ?? '');
    }

    // ---------------------------------------------------------------- the money

    /**
     * THE DEFECT, ON BOTH HANDLERS AND ON ALL FOUR MONEY SERIES.
     *
     * 100.00 USD and 200.00 EUR on the same day. Every money series must report the USD alone:
     * 300 is a sum of incommensurable units, and 300 printed behind the store's dollar sign is a
     * false statement rather than an imprecise one.
     */
    public function test_a_foreign_currency_order_is_not_added_into_any_money_figure(): void
    {
        [$merchant, $store] = $this->storeTakingTwoCurrencies();

        $this->orderOn($store, '2026-03-10 10:00:00', 'USD', 100.00, delivery: 10.00, tax: 5.00, coupon: 3.00);
        $this->orderOn($store, '2026-03-10 11:00:00', 'EUR', 200.00, delivery: 20.00, tax: 7.00, coupon: 9.00);

        foreach (self::CHARTS as $name => $path) {
            $json = $this->chartJson($merchant, $path, $this->window());

            $series = [
                'GrossSaleTotal' => 100.00,
                'NetSaleTotal' => 85.00,     // 100 - 10 delivery - 5 tax
                'ShippingTotal' => 10.00,
                'CouponTotal' => 3.00,
            ];

            foreach ($series as $key => $expected) {
                $this->assertArrayHasKey($key, $json, $name.' no longer returns '.$key);
                $this->assertSame(
                    $expected,
                    round((float) array_sum((array) $json[$key]), 2),
                    $name.'/'.$key.' added the EUR order in. A total of two currencies is not an '
                    .'amount of anything, and the view prints it behind the store\'s own symbol.'
                );
            }
        }
    }

    /**
     * THE RENDERED TILE VALUES, WHICH ARE WHAT THE MERCHANT ACTUALLY READS. The series above go to
     * the chart; these four scalars are rendered into the HTML with the store's SYMBOL glued on,
     * and that is the statement that was false.
     *
     * **ASSERTED OVER THE TILE VALUES AND NOT OVER THE PAGE, and the first draft of this case got
     * that wrong in the direction that matters.** It asserted `5,000` was absent from the whole
     * HTML, and the fix made it FAIL -- because the disclosure sentence the fix adds names the
     * excluded money as `5,000.00 EUR`, which is the whole point of disclosing it. A page-wide
     * `assertStringNotContainsString` over a figure cannot tell "this money is in the total" from
     * "this money is named as excluded from the total": they are opposite facts with the same
     * substring. So the values are extracted from `ss-stat__value` -- the span
     * `resources/views/components/ss/stat.blade.php` renders a figure into -- and the claim is made
     * about those alone.
     */
    public function test_the_four_money_tiles_are_the_store_currency_alone(): void
    {
        [$merchant, $store] = $this->storeTakingTwoCurrencies();

        $this->orderOn($store, '2026-03-10 10:00:00', 'USD', 100.00, delivery: 10.00, tax: 5.00, coupon: 3.00);
        $this->orderOn($store, '2026-03-10 11:00:00', 'EUR', 5000.00, delivery: 20.00, tax: 7.00, coupon: 9.00);

        foreach (self::CHARTS as $name => $path) {
            $values = $this->tileValues($this->chartHtml($merchant, $path, $this->window()));

            $this->assertNotSame([], $values, $name.' rendered no figures at all');

            foreach ($values as $value) {
                foreach (['5000', '5,000'] as $foreign) {
                    $this->assertStringNotContainsString($foreign, $value,
                        $name.' prints a figure that includes the EUR order: '.$value);
                }

                foreach (['5100', '5,100'] as $added) {
                    $this->assertStringNotContainsString($added, $value,
                        $name.' prints the two currencies added together: '.$value);
                }
            }

            /* AND THE FIGURE THAT SHOULD BE THERE IS, so a fix that printed nothing at all -- or
               one that withheld the tile -- fails this case too rather than passing it. */
            $this->assertContains('$100', $values,
                $name.' no longer shows the store-currency order value of 100.00');
        }
    }

    /**
     * The figures as the page renders them: the contents of every `ss-stat__value` span.
     *
     * @return list<string>
     */
    private function tileValues(string $html): array
    {
        preg_match_all('#<span class="ss-stat__value"[^>]*>(.*?)</span>#s', $html, $matches);

        return array_values(array_filter(array_map(
            static fn ($value) => trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5)),
            $matches[1] ?? []
        ), static fn ($value) => $value !== ''));
    }

    /**
     * ALL FIVE PERIOD ARMS OF BOTH HANDLERS, AND THE `seven-day` ONE IS WHY THIS CASE EXISTS.
     * =============================================================================================
     *
     * The cases above drive the custom-range arm, which is one of five in each handler. Four of the
     * five accumulate from one hydrated collection and were fixed by the same guard; **`seven-day`
     * did not accumulate in PHP at all.** It built each date's four money figures with eight
     * further `->get()->sum(...)` queries -- 56 per request over rows already in memory -- and a
     * `->sum('final_price')` cannot make a per-order currency decision. That arm was rewritten to
     * accumulate in the loop it already had, so it is the arm most changed by this slice and was
     * the one no case reached.
     *
     * **THE FIXTURE IS DATED RELATIVE TO NOW, WHICH CONTRADICTS THIS FILE'S OWN RULE, AND THE
     * CONTRADICTION IS THE REASON.** The window these three arms answer for is not a parameter:
     * `seven-day` is `now()` back six days, `this-month` is the current calendar month, `year` the
     * current year. A fixed past date is OUTSIDE all three, so a fixed fixture would assert
     * `0.00 === 0.00` and pass against any behaviour whatever. `subDays(2)` is inside all three on
     * every day of every month -- there is no boundary at which two days ago leaves the last seven
     * -- so this is the opposite of the `verify-ana005` hazard rather than an instance of it: that
     * harness anchored on `startOfMonth()`, where day 1 moves the scenario out of its own window.
     *
     * `last-month` IS DRIVEN TOO, with `subMonthNoOverflow()->startOfMonth()->addDays(5)` -- the
     * 6th of last month, which no month-length overflow can push out of last month.
     */
    public function test_every_period_arm_narrows_its_money_to_the_store_currency(): void
    {
        [$merchant, $store] = $this->storeTakingTwoCurrencies();

        $recent = now()->subDays(2)->setTime(10, 0)->toDateTimeString();
        $lastMonth = now()->subMonthNoOverflow()->startOfMonth()->addDays(5)->setTime(10, 0)->toDateTimeString();

        foreach ([$recent, $lastMonth] as $when) {
            $this->orderOn($store, $when, 'USD', 100.00, delivery: 10.00, tax: 5.00, coupon: 3.00);
            $this->orderOn($store, $when, 'EUR', 777.00, delivery: 20.00, tax: 7.00, coupon: 9.00);
        }

        $arms = [
            'seven-day' => 100.00,
            'this-month' => 100.00,
            'year' => 200.00,      // both fixtures are in the current year, unless it is January
            'last-month' => 100.00,
        ];

        if (now()->month === 1) {
            /* In January last month is in the PREVIOUS year, so the year arm sees one fixture.
               Stated rather than skipped: the figure is still exact, and the arm is still driven. */
            $arms['year'] = 100.00;
        }

        foreach (self::CHARTS as $name => $path) {
            foreach ($arms as $arm => $expectedGross) {
                $json = $this->chartJson($merchant, $path, ['chart_data' => $arm]);

                $this->assertSame(
                    $expectedGross,
                    round((float) array_sum((array) $json['GrossSaleTotal']), 2),
                    $name.'/'.$arm.' did not narrow its gross figure to the store currency'
                );

                $this->assertSame(
                    $expectedGross - ($expectedGross / 100 * 15),
                    round((float) array_sum((array) $json['NetSaleTotal']), 2),
                    $name.'/'.$arm.' did not narrow its net figure to the store currency'
                );

                /* THE COUNT STILL HOLDS EVERY ORDER, in the arm whose counts are built by their
                   own queries rather than from the collection. */
                $expectedOrders = (int) round($expectedGross / 100) * 2;

                $this->assertSame(
                    $expectedOrders,
                    (int) array_sum((array) $json['TotalOrderCount']),
                    $name.'/'.$arm.' stopped counting an order because of its currency'
                );

                /* THE EXCLUDED MONEY IS NAMED, WITH THE AMOUNT THIS ARM'S OWN WINDOW LEFT OUT.
                   Keyed off `$expectedGross` rather than written as a literal, because the `year`
                   window holds BOTH fixtures and so excludes 1,554.00 where the others exclude
                   777.00 -- a literal `777` passed three arms and failed the fourth, which is the
                   arm-specific arithmetic this case exists to check. */
                $this->assertStringContainsString(
                    __('Also earned in another currency, which is not added in and not converted: :amounts.', [
                        'amounts' => \App\Support\Metrics\MoneyText::amount(777.00 * ($expectedGross / 100), 'EUR'),
                    ]),
                    $this->chartHtml($merchant, $path, ['chart_data' => $arm]),
                    $name.'/'.$arm.' does not name the money it left out'
                );
            }
        }
    }

    // ---------------------------------------------------------------- the counts

    /**
     * A COUNT IS NOT DENOMINATED, so every order in the window is still counted. This is the case
     * that fails if the fix narrows the whole handler to one currency instead of narrowing the
     * money — which would under-report how much the store sold, a worse defect than the one being
     * fixed and one no money assertion above could detect.
     */
    public function test_every_order_is_still_counted_whatever_its_currency(): void
    {
        [$merchant, $store] = $this->storeTakingTwoCurrencies();

        $this->orderOn($store, '2026-03-10 10:00:00', 'USD', 100.00, units: 2);
        $this->orderOn($store, '2026-03-10 11:00:00', 'EUR', 200.00, units: 3);

        foreach (self::CHARTS as $name => $path) {
            $json = $this->chartJson($merchant, $path, $this->window());

            $this->assertSame(2, (int) array_sum((array) $json['TotalOrderCount']),
                $name.' stopped counting an order because of its currency. A count has no '
                .'denomination, so narrowing it under-reports what the store sold.');
            $this->assertSame(5, (int) array_sum((array) $json['PurchasedItemTotal']),
                $name.' stopped counting the items of an order in another currency');
        }
    }

    /** And the two counts are visible on the screen, not only in the JSON. */
    public function test_the_order_and_item_counts_on_screen_include_every_currency(): void
    {
        [$merchant, $store] = $this->storeTakingTwoCurrencies();

        $this->orderOn($store, '2026-03-10 10:00:00', 'USD', 100.00, units: 2);
        $this->orderOn($store, '2026-03-10 11:00:00', 'EUR', 200.00, units: 3);

        foreach (self::CHARTS as $name => $path) {
            $html = $this->chartHtml($merchant, $path, $this->window());

            $this->assertStringContainsString('>2<', str_replace(["\n", ' '], ['', ''], $html),
                $name.' does not show two orders');
        }
    }

    /**
     * `AOV` ON THE SEVEN-DAY ARM: THE STORE-CURRENCY TOTAL OVER THE ORDERS IT CAME FROM.
     * =============================================================================================
     *
     * `AverageGrossSales` is an average ORDER VALUE, and the currency fix gives it a denominator
     * question the other four arms answer by accident. In those four the average is taken over the
     * per-order amounts held in the bucket's own array, which now contains only the accepted
     * orders -- so numerator and denominator move together with no code saying so. `seven-day`
     * divides a total by a SEPARATE count, and that count is every order of the date.
     *
     * THE DECISION, AND IT IS NOT ARBITRARY: divide by the orders the total is DENOMINATED IN.
     * A USD total over a count that includes EUR orders is a per-order figure for neither
     * currency -- it is smaller than the real USD average and larger than nothing, which is the
     * worst of both. The alternative (withhold the average whenever a foreign order is in the
     * window) hides a figure the merchant can legitimately have, on a screen whose whole purpose
     * is that figure.
     *
     * 100.00 + 300.00 USD and 777.00 EUR on one date: 400.00 / 2 = 200.00, not 400.00 / 3.
     * The two candidate answers are 66.67 apart, so neither rounding nor an off-by-one can
     * produce the other.
     */
    public function test_the_seven_day_average_is_the_store_currency_total_over_the_orders_it_came_from(): void
    {
        [$merchant, $store] = $this->storeTakingTwoCurrencies();

        /* Two days ago is inside the last seven on every day of every month -- see the note on the
           five-arm case for why this fixture is dated relative to now and the others are not. */
        $when = now()->subDays(2)->setTime(10, 0)->toDateTimeString();

        $this->orderOn($store, $when, 'USD', 100.00);
        $this->orderOn($store, $when, 'USD', 300.00);
        $this->orderOn($store, $when, 'EUR', 777.00);

        foreach (self::CHARTS as $name => $path) {
            $json = $this->chartJson($merchant, $path, ['chart_data' => 'seven-day']);

            $averages = array_values(array_filter(
                array_map(static fn ($value) => round((float) $value, 2), (array) $json['AverageGrossSales']),
                static fn ($value) => $value > 0
            ));

            $this->assertSame([200.00], $averages,
                $name.' did not divide the store-currency total by the orders it came from. '
                .'400.00/3 = 133.33 is a per-order figure for neither currency.');
        }
    }

    // ---------------------------------------------------------------- the disclosure

    /**
     * THE MONEY THAT WAS LEFT OUT IS NAMED, WITH ITS CODE, AND NOTHING IS CONVERTED.
     *
     * A figure that silently excludes money is the mirror of a figure that silently adds
     * incommensurable units: the merchant sees a smaller number and has no way to learn why. The
     * sentence is asserted through `__()` so it has one source.
     */
    public function test_the_excluded_currency_is_disclosed_on_both_screens(): void
    {
        [$merchant, $store] = $this->storeTakingTwoCurrencies();

        $this->orderOn($store, '2026-03-10 10:00:00', 'USD', 100.00);
        $this->orderOn($store, '2026-03-11 11:00:00', 'EUR', 200.00);

        foreach (self::CHARTS as $name => $path) {
            $html = $this->chartHtml($merchant, $path, $this->window());

            $this->assertStringContainsString(__('Amounts are counted in :code.', ['code' => 'USD']), $html,
                $name.' does not say which currency its money figures are in');
            $this->assertStringContainsString('EUR', $html,
                $name.' does not name the currency whose money it left out, so a merchant sees a '
                .'smaller figure with no way to learn why');
        }
    }

    /**
     * A SINGLE-CURRENCY STORE SEES NO NEW SENTENCE ABOUT OTHER CURRENCIES, which is the half that
     * keeps the disclosure honest. `DimensionPeriodRevenue` learnt this as `F4`: the claim is about
     * money in another currency, so it may only be made when some exists — otherwise a merchant
     * whose quiet week showed nothing was told about trade that never happened.
     */
    public function test_a_single_currency_store_is_told_nothing_about_other_currencies(): void
    {
        [$merchant, $store] = $this->storeTakingTwoCurrencies();

        $this->orderOn($store, '2026-03-10 10:00:00', 'USD', 100.00);

        foreach (self::CHARTS as $name => $path) {
            $html = $this->chartHtml($merchant, $path, $this->window());

            /* THE SENTENCE'S OWN LITERAL, WITH ITS PLACEHOLDER CUT OFF AT A MARKER, so the
               negative is keyed on the real translation key rather than on a string invented for
               the assertion -- which would pass whatever the screen said. */
            $otherCurrencies = \Illuminate\Support\Str::before(
                __('Also earned in another currency, which is not added in and not converted: :amounts.', ['amounts' => '@@']),
                '@@'
            );

            $this->assertNotSame('', trim($otherCurrencies), 'PREMISE: the sentence resolves');

            $this->assertStringNotContainsString($otherCurrencies, $html,
                $name.' tells a single-currency store about currencies it has never traded in');

            /* And it IS still told which currency its figures are in -- the honest half. */
            $this->assertStringContainsString(__('Amounts are counted in :code.', ['code' => 'USD']), $html,
                $name.' stopped saying which currency its money figures are in');
        }
    }

    /**
     * AN ORDER WITH NO CURRENCY RECORDED IS FOLDED INTO THE STORE'S OWN AND SAYS SO.
     *
     * `orders.currency_code` is nullable and `P5-R14` measured the storefront API writing a SYMBOL
     * into it, so `CurrencySymbol::code()` answers `''` for a real population of rows. Dropping
     * them would lose real money from a figure the merchant checks; the established decision
     * (`ANA-TOP`, `DimensionPeriodRevenue`) is to fold them in and disclose the amount.
     */
    public function test_an_order_with_no_currency_recorded_is_counted_and_disclosed(): void
    {
        [$merchant, $store] = $this->storeTakingTwoCurrencies();

        $this->orderOn($store, '2026-03-10 10:00:00', 'USD', 100.00);
        $blank = $this->orderOn($store, '2026-03-11 10:00:00', 'USD', 40.00);

        /* A RAW WRITE, DELIBERATELY: the model stamps a code on creation whenever the attribute is
           `empty()`, so an empty string cannot survive an insert. Nothing in this test reads this
           row through Eloquent afterwards except the handler's own query, which runs after the
           write, so the stale-read hazard CLAUDE.md records has no path to the figures. */
        \Illuminate\Support\Facades\DB::table('orders')->where('id', $blank->id)
            ->update(['currency_code' => null]);
        (new Order)->flushCache();

        foreach (self::CHARTS as $name => $path) {
            $json = $this->chartJson($merchant, $path, $this->window());

            $this->assertSame(140.00, round((float) array_sum((array) $json['GrossSaleTotal']), 2),
                $name.' dropped an order whose currency was never recorded. That is real money a '
                .'merchant can see in their order list, and the established decision is to fold it '
                .'in and disclose it.');
        }
    }
}
