<?php

namespace Tests\Unit\Ui;

use App\Support\Branding\StoreSyriaBrand;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * `D-25` — THE INK ON THE HOST'S BRAND FILL IS NOT THE INK ON THE DESIGN SYSTEM'S BRAND FILL.
 * =================================================================================================
 *
 * THE OWNER DECISION. `OWNER-DECISION-PACKAGE.md`, `DECIDED 2026-11-30 (batch six)`: *"Fix both —
 * contrast now, tap targets now."* The 22 contrast findings `P06-06` had left open were measured
 * to be ONE COLOUR PAIR in shared admin chrome, and the owner accepted explicitly that repainting
 * it "changes the appearance of every merchant's screen across all 70 modules".
 *
 * THE PAIR, measured in the running admin as both principals, in all four theme/direction
 * combinations, with `APP_DEBUG=false`:
 *
 *     rgb(4,34,42) on rgb(51,93,168)   ->  2.58:1   against AA's 4.5:1
 *
 * THE MECHANISM, and it is not a bad colour choice — it is one token doing two jobs.
 *
 *   `--ss-on-brand` means "ink that belongs on `--ss-brand`". In dark mode `--ss-brand` is the
 *   CYAN end of the logo gradient (`--ss-cyan-500`, #2ac3e5) and the ink solved against it is
 *   #04222a, which measures 7.92:1. That pair is correct and this file asserts it stays correct.
 *
 *   But three families of HOST chrome also read `--ss-on-brand`, and their fill is not
 *   `--ss-brand` at all — it is `--color-customColor`, the MERCHANT'S OWN brand, which
 *   `public/css/custom-color.css` paints onto the active sidebar item and which the platform
 *   defaults to `StoreSyriaBrand::CHROME_DEFAULT` (#335da8). A near-black ink on a mid blue is
 *   the 2.58:1 above.
 *
 * NO SINGLE VALUE CAN FIX IT, AND THAT IS ASSERTED RATHER THAN ASSUMED — it is the whole reason
 * the repair re-points the token instead of changing it. Against #2ac3e5 the lightest ink that
 * exists, pure white, reaches only 2.09:1; against #335da8 the darkest ink that exists, pure
 * black, reaches only 3.27:1. So the two grounds have DISJOINT sets of AA-passing inks, and any
 * change to `--ss-on-brand`'s value breaks one of them. `test_no_single_ink_can_serve_both_grounds`
 * is that proof, and it is the test a later reader should look at before "simplifying" this.
 *
 * THE REPAIR USES A MECHANISM THIS CODEBASE ALREADY BUILT AND THEN MISWIRED BY ONE HYPHEN.
 * `resources/views/layouts/app.blade.php`'s first-in-body script computes `--ss-onbrand` — no
 * hyphen — from the merchant's own `--theme-color` by measured WCAG ratio, choosing white or a
 * near-black. That is exactly "ink for the host's brand fill". `store-syria-ds.css`'s own comment
 * records the hyphen collision from the other direction ("THE TOKEN NAME WAS `--ss-onbrand` AND
 * THE DECLARED ONE IS `--ss-on-brand` -- one hyphen, and it cost a dark-mode contrast failure"),
 * and the correction made there pointed a DESIGN-SYSTEM component at the design-system token,
 * which was right for that component and wrong for the host chrome beside it.
 *
 * So the dark-mode chrome gets `--ss-on-brand: var(--ss-onbrand, …)` — the per-brand ink — scoped
 * to exactly the selectors that carry the host fill. `test_the_script_ink_clears_aa_on_every_host
 * _preset_and_on_the_platform_default` runs the script's own arithmetic over all ten presets plus
 * the platform default, so the claim is "correct for every merchant" rather than "correct for the
 * one I measured".
 *
 * THIS FILE IS THE SOURCE-LEVEL HALF OF THE EVIDENCE. The rendered half is
 * `docs/development/phase-6/evidence/d25-p0516-shared-chrome-2026-11-30/` — the committed
 * operator harness over 31 surfaces x 4 combinations and a merchant harness over 10 x 4, before
 * and after, with the `APP_DEBUG` setting recorded per run. Neither half substitutes for the
 * other: a token can be right in the sheet and lose a cascade, and a screen can measure clean for
 * a reason nobody wrote down.
 *
 * OWNER VISUAL ACCEPTANCE OF THE CAPTURES HAS NOT OCCURRED. Nothing in this file records it and
 * nothing in it may be read as recording it.
 */
final class SharedChromeBrandInkContrastTest extends TestCase
{
    use StripsSourceComments;

    private const DS_SHEET = 'public/css/store-syria-ds.css';
    private const HOST_CHROME_SHEET = 'public/css/custom.css';
    private const HOST_CHROME_SHEET_RTL = 'public/css/rtl-custom.css';
    private const HOST_BRAND_FILL_SHEET = 'public/css/custom-color.css';
    private const HOST_THEME_SHEET = 'public/assets/css/style.css';
    private const LAYOUT = 'resources/views/layouts/app.blade.php';

    private const AA = 4.5;

    /**
     * The token roots — the three places `--ss-on-brand` is DECLARED AS A PALETTE VALUE rather
     * than re-pointed for a subtree. Anything outside this set is an override and this file
     * expects exactly one of them.
     */
    private const TOKEN_ROOT_SELECTORS = [
        ':root',
        '[data-ss-theme="light"]',
        '[data-ss-theme="dark"]',
        '[data-ss-theme="auto"]',
    ];

    /**
     * EVERY SELECTOR FAMILY THAT CARRIES THE HOST'S BRAND FILL AND READS `--ss-on-brand`,
     * asserted one at a time so a dropped selector is NAMED rather than absorbed into a count.
     *
     * The first three mirror `custom.css`'s F9 list exactly — `.active`, `:hover`, `:focus` on a
     * direct child of `.dash-navbar`. `.dash-item:active` also takes the fill
     * (`custom-color.css`) but `custom.css` never paints its ink from the token, so it is
     * deliberately NOT here: adding it would be an override of a declaration that does not exist.
     *
     * The ink reaches `span.dash-mtext` and the icon by INHERITANCE of the custom property from
     * the `.dash-link` that is the fill's own element, which is why the override sits on the link
     * and not on the span the finding names.
     */
    private const CHROME_SELECTORS = [
        '[data-ss-theme="dark"] .dash-sidebar .dash-navbar > .dash-item.active > .dash-link',
        '[data-ss-theme="dark"] .dash-sidebar .dash-navbar > .dash-item:hover > .dash-link',
        '[data-ss-theme="dark"] .dash-sidebar .dash-navbar > .dash-item:focus > .dash-link',
        '[data-ss-theme="dark"] .dash-content .list-group-item.active',
        '[data-ss-theme="dark"] .dash-content .list-group-item-action.active',
        '[data-ss-theme="dark"] .btn-primary',
    ];

    /** The script's two candidates, read from the layout rather than invented here. */
    private const WHITE = [255, 255, 255];
    private const INK = [17, 24, 28];

    // =============================================================================================
    //  PREMISES — the defect's mechanism is still real, in all four of its parts
    // =============================================================================================

    public function test_premise_the_host_fills_the_active_sidebar_item_from_the_merchants_own_brand(): void
    {
        $fill = $this->stripCss(self::HOST_BRAND_FILL_SHEET);

        $this->assertStringContainsString(
            'body.custom-color .dash-sidebar .dash-navbar > .dash-item.active > .dash-link',
            $fill,
            'custom-color.css no longer fills the active sidebar item. If the host has changed, '
            . 're-measure the pair before trusting anything below.'
        );
        $this->assertMatchesRegularExpression(
            '/\.dash-item\.active > \.dash-link[^{]*\{[^}]*var\(--color-customColor\)/s',
            $fill,
            'the active sidebar item is no longer filled from `--color-customColor`, so the ground '
            . 'this file measures its ink against is not the ground the product paints.'
        );

        $layout = $this->sourceWithoutComments($this->path(self::LAYOUT));
        $this->assertStringContainsString(
            '--color-customColor:',
            $layout,
            'the layout no longer publishes `--color-customColor`, so the fill has no value to take.'
        );
    }

    public function test_premise_the_platform_default_brand_is_the_blue_the_pair_was_measured_on(): void
    {
        $this->assertSame(
            '#335da8',
            strtolower(StoreSyriaBrand::CHROME_DEFAULT),
            'the platform default brand has moved. Every ratio in this file that names '
            . 'rgb(51,93,168) was measured on it, so they must be re-measured.'
        );
    }

    /**
     * THE THREE FAMILIES, READ FROM THE SHEETS THAT PAINT THEM. Two of the three live in
     * `custom.css` and its direction twin, which this slice does not own and does not edit — so
     * if either stops reading the token, this repair becomes a no-op silently, and that is
     * precisely the failure a premise test exists to make loud.
     */
    public function test_premise_the_host_chrome_takes_its_ink_from_the_design_systems_brand_token(): void
    {
        foreach ([self::HOST_CHROME_SHEET, self::HOST_CHROME_SHEET_RTL] as $sheet) {
            $css = $this->stripCss($sheet);

            $this->assertMatchesRegularExpression(
                '/\.dash-item\.active > \.dash-link \.dash-mtext[^{]*\{[^}]*color:\s*var\(--ss-on-brand/s',
                $css,
                $sheet . ' no longer paints the active sidebar LABEL from `--ss-on-brand`. '
                . '`span.dash-mtext` is the selector the 22-finding inventory names.'
            );
            $this->assertMatchesRegularExpression(
                '/body \.btn-primary[^{]*\{[^}]*color:\s*var\(--ss-on-brand/s',
                $css,
                $sheet . ' no longer paints `.btn-primary` from `--ss-on-brand`. That is the same '
                . 'pair a third time, measured on the merchant dashboard and on two operator '
                . 'queues, and it is NOT in the inventory of 22.'
            );
        }

        $ds = $this->stripCss(self::DS_SHEET);
        $this->assertMatchesRegularExpression(
            '/list-group-item-action\.active[^{]*\{[^}]*color:\s*var\(--ss-on-brand/s',
            $ds,
            'store-syria-ds.css no longer paints the active list-group item from `--ss-on-brand`. '
            . 'That is the settings/profile tab rail — the second selector in the inventory of 22.'
        );
    }

    public function test_premise_the_dark_design_system_pair_is_the_cyan_one_and_it_passes(): void
    {
        $dark = $this->tokensIn('[data-ss-theme="dark"]');

        $this->assertSame('#04222a', strtolower($dark['--ss-on-brand'] ?? ''), '--ss-on-brand moved in dark.');
        $this->assertSame('var(--ss-cyan-500)', $dark['--ss-brand'] ?? '', '--ss-brand moved in dark.');

        $cyan = $this->tokensIn(':root')['--ss-cyan-500'] ?? '';
        $this->assertSame('#2ac3e5', strtolower($cyan), '--ss-cyan-500 moved.');

        $this->assertSame(
            7.92,
            round($this->ratio($this->rgb('#04222a'), $this->rgb($cyan)), 2),
            'the design system pair is no longer 7.92:1, so the reason the token must KEEP its '
            . 'value has changed and this whole repair needs re-deriving.'
        );
    }

    public function test_the_defect_pair_is_the_measured_two_point_five_eight_to_one(): void
    {
        $ratio = $this->ratio($this->rgb('#04222a'), $this->rgb(StoreSyriaBrand::CHROME_DEFAULT));

        $this->assertSame(2.58, round($ratio, 2), 'rgb(4,34,42) on rgb(51,93,168) is not 2.58:1.');
        $this->assertLessThan(self::AA, $ratio);
    }

    /**
     * THE STRUCTURAL FACT, and the one a later reader most needs. It is proved from the BOUNDS of
     * the colour space rather than by trying candidates: white is the lightest ink there is and
     * black the darkest, so if neither ground can be served by its own extreme, no value serves
     * both. A reader tempted to "just change `--ss-on-brand` to white" should run this test.
     */
    public function test_no_single_ink_can_serve_both_grounds(): void
    {
        $cyan = $this->rgb($this->tokensIn(':root')['--ss-cyan-500']);
        $blue = $this->rgb(StoreSyriaBrand::CHROME_DEFAULT);

        $lightestOnCyan = $this->ratio(self::WHITE, $cyan);
        $darkestOnBlue = $this->ratio([0, 0, 0], $blue);

        $this->assertSame(2.09, round($lightestOnCyan, 2));
        $this->assertLessThan(
            self::AA,
            $lightestOnCyan,
            'pure white now clears AA on the dark brand cyan, so the two grounds may no longer be '
            . 'disjoint and the override in this file may be replaceable by one value. Re-derive.'
        );

        $this->assertSame(3.27, round($darkestOnBlue, 2));
        $this->assertLessThan(
            self::AA,
            $darkestOnBlue,
            'pure black now clears AA on the host brand blue, so a dark ink could serve it and the '
            . 'reasoning above needs re-deriving.'
        );
    }

    // =============================================================================================
    //  THE REPAIR
    // =============================================================================================

    /**
     * EXACTLY ONE OVERRIDE, AND THE SET IS RATCHETED IN BOTH DIRECTIONS. A second override would
     * mean two answers to "what ink goes on a brand fill", which is how the one-hyphen defect
     * happened; a missing one means the repair is gone.
     */
    public function test_the_design_system_declares_exactly_one_chrome_override_of_the_brand_ink(): void
    {
        $preludes = [];
        foreach ($this->rules(self::DS_SHEET) as [$prelude, $body]) {
            if (preg_match('/(^|[;{\s])--ss-on-brand\s*:/', $body)) {
                $preludes[] = $prelude;
            }
        }

        $this->assertNotEmpty($preludes, 'store-syria-ds.css declares `--ss-on-brand` nowhere.');

        $overrides = array_values(array_filter(
            $preludes,
            fn (string $p): bool => ! $this->isTokenRoot($p)
        ));

        $this->assertCount(
            1,
            $overrides,
            'the design system should declare `--ss-on-brand` at its three token roots and '
            . 're-point it in exactly ONE place — the dark-mode host chrome. Found these '
            . "non-root declaration sites:\n  " . implode("\n  ", $overrides)
        );

        /* Each theme must still carry its own palette value, or the override below re-points
           nothing. `[data-ss-theme="light"]` shares a prelude with `:root`, so membership is the
           question, never prelude equality -- which is how the first draft of this test read
           `--ss-on-brand` as absent from light mode while the sheet declared it. */
        foreach ([':root', '[data-ss-theme="dark"]', '[data-ss-theme="auto"]'] as $root) {
            $declaring = array_values(array_filter(
                $preludes,
                fn (string $p): bool => in_array($root, $this->selectorsOf($p), true)
            ));
            $this->assertNotEmpty(
                $declaring,
                "`{$root}` no longer declares `--ss-on-brand`, so a theme has lost its palette "
                . 'value and the override below would be re-pointing nothing.'
            );
        }
    }

    public function test_the_override_names_every_selector_family_that_carries_the_host_brand_fill(): void
    {
        $prelude = $this->overridePrelude();
        $selectors = $this->selectorsOf($prelude);

        foreach (self::CHROME_SELECTORS as $selector) {
            $this->assertContains(
                $selector,
                $selectors,
                "the override does not cover `{$selector}`. Every one of these is an element the "
                . 'host fills with the merchant brand and then paints from `--ss-on-brand`; '
                . 'leaving one out leaves that family at 2.58:1 while the others read as repaired.'
            );
        }

        $this->assertCount(
            count(self::CHROME_SELECTORS),
            $selectors,
            'the override covers selectors this file does not account for. Each one is an element '
            . 'whose ink is being changed on every merchant screen, so it needs a reason here '
            . "rather than only in CSS. Found:\n  " . implode("\n  ", $selectors)
        );
    }

    /** LIGHT MODE IS NOT TOUCHED, and the owner's decision named dark. */
    public function test_the_override_is_confined_to_dark_mode(): void
    {
        foreach ($this->selectorsOf($this->overridePrelude()) as $selector) {
            $this->assertStringStartsWith(
                '[data-ss-theme="dark"]',
                $selector,
                "`{$selector}` is not confined to dark mode. In light mode `--ss-on-brand` is "
                . 'already #ffffff at 6.42:1 on the shipped brand, so an unconfined override would '
                . 'change an appearance that measures clean — and the owner decided the DARK pair.'
            );
        }
    }

    /**
     * THE REGRESSION THE OVERRIDE COULD EASILY CAUSE, asserted as its own test rather than trusted.
     * Widening the override to `.dash-container` or `.modal` would reach `.ss-btn--primary`, whose
     * fill is the cyan — and white on the cyan is 2.09:1, worse than the defect being repaired.
     */
    public function test_the_override_does_not_reach_the_design_systems_own_brand_filled_components(): void
    {
        $prelude = $this->overridePrelude();

        foreach (['.ss-btn', '.ss-badge', '.ss-chip', '.dash-container', '.modal', '.dash-content:', 'body'] as $forbidden) {
            $this->assertStringNotContainsString(
                $forbidden,
                $prelude,
                "the override's selector list contains `{$forbidden}`, which can reach a component "
                . 'filled from `--ss-brand`. White on the dark brand cyan is 2.09:1 — a worse '
                . 'failure than the 2.58:1 this repair exists to close.'
            );
        }

        /* The positive control: the cyan-filled button still reads the unchanged token. */
        $this->assertMatchesRegularExpression(
            '/\bcolor:\s*var\(--ss-on-brand\)\s*;/',
            $this->blockOf('.ss-btn--primary'),
            '`.ss-btn--primary` no longer reads `--ss-on-brand`, so the pair this file protects at '
            . '7.92:1 is not the pair the product paints.'
        );
    }

    /**
     * BOTH ARMS OF THE OVERRIDE'S VALUE CLEAR AA, because either can be the one that paints: the
     * token when the layout script ran, the fallback when it was blocked or threw.
     */
    public function test_both_arms_of_the_override_clear_aa_on_the_shipped_brand(): void
    {
        $value = $this->overrideValue();

        $this->assertMatchesRegularExpression(
            '/^var\(\s*--ss-onbrand\s*,\s*(#[0-9a-fA-F]{3,8})\s*\)$/',
            $value,
            "the override's value is `{$value}`. It must be `var(--ss-onbrand, <fallback>)`: "
            . '`--ss-onbrand` is the per-merchant ink the layout computes by measured WCAG ratio, '
            . 'and a literal here would be correct only for the brand somebody happened to measure.'
        );

        preg_match('/^var\(\s*--ss-onbrand\s*,\s*(#[0-9a-fA-F]{3,8})\s*\)$/', $value, $m);
        $blue = $this->rgb(StoreSyriaBrand::CHROME_DEFAULT);

        $this->assertGreaterThanOrEqual(
            self::AA,
            $this->ratio($this->rgb($m[1]), $blue),
            "the override's FALLBACK (`{$m[1]}`) does not clear AA on the shipped brand. The "
            . 'fallback is what paints when the layout script is blocked, so it is a real arm.'
        );

        $declared = $this->tokensIn(':root')['--ss-onbrand'] ?? null;
        $this->assertNotNull(
            $declared,
            '`--ss-onbrand` is not declared at `:root`. It is written at runtime by an inline '
            . 'style on <html>, which wins over this declaration — but declaring it is what keeps '
            . '`DesignSystemTokensAreDeclaredTest` honest without an exception entry, and it gives '
            . 'the token a value on a page that never runs the script.'
        );
        $this->assertGreaterThanOrEqual(
            self::AA,
            $this->ratio($this->rgb($declared), $blue),
            "the declared `--ss-onbrand` (`{$declared}`) does not clear AA on the shipped brand."
        );
    }

    /**
     * THE CORRECTNESS CLAIM THAT MATTERS TO A MERCHANT WHO IS NOT ON THE DEFAULT BRAND.
     *
     * The override hands the chrome whatever the layout script computed, so this runs the script's
     * own rule — of white and the near-black, take whichever has the higher measured ratio — over
     * every brand the product ships, read from the host stylesheet rather than listed here. If any
     * preset came out below AA the repair would be "correct for the brand I measured", which is
     * exactly the kind of claim this project has been bitten by.
     */
    public function test_the_script_ink_clears_aa_on_every_host_preset_and_on_the_platform_default(): void
    {
        $brands = $this->hostPresetBrands();
        $brands['platform default'] = StoreSyriaBrand::CHROME_DEFAULT;

        $this->assertGreaterThanOrEqual(
            11,
            count($brands),
            'fewer brands were parsed from the host stylesheet than the ten presets it ships plus '
            . 'the platform default, so this test is measuring less than it claims.'
        );

        foreach ($brands as $label => $hex) {
            $ground = $this->rgb($hex);
            $white = $this->ratio(self::WHITE, $ground);
            $ink = $this->ratio(self::INK, $ground);
            $chosen = max($white, $ink);

            $this->assertGreaterThanOrEqual(
                self::AA,
                $chosen,
                sprintf(
                    'the layout script\'s rule leaves %s (%s) at %.2f:1 — white %.2f:1, '
                    . 'near-black %.2f:1. The override cannot be AA for that merchant.',
                    $label,
                    $hex,
                    $chosen,
                    $white,
                    $ink
                )
            );
        }
    }

    /**
     * THE SCRIPT IS STILL A MEASUREMENT AND NOT A LOOKUP. If somebody replaced the arithmetic
     * with a constant, the test above would still pass while the product painted one colour on
     * every brand.
     */
    public function test_premise_the_layout_still_computes_the_ink_by_measured_contrast(): void
    {
        $layout = $this->sourceWithoutComments($this->path(self::LAYOUT));

        $this->assertMatchesRegularExpression(
            "/setProperty\(\s*'--ss-onbrand'/s",
            $layout,
            'the layout no longer writes `--ss-onbrand`, so the override has nothing to read and '
            . 'falls back to one literal for every merchant.'
        );
        $this->assertMatchesRegularExpression(
            '/ratio\(WHITE, rgb\)\s*>=\s*ratio\(INK, rgb\)/',
            $layout,
            'the ink is no longer chosen by comparing the two measured ratios. A luminance '
            . 'threshold or a lookup table is what the mid-tone brands come out wrong on.'
        );
        $this->assertMatchesRegularExpression(
            '/var INK = \[\s*17,\s*24,\s*28\s*\]/',
            $layout,
            'the script\'s near-black candidate has moved; '
            . 'test_the_script_ink_clears_aa_on_every_host_preset_and_on_the_platform_default '
            . 'measures the OLD one and would pass against a value the product does not use.'
        );
    }

    /**
     * THE ONE-HYPHEN PAIR IS TWO TOKENS AND MUST STAY TWO. This is the ratchet against the tidy-up
     * a later reader will be tempted into: the names differ by a hyphen, so they look like a typo,
     * and collapsing them in either direction reintroduces a measured contrast failure.
     */
    public function test_the_two_token_names_are_two_tokens_with_two_different_grounds(): void
    {
        $root = $this->tokensIn(':root');
        $dark = $this->tokensIn('[data-ss-theme="dark"]');

        $this->assertArrayHasKey('--ss-onbrand', $root);
        $this->assertArrayHasKey('--ss-on-brand', $root);

        $darkOnBrand = $dark['--ss-on-brand'] ?? '';
        $darkOnbrand = $dark['--ss-onbrand'] ?? $root['--ss-onbrand'];

        $this->assertNotSame(
            strtolower($darkOnBrand),
            strtolower($darkOnbrand),
            'in dark mode `--ss-on-brand` and `--ss-onbrand` now hold the same value. They are '
            . 'inks for DIFFERENT grounds — the design system cyan and the merchant brand — and '
            . 'test_no_single_ink_can_serve_both_grounds proves no one value serves both.'
        );
    }

    /** LIGHT MODE, stated so "without breaking light mode" is a measurement and not an intention. */
    public function test_light_mode_keeps_the_ink_it_already_has(): void
    {
        $light = strtolower($this->tokensIn(':root')['--ss-on-brand']);

        $this->assertSame('#ffffff', $light, 'light `--ss-on-brand` moved; light mode measured clean.');
        $this->assertSame(
            6.42,
            round($this->ratio($this->rgb($light), $this->rgb(StoreSyriaBrand::CHROME_DEFAULT)), 2),
            'light mode no longer measures 6.42:1 on the shipped brand.'
        );
    }

    /** The rendered half has to be re-runnable, or the figures in this file cannot be argued with. */
    public function test_the_live_harnesses_behind_the_rendered_figures_are_committed(): void
    {
        foreach ([
            'tests/Support/bin/measure-superadmin-premium-live.cjs',
            'docs/development/phase-6/evidence/d25-p0516-shared-chrome-2026-11-30/measure-shared-chrome.cjs',
            'docs/development/phase-6/evidence/d25-p0516-shared-chrome-2026-11-30/CAPTURE-MATRIX.md',
        ] as $relative) {
            $this->assertFileExists(
                dirname(__DIR__, 3) . '/' . $relative,
                $relative . ' is gone, so the rendered measurement behind this slice cannot be re-run.'
            );
        }
    }

    // =============================================================================================
    //  helpers
    // =============================================================================================

    private function path(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        $this->assertFileExists($path);

        return $path;
    }

    /** CSS comments first, always: this file's own prose quotes `--ss-on-brand:` repeatedly. */
    private function stripCss(string $relative): string
    {
        return (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents($this->path($relative)));
    }

    /**
     * Every rule in the sheet as [prelude, body], by brace depth so rules inside `@media` are
     * found with their own prelude rather than the media query's.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function rules(string $relative): array
    {
        $css = $this->stripCss($relative);
        $rules = [];
        $buffer = '';
        $stack = [];

        for ($i = 0, $n = strlen($css); $i < $n; $i++) {
            $ch = $css[$i];

            if ($ch === '{') {
                $stack[] = trim(preg_replace('/\s+/', ' ', $buffer) ?? '');
                $buffer = '';
                continue;
            }

            if ($ch === '}') {
                $prelude = array_pop($stack) ?? '';
                if ($prelude !== '' && $prelude[0] !== '@') {
                    $rules[] = [$prelude, $buffer];
                }
                $buffer = '';
                continue;
            }

            $buffer .= $ch;
        }

        $this->assertNotEmpty($rules, 'no rules parsed from ' . $relative . '; the parser is broken.');

        return $rules;
    }

    /**
     * The custom properties a selector resolves to, merged in file order so the later declaration
     * wins -- the cascade's own rule for equal specificity.
     *
     * MEMBERSHIP, NOT PRELUDE EQUALITY. The semantic palette is declared on
     * `:root, [data-ss-theme="light"]`, one rule with two selectors, so an equality test reads
     * `--ss-on-brand` as ABSENT from `:root` while the sheet declares it four lines from the top
     * of the block. That was the first draft of this file and it failed for that reason.
     *
     * @return array<string, string>
     */
    private function tokensIn(string $selector): array
    {
        $tokens = [];

        foreach ($this->rules(self::DS_SHEET) as [$found, $body]) {
            if (! in_array($selector, $this->selectorsOf($found), true)) {
                continue;
            }
            preg_match_all('/(--[a-z0-9-]+)\s*:\s*([^;]+);/i', $body, $m, PREG_SET_ORDER);
            foreach ($m as $decl) {
                $tokens[$decl[1]] = trim($decl[2]);
            }
        }

        $this->assertNotEmpty($tokens, "no custom properties found on `{$selector}` in " . self::DS_SHEET);

        return $tokens;
    }

    /** The single non-root rule that re-points `--ss-on-brand`, as its prelude. */
    private function overridePrelude(): string
    {
        foreach ($this->rules(self::DS_SHEET) as [$prelude, $body]) {
            if ($this->isTokenRoot($prelude)) {
                continue;
            }
            if (preg_match('/(^|[;{\s])--ss-on-brand\s*:/', $body)) {
                return $prelude;
            }
        }

        $this->fail(
            'store-syria-ds.css re-points `--ss-on-brand` nowhere outside its token roots, so the '
            . 'dark-mode host chrome still takes the ink solved for the design system cyan: '
            . 'rgb(4,34,42) on rgb(51,93,168), measured 2.58:1 against AA 4.5:1.'
        );
    }

    private function overrideValue(): string
    {
        foreach ($this->rules(self::DS_SHEET) as [$prelude, $body]) {
            if ($this->isTokenRoot($prelude)) {
                continue;
            }
            if (preg_match('/(?:^|[;{\s])--ss-on-brand\s*:\s*([^;]+);/', $body, $m)) {
                return trim($m[1]);
            }
        }

        $this->fail('no `--ss-on-brand` override found; see overridePrelude().');
    }

    /** @return list<string> */
    private function selectorsOf(string $prelude): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $prelude))));
    }

    /**
     * A prelude is a TOKEN ROOT when every selector in it is one of the theme roots — so
     * `:root, [data-ss-theme="light"]` counts and `[data-ss-theme="dark"] .btn-primary` does not.
     * Asking "is this prelude equal to a root" is the wrong question for a sheet that groups two
     * roots in one rule.
     */
    private function isTokenRoot(string $prelude): bool
    {
        foreach ($this->selectorsOf($prelude) as $selector) {
            if (! in_array($selector, self::TOKEN_ROOT_SELECTORS, true)) {
                return false;
            }
        }

        return true;
    }

    private function blockOf(string $selector): string
    {
        $bodies = [];
        foreach ($this->rules(self::DS_SHEET) as [$prelude, $body]) {
            if (in_array($selector, $this->selectorsOf($prelude), true)) {
                $bodies[] = $body;
            }
        }

        $this->assertNotEmpty($bodies, "store-syria-ds.css declares no rule whose selector list contains `{$selector}`.");

        return implode("\n", $bodies);
    }

    /**
     * The ten brand presets the host ships, parsed from its own stylesheet.
     *
     * @return array<string, string>
     */
    private function hostPresetBrands(): array
    {
        $css = $this->stripCss(self::HOST_THEME_SHEET);
        $brands = [];

        preg_match_all(
            '/:root\s+\.(theme-\d+)\s*\{[^}]*?--theme-color\s*:\s*(#[0-9a-fA-F]{3,8})/s',
            $css,
            $m,
            PREG_SET_ORDER
        );

        foreach ($m as $preset) {
            $brands[$preset[1]] = $preset[2];
        }

        return $brands;
    }

    /** @return array{0: int, 1: int, 2: int} */
    private function rgb(string $hex): array
    {
        $hex = ltrim(trim($hex), '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }

        $this->assertSame(6, strlen($hex), "cannot read `{$hex}` as a colour.");

        return [
            (int) hexdec(substr($hex, 0, 2)),
            (int) hexdec(substr($hex, 2, 2)),
            (int) hexdec(substr($hex, 4, 2)),
        ];
    }

    /** WCAG 2.1 relative luminance. */
    private function luminance(array $rgb): float
    {
        $channel = static function (float $v): float {
            $v /= 255;

            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        };

        return 0.2126 * $channel($rgb[0]) + 0.7152 * $channel($rgb[1]) + 0.0722 * $channel($rgb[2]);
    }

    private function ratio(array $a, array $b): float
    {
        $x = $this->luminance($a);
        $y = $this->luminance($b);

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }
}
