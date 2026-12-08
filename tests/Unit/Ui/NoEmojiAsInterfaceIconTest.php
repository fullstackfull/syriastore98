<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * `P2.5-F-03` — "NO EMOJIS AS INTERFACE ICONS", AND THE ONE EXCEPTION MADE CONDITIONAL.
 * =================================================================================================
 *
 * THE RULE IS REAL AND THE EARLIER REFUTATION CITED THE WRONG DOCUMENT. It is in the owner's
 * premium bar, `docs/development/phase-2.5/ACCOUNT-HANDOFF.md` §10: *"No emojis as interface
 * icons."* The finding was once dismissed on the grounds that "no repository directive forbids
 * emoji", having checked `PHASE-02-MASTER-EXECUTION-PROMPT.md` — the Phase 02 prompt, which has no
 * such rule. Verified 2026-12-01: the rule is where the row says it is.
 *
 * MEASURED, THE WHOLE SURFACE: **zero** emoji-range characters in any merchant-admin Blade view,
 * with Blade comments stripped first — the storefront is another lane's and is excluded. So nothing
 * in this repository's admin markup draws an emoji. There is exactly **one** configuration that
 * makes a LIBRARY draw them: `flagType: 'emoji'` for svgMap on the country report.
 *
 * AND THE JUDGEMENT THE ROW SAYS NOBODY HAD MADE, MADE HERE ON THREE MEASURED GROUNDS rather than
 * asserted. That use is decoration and not an interface icon because:
 *
 *   1. the element is `aria-hidden="true"`, so no assistive technology is offered the glyphs;
 *   2. the same figures render as a REAL TABLE in the card beside it, and the card's own note says
 *      so to the reader: *"A picture of the same figures. The table above is the readable
 *      version."*;
 *   3. it is not a control. Nothing is clicked, submitted or toggled by a flag.
 *
 * An emoji inside an `aria-hidden` data picture, redundant with an adjacent table, is not an
 * interface icon under any reading of the phrase. **But that is a judgement about THIS use, and a
 * judgement recorded in prose is what let the original dismissal stand.** So the exception is
 * CONDITIONAL and this test is the condition: the moment the map stops being `aria-hidden`, or the
 * table beside it goes away, or a second emoji use appears anywhere in the admin, the exception no
 * longer describes the code and this fails.
 *
 * WHAT THIS TEST DOES NOT DO is choose between the row's three dispositions — local flag assets,
 * drop the flag, or record the exception. That is the phase's. It makes the third one SAFE to
 * choose, by making it enforceable instead of asserted.
 */
final class NoEmojiAsInterfaceIconTest extends TestCase
{
    use StripsSourceComments;

    private const BAR = 'docs/development/phase-2.5/ACCOUNT-HANDOFF.md';

    private const REPORT = 'resources/views/reports/order_country_Report.blade.php';

    /**
     * Codepoint ranges that render as a pictograph rather than text. The flag range
     * `U+1F1E6..U+1F1FF` (regional indicators) is included because a PAIR of them IS a flag, which
     * is the exact case this row is about.
     *
     * @var array<array{int, int}>
     */
    private const EMOJI_RANGES = [
        [0x1F000, 0x1F2FF],
        [0x1F300, 0x1FAFF],
        [0x2600, 0x27BF],
        [0x2B00, 0x2BFF],
        [0x1F1E6, 0x1F1FF],
        [0xFE0F, 0xFE0F],
    ];

    /** @return list<string> */
    private function adminViews(): array
    {
        $all = [];
        /* ROOT-NAMESPACED, because this class is in `Tests\Unit\Ui` and PHP resolves an
           unqualified class name against the CURRENT namespace: `RecursiveIteratorIterator` meant
           `Tests\Unit\Ui\RecursiveIteratorIterator`, which does not exist. The first run failed
           on that and not on anything about emoji. */
        $dir = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(base_path('resources/views'), \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($dir as $file) {
            $path = $file->getPathname();
            if (! $file->isFile() || ! str_ends_with($path, '.blade.php')) {
                continue;
            }
            /* The storefront is a different lane's surface and a different audience. */
            if (str_contains($path, '/front_end/')) {
                continue;
            }
            $all[] = $path;
        }

        sort($all);

        return $all;
    }

    /** @return list<string> the emoji-range characters in a string */
    private function emojiIn(string $text): array
    {
        $found = [];
        foreach (preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $char) {
            $code = mb_ord($char, 'UTF-8');
            if ($code === false) {
                continue;
            }
            foreach (self::EMOJI_RANGES as [$from, $to]) {
                if ($code >= $from && $code <= $to) {
                    $found[] = sprintf('U+%04X', $code);
                    break;
                }
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * THE PREMISE, in two halves, because this file's whole argument rests on a document saying
     * what it is quoted as saying and on the scan reaching real views.
     */
    #[Test]
    public function test_premise_the_owner_bar_still_carries_the_rule_and_the_scan_reads_views(): void
    {
        $bar = (string) file_get_contents(base_path(self::BAR));

        $this->assertMatchesRegularExpression('/No emojis as interface icons/i', $bar, sprintf(
            'The rule this file enforces is no longer in %s. It was quoted from there on '
            . '2026-12-01 after an earlier refutation had cited the Phase 02 prompt, which has no '
            . 'such rule. If the bar changed, this test is enforcing something nobody asked for.',
            self::BAR
        ));

        $views = $this->adminViews();

        $this->assertGreaterThan(300, count($views), sprintf(
            'Only %d admin Blade views were found. The census has stopped reading the view tree and '
            . 'every assertion below is vacuous.',
            count($views)
        ));

        /* And the scan can actually see an emoji when one is there -- a positive control, because
           `assertSame([], $found)` over a broken decoder reads exactly like a clean repository. */
        $this->assertSame(['U+1F1F8', 'U+1F1FE'], $this->emojiIn('orders from 🇸🇾 today'),
            'The emoji decoder cannot see a flag made of two regional indicators, which is the '
            . 'exact character pair this row is about.');
    }

    #[Test]
    public function test_no_admin_view_draws_an_emoji(): void
    {
        $offenders = [];

        foreach ($this->adminViews() as $path) {
            $relative = ltrim(str_replace(base_path(), '', $path), '/');
            $found = $this->emojiIn($this->sourceWithoutComments($relative));

            if ($found) {
                $offenders[] = $relative . ': ' . implode(' ', $found);
            }
        }

        $this->assertSame([], $offenders, implode("\n", array_merge(
            ['An emoji is drawn by an admin view. The owner bar forbids emojis as interface icons '
                . '(ACCOUNT-HANDOFF.md section 10). Use a `ti ti-*` glyph, which is what every '
                . 'other icon in the admin uses:'],
            $offenders
        )));
    }

    /**
     * THE ONE EXCEPTION, AND THE THREE CONDITIONS THAT MAKE IT ONE. If any of them stops holding,
     * the recorded judgement no longer describes the code.
     */
    #[Test]
    public function test_the_only_library_drawn_emoji_stays_decoration_inside_an_aria_hidden_picture(): void
    {
        $report = $this->sourceWithoutComments(self::REPORT);

        $uses = preg_match_all("/flagType:\s*'emoji'/", $report);

        $this->assertSame(1, $uses, sprintf(
            'The country report declares flagType emoji %d times, not once. The exception recorded '
            . 'for P2.5-F-03 covers ONE decorative map.',
            $uses
        ));

        /* CONDITION 1: hidden from assistive technology. */
        $this->assertMatchesRegularExpression(
            '/<div\s+id="map"\s+aria-hidden="true"\s*>/',
            $report,
            'The country-report map is no longer `aria-hidden="true"`, so its flag emoji are now '
            . 'offered to assistive technology and the decoration exception recorded for '
            . 'P2.5-F-03 no longer applies. Either restore the attribute or take the emoji out.'
        );

        /*
         * CONDITION 1, SECOND HALF -- AND THE ATTRIBUTE ABOVE DOES NOT COVER THE GLYPH.
         *
         * `PHASE-2.5-F-03-EMOJI-DISPOSITION-2026-12-03.md` §6 records that condition 1's
         * enforcement was imprecise: the assertion above is about `#map`, while the flag emoji is
         * drawn in the TOOLTIP. Read from the vendored library rather than assumed, the tooltip is
         * `createElement("div", "svgMap-tooltip", document.getElementsByTagName("body")[0])` -- a
         * BODY-LEVEL node. It is not a descendant of `#map`, so `aria-hidden="true"` on the map
         * cannot reach it, and the thing that keeps the emoji out of both the render and the
         * accessibility tree is the stylesheet: `.svgMap-tooltip { display: none }`, lifted only by
         * `.svgMap-tooltip.svgMap-active { display: block }` while a pointer is on a country.
         * `display: none` removes a subtree from the accessibility tree; `opacity: 0` or
         * `visibility` games would not, and the disposition names that substitution as the change
         * this assertion exists to catch.
         *
         * This is the one bounded engineering item §6 left open for P2.5-F-03. Added 2026-12-06;
         * no requirement row's status was promoted by it.
         */
        $library = (string) file_get_contents(base_path('public/assets/js/svgMap.min.js'));

        $this->assertStringContainsString(
            'svgMap-tooltip",document.getElementsByTagName("body")[0]',
            $library,
            'svgMap no longer appends its tooltip to `body`. If the tooltip is now built INSIDE the '
            . 'map element, `aria-hidden="true"` covers it and the stylesheet assertion below is no '
            . 'longer the enforcement point -- but check which way round it is before deleting '
            . 'either, because the other possibility is that the tooltip moved somewhere nothing '
            . 'hides it at all.'
        );

        $tooltipCss = (string) file_get_contents(base_path('public/assets/css/svgMap.min.css'));

        $this->assertMatchesRegularExpression(
            '/\.svgMap-tooltip\s*\{[^}]*\bdisplay\s*:\s*none\b/s',
            $tooltipCss,
            'The `.svgMap-tooltip` rule in `public/assets/css/svgMap.min.css` no longer carries '
            . '`display: none`, so the country report\'s flag emoji is now rendered and offered to '
            . 'assistive technology outside the `aria-hidden` map. The P2.5-F-03 exception covers a '
            . 'DECORATION that is hidden until hovered; this is the substitution (for example '
            . '`opacity: 0`) that the disposition names as the one to catch.'
        );

        $this->assertMatchesRegularExpression(
            '/\.svgMap-tooltip\.svgMap-active\s*\{\s*display\s*:\s*block\s*\}/s',
            $tooltipCss,
            'The tooltip is no longer revealed by `.svgMap-active`, so either the reveal mechanism '
            . 'changed or the tooltip is permanently hidden. Both make the recorded judgement for '
            . 'P2.5-F-03 describe code that is no longer there.'
        );

        /*
         * CONDITION 2: the readable equivalent is still there. A picture that is the ONLY
         * representation of its data is not decoration, whatever it is marked.
         *
         * AND IT IS NOT IN THIS VIEW, which the first draft of this assertion assumed and failed
         * on: the report renders `<x-ss.bar-chart>` and the accessible `<table>` with its
         * `<caption>` and `<th scope="col">` lives inside THAT component. So the condition is
         * checked where the markup actually is -- the view must still use the charting component,
         * and the component must still render a table. Asserting over the view alone would have
         * passed only by accident and broken on any refactor that moved the table.
         */
        $this->assertStringContainsString('<x-ss.bar-chart', $report,
            'The country report no longer renders its figures through `x-ss.bar-chart`, so the '
            . 'readable equivalent of the map may be gone. The emoji exception for P2.5-F-03 '
            . 'rested on the same figures being available as a table.');

        $this->assertMatchesRegularExpression(
            '/<table[^>]*>\s*<caption/',
            $this->sourceWithoutComments('resources/views/components/ss/bar-chart.blade.php'),
            '`x-ss.bar-chart` no longer renders a captioned table, so the country report\'s map is '
            . 'now the only representation of its data and is not redundant decoration any more.'
        );

        /* CONDITION 3: the alternative's real cost, pinned so it is not re-argued from memory.
           svgMap's `flagType: 'image'` fetches from cdn.jsdelivr.net/gh/hjnilsson/country-flags --
           read from the vendored library, not assumed. Nothing ratchets the hosts a VIEW may
           reference (the CI host ratchet covers the design skills), and jsdelivr is ALREADY used by
           `order/shippinglabel.blade.php`, so "it would add a new host" was wrong twice. The real
           cost is that a merchant report would fetch decoration from a third party at render time,
           and every capture harness blocks off-origin assets, so every future contrast run would
           photograph a map with no flags on it. */
        $libraryPath = base_path('public/assets/js/svgMap.min.js');

        $this->assertFileExists($libraryPath);
        $this->assertStringContainsString('cdn.jsdelivr.net/gh/hjnilsson/country-flags',
            (string) file_get_contents($libraryPath),
            'svgMap no longer names the flag CDN, so the measured cost of the `flagType: image` '
            . 'alternative recorded against P2.5-F-03 has changed and the disposition should be '
            . 're-read rather than assumed.');
    }
}
