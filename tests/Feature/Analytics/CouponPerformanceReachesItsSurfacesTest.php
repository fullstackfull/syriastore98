<?php

namespace Tests\Feature\Analytics;

use App\Models\Store;
use App\Models\User;
use App\Support\Metrics\MerchantAnalyticsFigures;
use App\Support\Metrics\PlatformAnalyticsFigures;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P05-10` / `P5-5` — THE COUPON REPORT ON THE SCREENS A READER CAN ACTUALLY REACH.
 * =================================================================================================
 *
 * `CouponPerformanceIsTheSameFigureGroupedTest` is the arithmetic: the rows add up to the total,
 * each one reports the money rather than the configured rate, a fan-out is one order, and another
 * store's identically-named coupon stays out. This file asks the four questions a screen has that
 * an aggregator does not — who can open it, whether the rows are printed, whether they are printed
 * in the reader's own language, and whether the download says the same thing.
 *
 * THAT SPLIT IS THE WHOLE LESSON OF THE ROW NEXT DOOR. `P05-02`(2) / `P05-03`(d) / `P05-04` each
 * recorded five metrics "computed by a class nothing instantiates", every one with a passing
 * verification test, for as long as they reached nobody: *"their definitions have been verified
 * against a class and never against the product."* A coupon figure with a green arithmetic suite and
 * no surface would be the sixth.
 *
 * THE WITHHELD STATE IS ASSERTED AS CAREFULLY AS THE SHOWN ONE, and is the likelier of the two in
 * production. A store whose coupon records cannot vouch for the whole period gets no rows and the
 * reason — never a zero, because a `0.00` beside a coupon code is the claim *this coupon discounted
 * nothing* and in that state there is no period in which it could be checked. A case that only
 * drove the happy path would pass against a panel that silently printed zeros for every coupon in a
 * store with no reliable history.
 *
 * ARABIC IS ASSERTED AS ARABIC. `__()` returns its own key, so comparing the page against
 * `__('Coupon performance')` is satisfied by the ENGLISH heading on the Arabic page — and the locale
 * is set on the user's own `language` column, because `SetLocate` re-reads it from there on every
 * panel request and overwrites anything `app()->setLocale()` did.
 */
final class CouponPerformanceReachesItsSurfacesTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const MERCHANT_URI = '/analytics';

    private const OPERATOR_URI = '/platform/analytics';

    /** The heading, in English and in the Arabic `ar.json` really declares. */
    private const HEADING_EN = 'Coupon performance';

    private const HEADING_AR = 'أداء الكوبونات';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        /*
         * FREEZE THE CLOCK TO THE FIXTURE'S OWN `now()`. The figure helpers below inject
         * `$this->now()`, but the HTTP screens and downloads resolve their window from
         * `CarbonImmutable::now()` (the `$now === null` branch of `forStore()`/`forPlatform()`),
         * so without this the seeded redemptions two days before a FIXED 2026-11-20 drift out of
         * "last 30 days" as the real wall clock advances -- the ANA-005 date-rot hazard CLAUDE.md
         * §3 records, which reads as a money regression on a correct product. Pinning the global
         * clock makes both paths share one "now" and makes the withheld-state case empty for its
         * real reason (incomplete records) rather than by accident of the date.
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
        return CarbonImmutable::parse('2026-11-20 12:00:00');
    }

    /**
     * A STORE WHOSE COUPON RECORDS ARE COMPLETE, which is what it takes to see any row at all.
     *
     * `CouponRedemptionCoverage` derives completeness from the data: a store is complete when no
     * DISCOUNTED order lacks a coupon-detail row. So the fixture writes `coupon_price` only on
     * orders it also gives a detail row — an order with a discount and no record is precisely what
     * makes the figure non-authoritative, and the withheld case below creates one deliberately.
     *
     * @return array{0: User, 1: Store}
     */
    private function storeWithCompleteCouponRecords(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $this->redeem($store, 'SPRING', money: 22.00, rate: 10.0);
        $this->redeem($store, 'SPRING', money: 18.00, rate: 10.0);
        $this->redeem($store, 'WELCOME', money: 5.00, rate: 5.0);

        return [User::find($merchant->id), $store];
    }

    /** One discounted order with its redemption record, inside the recent window. */
    private function redeem(Store $store, string $code, float $money, float $rate): void
    {
        $order = $this->makeOrder($store, [
            'order_date' => $this->now()->subDays(2),
            'coupon_price' => $money,
            'currency_code' => 'USD',
        ]);

        DB::table('order_coupon_details')->insert([
            'order_id' => $order->id,
            'coupon_id' => crc32($code) % 1000,
            'coupon_name' => $code,
            'coupon_code' => $code,
            'coupon_discount_type' => 'percentage',
            'coupon_discount_number' => $rate,
            'coupon_discount_amount' => $rate,
            'applied_discount_amount' => $money,
            'coupon_final_amount' => 0.0,
            'created_at' => $this->now()->subDays(2),
            'updated_at' => $this->now()->subDays(2),
        ]);
    }

    /** @return array<string, mixed> */
    private function merchantPanel(Store $store): array
    {
        return MerchantAnalyticsFigures::forStore((int) $store->id, 'USD', $this->now())['couponPerformance'];
    }

    /** @return array<string, mixed> */
    private function operatorPanel(): array
    {
        return PlatformAnalyticsFigures::forPlatform($this->now())['couponPerformance'];
    }

    /**
     * `label => amount`, isolates stripped from BOTH, so a case can name one coupon.
     *
     * THE LABEL NEEDS STRIPPING TOO AND THAT IS NOT A TEST CONVENIENCE. The cross-tenant row
     * appends "used by N store(s)" after an em dash, and `MoneyText::isolate()` wraps the N in
     * U+2066..U+2069 because a Western-digit number between punctuation and Arabic text reorders
     * without it. The campaign-traffic precedent does NOT isolate its own store count -- correctly,
     * because there the count is a cell of its own with no neighbouring punctuation -- so the two
     * really do differ, by position rather than by accident. A case comparing against the bare
     * sentence fails with an invisible diff, which is how this one first failed.
     */
    private function rowsOf(array $panel): array
    {
        $rows = [];

        foreach ($panel['rows'] ?? [] as $row) {
            $rows[self::plain((string) $row['label'])] = self::plain((string) $row['count']);
        }

        return $rows;
    }

    /** `FigureCsv::plain()`'s removal, which is what the download does to the same strings. */
    private static function plain(string $text): string
    {
        return trim(str_replace(["\u{2066}", "\u{2067}", "\u{2068}", "\u{2069}"], '', $text));
    }

    /*
     * ---------------------------------------------------------------------------------------
     * Premise
     * ---------------------------------------------------------------------------------------
     */

    /**
     * PREMISE: both facades answer, and the rows really carry the per-coupon money.
     *
     * Without this every rendering case below is satisfiable by a page printing a heading over an
     * empty table, which is exactly how five metrics spent three requirement rows being
     * "implemented".
     */
    public function test_premise_both_facades_answer_with_the_per_coupon_money(): void
    {
        [, $store] = $this->storeWithCompleteCouponRecords();

        $merchant = $this->rowsOf($this->merchantPanel($store));

        $this->assertArrayHasKey('SPRING', $merchant,
            'the merchant panel has no row for a coupon this store really redeemed twice.');

        $this->assertStringContainsString('40.00', $merchant['SPRING'],
            'SPRING discounted 22.00 and 18.00, so its row must state 40.00 -- the money actually '
            . 'deducted, which the owner ruled on 2026-12-13 is the authoritative figure.');

        $this->assertStringContainsString('5.00', $merchant['WELCOME'] ?? '',
            'the second coupon is missing or its money is attributed to the first.');

        $this->assertNotEmpty($this->operatorPanel()['rows'],
            'the operator panel produces no rows for a platform whose only store redeemed three '
            . 'coupons. `P05-14` is "the SAME metrics across tenants".');
    }

    /**
     * PREMISE: the panel states a period and a disclosure, in both scopes.
     *
     * A figure that dropped its caveat reads as an improvement and is a regression. The coverage
     * caveat is the one that matters here: it is what says this figure is not the authoritative
     * answer the owner's F134/F135 review would make it.
     */
    public function test_premise_the_panel_states_a_period_and_a_disclosure(): void
    {
        [, $store] = $this->storeWithCompleteCouponRecords();

        foreach ([['the merchant', $this->merchantPanel($store)], ['the operator', $this->operatorPanel()]] as [$who, $panel]) {
            $this->assertNotSame('', trim((string) $panel['period']),
                "{$who} coupon panel states no period.");

            $this->assertNotSame('', trim((string) $panel['hint']),
                "{$who} coupon panel carries no disclosure, so a per-coupon money figure is shown "
                . 'with nothing said about what its records can vouch for.');
        }
    }

    /*
     * ---------------------------------------------------------------------------------------
     * The screens
     * ---------------------------------------------------------------------------------------
     */

    public function test_the_merchant_screen_prints_the_panel_and_its_rows(): void
    {
        [$merchant, $store] = $this->storeWithCompleteCouponRecords();

        $html = $this->actingAs($merchant->fresh())->get(self::MERCHANT_URI)->assertStatus(200)->getContent();

        $this->assertStringContainsString(self::HEADING_EN, $html,
            'the merchant screen does not print the coupon panel, so the figure reaches no reader.');

        $this->assertStringContainsString('<th scope="row">SPRING</th>', $html,
            'the coupon row does not carry its code as a row header, so a screen reader announces '
            . 'the amount with no indication of which coupon took it off.');

        $this->assertNotNull($store->id);
    }

    public function test_the_merchant_screen_prints_the_panel_in_arabic(): void
    {
        [$merchant, $store] = $this->storeWithCompleteCouponRecords();
        $merchant->language = 'ar';
        $merchant->save();

        $html = $this->actingAs($merchant->fresh())->get(self::MERCHANT_URI)->assertStatus(200)->getContent();

        $this->assertStringContainsString(self::HEADING_AR, $html,
            'the Arabic merchant screen prints the English heading. A missing __() key renders the '
            . 'key itself with no error, which no status assertion can see.');

        $this->assertStringContainsString('<th scope="row">SPRING</th>', $html,
            'the coupon CODE is data and must not be translated away.');

        $this->assertNotNull($store->id);
    }

    public function test_the_operator_screen_prints_the_panel_in_both_languages(): void
    {
        $this->storeWithCompleteCouponRecords();

        $operator = $this->makePlatformAdmin();

        foreach (['en' => self::HEADING_EN, 'ar' => self::HEADING_AR] as $locale => $heading) {
            $operator->language = $locale;
            $operator->save();

            $html = $this->actingAs($operator->fresh())->get(self::OPERATOR_URI)->assertStatus(200)->getContent();

            $this->assertStringContainsString($heading, $html,
                "the {$locale} operator screen does not print the coupon panel.");
        }
    }

    /**
     * A COUPON CODE USED BY TWO STORES SAYS SO, ON THE OPERATOR'S SCREEN ONLY.
     *
     * `coupons` is per store, so two tenants can each own `SPRING`, and a grouped row merges them.
     * `D-N42` settled the identical question for campaign traffic: a cross-tenant row says how many
     * stores it covers. The merchant's own panel must NOT say it — one store is always one store,
     * and the note would be noise that reads as a warning.
     */
    public function test_a_code_used_by_two_stores_says_so_across_tenants_and_not_on_one_store(): void
    {
        [, $mine] = $this->storeWithCompleteCouponRecords();

        [, $theirs] = $this->makeTenant();
        $this->redeem($theirs, 'SPRING', money: 7.00, rate: 10.0);

        $operatorRows = array_keys($this->rowsOf($this->operatorPanel()));
        $shared = array_values(array_filter($operatorRows, static fn (string $l): bool => str_starts_with($l, 'SPRING')));

        $this->assertNotSame([], $shared, 'the shared code is absent from the operator panel.');

        $this->assertStringContainsString(__('used by :count store(s)', ['count' => '2']), $shared[0],
            'a coupon code two stores used is reported as one row with no indication that it covers '
            . 'two campaigns, which is what `D-N42` decided must not happen.');

        $this->assertSame(['SPRING', 'WELCOME'], array_keys($this->rowsOf($this->merchantPanel($mine))),
            "the merchant's own panel carries the cross-tenant store note, which is noise on a "
            . 'screen where the answer is always one store -- and it reads as a warning.');

        $this->assertNotNull($theirs->id);
    }

    /*
     * ---------------------------------------------------------------------------------------
     * The withheld state, which is the likelier one
     * ---------------------------------------------------------------------------------------
     */

    /**
     * A STORE WHOSE RECORDS CANNOT VOUCH FOR THE PERIOD GETS THE REASON, NOT ZEROS.
     *
     * The fixture makes the condition rather than mocking it: a DISCOUNTED order with no
     * coupon-detail row is exactly what `P4-F134` produced and exactly what
     * `CouponRedemptionCoverage` reads to decide a store is incomplete.
     */
    public function test_a_store_with_unreliable_records_gets_the_reason_rather_than_zeros(): void
    {
        [$merchant, $store] = $this->storeWithCompleteCouponRecords();

        /* The `P4-F134` shape: a discount recorded on the order and no redemption row at all. */
        $this->makeOrder($store, [
            'order_date' => $this->now()->subDay(),
            'coupon_price' => 40.00,
            'currency_code' => 'USD',
        ]);

        $panel = $this->merchantPanel($store);

        $this->assertSame([], $panel['rows'],
            'a store whose coupon records are incomplete is shown per-coupon amounts as if they '
            . 'were complete. The rows would be a subset presented as the whole.');

        $this->assertStringContainsString(__('are not reconstructed'), $panel['hint'],
            'the panel is empty and does not say why, so it reads as a product that does not '
            . 'compute coupon performance rather than as records that cannot vouch for it.');

        $html = $this->actingAs($merchant->fresh())->get(self::MERCHANT_URI)->assertStatus(200)->getContent();

        $this->assertStringContainsString(__('Not available'), $html,
            'the withheld panel must print the words; an empty table reads as a broken page.');

        $this->assertStringNotContainsString('<th scope="row">SPRING</th>', $html,
            'a coupon row survived into the withheld state, so some rows are shown under a '
            . 'disclosure that says none can be.');
    }

    /*
     * ---------------------------------------------------------------------------------------
     * The download
     * ---------------------------------------------------------------------------------------
     */

    public function test_both_downloads_carry_the_panel_and_its_rows(): void
    {
        [$merchant, $store] = $this->storeWithCompleteCouponRecords();

        $mine = $this->actingAs($merchant->fresh())->get('/analytics/export')->assertStatus(200)->getContent();

        $this->assertStringContainsString(self::HEADING_EN, $mine,
            'the merchant download does not name the coupon panel, so the screen and the file '
            . 'disagree about what this product reports.');

        $this->assertMatchesRegularExpression('/SPRING.*40\.00/u', $mine,
            'the file names the coupon and not its money, so it states a heading over nothing.');

        $operator = $this->makePlatformAdmin();
        $theirs = $this->actingAs($operator->fresh())->get('/platform/analytics/export')->assertStatus(200)->getContent();

        $this->assertStringContainsString(self::HEADING_EN, $theirs,
            'the operator download does not name the coupon panel.');

        $this->assertNotNull($store->id);
    }
}
