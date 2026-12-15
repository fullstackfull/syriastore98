<?php

namespace Tests\Unit\Ui;

use Tests\TestCase;

/**
 * SECTION 04-D, BULLET 10 — THE CARRIER REPORT AS MARKUP AND AS STRINGS.
 * =================================================================================================
 *
 * What the behavioural suites cannot see, and each of these is a failure mode `CLAUDE.md` records
 * as having actually shipped:
 *
 *  1. **A SCREEN WITH NO LINK IS NOT A FEATURE.** `PRD-003`'s customisation screen shipped with
 *     four working routes, a passing handler suite and no entry point anywhere. The merchant
 *     sidebar is seeded by a VENDORED seeder this project may not edit, so the reachability link
 *     lives on the sibling report screen that shares this one's permission — and that link is
 *     pinned here, with its accessible name, because no handler test can see it.
 *
 *  2. **EVERY NEW STRING NEEDS AN `en` AND AN `ar` ENTRY.** `__()` falls back to its KEY, so an
 *     undeclared string makes the English screen right by accident and answers the Arabic one in
 *     English. The keys are EXTRACTED from the source rather than listed, so a string added later
 *     is covered the day it is added, and the Arabic value must differ from the key so an echoed
 *     placeholder fails. `trans_choice` keys are collected too: they are the ones most likely to
 *     be left out, because the English side reads correctly without the file.
 *
 *  3. **THE ARABIC PLURAL IS NOT THE ENGLISH ONE.** Arabic has six plural forms and English two,
 *     so an `ar` value copied from the key would read "1 طلبات". The one `trans_choice` string
 *     this screen adds is asserted to carry the explicit-range forms the order-attention strings
 *     already use.
 *
 *  4. **COMMENTS ARE STRIPPED FROM EVERY SOURCE CENSUS.** `CLAUDE.md` records eight occasions on
 *     which a census was satisfied — or broken — by prose about the thing it measures, and this
 *     file would be a ninth: the docblock above contains `__()`, `trans_choice` and
 *     `route('reports.delivery_performance')`, and the view's own comments name them while
 *     explaining why they are there.
 *
 *  5. **THE SCREEN IS BOOTSTRAP AND THE DESIGN SYSTEM, NOT TAILWIND.** The merchant admin loads
 *     no Tailwind build (`@vite` appears in zero views), so a utility class on an admin screen
 *     styles nothing at all. Asserted, because a Tailwind-shaped class looks right in a diff and
 *     renders unstyled.
 */
final class DeliveryPerformanceSurfaceTest extends TestCase
{
    private const REPORT_VIEW = 'resources/views/reports/delivery_performance.blade.php';

    private const ENTRY_VIEW = 'resources/views/reports/order_report.blade.php';

    private const SERVICE = 'app/Support/Shipping/CarrierPerformance.php';

    private function source(string $relative): string
    {
        $path = base_path($relative);

        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** Blade source with `{{-- --}}` comments removed — see point 4 in the class docblock. */
    private function bladeWithoutComments(string $relative): string
    {
        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $this->source($relative));
    }

    /** @return list<string> every `__()` and `trans_choice()` key in the given sources */
    private function translationKeys(array $relatives): array
    {
        $keys = [];

        foreach ($relatives as $relative) {
            $source = $this->bladeWithoutComments($relative);

            foreach (['__', 'trans_choice'] as $fn) {
                preg_match_all("/{$fn}\(\s*'((?:[^'\\\\]|\\\\.)*)'/", $source, $matches);

                foreach ($matches[1] as $raw) {
                    $keys[] = str_replace(["\\'", '\\\\'], ["'", '\\'], $raw);
                }
            }
        }

        return array_values(array_unique($keys));
    }

    /** @return array<string,string> */
    private function language(string $file): array
    {
        $decoded = json_decode($this->source('resources/lang/' . $file), true);

        $this->assertIsArray($decoded, $file . ' is not valid JSON');

        return $decoded;
    }

    // ---------------------------------------------------------------------------------------------
    // 1. the entry point
    // ---------------------------------------------------------------------------------------------

    public function test_the_order_report_offers_a_way_into_the_carrier_report(): void
    {
        $source = $this->bladeWithoutComments(self::ENTRY_VIEW);

        $this->assertStringContainsString(
            "route('reports.delivery_performance')",
            $source,
            'a report nobody can navigate to is not delivered'
        );

        /*
         * THE ACCESSIBLE NAME, because the control is an icon. The surrounding comments in that
         * view record what happened the last time an icon-only control's only name was a `title`:
         * Bootstrap 5.1.3's `_fixTitle` emptied the attribute and the glyph was all that was left,
         * which Chromium reads out as a private-use character. So the name is a visually-hidden
         * span, exactly as its two siblings.
         */
        $anchor = $this->anchorFor($source, "route('reports.delivery_performance')");

        $this->assertStringContainsString('ss-visually-hidden', $anchor, 'the icon link carries a text name');
        $this->assertMatchesRegularExpression(
            '/ss-visually-hidden">\s*\{\{\s*__\(/',
            $anchor,
            'and that name is translated'
        );
        $this->assertMatchesRegularExpression(
            '/aria-hidden="true"/',
            $anchor,
            'the icon itself is hidden from the accessibility tree, or it is announced twice'
        );
    }

    /** The anchor containing `$needle`. */
    private function anchorFor(string $source, string $needle): string
    {
        $offset = strpos($source, $needle);

        $this->assertNotFalse($offset);

        $start = strrpos(substr($source, 0, $offset), '<a ');

        $this->assertNotFalse($start, 'the route is reached from an anchor');

        $end = strpos($source, '</a>', $start);

        $this->assertNotFalse($end);

        return substr($source, $start, $end - $start);
    }

    // ---------------------------------------------------------------------------------------------
    // 2. both languages
    // ---------------------------------------------------------------------------------------------

    public function test_every_string_this_screen_adds_is_declared_in_both_languages(): void
    {
        $keys = $this->translationKeys([self::REPORT_VIEW]);

        $this->assertGreaterThan(15, count($keys), 'premise: the extraction found the screen\'s strings');

        $en = $this->language('en.json');
        $ar = $this->language('ar.json');

        foreach ($keys as $key) {
            $this->assertArrayHasKey($key, $en, "`{$key}` is not declared in en.json");
            $this->assertArrayHasKey($key, $ar, "`{$key}` is not declared in ar.json");

            $this->assertNotSame(
                $key,
                $ar[$key],
                "ar.json echoes the English key for `{$key}`, so the Arabic screen answers in English"
            );
        }
    }

    public function test_the_arabic_plural_carries_the_forms_arabic_needs(): void
    {
        $plural = 'over :count order|over :count orders';

        $ar = $this->language('ar.json');

        $this->assertArrayHasKey($plural, $ar, 'premise: the screen\'s one plural string is declared');

        /*
         * Six forms with explicit selectors, which is how `resources/lang/ar.json` already carries
         * the order-attention counts. Laravel's `MessageSelector` reads `{n}` and `[a,b]`; with
         * only two forms, "1 طلبات" is what a merchant sees.
         */
        foreach (['{0}', '{1}', '{2}', '[3,10]', '[11,99]', '[100,*]'] as $selector) {
            $this->assertStringContainsString(
                $selector,
                $ar[$plural],
                "the Arabic plural is missing the `{$selector}` form"
            );
        }

        $this->assertSame(
            6,
            count(explode('|', $ar[$plural])),
            'six forms, as Arabic takes'
        );
    }

    // ---------------------------------------------------------------------------------------------
    // 3. the admin stylesheet, and the figure the screen must not print
    // ---------------------------------------------------------------------------------------------

    public function test_the_screen_uses_the_design_system_and_not_tailwind(): void
    {
        $source = $this->bladeWithoutComments(self::REPORT_VIEW);

        $this->assertStringContainsString('ss-table', $source, 'premise: this is a design-system screen');

        /*
         * A SHORT LIST OF TAILWIND SHAPES WOULD BE THE WRONG INSTRUMENT ANYWHERE ELSE — `CLAUDE.md`
         * §3's rule is to enumerate the SAFE set — but here the safe set is unbounded (every
         * Bootstrap and `ss-` class) while the dangerous one is a closed vocabulary with a
         * recognisable grammar. These five prefixes are the ones a Tailwind habit reaches for
         * first, and each would render completely unstyled on an admin screen.
         */
        foreach (['class="flex ', ' lg:', ' md:', 'bg-gray-', 'text-gray-'] as $tailwindism) {
            $this->assertStringNotContainsString(
                $tailwindism,
                $source,
                "`{$tailwindism}` is a Tailwind utility and the merchant admin loads no Tailwind "
                . 'build, so it styles nothing'
            );
        }
    }

    /**
     * THE ABSENCE THE REQUIREMENT TURNS ON, ASSERTED ON THE SCREEN AS WELL AS ON THE READER.
     *
     * `CarrierPerformanceTest::test_the_reader_offers_no_on_time_or_sla_figure` pins the data
     * side. This pins the screen: a later change could print an "on time" column computed in
     * Blade from the columns that ARE there, which is the approximation the wording forbids. The
     * sentence explaining the absence must be on the screen, and the word must not be a column.
     */
    public function test_the_screen_states_the_absence_rather_than_approximating_it(): void
    {
        $source = $this->bladeWithoutComments(self::REPORT_VIEW);

        $this->assertStringContainsString(
            'no expected delivery date is recorded against an order',
            $source,
            'the screen must say why there is no punctuality figure'
        );

        foreach (['On time', 'on-time', 'On-time', 'SLA'] as $forbidden) {
            $this->assertStringNotContainsString(
                "__('" . $forbidden,
                $source,
                "`{$forbidden}` appears as a label on a screen whose data cannot support it"
            );
        }

        /* And the reader itself still offers no such key — asserted here too, because this file
           is the one a UI change is reviewed against. */
        $this->assertDoesNotMatchRegularExpression(
            "/'(?:on_time|sla|promised|due)_[a-z_]*' =>/",
            $this->source(self::SERVICE),
            'the reader has grown a punctuality key'
        );
    }
}
