<?php

namespace Tests\Feature\Merchant;

use App\Models\AnalyticsReportSchedule;
use App\Models\Setting;
use App\Models\Utility;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * GAP-531 / J183 — THE TIME FORMAT PREFERENCE NOW DOES SOMETHING.
 * =================================================================================================
 *
 * THE OWNER'S RULING, VERBATIM (`J183`): "Remove the redundant nonfunctional tax display control
 * while preserving the working `price_type`/`shop_price` behaviour. **Implement the declared time
 * format preference correctly.**"
 *
 * WHAT WAS WRONG. `setting/system_setting.blade.php` offers three time formats (`g:i A`, `g:i a`,
 * `H:i`), `SettingController::SystemSettings()` stores the choice and `defaultSetting()` seeds
 * `g:i A` into every store — and **`Utility::timeFormat()` did not exist.** Measured before this
 * change: zero occurrences of `timeFormat` in `app/`, `resources/views/` or `packages/workdo/`, and
 * nothing anywhere formatted a time with the value. A merchant could choose the 24-hour clock, save
 * it, and every time in the panel stayed on whatever literal the view had been written with.
 *
 * WHAT "CORRECTLY" MEANS HERE, AND WHY IT IS NOT JUST A `date()` CALL:
 *
 *   - IT IS THE SIBLING OF `dateFormat()`, not a second implementation. `Utility::timeFormat()`
 *     reads the name through `GetValueByName()` and hands it to `formatMomentForLocale()`, so a
 *     time gets Carbon's `translatedFormat()` for free. That matters for the two 12-hour formats:
 *     `date('g:i A')` emits a Latin `PM` inside a right-to-left line, which is the defect
 *     `P2.5-PKG-M` fixed for dates and would have been reintroduced for times by a `date()` call.
 *   - A MISSING OR EMPTY SETTING FALLS BACK TO THE SHIPPED DEFAULT rather than to an empty string.
 *     `formatMomentForLocale('')` answers `''`, so a store with no row would have printed a blank
 *     cell where a time used to be. `defaultSetting()` seeds `g:i A`, and that is the fallback.
 *   - THE RENDER SITES ARE REAL. A formatter nothing calls leaves the control exactly as
 *     nonfunctional as it was, which is the thing being repaired. Three panel sites printed a
 *     hardcoded clock and now print the merchant's choice; `test_no_panel_view_prints_a_hardcoded_
 *     clock_any_more` is the census, with comments stripped so this file's own prose about `H:i`
 *     cannot satisfy or break it (`CLAUDE.md` §3).
 *
 * AND TWO OF THE THREE WERE ALSO IGNORING `site_date_format`, which is a second finding the same
 * census produced: `finance/index` and `finance/withdrawals` printed `Y-m-d H:i` whole, so the
 * date half contradicted the Date Format control's own instruction ("The pattern every date in
 * this panel is printed with"). `Utility::dateTimeFormat()` joins the two stored patterns, so both
 * halves follow their own setting and neither view carries a literal.
 */
class MerchantTimeFormatTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /** A known instant: 22:30 local, so all three formats differ from each other. */
    private const AT = '2026-11-22 22:30:00';

    /** The panel views that print a clock. Each must take the setting, not a literal. */
    private const PANEL_VIEWS_THAT_PRINT_A_CLOCK = [
        'resources/views/finance/index.blade.php',
        'resources/views/finance/withdrawals.blade.php',
        'resources/views/analytics/index.blade.php',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        Cache::flush();
    }

    /* ======================================================== the formatter =================== */

    /**
     * PREMISE: the formatter exists at all. Before this change it did not, and every assertion
     * below would have been an "undefined method" error rather than a measurement.
     */
    public function test_premise_the_formatter_exists(): void
    {
        $this->assertTrue(method_exists(Utility::class, 'timeFormat'),
            'Utility::timeFormat() does not exist, which is the whole defect J183 named.');
        $this->assertTrue(method_exists(Utility::class, 'dateTimeFormat'),
            'Utility::dateTimeFormat() does not exist, so the two views that print a date AND a '
            . 'time have nothing to call.');
    }

    /** Each of the three offered formats is honoured, and they really differ from one another. */
    public function test_each_offered_time_format_is_honoured(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->actingAs($merchant->fresh());

        $answers = [];

        foreach (['g:i A' => '10:30 PM', 'g:i a' => '10:30 pm', 'H:i' => '22:30'] as $format => $expected) {
            $this->storeSetting($store->id, $merchant->id, 'site_time_format', $format);

            $answers[$format] = Utility::timeFormat(self::AT);

            $this->assertSame($expected, $answers[$format], sprintf(
                'with site_time_format = %s the panel printed %s. The three options on '
                . 'setting/system_setting.blade.php are labelled 10:30 PM, 10:30 pm and 22:30, so '
                . 'the label and the output must agree.',
                $format, var_export($answers[$format], true)
            ));
        }

        /* THE OPTIONS MUST BE TELLABLE APART, or a formatter that ignored the setting and always
           answered one of them would pass the loop above for that one and this test would be
           measuring a constant (`CLAUDE.md` §6 trap 9). */
        $this->assertSame(3, count(array_unique($answers)),
            'two of the three time formats produced the same string, so this case cannot tell a '
            . 'formatter that reads the setting from one that ignores it.');
    }

    /**
     * A STORE WITH NO ROW GETS THE SHIPPED DEFAULT, NOT AN EMPTY CELL.
     *
     * `formatMomentForLocale('')` returns `''` by design (an unusable format must not throw), so a
     * naive implementation blanks every time on a store that has never saved the System tab —
     * which is every store created before the setting existed. `defaultSetting()` seeds `g:i A`.
     */
    public function test_a_store_with_no_stored_format_gets_the_shipped_default(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->actingAs($merchant->fresh());

        $this->assertSame(0, DB::table('settings')->where('store_id', $store->id)
            ->where('name', 'site_time_format')->count(),
            'Premise: the fixture store has no stored time format, which is the case under test.');

        $this->assertSame('10:30 PM', Utility::timeFormat(self::AT),
            'a store with no stored time format printed ' . var_export(Utility::timeFormat(self::AT), true)
            . '. An empty format answers an empty string, so this is the case that blanks every '
            . 'time in the panel for a store that never opened the System tab.');
    }

    /** An empty stored value is the same case as no row, and it is reachable: the select can post one. */
    public function test_an_empty_stored_format_gets_the_shipped_default_too(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->actingAs($merchant->fresh());
        $this->storeSetting($store->id, $merchant->id, 'site_time_format', '');

        $this->assertSame('10:30 PM', Utility::timeFormat(self::AT));
    }

    /**
     * THE 12-HOUR MARKER IS TRANSLATED, which is why this goes through `formatMomentForLocale()`
     * rather than `date()`.
     *
     * `date('g:i A')` emits a Latin `PM` whatever the locale is — the exact defect `P2.5-PKG-M`
     * fixed for dates (`Nov 6, 2026` inside a right-to-left line). Carbon's `translatedFormat()`
     * translates the textual tokens only, so the digits and the colon are untouched.
     *
     * ASSERTED AS A PROPERTY, NOT AS ONE BUILD'S STRING: the Arabic answer must not contain the
     * Latin `PM`, and must still contain `10:30`. Pinning the exact Arabic marker would pin
     * whichever CLDR data the installed Carbon carries, and `CLAUDE.md` §5 rule 8 records two
     * exact-text pins failing on a newer library than the one they were written on.
     */
    public function test_the_twelve_hour_marker_is_translated_for_an_arabic_merchant(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $merchant->language = 'ar';
        $merchant->save();
        $this->actingAs($merchant->fresh());
        $this->storeSetting($store->id, $merchant->id, 'site_time_format', 'g:i A');

        app()->setLocale('ar');

        $arabic = Utility::timeFormat(self::AT);

        $this->assertStringContainsString('10:30', $arabic,
            'the digits moved, so this is not a translation of the marker but a different time.');
        $this->assertStringNotContainsString('PM', $arabic,
            'the Arabic rendering still carries the Latin `PM`, which is `date()` behaviour. '
            . 'formatMomentForLocale() is what translates it; a plain date() call does not.');

        app()->setLocale('en');
        $this->assertSame('10:30 PM', Utility::timeFormat(self::AT),
            'the English rendering must be byte-identical to what date() gave, or this change is '
            . 'not a localisation but a reformat.');
    }

    /** `dateTimeFormat()` is the two stored patterns, and neither half carries a literal. */
    public function test_the_combined_formatter_honours_both_settings(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->actingAs($merchant->fresh());

        $this->storeSetting($store->id, $merchant->id, 'site_date_format', 'Y-m-d');
        $this->storeSetting($store->id, $merchant->id, 'site_time_format', 'H:i');

        $this->assertSame('2026-11-22 22:30', Utility::dateTimeFormat(self::AT));

        $this->storeSetting($store->id, $merchant->id, 'site_date_format', 'd-m-Y');
        $this->storeSetting($store->id, $merchant->id, 'site_time_format', 'g:i A');

        $this->assertSame('22-11-2026 10:30 PM', Utility::dateTimeFormat(self::AT),
            'the combined formatter does not follow BOTH settings. Either half taking a literal is '
            . 'the defect: finance/index and finance/withdrawals printed `Y-m-d H:i` whole, so the '
            . 'date half contradicted the Date Format control as well as the Time Format one.');
    }

    /* ==================================================== the render sites ==================== */

    /**
     * THE CENSUS: no panel view that prints a clock still carries a literal clock format.
     *
     * A SAFE-SET SHAPE RATHER THAN A LIST OF SPELLINGS (`CLAUDE.md` §3): the assertion is that the
     * three views call the formatter, and separately that none of them contains a `format('...')`
     * whose argument carries an hour token. A list of the three literals that were found would be
     * short by the fourth (`h:i`, `G:i`, `g:ia`, …).
     *
     * Comments are stripped first, in both syntaxes the files use, because this very change added
     * Blade comments to two of them that NAME the literal being removed.
     */
    public function test_no_panel_view_prints_a_hardcoded_clock_any_more(): void
    {
        $findings = [];

        foreach (self::PANEL_VIEWS_THAT_PRINT_A_CLOCK as $view) {
            $source = $this->bladeWithoutComments($view);

            $this->assertStringContainsString('Utility::', $source,
                $view . ' no longer calls a Utility formatter at all, so this census has nothing '
                . 'to measure in it and the "no literal" half below would pass vacuously.');

            /* Any `->format('<something with an hour token>')`. `H`, `G`, `g` and `h` are PHP's
               four hour characters; a format with none of them is a date-only format and is not
               this census's subject. */
            if (preg_match_all('/->format\(\s*[\'"]([^\'"]*)[\'"]\s*\)/', $source, $m, PREG_SET_ORDER)) {
                foreach ($m as $hit) {
                    if (preg_match('/(?<!\\\\)[HGgh]/', $hit[1])) {
                        $findings[] = $view . ": ->format('" . $hit[1] . "')";
                    }
                }
            }
        }

        sort($findings);

        $this->assertSame([], $findings, sprintf(
            "%d panel site(s) still print a clock with a literal format, so the merchant's Time "
            . "Format choice does not reach them. Call Utility::timeFormat() or "
            . "Utility::dateTimeFormat():\n  %s",
            count($findings), implode("\n  ", $findings)
        ));
    }

    /**
     * AND THE CHOICE REACHES A RENDERED PAGE, which the source census cannot say.
     *
     * Driven through the analytics schedule list, because that is the one of the three that prints
     * a BARE time: a combined date and time would still read plausibly if the time half were
     * ignored. The page is rendered twice, once per format, and the two must differ.
     */
    public function test_the_stored_choice_reaches_the_rendered_analytics_schedule_list(): void
    {
        [$merchant, $store] = $this->makeTenant();

        AnalyticsReportSchedule::forceCreate([
            'store_id' => $store->id,
            'created_by' => $merchant->id,
            'name' => 'Time format probe',
            'frequency' => AnalyticsReportSchedule::FREQ_WEEKLY,
            'period_key' => 'last_7_days',
            'recipient_email' => $merchant->email,
            'next_due_at' => CarbonImmutable::parse('2026-11-29 09:00:00'),
            'last_run_at' => CarbonImmutable::parse(self::AT),
            'last_outcome' => AnalyticsReportSchedule::OUTCOME_SKIPPED_NO_OWNER,
        ]);

        $seen = [];

        foreach (['H:i' => '22:30', 'g:i A' => '10:30 PM'] as $format => $expected) {
            $this->storeSetting($store->id, $merchant->id, 'site_time_format', $format);
            Cache::forget('admin_details');

            $response = $this->actingAs($merchant->fresh())->get('/analytics');

            $this->assertNotSame(404, $response->getStatusCode(),
                'the analytics route does not exist, so a "the page shows the time" assertion is '
                . 'satisfied by a 404 (CLAUDE.md §3 trap 2).');
            $this->assertSame(200, $response->getStatusCode(),
                'the analytics page did not render, so this measures an error screen.');

            $html = (string) $response->getContent();

            $this->assertStringContainsString('Time format probe', $html,
                'the probe schedule is not on the page, so the time beside it is not there either '
                . 'and the assertion below would be about some other row.');
            $this->assertStringContainsString($expected, $html, sprintf(
                'with site_time_format = %s the schedule list does not print %s. The merchant\'s '
                . 'choice does not reach this page.', $format, $expected
            ));

            $seen[$format] = $expected;
        }

        $this->assertSame(2, count(array_unique($seen)),
            'the two renders expected the same string, so this case cannot tell a page that reads '
            . 'the setting from one that hardcodes a clock.');
    }

    /* ================================================================= helpers ================= */

    private function storeSetting($storeId, $createdBy, string $name, string $value): void
    {
        Setting::withoutGlobalScopes()
            ->where('store_id', $storeId)
            ->where('name', $name)
            ->delete();

        Setting::forceCreate([
            'name' => $name,
            'value' => $value,
            'store_id' => $storeId,
            'created_by' => $createdBy,
        ]);

        (new Setting)->flushCache();
        Cache::flush();
    }

    /** A Blade source with its Blade and CSS comments removed. */
    private function bladeWithoutComments(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;

        $this->assertFileExists($path);

        $source = (string) file_get_contents($path);

        $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);
        $source = (string) preg_replace('#/\*.*?\*/#s', '', $source);

        return $source;
    }
}
