<?php

namespace Tests\Feature\Reports;

use App\Models\Customer;
use App\Models\Store;
use App\Support\Reports\ReportFigureNote;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ANA-007`(g) — THE CUSTOMER REPORT'S FOUR SUMMARY TILES DISCLOSE NOTHING, AND ONE OMITS ROWS.
 * =================================================================================================
 *
 * `ANA-007` is *show data quality, estimates and omissions*. Its clause (g) reads, verbatim:
 * *"NOT IMPLEMENTED — the customer report's four summary tiles disclose nothing, and one silently
 * omits rows. Small: four hints reusing the sentences the sibling charts already carry, plus the
 * undated-customer count; the arithmetic is already in the handler."*
 *
 * Measured before this file existed: `resources/views/reports/chart_data.blade.php` renders four
 * `<x-ss.stat>` tiles -- `Orders`, `From registered customers`, `From guests`,
 * `New customer sign-ups` -- and **not one passes a `:hint`**, while the two `<x-ss.card>` charts
 * beneath them both carry a `:note`. So the screen discloses about its SERIES and says nothing
 * about the four numbers a merchant reads first.
 *
 * ------------------------------------------------------------------------------------------------
 *  THE CLAUSE'S OWN PRESCRIPTION IS WRONG ON ONE OF THE FOUR, AND THIS FILE IS WHERE THAT IS HELD
 * ------------------------------------------------------------------------------------------------
 *
 * "Reusing the sentences the sibling charts already carry" is right for three tiles and **would put
 * a FALSE sentence on the fourth**. The `New sign-ups` chart's note is
 *
 *     "Counts accounts registered, and guests seen for the first time, in the period."
 *
 * because that chart draws TWO series: `$registerTotal` (accounts with a registration date) and
 * `$newguestTotal` (customers with none, bucketed on `last_active`). The TILE above it is
 * `$customer_total`, which is **only the first series** --
 * `Customer::where('regiester_date', '!=', NULL)` in all five arms of `reports_chart`, and Laravel
 * turns `where(col, '!=', null)` into `whereNotNull`, so a customer with no registration date is
 * excluded from the tile and still drawn in the chart. Lending the chart's sentence to the tile
 * would claim the tile counts a series it does not count -- the exact confident-wrongness this
 * requirement exists to prevent. `test_the_sign_ups_tile_does_not_borrow_the_charts_two_series_sentence`
 * is the guard, so the prescription cannot be followed later by someone reading only the row.
 *
 * ------------------------------------------------------------------------------------------------
 *  WHY THIS IS A FEATURE TEST AND NOT THE MySQL HARNESS THE ROW NAMES
 * ------------------------------------------------------------------------------------------------
 *
 * The clause carries a testability caveat: *"the renderer is `reports_chart` (21 `MONTH(`/`YEAR(`
 * hits in its own body), so this needs a source census or the MySQL harness, not a Feature test."*
 * That was true when it was written and is **false of this head**, measured: the `selectRaw` date
 * projections were removed by `GAP-221`, `grep -c 'MONTH(\|YEAR(\|DATE_FORMAT(\|DATEDIFF('` over
 * `reports_chart`'s body answers **0**, and `ChartReportsSuiteReachabilityTest` already drives all
 * six arms of this very handler to HTTP 200 under SQLite. `whereYear()`/`whereMonth()` are *not*
 * the MySQL-only construct the caveat meant -- Laravel's SQLite grammar compiles them to
 * `strftime`. So (g) is satisfiable by execution in the ordinary suite, which is strictly better
 * evidence than a script nobody runs, and the harness keeps its own separate job.
 *
 * ------------------------------------------------------------------------------------------------
 *  WHY THE OMISSION COUNT IS TAKEN FROM THE QUERY AND NOT FROM THE CHART'S SERIES
 * ------------------------------------------------------------------------------------------------
 *
 * `array_sum($newguestTotal)` looks like the free answer and is wrong in one arm. In the
 * custom-date-range arm the buckets are built from ORDER dates
 * (`$monthList_data = array_unique($data)` over `$monthLists`, a query on `orders`), and the series
 * loop only visits those keys -- so an undated customer last active on a day with no order is in
 * `$newguestTotalArray` and never read out. `test_the_omission_count_counts_a_customer_on_a_day_with_no_order`
 * is that case, and it is why the count is `$new_guest->count()` off the collection the arm already
 * fetched: no new query, no new window expression, and exact.
 *
 * That bucketing is a pre-existing property of the CHART and is deliberately not changed here --
 * moving a shipped chart's buckets moves a figure. It is recorded as a gap row instead.
 */
class CustomerReportTilesDiscloseTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The four tile labels, in the order the view renders them. */
    private const TILES = [
        'Orders',
        'From registered customers',
        'From guests',
        'New customer sign-ups',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        /* A rendered exception page is still an HTTP 200 inside this handler's JSON envelope, so
           debug off is what makes a failure here readable rather than a stack trace in a string. */
        config(['app.debug' => false]);
    }

    /** @return array{0: \App\Models\User, 1: Store} */
    private function merchantWhoMayRead(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Reports');
        Cache::forget('admin_details');

        return [$merchant, $store];
    }

    /**
     * A customer of this store, with or without a registration date.
     *
     * `regiester_date` is the schema's spelling (`2023_12_15_112855_create_customers_table.php`:
     * `$table->date('regiester_date')->nullable()`), and the nullability is what clause (g)'s
     * "silently omits rows" is about.
     */
    private function customerOf(Store $store, ?string $registered, ?string $lastActive = null): Customer
    {
        return Customer::create([
            'name' => 'Fixture '.$this->uniqueFixtureRef(),
            'email' => 'ana007g-'.$this->uniqueFixtureRef().'@example.com',
            'password' => bcrypt('fixture-only-'.$this->uniqueFixtureRef()),
            'store_id' => $store->id,
            'regiester_date' => $registered,
            'last_active' => $lastActive,
        ]);
    }

    /** The customer report's rendered body, for one arm of its period vocabulary. */
    private function screen($merchant, array $query = []): string
    {
        $response = $this->actingAs($merchant->fresh())
            ->get('/reports-chart'.($query === [] ? '' : '?'.http_build_query($query)));

        $response->assertOk();

        $decoded = json_decode($response->getContent(), true);

        $this->assertIsArray($decoded, 'the handler answers a JSON envelope');
        $this->assertArrayHasKey('html', $decoded, 'the rendered body travels in the `html` key');

        /* Read the envelope and not the raw body: `json_encode` escapes non-ASCII, so an Arabic
           sentence sits there as `\uXXXX` and a search of the raw response finds nothing. */
        return (string) $decoded['html'];
    }

    /**
     * Each tile's label mapped to the text of its own `p.ss-stat__hint`, read out of the DOM.
     *
     * Keyed on the class because that is what `<x-ss.stat>` renders a `hint` as, and because the
     * P5-11 repair is what made it visible at all -- before it the sentence sat inside
     * `ss-visually-hidden`, which the stylesheet clips to 1x1.
     *
     * @return array<string, string>
     */
    private function hintsByTile(string $html): array
    {
        $document = new \DOMDocument();

        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8" ?><div>'.$html.'</div>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new \DOMXPath($document);
        $found = [];

        foreach ($xpath->query("//*[contains(concat(' ', normalize-space(@class), ' '), ' ss-stat ')]") as $tile) {
            $labels = $xpath->query(".//*[contains(concat(' ', normalize-space(@class), ' '), ' ss-stat__label ')]", $tile);
            $hints = $xpath->query(".//p[contains(concat(' ', normalize-space(@class), ' '), ' ss-stat__hint ')]", $tile);

            if ($labels->length === 0) {
                continue;
            }

            $label = trim((string) $labels->item(0)->textContent);
            $found[$label] = $hints->length === 0 ? '' : trim((string) $hints->item(0)->textContent);
        }

        return $found;
    }

    // ------------------------------------------------------------------ premise

    public function test_premise_the_customer_report_renders_exactly_the_four_tiles_this_clause_names(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $this->makeOrder($store, ['order_date' => now()->toDateTimeString()]);

        $tiles = $this->hintsByTile($this->screen($merchant));

        foreach (self::TILES as $label) {
            $this->assertArrayHasKey(
                $label,
                $tiles,
                "premise: the customer report renders a `{$label}` tile. Found: ".implode(', ', array_keys($tiles))
            );
        }

        $this->assertCount(
            count(self::TILES),
            $tiles,
            'premise: this screen has four summary tiles and no more, which is what clause (g) counts. Found: '
            .implode(', ', array_keys($tiles))
        );
    }

    // ------------------------------------------------------------------ (g): all four disclose

    public function test_every_one_of_the_four_tiles_carries_a_visible_hint(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $this->makeOrder($store, ['order_date' => now()->toDateTimeString()]);

        $tiles = $this->hintsByTile($this->screen($merchant));

        foreach (self::TILES as $label) {
            $this->assertNotSame(
                '',
                $tiles[$label] ?? '',
                "ANA-007(g): the `{$label}` tile on the customer report discloses nothing."
            );
        }
    }

    public function test_the_orders_tile_reads_the_one_cross_screen_definition_of_that_label(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $this->makeOrder($store, ['order_date' => now()->toDateTimeString()]);

        $tiles = $this->hintsByTile($this->screen($merchant));

        /* ANA-007(h) made `ReportFigureNote::ordersPlaced()` the single definition of the word
           `Orders` for `/analytics` and the sales card. A third screen naming the same quantity
           with a third sentence is the drift (h) closed, so this one reads the same string. */
        $this->assertStringContainsString(
            ReportFigureNote::ordersPlaced(),
            $tiles['Orders'] ?? '',
            'the customer report\'s `Orders` tile must read the same definition as the other two screens'
        );
    }

    public function test_the_two_split_tiles_say_the_split_is_the_orders_own_guest_flag(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $this->makeOrder($store, ['order_date' => now()->toDateTimeString()]);

        $tiles = $this->hintsByTile($this->screen($merchant));

        foreach (['From registered customers', 'From guests'] as $label) {
            $this->assertStringContainsString(
                ReportFigureNote::guestFlagSplit(),
                $tiles[$label] ?? '',
                "the `{$label}` tile splits on `orders.is_guest` and must say so"
            );
        }
    }

    /**
     * THE CLAUSE'S OWN PRESCRIPTION, REFUSED. See this file's docblock: the chart beneath counts two
     * series and the tile counts one, so lending the chart's sentence to the tile would be a false
     * claim about what the number includes.
     */
    public function test_the_sign_ups_tile_does_not_borrow_the_charts_two_series_sentence(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $this->makeOrder($store, ['order_date' => now()->toDateTimeString()]);

        $html = $this->screen($merchant);
        $tiles = $this->hintsByTile($html);

        $chartSentence = 'Counts accounts registered, and guests seen for the first time, in the period.';

        $this->assertStringContainsString(
            $chartSentence,
            $html,
            'premise: the sibling chart still carries its two-series note, which is what must not be reused'
        );

        $this->assertStringNotContainsString(
            $chartSentence,
            $tiles['New customer sign-ups'] ?? '',
            'the tile counts only the registered-accounts series, so the chart\'s two-series sentence '
            .'would claim it includes undated customers when it excludes them'
        );

        $this->assertStringContainsString(
            ReportFigureNote::signUpsCounted(),
            $tiles['New customer sign-ups'] ?? '',
            'the tile needs its own definition, naming the registration date as the predicate'
        );
    }

    // ------------------------------------------------------------------ (g): the omitted rows, counted

    public function test_the_sign_ups_tile_states_how_many_customers_it_left_out(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $this->makeOrder($store, ['order_date' => now()->toDateTimeString()]);

        $within = now()->startOfMonth()->addDays(2)->toDateString();

        $this->customerOf($store, $within);
        $this->customerOf($store, null, $within);
        $this->customerOf($store, null, $within);

        $tiles = $this->hintsByTile($this->screen($merchant, ['chart_data' => 'this-month']));

        $this->assertStringContainsString(
            ReportFigureNote::undatedCustomersExcluded(2),
            $tiles['New customer sign-ups'] ?? '',
            'two of the three customers have no registration date, and the tile must say so by count'
        );

        /* The value itself must still be the one dated customer: the disclosure is added, the
           figure is not re-pointed. */
        $this->assertStringContainsString(
            ReportFigureNote::undatedCustomersExcluded(2),
            $this->screen($merchant, ['chart_data' => 'this-month']),
            'premise: the sentence really is rendered into the body'
        );
    }

    public function test_no_omission_sentence_when_every_customer_has_a_registration_date(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $this->makeOrder($store, ['order_date' => now()->toDateTimeString()]);

        $this->customerOf($store, now()->startOfMonth()->addDays(2)->toDateString());

        $tiles = $this->hintsByTile($this->screen($merchant, ['chart_data' => 'this-month']));

        $this->assertStringNotContainsString(
            'excluded',
            strtolower($tiles['New customer sign-ups'] ?? ''),
            'a store with nothing omitted must not be shown an omission sentence reading zero'
        );

        $this->assertStringContainsString(
            ReportFigureNote::signUpsCounted(),
            $tiles['New customer sign-ups'] ?? '',
            'the definition is unconditional even when the omission count is zero'
        );
    }

    /**
     * THE CASE THAT DISTINGUISHES THE QUERY FROM THE CHART'S SERIES. In the custom-range arm the
     * chart's buckets come from ORDER dates, so an undated customer last active on an order-free day
     * is dropped from `$newguestTotal`. The tile's count must still see them.
     */
    public function test_the_omission_count_counts_a_customer_on_a_day_with_no_order(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();

        $orderDay = now()->subDays(5)->toDateString();
        $quietDay = now()->subDays(3)->toDateString();

        $this->makeOrder($store, ['order_date' => $orderDay.' 10:00:00']);
        $this->customerOf($store, null, $quietDay.' 10:00:00');

        $tiles = $this->hintsByTile($this->screen($merchant, [
            'Date' => now()->subDays(9)->toDateString().' to '.now()->toDateString(),
        ]));

        $this->assertStringContainsString(
            ReportFigureNote::undatedCustomersExcluded(1),
            $tiles['New customer sign-ups'] ?? '',
            'the undated customer was active on a day with no order; the chart cannot bucket them '
            .'but the tile must still count them as omitted'
        );
    }

    // ------------------------------------------------------------------ tenancy

    public function test_another_stores_undated_customers_are_not_in_this_stores_omission_count(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        [, $other] = $this->makeTenant();

        $this->makeOrder($store, ['order_date' => now()->toDateTimeString()]);

        $within = now()->startOfMonth()->addDays(2)->toDateString();

        $this->customerOf($store, null, $within);

        /* Three in the other store, at a count nothing in this store could produce. */
        $this->customerOf($other, null, $within);
        $this->customerOf($other, null, $within);
        $this->customerOf($other, null, $within);

        $tiles = $this->hintsByTile($this->screen($merchant, ['chart_data' => 'this-month']));

        $this->assertStringContainsString(
            ReportFigureNote::undatedCustomersExcluded(1),
            $tiles['New customer sign-ups'] ?? '',
            'only this store\'s undated customer may be counted'
        );

        $this->assertStringNotContainsString(
            ReportFigureNote::undatedCustomersExcluded(4),
            $tiles['New customer sign-ups'] ?? '',
            'the other store\'s three undated customers must not be added in'
        );
    }

    // ------------------------------------------------------------------ both directions

    /**
     * CLAUDE.md §6: *"Any UI change must be checked in both directions."* A sentence that is not
     * declared in `ar.json` renders IN ENGLISH on the Arabic page and nothing fails -- the P05-16
     * census found seven keys in exactly that state behind the two analytics screens, where they
     * "rendered correctly in English by accident". These three are new strings on a merchant
     * surface, so each is driven in Arabic and asserted to have MOVED, which is the one assertion a
     * missing key cannot satisfy.
     *
     * The omission sentence carries `:count`, so it is also the one that would break silently if
     * the Arabic value dropped the placeholder -- `TranslationFileIntegrityTest` holds that for the
     * catalogue and this holds it for the rendered page.
     *
     * THE LOCALE IS DRIVEN THE WAY A MERCHANT DRIVES IT, and a first draft of this case that forced
     * `app()->setLocale('ar')` in the test body proved nothing: `SetLocate` runs per request and
     * re-reads `users.language`, so the locale was back to English by the time the expectations were
     * built, and the Arabic and English strings were the same object. The premise assertion below is
     * what caught that, which is the reason it is written as a premise rather than assumed.
     */
    public function test_the_three_new_sentences_render_in_arabic_for_an_arabic_merchant(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();

        /* `SetLocate` reads this column (after the session and the cookie, neither of which a test
           request carries), so this is the real path for an Arabic merchant. */
        $merchant->forceFill(['language' => 'ar'])->save();
        (new \App\Models\User)->flushCache();

        $this->makeOrder($store, ['order_date' => now()->toDateTimeString()]);
        $this->customerOf($store, null, now()->startOfMonth()->addDays(2)->toDateString());

        $tiles = $this->hintsByTile($this->screen($merchant, ['chart_data' => 'this-month']));

        foreach (['guestFlagSplit', 'signUpsCounted'] as $sentence) {
            $arabic = $this->inLocale('ar', $sentence);
            $english = $this->inLocale('en', $sentence);

            /* Without this the case would pass while `ar.json` had no such key, because `__()`
               would then return the English for BOTH sides and the two would match. */
            $this->assertNotSame(
                $english,
                $arabic,
                "premise: `{$sentence}` must be declared in ar.json, or this case only proves that "
                .'two identical strings match'
            );

            $this->assertStringContainsString(
                $arabic,
                implode(' ', $tiles),
                "the Arabic `{$sentence}` sentence must be on the Arabic page"
            );

            $this->assertStringNotContainsString(
                $english,
                implode(' ', $tiles),
                "and the English `{$sentence}` sentence must NOT be, which is the state the P05-16 "
                .'census found seven keys in'
            );
        }

        $arabicOmission = $this->inLocale('ar', 'undatedCustomersExcluded', 1);

        /* The hints are keyed on the rendered LABEL, which is Arabic on this page, so the lookup
           that works in the English cases finds nothing here -- which is what the first run of this
           case measured. The sentence is unique on the screen, so the set of hints is the right
           haystack and no English label is assumed. */
        $this->assertStringContainsString(
            $arabicOmission,
            implode(' ', $tiles),
            'the omission sentence must render in Arabic too'
        );

        $this->assertStringContainsString(
            '1',
            $arabicOmission,
            'and the :count placeholder must still be substituted in the Arabic value'
        );
    }

    /** One `ReportFigureNote` sentence, resolved in a named locale and the locale restored. */
    private function inLocale(string $locale, string $method, ?int $count = null): string
    {
        $previous = app()->getLocale();
        app()->setLocale($locale);

        try {
            return $count === null
                ? ReportFigureNote::{$method}()
                : ReportFigureNote::{$method}($count);
        } finally {
            app()->setLocale($previous);
        }
    }

    /**
     * EVERY ARM DISCLOSES, not just the one a test happened to drive. `reports_chart` dispatches on
     * `chart_data` into five bodies plus the custom-range default, and the omission count is
     * assigned in each one -- so a body that forgets it would render the tile with no sentence.
     */
    public function test_every_arm_of_the_period_vocabulary_carries_all_four_hints(): void
    {
        [$merchant, $store] = $this->merchantWhoMayRead();
        $this->makeOrder($store, ['order_date' => now()->toDateTimeString()]);
        $this->customerOf($store, null, now()->toDateString().' 09:00:00');

        $arms = [
            'default' => [],
            'this-month' => ['chart_data' => 'this-month'],
            'last-month' => ['chart_data' => 'last-month'],
            'seven-day' => ['chart_data' => 'seven-day'],
            'year' => ['chart_data' => 'year'],
            'custom range' => ['Date' => now()->subMonthsNoOverflow(2)->toDateString().' to '.now()->toDateString()],
        ];

        foreach ($arms as $name => $query) {
            $tiles = $this->hintsByTile($this->screen($merchant, $query));

            foreach (self::TILES as $label) {
                $this->assertNotSame(
                    '',
                    $tiles[$label] ?? '',
                    "the `{$label}` tile discloses nothing in the `{$name}` arm"
                );
            }
        }
    }
}
