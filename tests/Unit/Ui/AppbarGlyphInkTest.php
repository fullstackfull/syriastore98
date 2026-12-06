<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;

/**
 * P02-B4 step 2 / P2.5-APPBAR-INK — the four header glyphs whose ink is a literal, two of them
 * at 1.42:1 in dark mode, and none of them visible to a text-node contrast harness.
 * =================================================================================================
 *
 * `P02-B4`'s status cell says it in terms: *"The header's styling has NOT moved onto design-system
 * tokens; it is an additive scope only."* D-25 step 1 moved exactly one declaration —
 * `.ss-appbar { color: var(--ss-fg-muted) }` — and its own note in the stylesheet says the next
 * step belongs to whatever moves a SURFACE, with a before/after. **Measured here, the surface is
 * the wrong next step and the glyphs are the right one.**
 *
 * WHY NOT THE SURFACE. The host paints the dark header `#292a33` and the dark sidebar `#1c232f`;
 * the design system's `--ss-surface` is `#262b33` in dark. So moving the header onto the token
 * would put it on a THIRD grey, three values per channel away from every host card beside it —
 * which is the collision step 1's note was protecting against, arriving from the other direction.
 * The sidebar is `#1c232f` in BOTH sheets and is not token-driven either, and `custom-color.css`
 * drives the active sidebar item off the merchant's own chosen colour, which is a product
 * feature. None of that is a repair; it is a token-reconciliation question for whoever owns both.
 *
 * WHAT IS A REPAIR, MEASURED IN THE SHEETS RATHER THAN READ OFF THE MARKUP. Most header controls
 * draw with a Tabler `<i>`, which is a FONT: it takes `color`, so step 1 already put them on
 * `--ss-fg-muted` in both themes. SIX draw with an inline `<svg>`, whose ink is a PRESENTATION
 * ATTRIBUTE. A font follows `color`; a presentation attribute does not, and a CSS declaration
 * beats one. So the glyph controls are a different colour from the font ones, in both themes, and
 * nothing said so:
 *
 *   4 stroked, `stroke="#060606"`   the language globe, Store Link, POS, the store megamenu —
 *                                   every one of them merchant-visible on every screen
 *   1 filled,  `fill="#060606"`     the operator's Clear Cache glyph
 *   1 stroked, `stroke="currentColor"`  THE ACCOUNT GLYPH, WHICH ALREADY SAID THE RIGHT THING AND
 *                                   WAS ALREADY LOSING. Its attribute is correct and the host's
 *                                   dark rule overrides it anyway, so it painted `#808191` in
 *                                   dark like the literals beside it. **That is the decisive
 *                                   evidence that changing the markup is not the fix**: a reader
 *                                   auditing this partial would have marked that glyph done.
 *
 * The figures, per element type, because the host's rescue rule does not cover them all:
 *
 *                                      light (en + ar)            dark (en + ar)
 *   `path` / `rect` / `circle`         #060606 on #ffffff         #808191 on #292a33
 *                                        20.26:1 — passes,          **3.71:1** — the host's own
 *                                        off-token, visibly          literal, barely over
 *                                        heavier than its            WCAG 1.4.11's 3:1 for a
 *                                        neighbours                  graphic that IS the control
 *   Store Link's `<polyline>`          #060606 on #ffffff         **#060606 on #292a33 = 1.42:1**
 *   Clear Cache's filled `path`        #060606 on #ffffff         **#060606 on #292a33 = 1.42:1**
 *
 * THE TWO 1.42:1 READINGS ARE THE FINDING, AND THE SECOND COLUMN EXPLAINS BOTH. The host's dark
 * rescue rule (`style-dark.css` and `rtl-style-dark.css`, both) is
 * `.dash-header .dash-head-link svg path, … rect, … line, … circle { stroke: #808191 }`. It names
 * four element types and sets `stroke`. So a `<polyline>` is not covered — one element of the
 * three-element Store Link glyph stays near-black while the other two go grey — and a FILLED path
 * is not covered either, because `fill` is a different property. A merchant on a dark page sees
 * a house icon with a missing roofline.
 *
 * NO TEXT-NODE CONTRAST WALK CAN SEE ANY OF IT. This project's instrument is a compositing walk
 * over TEXT nodes, and an `<svg>` contains none — which is why `check-header-contrast-live.cjs`
 * reports all 30 header text nodes clean in all four configurations while two glyphs sit at
 * 1.42:1 beside them. `GridCardIconContrastTest` is the same class of defect found the same way
 * on the order grid card (#000000 on #292A33 = 1.47:1), and this file follows its shape
 * deliberately.
 *
 * THE REPAIR IS `currentColor` PLUS ONE SCOPED RULE, and the rule is needed for exactly one
 * reason: a CSS declaration beats a presentation attribute, so `stroke="currentColor"` in the
 * markup would still lose to the host's `stroke: #808191`. The rule is specificity 0-3-2 against
 * the host's 0-2-2, so it wins on specificity and not on load order — which matters, because
 * `store-syria-ds.css` being last is a property of one layout file. `fill` needs no rule: no
 * stylesheet in the admin sets `fill` on a header glyph, which is asserted below rather than
 * assumed, and the attribute therefore carries.
 *
 * AFTER: every glyph is `--ss-fg-muted`, the token the other five already use —
 * **6.42:1 in light, 6.18:1 in dark**, in both languages, and the eight controls finally match.
 */
class AppbarGlyphInkTest extends TestCase
{
    private const HEADER = 'resources/views/partision/header.blade.php';
    private const DS = 'public/css/store-syria-ds.css';

    /** The host's dark header background. `style-dark.css` `.dash-header:not(.transprent-bg)`. */
    private const DARK_HEADER = '#292a33';
    private const LIGHT_HEADER = '#ffffff';

    /** `--ss-fg-muted`: `--ss-grey-600` in light, the explicit dark override. */
    private const MUTED_LIGHT = '#5b5f66';
    private const MUTED_DARK = '#a7abb2';

    /** What the glyphs carried before: the markup literal and the host's dark rescue colour. */
    private const LITERAL = '#060606';
    private const HOST_DARK_STROKE = '#808191';

    private function path(string $relative): string
    {
        return dirname(__DIR__, 3) . '/' . $relative;
    }

    private function read(string $relative): string
    {
        $path = $this->path($relative);
        $this->assertFileExists($path, "premise: {$relative} exists");

        return (string) file_get_contents($path);
    }

    /** Blade comments are not markup. A census that reads them is satisfied by prose about it. */
    private function header(): string
    {
        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $this->read(self::HEADER));
    }

    // =============================================================================================
    //  THE MEASUREMENT — stated as arithmetic so the figures in the docblock cannot drift
    // =============================================================================================

    public function test_the_before_and_after_figures_quoted_above_are_the_arithmetic(): void
    {
        $this->assertSame('20.26', $this->ratio(self::LITERAL, self::LIGHT_HEADER),
            'the literal-on-white figure quoted above is not what the formula gives');
        $this->assertSame('1.42', $this->ratio(self::LITERAL, self::DARK_HEADER),
            'the 1.42:1 dark reading — the uncovered polyline and the filled operator glyph — is '
            . 'not what the formula gives, so the docblock and the code disagree');
        $this->assertSame('3.71', $this->ratio(self::HOST_DARK_STROKE, self::DARK_HEADER),
            'the host\'s own dark rescue colour no longer measures 3.71:1');

        $this->assertSame('6.42', $this->ratio(self::MUTED_LIGHT, self::LIGHT_HEADER),
            'the repaired light figure is not 6.42:1');
        $this->assertSame('6.18', $this->ratio(self::MUTED_DARK, self::DARK_HEADER),
            'the repaired dark figure is not 6.18:1');

        // AND THE REPAIR MUST BE AN IMPROVEMENT IN DARK IN BOTH DIRECTIONS, not only against the
        // literal. 3.71 -> 6.18 is the one that matters: the host's rescue colour was already
        // over WCAG's graphical 3:1, so "it was failing" would be the wrong argument for three of
        // the four glyph parts. The argument is coherence plus the two that really do fail.
        $this->assertGreaterThan(
            (float) $this->ratio(self::HOST_DARK_STROKE, self::DARK_HEADER),
            (float) $this->ratio(self::MUTED_DARK, self::DARK_HEADER),
            'the token is darker against the dark header than the host literal it replaces'
        );
    }

    public function test_premise_the_token_values_this_test_computes_with_are_the_declared_ones(): void
    {
        $css = $this->read(self::DS);

        $this->assertMatchesRegularExpression('/--ss-grey-600:\s*' . self::MUTED_LIGHT . '/i', $css,
            '`--ss-grey-600` is no longer ' . self::MUTED_LIGHT . ', so every light figure above '
            . 'is arithmetic about a colour the product does not use');
        /*
         * BOTH DARK SCOPES, AND THE MUTATION HARNESS IS WHY. The first version asked
         * `assertMatchesRegularExpression`, which is satisfied by ONE occurrence — and there are
         * two: the explicit `[data-ss-theme="dark"]` block and the `prefers-color-scheme: dark`
         * block for `[data-ss-theme="auto"]`. Mutation 8 of
         * `tests/Support/bin/mutate-p02b4-appbar-glyph-ink.py` changes the explicit one only, and
         * SURVIVED: a merchant on `auto` would have kept the measured colour while a merchant who
         * chose dark got an unmeasured one, and the figures above would have gone on agreeing
         * with themselves. The design system already treats this pair as one value —
         * `docs/design-system/README.md`'s contrast run fails if the auto scope drifts from dark
         * — so the premise is a COUNT, not a match.
         */
        $this->assertSame(2, preg_match_all('/--ss-fg-muted:\s*' . self::MUTED_DARK . '/i', $css),
            '`--ss-fg-muted` is not ' . self::MUTED_DARK . ' in BOTH dark scopes (the explicit '
            . '`[data-ss-theme="dark"]` one and the `prefers-color-scheme` one for `auto`), so '
            . 'the dark figures above describe only one of the two ways a merchant gets a dark '
            . 'page');
        $this->assertMatchesRegularExpression('/--ss-fg-muted:\s*var\(--ss-grey-600\)/i', $css,
            'the light `--ss-fg-muted` no longer resolves through `--ss-grey-600`');
    }

    public function test_premise_step_one_put_the_headers_inherited_colour_on_the_token(): void
    {
        // The whole repair is "make the glyphs follow `color`", which is only a repair if `color`
        // is the token. If step 1 were reverted these glyphs would follow `#525b69` instead.
        $this->assertMatchesRegularExpression(
            '/\.ss-appbar\s*\{[^}]*color:\s*var\(--ss-fg-muted\)/s',
            $this->withoutCssComments($this->read(self::DS)),
            'D-25 step 1\'s `.ss-appbar { color: var(--ss-fg-muted) }` is gone from the live css, '
            . 'so `currentColor` on a glyph no longer resolves to the design system token'
        );
    }

    public function test_premise_the_host_really_does_override_a_stroke_attribute_in_dark(): void
    {
        // If this stops being true the scoped rule is unnecessary rather than broken — but the
        // reason it carries 0-3-2 of specificity would have changed, and that should be noticed.
        foreach (['style-dark.css', 'rtl-style-dark.css'] as $sheet) {
            $this->assertMatchesRegularExpression(
                '/\.dash-header\s+\.dash-head-link\s+svg\s+path,[^{]*\{[^}]*stroke:\s*'
                    . self::HOST_DARK_STROKE . '/is',
                $this->read('public/assets/css/' . $sheet),
                "public/assets/css/{$sheet} no longer sets a literal stroke on the header glyphs, "
                . 'so the scoped rule below may no longer be necessary — re-read before removing it'
            );
        }
    }

    public function test_premise_no_admin_stylesheet_sets_fill_on_a_header_glyph(): void
    {
        // This is what lets `fill="currentColor"` carry as a presentation attribute with no rule
        // of its own. Data-URI fills are not rules and are excluded by reading declarations only.
        foreach ([
            'public/assets/css/style.css',
            'public/assets/css/style-dark.css',
            'public/assets/css/style-rtl.css',
            'public/assets/css/rtl-style-dark.css',
            'public/css/custom.css',
            'public/css/rtl-custom.css',
        ] as $sheet) {
            $this->assertDoesNotMatchRegularExpression(
                '/\.dash-(header|head-link)[^{,]*(svg|path)[^{]*\{[^}]*(^|[^-])fill:/im',
                $this->withoutCssComments($this->read($sheet)),
                "{$sheet} now sets `fill` on a header glyph, so the `fill=\"currentColor\"` "
                . 'attribute no longer decides the operator glyph\'s ink'
            );
        }
    }

    // =============================================================================================
    //  THE SLICE
    // =============================================================================================

    public function test_no_header_glyph_carries_a_hard_coded_ink(): void
    {
        $header = $this->header();

        // ENUMERATE THE SAFE SET: `none` and `currentColor` are the only inks a glyph in themed
        // chrome may name. A dangerous-values list would be short by the next literal somebody
        // pastes, and `#060606` arrived here by paste from a generated React component.
        preg_match_all('/\b(fill|stroke)="([^"]*)"/i', $header, $m, PREG_SET_ORDER);

        $this->assertNotSame([], $m, 'premise: the header declares no ink at all, so this census '
            . 'is measuring nothing — the glyphs were probably replaced');

        foreach ($m as [$whole, $property, $value]) {
            $this->assertContains(strtolower(trim($value)), ['none', 'currentcolor'],
                "resources/views/partision/header.blade.php carries `{$whole}`. A literal ink in "
                . 'themed chrome does not follow the theme: `' . self::LITERAL . '` measures '
                . $this->ratio(self::LITERAL, self::DARK_HEADER) . ':1 on the dark header. Use '
                . '`currentColor`, which resolves to `--ss-fg-muted` through `.ss-appbar`');
        }
    }

    public function test_the_stroked_glyphs_defeat_the_hosts_dark_literal(): void
    {
        $live = $this->withoutCssComments($this->read(self::DS));

        // `polyline` IS IN THE LIST AND IS THE ONE THE HOST FORGOT. Without it the Store Link
        // glyph's roofline stays at 1.42:1 in dark while the rest of the same icon is repaired,
        // which is a worse reading than leaving the whole icon alone.
        foreach (['path', 'rect', 'line', 'circle', 'polyline'] as $element) {
            $this->assertMatchesRegularExpression(
                '/\.ss-appbar\s+\.dash-head-link\s+svg\.ss-appbar__glyph\s+' . $element . '\b/',
                $live,
                "the scoped rule does not name `{$element}`, so that part of a header glyph is "
                . 'still inked by the host — `#' . ltrim(self::HOST_DARK_STROKE, '#')
                . '` at 3.71:1 for the four the host covers, and ' . self::LITERAL . ' at 1.42:1 '
                . 'for `polyline`, which it does not'
            );
        }

        $this->assertMatchesRegularExpression(
            '/\.ss-appbar\s+\.dash-head-link\s+svg\.ss-appbar__glyph\s+polyline\s*\{[^}]*'
                . 'stroke:\s*currentColor/s',
            $live,
            'the rule exists but does not set `stroke: currentColor`, so the glyphs do not follow '
            . 'the header\'s own token'
        );

        /*
         * AND NO `!important`, which it does not need and must not have. The rule wins on
         * SPECIFICITY — 0-3-2 against the host's 0-2-2 — so it does not depend on
         * `store-syria-ds.css` being the last sheet the layout links, which is a property of one
         * Blade file. An `!important` here would also outrank any future state rule a hover or
         * focus treatment wanted to give these glyphs, which is the reason
         * `GridCardIconContrastTest` refuses one on the same class of repair.
         */
        preg_match('/\.ss-appbar\s+\.dash-head-link\s+svg\.ss-appbar__glyph[^{]*\{([^}]*)\}/s', $live, $body);
        $this->assertNotSame([], $body, 'premise: the scoped rule could not be extracted');
        $this->assertStringNotContainsString('!important', $body[1],
            'the scoped glyph rule carries `!important`. It wins on specificity (0-3-2 against '
            . 'the host\'s 0-2-2) and does not need one, and an `!important` would outrank any '
            . 'later hover or focus treatment for these same glyphs');
    }

    /**
     * THE CLASS MUST BE ON THE FIVE STROKED GLYPHS AND NOT ON THE FILLED ONE, and that is not
     * tidiness. `stroke: currentColor` on a FILLED path paints a hairline outline on a glyph that
     * asked for none — the default `stroke-width` is 1 — so the operator's Clear Cache icon would
     * gain an outline as a side effect of a colour fix.
     */
    public function test_the_scope_class_is_on_the_stroked_glyphs_only(): void
    {
        $header = $this->header();

        preg_match_all('/<svg\b[^>]*>/i', $header, $m);
        $this->assertCount(6, $m[0],
            'the header renders ' . count($m[0]) . ' inline SVGs, not 6: this file\'s whole '
            . 'argument is which of them is stroked and which is filled, so re-read it rather '
            . 'than moving the number');

        $stroked = 0;
        $filled = 0;

        foreach ($m[0] as $tag) {
            $hasClass = (bool) preg_match('/\bclass="[^"]*\bss-appbar__glyph\b/', $tag);

            if (preg_match('/\bstroke="currentColor"/i', $tag)) {
                $stroked++;
                $this->assertTrue($hasClass,
                    "a stroked header glyph does not carry `ss-appbar__glyph`, so the host's "
                    . 'dark literal still wins over its `currentColor` attribute: ' . $tag);
                continue;
            }

            $filled++;
            $this->assertFalse($hasClass,
                '`ss-appbar__glyph` is on a glyph that is not stroked, so the scoped rule will '
                . 'paint a 1px outline on a filled icon: ' . $tag);
        }

        $this->assertSame(5, $stroked, 'the five stroked header glyphs are not all stroked');
        $this->assertSame(1, $filled, 'the one filled glyph is not the only filled one');
    }

    // =============================================================================================
    //  THE CRUFT THAT CAME WITH THEM — measured dead, not assumed dead
    // =============================================================================================

    /**
     * THE THREE PASTED GLYPHS CARRY TAILWIND CLASSES, AND THE MERCHANT ADMIN IS NOT TAILWIND.
     * CLAUDE.md records the measurement: `@vite` appears in zero views and there is no
     * `public/build`, so the build toolchain is installed and never loaded. Measured again here
     * against every admin stylesheet the layout links — none of the five selectors is defined
     * anywhere — so `w-4 h-4` and `w-5 h-5 mr-3 text-primary` styled nothing. `mr-3` is also a
     * PHYSICAL-direction utility and `text-primary` cannot colour an SVG whose ink is an
     * attribute, so two of them would have been wrong even in a project that loaded Tailwind.
     */
    public function test_the_header_glyphs_carry_no_dead_utility_classes(): void
    {
        $header = $this->header();
        $sheets = '';

        foreach ([
            'public/assets/css/style.css',
            'public/assets/css/style-dark.css',
            'public/css/custom.css',
            'public/css/store-syria-ds.css',
        ] as $sheet) {
            $sheets .= $this->read($sheet);
        }

        foreach (['w-4', 'h-4', 'w-5', 'h-5', 'mr-3'] as $utility) {
            // PREMISE FIRST: the class really is undefined. If a sheet ever defines it the
            // argument for removing it changes, and this should fail rather than pass quietly.
            $this->assertDoesNotMatchRegularExpression('/\.' . preg_quote($utility, '/') . '\b/', $sheets,
                "`.{$utility}` is now defined in an admin stylesheet, so it is no longer dead and "
                . 'the reason it was removed from the header needs re-reading');

            $this->assertDoesNotMatchRegularExpression(
                '/<svg\b[^>]*\bclass="[^"]*\b' . preg_quote($utility, '/') . '\b/i',
                $header,
                "a header glyph carries `{$utility}`, a utility class no admin stylesheet defines"
            );
        }
    }

    /**
     * AND THEY CARRY BUILD METADATA FROM ANOTHER PROJECT. `data-replit-metadata` names
     * `client/src/components/icons/CustomIcons.tsx`, a path that does not exist in this
     * repository, and it shipped on every merchant page. Scoped to first-party views, because
     * `packages/workdo/` is vendored and not ours to edit.
     */
    public function test_no_first_party_view_ships_foreign_build_metadata(): void
    {
        $offenders = [];

        $base = dirname(__DIR__, 3) . '/resources/views';
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
        );

        $scanned = 0;

        foreach ($it as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $scanned++;
            $source = (string) file_get_contents($file->getPathname());

            if (str_contains($source, 'data-replit-metadata') || str_contains($source, 'data-component-name')) {
                $offenders[] = str_replace($base . '/', '', $file->getPathname());
            }
        }

        $this->assertGreaterThan(500, $scanned,
            'premise: this walk scanned only ' . $scanned . ' Blade files, so an empty result '
            . 'below would be vacuous');

        $this->assertSame([], $offenders,
            'these first-party views ship `data-replit-metadata` / `data-component-name` '
            . 'attributes naming a React source tree that is not in this repository');
    }

    // =============================================================================================
    //  ARITHMETIC
    // =============================================================================================

    private function ratio(string $a, string $b): string
    {
        $la = $this->luminance($a);
        $lb = $this->luminance($b);

        return number_format((max($la, $lb) + 0.05) / (min($la, $lb) + 0.05), 2, '.', '');
    }

    private function luminance(string $hex): float
    {
        $hex = ltrim($hex, '#');
        $channel = static function (int $v): float {
            $s = $v / 255;

            return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel((int) hexdec(substr($hex, 0, 2)))
            + 0.7152 * $channel((int) hexdec(substr($hex, 2, 2)))
            + 0.0722 * $channel((int) hexdec(substr($hex, 4, 2)));
    }

    private function withoutCssComments(string $css): string
    {
        $out = '';
        $n = strlen($css);

        for ($i = 0; $i < $n;) {
            if ($css[$i] === '/' && $i + 1 < $n && $css[$i + 1] === '*') {
                $end = strpos($css, '*/', $i + 2);
                $end = $end === false ? $n : $end + 2;
                for ($k = $i; $k < $end; $k++) {
                    $out .= $css[$k] === "\n" ? "\n" : ' ';
                }
                $i = $end;
                continue;
            }
            $out .= $css[$i];
            $i++;
        }

        return $out;
    }
}
