<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * P01-G8 — THE RENDERED-PAGE TEXT-CONTRAST FINDINGS, MADE DURABLE WITHOUT A BROWSER.
 * =================================================================================================
 *
 * §G step 8 asks for the storefront *"contrast-checked"* in Arabic (RTL) and English (LTR) on
 * RENDERED pages. `tests/Support/bin/measure-storefront-text-contrast-live.cjs` is that
 * measurement: 42 captures (7 pages x 3 themes x 2 directions) x 2 appearances, 2,404 text runs,
 * 2,078 of them decidable by a colour-only instrument, **30 below the WCAG 1.4.3 floor**.
 *
 * THAT HARNESS CANNOT RUN IN CI -- it needs Chromium and a `php artisan test` subprocess -- so the
 * figures it produced would decay silently. This file is what stops that: it pins the SOURCE each
 * finding came from and recomputes the ratio in PHP, so a lane that changes one of those colours
 * reddens here and has to re-measure rather than discovering the drift in a browser session nobody
 * runs.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE TWO FINDINGS, AND WHY THEY ARE PINNED RATHER THAN FIXED
 * -------------------------------------------------------------------------------------------------
 *
 * **A. THE NOTIFIER BODY — 24 of the 30, on every theme, both directions, both appearances.
 * REPAIRED 2026-12-13 under `GAP-481`; this file now pins the repair instead of the defect.**
 * `public/assets/css/plugins/notifier.css` sets `color:#999` on `.notifier-container` and
 * `background:#fff` on `.notifier`, and `.notifier-body` is 13px — so 2.85:1 against a 4.5:1 floor.
 * This is the component EVERY storefront error and success message uses (`show_toastr`), so it was
 * an error a shopper could not read, and it was theme- and appearance-independent because the
 * stylesheet is.
 *
 * THE PLUGIN IS UNCHANGED AND STILL SHIPS THOSE COLOURS. It is a bundled stylesheet shared with the
 * merchant panel and three vendored module layouts — six loaders, and `ToastContrastTest` pins its
 * sha256 — so the repair is an OVERRIDE in `public/css/store-syria-ds.css`, confined by
 * `[data-ss-appearance-key]`, the attribute the storefront's pre-paint script sets and nothing else
 * in the repository sets. The three assertions below therefore split into: the plugin still ships
 * the failing pair (so the override is still needed and still written against the right colours),
 * the override is present and confined (so it reaches the storefront and nothing else), and the
 * resulting pairs clear AA in BOTH appearances (so the repair is a repair).
 *
 * THE GAP REGISTER NOMINATED A DIFFERENT HOST AND IT WOULD NOT HAVE WORKED. `GAP-481`'s remedy says
 * *"an override layer (`public/css/storefront-appearance.css` exists for exactly this)"*. That
 * file's own header states the invariant *"LIGHT MODE IS NOT TOUCHED BY ANY RULE IN THIS FILE"* —
 * every rule in it is inside `[data-ss-theme="dark"]` or the `prefers-color-scheme` arm — and this
 * defect is appearance-INDEPENDENT, so half the repair could not live there. The divergence is
 * recorded on the row rather than taken silently.
 *
 * MEASURED AFTER, on rendered documents with the real plugin raising real notifications, by
 * `tests/Support/bin/measure-storefront-toast-contrast.cjs` — 3 themes x 2 directions x 2
 * appearances x 4 notifications x 3 painted pairs = **144 readings, 0 undecidable, 0 below the
 * floor**:
 *
 *     light   title 16.88:1   body 6.42:1   dismiss 6.42:1
 *     dark    title 11.81:1   body 6.17:1   dismiss 6.17:1
 *
 * **B. THE PRODUCT PAGE'S "Description" TAB — 6 of the 30, and the asymmetry is the interesting
 * part. ALREADY REPAIRED, 2026-12-01, under `P03-A-03`, and this file had not caught up.** All
 * three themes' `.tab-button.active` now read `color: var(--brand-ink-on-surface,
 * var(--primary-color))` and the matching `border-color`, and
 * {@see StorefrontProductTabStripInkTest} resolves each theme's var() chain per appearance and
 * asserts the PASS — 4.5:1 for the ink and SC 1.4.11's 3:1 for the 2px border. So the case below
 * no longer pins an open defect: it pins the TOKEN'S VALUE, which is still exactly what it was and
 * is still load-bearing as a BACKGROUND, where white ink clears AA on it. Changing
 * `--primary-color` to "fix" this would move a passing surface to repair one already repaired.
 *
 * As measured, each theme painted that tab's label in its OWN `--primary-color` as INK on the page
 * background:
 *
 *     stylique   #f8796c  2.64:1   fails in LIGHT
 *     greentic   #39843c  3.08:1   fails in DARK
 *     techzonix  #9952e0  3.14:1   fails in DARK
 *
 * A single total would have said "6 failures" and hidden that the themes fail in DIFFERENT
 * appearances, which is precisely what the harness's by-subject table exists to prevent.
 *
 * AND THE THEMES' OWN STYLESHEETS ALREADY DOCUMENT THE RATIO. `main-style.css` carries
 * `#ffffff on #f8796c = 2.64:1   AA for normal text needs 4.5:1` for stylique — the same number
 * this file recomputes, because contrast is symmetric. So the pair was known to fail as a
 * background-and-ink pair; what nobody had measured is that the product page uses it the other way
 * round, as INK on the page, where the same ratio applies and the same floor is missed.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THIS FILE DOES NOT CLAIM
 * -------------------------------------------------------------------------------------------------
 *  - It is NOT the measurement. It pins the inputs the measurement used. The measurement is the
 *    harness, and `docs/development/phase-1/PHASE-01-G8-CONTRAST-EVIDENCE.md` records its output.
 *  - It says NOTHING about text painted over an image. 326 of the 2,404 readings are undecidable by
 *    a colour-only instrument -- `getComputedStyle` cannot see an image's pixels -- and 22 of the
 *    harness's FIRST 50 findings were exactly that mistake, reported as "white on white, 1:1" for a
 *    caption sitting on a category photograph. Those are declared, not counted.
 */
final class StorefrontTextContrastFindingsTest extends TestCase
{
    use StripsSourceComments;

    /** WCAG 2.1 AA 1.4.3 for normal text. Both findings are normal text at their measured sizes. */
    private const FLOOR = 4.5;

    /**
     * FINDING B's three colours, with the ratio the browser measured against the page background
     * each theme paints behind that tab.
     *
     * THE BACKGROUND IS THE MEASURED ONE, READ OUT OF THE HARNESS, NOT GUESSED — and that
     * distinction cost two red cases before it was respected. The first version of this table
     * invented `#15181d` and `#1a1d23` for the two dark themes from what their stylesheets
     * discuss, and the recomputation came out 3.85:1 and 3.73:1 against measured 3.08 and 3.14.
     * The harness had been printing each element's OWN `background-color` — `rgba(0,0,0,0)` for
     * every finding — so the composited value was not in the report to read. It prints the
     * composited pair now, which is what the ratio is computed from and therefore what a reader
     * needs. Both dark themes composite to the same canvas, `#262b33`.
     *
     * Pinning the PAIR rather than the ink alone is what makes the recomputation meaningful.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: float, 4: string}>
     */
    public static function brandInkPairs(): array
    {
        return [
            'stylique light' => ['themes/stylique/assets/css/main-style.css', '#f8796c', '#ffffff', 2.64, 'light'],
            'greentic dark' => ['themes/greentic/assets/css/main-style.css', '#39843c', '#262b33', 3.08, 'dark'],
            'techzonix dark' => ['themes/techzonix/assets/css/main-style.css', '#9952e0', '#262b33', 3.14, 'dark'],
        ];
    }

    /**
     * THE PREMISE: this file's arithmetic is the harness's arithmetic.
     *
     * Without it, every figure below could be self-consistently wrong. The control is stylique's
     * OWN stylesheet comment, which states `#ffffff on #f8796c = 2.64:1` — a number written by
     * somebody else, from a different instrument, which this implementation has to reproduce.
     */
    public function test_premise_the_ratio_this_file_computes_reproduces_a_figure_it_did_not_write(): void
    {
        $this->assertSame(2.64, round($this->contrast('#ffffff', '#f8796c'), 2),
            'this file\'s contrast arithmetic does not reproduce the figure stylique\'s own '
            . 'stylesheet states, so none of the assertions below mean anything');

        /* And the two ends of the scale, so a formula that returned a constant would be caught. */
        $this->assertSame(21.0, round($this->contrast('#000000', '#ffffff'), 2));
        $this->assertSame(1.0, round($this->contrast('#777777', '#777777'), 2));
    }

    /**
     * FINDING A, HALF ONE: the plugin still ships the pair the override is written against.
     *
     * This is NOT a leftover from when the finding was open. The override replaces specific
     * declarations at specific specificities, and if the plugin's own colours moved, the override
     * would be correcting something that is no longer there -- or, worse, would be unnecessary and
     * nobody would know. The sha256 in `ToastContrastTest` says the file is byte-identical; this
     * says what the bytes MEAN for contrast.
     */
    public function test_finding_a_the_plugin_still_ships_the_colours_the_override_corrects(): void
    {
        $css = (string) file_get_contents(base_path('public/assets/css/plugins/notifier.css'));

        $this->assertStringContainsString('.notifier-container{', $css,
            'the notifier plugin stylesheet no longer declares `.notifier-container`, so this '
            . "finding's source has moved and the browser measurement must be re-run");

        $this->assertMatchesRegularExpression('/\.notifier-container\{[^}]*color:#999/', $css,
            "the notifier container's `color:#999` is gone. The GAP-481 override in "
            . 'store-syria-ds.css is written against it; if the plugin itself changed, re-run '
            . 'tests/Support/bin/measure-storefront-toast-contrast.cjs and re-derive the override '
            . 'rather than assuming it still corrects the right declaration.');

        $this->assertMatchesRegularExpression('/\.notifier\{[^}]*background:#fff/', $css,
            "the notifier panel's white background is gone, so the pair this finding is about has "
            . 'changed on the other side');

        $ratio = $this->contrast('#999999', '#ffffff');

        $this->assertSame(2.85, round($ratio, 2),
            'the measured ratio has moved from the 2.85:1 recorded by the rendered-page harness');

        $this->assertLessThan(self::FLOOR, $ratio,
            'the plugin\'s own pair now clears AA by itself at ' . round($ratio, 2) . ':1. That '
            . 'would make the GAP-481 override unnecessary rather than wrong -- re-measure and '
            . 'decide deliberately whether to keep it.');
    }

    /**
     * FINDING A, HALF TWO: the override exists, reaches the storefront, and reaches nothing else.
     *
     * EVERY ONE OF THESE IS A WAY THE REPAIR WOULD SILENTLY STOP WORKING. The confinement attribute
     * is what keeps it off the merchant panel and what lets it on at all; the tokens are what make
     * it follow an appearance; `opacity: 1` is what stops a 6.42:1 colour painting at 3.21:1; and a
     * border property is what would flatten the plugin's status bar in Arabic. None of them is
     * visible in a screenshot of a passing page.
     */
    public function test_finding_a_the_storefront_override_is_present_and_correctly_confined(): void
    {
        $block = $this->gap481Block();

        $this->assertNotSame('', $block,
            'public/css/store-syria-ds.css no longer carries the GAP-481 section, so every '
            . 'storefront toast is back at 2.85:1 and nothing else would say so.');

        foreach ([
            '.notifier' => 'the panel, which must follow the appearance',
            '.notifier-title' => 'the title, which the plugin paints `black` and which would be '
                . 'black on #262b33 the moment the panel moved',
            '.notifier-body' => 'the message itself',
            '.notifier-close' => 'the dismiss control',
        ] as $selector => $why) {
            $this->assertStringContainsString('[data-ss-appearance-key] ' . $selector, $block,
                'the GAP-481 block no longer confines `' . $selector . '` with '
                . '`[data-ss-appearance-key]` (' . $why . '). Unconfined it would paint the '
                . 'merchant panel too; differently confined it may paint nothing at all.');
        }

        foreach (['var(--ss-surface)', 'var(--ss-fg)', 'var(--ss-fg-muted)', 'var(--ss-border)'] as $token) {
            $this->assertStringContainsString($token, $block,
                'the GAP-481 block no longer reads ' . $token . '. A literal colour here is a '
                . 'second source of truth beside the palette and cannot follow an appearance.');
        }

        $this->assertDoesNotMatchRegularExpression('/:\s*#[0-9a-f]{3,8}\b/i', $block,
            'a literal colour appeared in the GAP-481 block.');

        $this->assertMatchesRegularExpression('/notifier-close\s*\{[^}]*opacity:\s*1/s', $block,
            "the plugin's `opacity:.5` on the dismiss control is no longer overridden. It halves "
            . 'whatever contrast the colour achieves: #aaa is 2.32:1 as a colour and 1.48:1 as a '
            . 'pixel.');

        $this->assertDoesNotMatchRegularExpression('/\bborder(-[a-z-]+)?\s*:/', $block,
            'the GAP-481 block sets a border property. The plugin draws its type bar as a PHYSICAL '
            . '`border-left: 4px` recoloured per status, so in Arabic a logical `border-inline-end` '
            . 'resolves onto that same edge and paints a hairline over the status colour. The panel '
            . 'edge is a shadow ring for exactly that reason.');
    }

    /**
     * FINDING A, HALF THREE: the resulting pairs clear AA in both appearances.
     *
     * COMPUTED FROM THE TOKENS THIS REPOSITORY ACTUALLY DECLARES, not from the four hex values the
     * harness printed. A pinned hex would pass while somebody re-solved the palette underneath it,
     * which is the failure {@see StorefrontProductTabStripInkTest} was written to avoid on the tab
     * strip and the same failure here. The figures on the right are what Chromium measured on the
     * rendered documents, and they agree with this arithmetic to the last place.
     */
    public function test_finding_a_the_overridden_toast_clears_aa_in_both_appearances(): void
    {
        $expected = [
            'light title' => ['light', '--ss-fg', 16.88],
            'light body' => ['light', '--ss-fg-muted', 6.42],
            'dark title' => ['dark', '--ss-fg', 11.81],
            'dark body' => ['dark', '--ss-fg-muted', 6.17],
        ];

        foreach ($expected as $case => [$appearance, $ink, $measured]) {
            $surface = $this->designSystemToken('--ss-surface', $appearance);
            $colour = $this->designSystemToken($ink, $appearance);
            $ratio = $this->contrast($colour, $surface);

            $this->assertSame($measured, round($ratio, 2), sprintf(
                '%s: `%s` (%s) on `--ss-surface` (%s) now computes %s:1 where '
                . 'measure-storefront-toast-contrast.cjs measured %s:1 in Chromium. Re-run that '
                . 'harness and replace the figure rather than editing it to match.',
                $case, $ink, $colour, $surface, round($ratio, 2), $measured
            ));

            $this->assertGreaterThanOrEqual(self::FLOOR, $ratio, sprintf(
                '%s: the storefront toast is BACK BELOW the AA floor at %s:1. GAP-481 is a '
                . 'regression, not a drift -- every storefront error and success message is '
                . 'affected, on all three themes and in both directions.',
                $case, round($ratio, 2)
            ));
        }

        /* The dismiss control carries the body's ink, so its figure is the body's. Asserted rather
           than implied, because the plugin gives it a DIFFERENT colour (#aaa) and the override is
           what makes the two agree -- if they ever diverge, the harness's two identical columns
           would quietly stop being identical and nobody reads a column for sameness. */
        $block = $this->gap481Block();

        $this->assertMatchesRegularExpression(
            '/notifier-close\s*\{[^}]*color:\s*var\(--ss-fg-muted\)/s',
            $block,
            'the dismiss control no longer takes the body ink, so the 6.42:1 / 6.17:1 figures '
            . 'measured for it no longer follow from the body figures above.'
        );
    }

    /** The rendered-page toast harness must still exist and still declare what it measures. */
    public function test_the_toast_harness_is_still_present_and_still_names_its_scope(): void
    {
        $path = 'tests/Support/bin/measure-storefront-toast-contrast.cjs';

        $this->assertFileExists(base_path($path),
            'the toast measurement is gone. The storefront SWEEP cannot replace it: a toast is '
            . 'built at run time by notifier.js, so none of the 42 captures contains one, and a '
            . 'sweep over them reports a clean storefront while saying nothing about this surface '
            . '-- which is how a 2.85:1 message survived a rendered-page contrast gate.');

        $source = (string) file_get_contents(base_path($path));

        foreach ([
            'SS_TOAST_SELFTEST' => 'the positive control, which is the only thing proving the '
                . 'plugin stylesheet is loaded and the override is what moves the numbers',
            'data-ss-appearance-key' => 'the confinement premise, without which a clean reading '
                . 'would be a reading of the plugin by accident',
            'fgWithOpacity' => 'element opacity in the figure, without which #aaa reads 2.32:1 '
                . 'instead of the 1.48:1 it paints',
            'undecidable' => 'an image counted as a colour',
            'APPEARANCES' => 'one appearance only',
        ] as $limb => $why) {
            $this->assertStringContainsString($limb, $source,
                'the toast harness no longer carries its `' . $limb . '` limb: ' . $why . '.');
        }
    }

    /** FINDING B, one case per theme, each with its own appearance. */
    #[DataProvider('brandInkPairs')]
    public function test_finding_b_each_themes_brand_ink_still_fails_aa_on_its_own_page(
        string $stylesheet,
        string $ink,
        string $page,
        float $measured,
        string $appearance
    ): void {
        $css = $this->sourceWithoutComments($stylesheet);

        $this->assertStringContainsString('--primary-color: ' . $ink, $css,
            $stylesheet . ' no longer declares `--primary-color: ' . $ink . '`. COMMENTS ARE '
            . 'STRIPPED before this check, because all three of these stylesheets discuss their own '
            . 'contrast ratios in prose and a census that read the prose would pass with the token '
            . 'deleted — the trap CLAUDE.md records eight times.');

        $ratio = $this->contrast($ink, $page);

        $this->assertSame($measured, round($ratio, 2),
            'the ' . $appearance . '-appearance pair ' . $ink . ' on ' . $page . ' now computes '
            . round($ratio, 2) . ':1 where the browser measured ' . $measured . ':1');

        $this->assertLessThan(self::FLOOR, $ratio,
            'this pair now clears AA as a pair. It is pinned because `--primary-color` is still '
            . 'load-bearing as a BACKGROUND on every theme; the COMPONENT that used to paint it as '
            . 'ink was repaired under P03-A-03 and is asserted by StorefrontProductTabStripInkTest. '
            . 'If the token itself moved, re-measure both uses before changing either.');
    }

    /**
     * FINDING B IS CLOSED, AND THIS IS WHAT CLOSED IT -- asserted here because the case above still
     * reads like an open defect to anyone who meets it first.
     *
     * The three cases above pin a COLOUR. What was wrong was a COMPONENT: the product page's tab
     * strip painted that colour as ink. All three themes now read the deepened/lightened ink token
     * instead, with both appearance arms, and {@see StorefrontProductTabStripInkTest} resolves the
     * var() chain and asserts the pass. This assertion is the pointer between the two files, so a
     * lane that re-points the component cannot leave finding B describing a defect that is gone.
     */
    #[DataProvider('brandInkPairs')]
    public function test_finding_b_the_component_no_longer_paints_the_brand_colour_as_ink(
        string $stylesheet,
        string $ink,
        string $page,
        float $measured,
        string $appearance
    ): void {
        $css = $this->sourceWithoutComments($stylesheet);

        $this->assertMatchesRegularExpression(
            '/\.tab-button\.active\s*\{[^}]*color:\s*var\(--brand-ink-on-surface/s',
            $css,
            $stylesheet . ": `.tab-button.active` no longer takes its ink from "
            . '`--brand-ink-on-surface`. That rule IS finding B: with `var(--primary-color)` back '
            . 'in it the Description tab returns to ' . $measured . ':1 in ' . $appearance
            . '. See StorefrontProductTabStripInkTest, which measures the resolved value.'
        );
    }

    /** The harness itself must still exist and still declare what it measures. */
    public function test_the_rendered_page_harness_is_still_present_and_still_names_its_scope(): void
    {
        $path = 'tests/Support/bin/measure-storefront-text-contrast-live.cjs';

        $this->assertFileExists(base_path($path),
            'the rendered-page measurement is gone, and this file only pins its INPUTS — without '
            . 'it, P01-G8 has no measurement at all');

        $source = (string) file_get_contents(base_path($path));

        foreach (['APPEARANCES', 'undecidable', 'plantKnownBad', 'makeSettler'] as $limb) {
            $this->assertStringContainsString($limb, $source,
                'the harness no longer carries its `' . $limb . '` limb. Each one is a way the '
                . 'measurement would otherwise lie: one appearance only, an image counted as a '
                . 'colour, an instrument gone quiet, or a moving page.');
        }
    }

    // ---------------------------------------------------------------------------------------------

    /** The GAP-481 section of the design system stylesheet, declarations only. */
    private function gap481Block(): string
    {
        $css = (string) file_get_contents(base_path('public/css/store-syria-ds.css'));
        $open = strpos($css, 'GAP-481 — THE STOREFRONT TOAST A SHOPPER CANNOT READ');

        if ($open === false) {
            return '';
        }

        $block = substr($css, $open);

        /* THE SLICE STARTS INSIDE THE OPENING COMMENT -- it anchors on the section banner, which is
           a line of comment prose -- so it begins with a dangling tail whose `/*` is behind it.
           Left in, the comment strip below finds nothing to pair that tail with, the BEFORE table
           survives, and its `#999` / `#fff` / `#262b33` read as declarations: the no-hex assertion
           then fails against the very prose that explains which colours are being REPLACED. Caught
           by that assertion on the first run, and it is the same trap ToastContrastTest::block()
           records hitting twice before it -- which is the argument for both files carrying it. */
        if (($close = strpos($block, '*/')) !== false) {
            $first = strpos($block, '/*');

            if ($first === false || $close < $first) {
                $block = substr($block, $close + 2);
            }
        }

        /* Comments stripped for the reason every census in this repository strips them: the
           block's own prose quotes `#999`, `#fff`, `border-left: 4px` and `opacity:.5` while
           explaining what it replaces, and a check that read the prose would be satisfied with
           every rule deleted. */
        return (string) preg_replace('{/\*.*?\*/}s', '', $block);
    }

    /**
     * A design-system token's value in one appearance, through AT MOST ONE `var()` hop.
     *
     * DELIBERATELY NOT A GENERAL RESOLVER. `StorefrontProductTabStripInkTest` has one for the theme
     * palettes, and a second general copy is the duplication CLAUDE.md records as having shipped a
     * brace walk that was wrong AND passing. The four values this file needs are either literal
     * (the dark arm) or one hop into the grey scale (the light arm), so this resolves exactly that
     * and FAILS on anything deeper rather than guessing -- if the palette grows a second hop, this
     * reddens and a reader decides, which is the point of a ratchet.
     */
    private function designSystemToken(string $name, string $appearance): string
    {
        $css = (string) preg_replace(
            '{/\*.*?\*/}s', '', (string) file_get_contents(base_path('public/css/store-syria-ds.css'))
        );

        $marker = $appearance === 'dark' ? '[data-ss-theme="dark"]' : '[data-ss-theme="light"]';
        $raw = $this->declarationIn($css, $marker, $name);

        $this->assertNotNull($raw, sprintf(
            '`%s` is not declared in the `%s` block of store-syria-ds.css, so the %s figures below '
            . 'would be computed from nothing.', $name, $marker, $appearance
        ));

        if (preg_match('/^var\(\s*(--[a-z0-9-]+)\s*\)$/i', (string) $raw, $m) === 1) {
            $raw = $this->declarationIn($css, ':root', $m[1]);

            $this->assertNotNull($raw, sprintf(
                '`%s` resolves to `%s`, which the `:root` block does not declare.', $name, $m[1]
            ));
        }

        $this->assertMatchesRegularExpression('/^#[0-9a-f]{3,8}$/i', (string) $raw, sprintf(
            '`%s` in the %s appearance resolves to `%s`, which is not a literal colour after one '
            . 'hop. This resolver deliberately goes no deeper -- extend it on purpose, with a '
            . 'reason, rather than widening the regex until it passes.', $name, $appearance, $raw
        ));

        return (string) $raw;
    }

    /** The last value `$name` is given inside the first rule whose selector names `$marker`. */
    private function declarationIn(string $css, string $marker, string $name): ?string
    {
        if (preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER) === false) {
            return null;
        }

        $found = null;

        foreach ($rules as $rule) {
            if (! str_contains($rule[1], $marker)) {
                continue;
            }

            if (preg_match_all('/' . preg_quote($name, '/') . '\s*:\s*([^;{}]+);/i', $rule[2], $hits)) {
                $found = trim(end($hits[1]));
            }
        }

        return $found;
    }

    /** WCAG 2.1 relative luminance and contrast — the same formula the harness uses. */
    private function contrast(string $a, string $b): float
    {
        $l = [$this->luminance($a), $this->luminance($b)];
        rsort($l);

        return ($l[0] + 0.05) / ($l[1] + 0.05);
    }

    private function luminance(string $hex): float
    {
        $hex = ltrim($hex, '#');

        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }

        $channel = static function (int $value): float {
            $s = $value / 255;

            return $s <= 0.03928 ? $s / 12.92 : (($s + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel((int) hexdec(substr($hex, 0, 2)))
            + 0.7152 * $channel((int) hexdec(substr($hex, 2, 2)))
            + 0.0722 * $channel((int) hexdec(substr($hex, 4, 2)));
    }
}
