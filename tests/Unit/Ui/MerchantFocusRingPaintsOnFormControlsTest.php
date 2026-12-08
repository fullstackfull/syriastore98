<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * THE PRIOR QUESTION: DOES THE MERCHANT ADMIN'S FOCUS RING PAINT ON EVERY CONTROL AT ALL?
 * =================================================================================================
 *
 * `MerchantFocusIndicatorContrastTest` answers the question about the ring's COLOUR and finds the
 * admin layer adequate against its own palette. A ring with ideal contrast that never paints is
 * worth nothing, and that failure is invisible to a contrast harness, which can only measure rings
 * it finds. So this file asks the coverage question, and the answer was a real defect.
 *
 * WHERE THE HOLE WAS, AND WHY IT IS NOT THE PLATFORM SITE'S HOLE. On the platform site the site-wide
 * rule enumerated `a`, `button`, `summary`, `[tabindex]` and therefore missed every text field.
 * Here `public/css/store-syria-a11y.css` §1 is `*:focus-visible`, deliberately unconfined, so there
 * is no SELECTOR hole: it matches an `<input>`, a `<select>` and a `<textarea>` as readily as a
 * `<button>`. The hole is SPECIFICITY -- the vendored host theme suppresses the outline on each
 * form-control family at (0,2,0) in all four of its sheets, and (0,2,0) beats §1's (0,1,0) whatever
 * the load order. The design system's own file cannot repair it either, because
 * `DesignSystemStylesheetScopeTest` requires every selector there to be confined by an `.ss-` class
 * or a `data-ss-` attribute and these are the host's classes. §4 of the a11y sheet is the repair.
 *
 * WHAT THE SUBSTITUTE MEASURES, 2026-12-06. The theme leaves a recoloured border plus a 25%-alpha
 * glow. In light that border is `#51459d` on white: 7.81:1, fine -- so the product looked correct
 * in one scheme, which is why four combinations are the discipline. In dark:
 *
 *   .form-control:focus recolours the border to `var(--theme-color)`, THE MERCHANT'S OWN COLOUR,
 *   against the field's own `#22242c`. SIX of the host's TEN swatches fail 3:1 (`#0c7785` 2.94,
 *   `#145388` 1.93, `#48494b` 1.72, `#584ed2` 2.53, `#922c88` 2.17, `#b9406b` 2.95), the
 *   design-system default `#335da8` fails at 2.41, and a merchant's custom colour is arbitrary.
 *
 *   .form-select:focus and .form-check-input:focus recolour to a FIXED `#51459d`: 1.82:1 on the
 *   dark select surface -- failing in every configuration, with nothing configurable about it.
 *
 *   The glow composites to `#31324e` on that surface: 1.15:1, i.e. not an indicator.
 *
 *   `.form-control-plaintext`, `.choices`, `.choices__input` and `.choices__button` are left with
 *   NOTHING at all, in both schemes -- the Choices.js trio is the admin's "select several" field,
 *   so that part is not a dark-only defect.
 *
 * THE RESTORED RING IS SINGLE-TONE, MEASURED, AND THAT IS THE SAME ANSWER AS THE COLOUR QUESTION'S.
 * A positive `outline-offset` paints outside the border edge, so the ring's adjacent colour is the
 * field's PARENT surface, never the merchant's border: light `#4f77c0` reads 4.44:1 on the white
 * card and 3.21:1 on the darkest ground it can meet; dark `#68cbe1` reads 7.60:1 to 8.84:1. The
 * storefront needed a two-tone pair because a shopper's ring is drawn on a merchant-configured
 * BACKGROUND. In the admin it never is -- so the authorisation for a two-tone pair is still not
 * taken up, and the repair is a coverage repair.
 *
 * AND THE COMPLETENESS CLAIM IS HERE RATHER THAN IN A COMMENT. The platform site's rule claimed in
 * its own comment that it covered "every interactive element on the site", which is what made the
 * hole invisible to everyone who checked the rule against its documentation. So this file
 * ENUMERATES every focus-outline suppression in the four theme sheets and compares it with what §4
 * restores: a suppression that is neither restored nor declared below with a reason is a failure,
 * in both directions. A new one arriving in a vendored sheet lands in neither list.
 *
 * NOT CLAIMED: that anybody has tabbed through a form in a browser and seen the ring. No capture
 * was taken; the arithmetic is over declared values and the specificity argument is read from the
 * sheets. Human visual acceptance is outstanding.
 */
final class MerchantFocusRingPaintsOnFormControlsTest extends TestCase
{
    private const THEMES = [
        'public/assets/css/style.css',
        'public/assets/css/style-dark.css',
        'public/assets/css/style-rtl.css',
        'public/assets/css/rtl-style-dark.css',
    ];

    private const A11Y = 'public/css/store-syria-a11y.css';
    private const DS = 'public/css/store-syria-ds.css';

    /** Suppressions that are correct or out of the admin, with the reason each is not a defect. */
    private const DECLARED_SAFE = [
        '*:focus' => 'the universal suppression §1 exists to restore; §1 wins on source order at equal specificity',
        'button:focus:not(:focus-visible)' => 'this IS the keyboard-only discipline: it suppresses the ring for pointer focus only',
        '.carousel-control-prev:focus' => 'no carousel is rendered in the merchant admin',
        '.carousel-control-next:focus' => 'no carousel is rendered in the merchant admin',
    ];

    /**
     * Suppressions left for a separate, measured decision. Each reason is a fact about the code,
     * not a preference: a restoration without the arithmetic is how a ring ends up somewhere it
     * was not needed while the real hole stays open.
     */
    private const DECLARED_DEFERRED = [
        '.btn:focus-visible' => 'its focus state is a whole-button inversion to var(--theme-color) with white ink, recorded and ratcheted elsewhere; P2.5-WAVE-31 proved that writing over the host\'s state rules from a later sheet cancels them',
        '.btn-check:focus-visible+.btn' => 'substitutes through --bs-btn-focus-box-shadow, whose resolved value is not measured',
        '.page-link:focus' => 'substitutes through --bs-pagination-focus-box-shadow, whose resolved value is not measured',
        '.accordion-button:focus' => 'substitutes through --bs-accordion-btn-focus-box-shadow, whose resolved value is not measured',
        '.navbar-toggler:focus' => 'substitutes through --bs-navbar-toggler-focus-width with no colour, so it falls back to currentColor; not measured',
        '.bootstrap-select>.dropdown-toggle.btn-default:focus' => 'outline: none !important -- unreachable from this sheet without an !important of its own',
        '.bootstrap-select>.dropdown-toggle.btn-light:focus' => 'outline: none !important -- unreachable from this sheet without an !important of its own',
        '.bootstrap-select>.dropdown-toggle.btn-secondary:focus' => 'outline: none !important -- unreachable from this sheet without an !important of its own',
        '.card .card-header .card-header-right .btn.dropdown-toggle:focus' => '(0,4,0): a (0,2,0) restoration cannot reach it, and it is in the .btn family above',
        /* Found by this census and not by the hand-grep that preceded it: the `-left` variant is
           in a different theme sheet, which is the argument for reading all four. */
        '.card .card-header .card-header-left .btn.dropdown-toggle:focus' => '(0,4,0), and in a sheet the first hand-census did not read; same .btn family',
    ];

    /** The grounds a field\'s ring can be painted on, outside the field\'s border edge. */
    private const GROUNDS = ['#ffffff', '#262b33', '#22242c', '#1b1f25', '#292a33'];

    #[Test]
    public function test_premise_the_themes_still_suppress_the_outline_on_the_form_controls(): void
    {
        $suppressed = $this->suppressions();

        $this->assertNotEmpty($suppressed,
            'No focus-outline suppression was found in any of the four theme sheets. Either the '
            . 'vendored theme changed or the reader stopped recognising the rules -- and in the '
            . 'second case every assertion in this file is vacuous.');

        foreach (['.form-control:focus', '.form-select:focus', '.form-check-input:focus'] as $key) {
            $this->assertArrayHasKey($key, $suppressed, sprintf(
                '%s no longer suppresses the focus outline. If the vendored theme has been fixed, '
                . 'the §4 restoration may now be redundant -- read it before deleting it, because '
                . 'the other possibility is that the rule moved to a spelling this reader misses.',
                $key
            ));
        }
    }

    #[Test]
    public function test_every_suppression_is_either_restored_or_declared_with_a_reason(): void
    {
        $restored = $this->restoredKeys();
        $declared = array_merge(self::DECLARED_SAFE, self::DECLARED_DEFERRED);

        $this->assertNotEmpty($restored, '§4 of the a11y sheet restores nothing.');

        $undeclared = [];

        foreach (array_keys($this->suppressions()) as $key) {
            if (in_array($this->asFocus($key), $restored, true)) {
                continue;
            }

            if (array_key_exists($key, $declared)) {
                continue;
            }

            $undeclared[] = $key;
        }

        sort($undeclared);

        $this->assertSame([], $undeclared, implode("\n", array_merge(
            ['A vendored theme sheet suppresses the focus outline on a control that §4 of '
                . 'public/css/store-syria-a11y.css does not restore and this file does not declare. '
                . 'A keyboard user has no focus indicator on it. Either add the control to §4 (if '
                . 'the suppression is (0,2,0) or lower, the a11y sheet loads last and wins) or '
                . 'declare it here WITH THE ARITHMETIC for whatever substitute the theme leaves:'],
            $undeclared
        )));

        foreach ($declared as $key => $reason) {
            $this->assertNotSame('', trim((string) $reason),
                "The declaration for {$key} has no reason.");
        }
    }

    /** A grandfather list nobody prunes is how an exemption outlives its reason. */
    #[Test]
    public function test_every_declared_suppression_still_exists_in_a_theme_sheet(): void
    {
        $suppressed = $this->suppressions();

        $gone = array_values(array_diff(
            array_keys(array_merge(self::DECLARED_SAFE, self::DECLARED_DEFERRED)),
            array_keys($suppressed)
        ));

        sort($gone);

        $this->assertSame([], $gone,
            'These are declared as suppressing the focus outline and no longer do. Delete them '
            . 'from the declarations -- and if one of them was DEFERRED, check whether the control '
            . 'now has an indicator or merely a different missing one: ' . implode(', ', $gone));
    }

    #[Test]
    public function test_the_restored_ring_clears_three_to_one_on_every_ground_a_field_sits_on(): void
    {
        foreach (['light' => '#4f77c0', 'dark' => '#68cbe1'] as $theme => $expected) {
            $ring = $this->focusRing($theme);

            $this->assertSame($expected, $ring, "The {$theme} focus ring token moved.");
        }

        $measured = [];

        foreach (self::GROUNDS as $ground) {
            $light = $this->ratio($this->focusRing('light'), $ground);
            $dark = $this->ratio($this->focusRing('dark'), $ground);

            /* The ring is painted in the theme that owns the ground: a white card is a light-mode
               ground and the four dark greys are dark-mode ones. Measuring the dark ring on white
               would be measuring a combination that is never on screen. */
            $applicable = $ground === '#ffffff' ? $light : $dark;

            $this->assertGreaterThanOrEqual(3.0, $applicable, sprintf(
                'The restored field ring is under 3:1 against %s, so WCAG 1.4.11 is not met on a '
                . 'ground a focused field really sits on.',
                $ground
            ));

            $measured[$ground] = round($applicable, 2);
        }

        $this->assertSame(
            ['#ffffff' => 4.44, '#262b33' => 7.60, '#22242c' => 8.27, '#1b1f25' => 8.84, '#292a33' => 7.61],
            $measured,
            'The figures §4 of the a11y sheet quotes for the restored ring have moved.'
        );

        /* And the tightest ground for the LIGHT ring, which is the figure the colour question
           turned on: 3.21:1 on the host chrome's dark card, still above 3:1. */
        $this->assertEqualsWithDelta(3.21, $this->ratio($this->focusRing('light'), '#292a33'), 0.01,
            'The light ring\'s tightest admin ground moved.');
    }

    #[Test]
    public function test_the_substitute_the_theme_leaves_still_fails_in_dark(): void
    {
        $dark = $this->rules('public/assets/css/style-dark.css');

        $field = $this->bodyOf($dark, '.form-control:focus');

        $this->assertStringContainsString('border-color: var(--theme-color)', $field,
            'The dark theme no longer recolours a focused field\'s border to the merchant\'s own '
            . 'colour. That was the finding behind §4 -- re-measure before trusting this file\'s '
            . 'prose, because a fixed theme and a moved rule read the same here.');

        preg_match('/background-color:\s*(#[0-9a-fA-F]{6})/', $field, $m);

        $this->assertNotEmpty($m, 'The focused field\'s own background is no longer a literal.');

        $ground = strtolower($m[1]);
        $failing = [];

        foreach ($this->themeSwatches() as $swatch) {
            if ($this->ratio($swatch, $ground) < 3.0) {
                $failing[] = $swatch;
            }
        }

        $this->assertCount(6, $failing, sprintf(
            'Six of the host theme\'s ten swatches measured under 3:1 as a focused field\'s only '
            . 'indicator on %s; this run found %d. The §4 restoration does not depend on the '
            . 'count, but the record of why it exists does.',
            $ground,
            count($failing)
        ));

        /* The design system's own default is one of the failures, which is what makes this a
           product defect rather than a warning about an unusual choice. */
        $this->assertLessThan(3.0, $this->ratio('#335da8', $ground));
        $this->assertEqualsWithDelta(2.41, $this->ratio('#335da8', $ground), 0.01);

        /* The select and the checkbox take a FIXED colour, so nothing a merchant does can fix it. */
        $select = $this->bodyOf($dark, '.form-select:focus');

        $this->assertStringContainsString('border-color: #51459d', $select,
            'The dark select\'s focus border is no longer the fixed host purple.');

        $this->assertEqualsWithDelta(1.82, $this->ratio('#51459d', '#262b33'), 0.01,
            'The fixed select focus border\'s ratio on the dark select surface moved.');
    }

    #[Test]
    public function test_premise_the_admin_is_made_of_the_controls_this_restores(): void
    {
        $views = 0;
        $hits = 0;

        foreach ($this->bladeFiles() as $file) {
            $source = (string) file_get_contents($file);
            $found = preg_match_all('/\b(form-control|form-select|form-check-input|choices)\b/', $source);

            if ($found > 0) {
                $views++;
                $hits += $found;
            }
        }

        /* MEASURED 2026-12-06: 182 views, 1,124 occurrences. The floors are below those, because
           this premise asks whether the admin is still built from these controls, not whether a
           lane added or removed a form. */
        $this->assertGreaterThan(150, $views, sprintf(
            'Only %d first-party admin views reference the control classes §4 restores. If the '
            . 'admin has moved to the design system\'s own `.ss-input` family, §4 is guarding less '
            . 'than this file claims and the premise should be re-read.',
            $views
        ));

        $this->assertGreaterThan(900, $hits,
            'The occurrence count fell well below the 1,124 measured on 2026-12-06.');
    }

    #[Test]
    public function test_the_restoration_does_not_write_over_the_host_s_button_state_rules(): void
    {
        $section = $this->sectionFour();

        foreach (['background', 'color:', 'box-shadow'] as $property) {
            $this->assertStringNotContainsString($property, $section, sprintf(
                '§4 declares `%s`. It must declare OUTLINE ONLY: P2.5-WAVE-31 cancelled the host\'s '
                . 'own focus state by writing resolved properties over it from the last-loaded '
                . 'sheet, and this sheet is the last-loaded one.',
                $property
            ));
        }

        foreach (array_keys(self::DECLARED_DEFERRED) as $deferred) {
            $selector = str_replace([':focus-visible', ':focus'], '', $deferred);

            $this->assertStringNotContainsString($selector . ':focus-visible', $this->restorationRule(),
                "§4 restores {$deferred}, which is declared as deferred. One of the two is wrong.");
        }
    }

    // ---------------------------------------------------------------- helpers

    private function path(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;

        $this->assertFileExists($path);

        return $path;
    }

    private function code(string $relative): string
    {
        return (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents($this->path($relative)));
    }

    /** @return array<string,string> selector => body, comments already stripped */
    private function rules(string $relative): array
    {
        preg_match_all('/([^{}]+)\{([^{}]*)\}/s', $this->code($relative), $m, PREG_SET_ORDER);

        $out = [];

        foreach ($m as $rule) {
            $out[$this->normalise($rule[1])] = $this->normalise($rule[2]);
        }

        return $out;
    }

    private function bodyOf(array $rules, string $selector): string
    {
        foreach ($rules as $sel => $body) {
            foreach (explode(',', $sel) as $one) {
                if ($this->normalise($one) === $selector && str_contains($body, 'outline')) {
                    return $body;
                }
            }
        }

        $this->fail("No rule for {$selector} declares an outline.");
    }

    /**
     * Every focus-outline suppression in the four theme sheets, keyed by the single selector it
     * applies to -- a comma list is split, because a four-selector rule hides three controls
     * behind the one a reader happens to notice.
     *
     * @return array<string,string> selector => the sheet it was found in
     */
    private function suppressions(): array
    {
        $out = [];

        foreach (self::THEMES as $sheet) {
            foreach ($this->rules($sheet) as $selector => $body) {
                if (! preg_match('/outline\s*:\s*(none|0)\b/', $body)) {
                    continue;
                }

                foreach (explode(',', $selector) as $one) {
                    $one = $this->normalise($one);

                    if (str_contains($one, ':focus')) {
                        $out[$one] ??= $sheet;
                    }
                }
            }
        }

        return $out;
    }

    /** The selector list of §4's restoration rule, mapped to the `:focus` spelling for comparison. */
    private function restoredKeys(): array
    {
        preg_match_all('/([^,{]+):focus-visible/', $this->restorationRule(), $m);

        return array_map(fn (string $s): string => $this->normalise($s) . ':focus', $m[1]);
    }

    private function restorationRule(): string
    {
        $section = $this->sectionFour();

        $at = strpos($section, '{');

        $this->assertNotFalse($at, '§4 declares no rule.');

        return substr($section, 0, $at);
    }

    /** §4's CODE -- the comment is stripped first, so its prose cannot satisfy an assertion. */
    private function sectionFour(): string
    {
        $code = $this->code(self::A11Y);

        $at = strpos($code, '.form-control:focus-visible');

        $this->assertNotFalse($at,
            'The a11y sheet no longer restores the ring on `.form-control`, which is §4\'s whole '
            . 'purpose. If it was removed deliberately, this file has to go with it and the '
            . 'measurement in its header has to be answered.');

        return substr($code, $at);
    }

    private function asFocus(string $selector): string
    {
        return str_replace(':focus-visible', ':focus', $selector);
    }

    private function normalise(string $text): string
    {
        $text = (string) preg_replace('/\s+/', ' ', trim($text));

        return (string) preg_replace('/\s*([>+~])\s*/', '$1', $text);
    }

    /** @return list<string> */
    private function themeSwatches(): array
    {
        preg_match_all('/--theme-color:\s*(#[0-9a-fA-F]{6})/', $this->code('public/assets/css/style.css'), $m);

        $swatches = array_values(array_unique(array_map('strtolower', $m[1])));

        $this->assertCount(10, $swatches, 'The host theme no longer offers ten swatches.');

        return $swatches;
    }

    private function focusRing(string $theme): string
    {
        $css = $this->code(self::DS);

        $scope = $theme === 'dark'
            ? '[data-ss-theme="dark"] {'
            : ":root,\n[data-ss-theme=\"light\"] {";

        /* The light scope's selector is written across two lines; normalising the whole sheet
           would move every other offset, so only the needle is matched loosely. */
        $needle = $theme === 'dark' ? $scope : '/:root,\s*\[data-ss-theme="light"\]\s*\{/';

        if ($theme === 'dark') {
            $at = strpos($css, $needle);
            $this->assertNotFalse($at, 'The dark scope is gone from the design system.');
        } else {
            $this->assertSame(1, preg_match($needle, $css, $m, PREG_OFFSET_CAPTURE),
                'The light scope is gone from the design system.');
            $at = $m[0][1];
        }

        $body = substr($css, (int) $at, 4000);

        $this->assertSame(1, preg_match('/--ss-focus-ring:\s*([^;]+);/', $body, $ring),
            "The {$theme} scope does not declare `--ss-focus-ring`.");

        $value = trim($ring[1]);

        if (preg_match('/^var\(\s*(--[a-z0-9-]+)\s*\)$/i', $value, $token)) {
            $this->assertSame(1, preg_match('/' . preg_quote($token[1], '/') . ':\s*(#[0-9a-f]{6})/i', $css, $hit),
                "Primitive {$token[1]} is declared nowhere.");

            return strtolower($hit[1]);
        }

        return strtolower($value);
    }

    /** @return list<string> */
    private function bladeFiles(): array
    {
        $root = dirname(__DIR__, 3) . '/resources/views';
        $out = [];

        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));

        foreach ($it as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.blade.php')) {
                $out[] = $file->getPathname();
            }
        }

        $this->assertNotEmpty($out);

        return $out;
    }

    private function luminance(string $hex): float
    {
        $hex = ltrim($hex, '#');

        $channel = function (int $byte): float {
            $c = $byte / 255;

            return $c <= 0.03928 ? $c / 12.92 : pow(($c + 0.055) / 1.055, 2.4);
        };

        return 0.2126 * $channel((int) hexdec(substr($hex, 0, 2)))
            + 0.7152 * $channel((int) hexdec(substr($hex, 2, 2)))
            + 0.0722 * $channel((int) hexdec(substr($hex, 4, 2)));
    }

    private function ratio(string $a, string $b): float
    {
        $la = $this->luminance($a);
        $lb = $this->luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }
}
