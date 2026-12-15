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
 * ------------------------------------------------------------------------------------------------
 * 2026-11-30, THE SAME DEFECT IN THE OTHER APPEARANCE. The first version of this slice repaired
 * DARK and recorded, without fixing, that light had the same SHAPE of gap for a merchant who is not
 * on the shipped brand. The owner then authorised the extension: *"Extend the re-point to light
 * mode now. Point the light-mode host-chrome selectors at the same per-merchant ink the dark fix
 * now uses."*
 *
 * WHY LIGHT WAS NEVER CLEAN, only measured clean. `--ss-on-brand` is `#ffffff` in light, so light
 * chrome painted plain white on whatever brand the merchant chose. On the platform default that is
 * 6.42:1 and on five of the ten presets it is above AA — and on the other four it is 2.19:1
 * (`theme-2`), 2.49:1 (`theme-8`), 2.59:1 (`theme-3`) and 3.66:1 (`theme-6`). The hyphen that cost
 * the dark failure cost this one too: the per-merchant ink existed and nothing read it.
 *
 * THE SIX BRANDS THAT ALREADY PASSED CANNOT MOVE, AND THAT IS A STRUCTURAL FACT RATHER THAN SIX
 * MEASUREMENTS. The script takes whichever of white and `#11181c` has the HIGHER ratio, and the two
 * are equal at 4.23:1 — strictly below AA. So any brand white already cleared at 4.5:1 or better is
 * on white's side of that crossover and the script returns white for it, unchanged.
 * `test_the_script_rule_cannot_move_a_brand_that_white_already_cleared` is that proof, and it is
 * the test that makes "the ones that passed are untouched" an argument instead of a hope.
 *
 * THE ONE PLACE A RE-POINT ALONE IS INERT. Light mode's tab rail does not read `--ss-on-brand` at
 * all: Bootstrap inks `.list-group-item.active` from `--bs-list-group-active-color`, `#ffffff`, and
 * the design system's `color: var(--ss-on-brand, #fff)` arm for it is inside the `P2.5-WAVE-31`
 * span, which `DarkPageSurfaceTest` requires to be dark-confined — so that arm could not be widened
 * where it stands and a light one had to be written outside the span.
 * `test_premise_bootstrap_inks_the_light_tab_rail_from_its_own_token_and_not_from_ours` measures
 * that premise, and `test_every_family_takes_its_ink_from_the_token_in_both_appearances` is the
 * guard against declaring a re-point that nothing reads.
 *
 * OWNER VISUAL ACCEPTANCE OF THE CAPTURES HAS NOT OCCURRED. Nothing in this file records it and
 * nothing in it may be read as recording it. The light-mode figures for the nine presets this
 * project cannot render are ARITHMETIC over the brands parsed from the host stylesheet, not
 * renderings, and `CAPTURE-MATRIX.md` says so in the same words.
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
     * EVERY SELECTOR FAMILY THAT CARRIES THE HOST'S BRAND FILL AND READS `--ss-on-brand`, written
     * WITHOUT a confinement prefix and asserted one at a time so a dropped selector is NAMED
     * rather than absorbed into a count.
     *
     * THE PREFIX IS A SEPARATE QUESTION — see `CONFINEMENTS`. The same six have to be re-pointed
     * once per appearance and the prefix is the only difference between the two rules, so holding
     * the families once is what keeps the two rules from drifting apart selector by selector.
     *
     * The first three mirror `custom.css`'s F9 list exactly — `.active`, `:hover`, `:focus` on a
     * direct child of `.dash-navbar`. `.dash-item:active` also takes the fill
     * (`custom-color.css`) but `custom.css` never paints its ink from the token, so it is
     * deliberately NOT here: adding it would be an override of a declaration that does not exist.
     *
     * The ink reaches `span.dash-mtext` and the icon by INHERITANCE of the custom property from
     * the `.dash-link` that is the fill's own element, which is why the re-point sits on the link
     * and not on the span the finding names.
     */
    private const CHROME_FAMILIES = [
        '.dash-sidebar .dash-navbar > .dash-item.active > .dash-link',
        '.dash-sidebar .dash-navbar > .dash-item:hover > .dash-link',
        '.dash-sidebar .dash-navbar > .dash-item:focus > .dash-link',
        '.dash-content .list-group-item.active',
        '.dash-content .list-group-item-action.active',
        '.btn-primary',
    ];

    /**
     * WHICH APPEARANCES A CONFINEMENT ACTUALLY REACHES ON THE PRODUCT'S OWN MARKUP. The asymmetry
     * here is the whole reason the light repair could not be written the obvious way.
     *
     *   `[data-ss-theme="dark"]`  DARK ONLY, and it is the committed `D-25` rule.
     *   `[data-ss-admin]`         BOTH APPEARANCES. It is on `layouts/app.blade.php`'s <body>
     *                             unconditionally, and on nothing else — not `guest.blade.php`,
     *                             not `theme_layout.blade.php`, not the storefront, not the
     *                             vendored LandingPage, each of which can load this sheet. So it
     *                             is the marker for "the merchant admin shell", which is exactly
     *                             where the host chrome lives.
     *
     * `[data-ss-theme="light"]` IS DELIBERATELY ABSENT, BECAUSE IT WOULD BE INERT — and that is
     * measured, not assumed. The attribute is set only in dark mode and reads `null` in light:
     * every light cell of this slice's committed `READINGS.txt` records `theme=null`, and
     * `layouts/app.blade.php` says the same in prose where it explains why `data-ss-admin` exists
     * at all. A light-mode rule hung on `[data-ss-theme="light"]` would be a repair that parses,
     * passes a source census, and paints nothing.
     */
    private const CONFINEMENTS = [
        '[data-ss-theme="dark"]' => ['dark'],
        '[data-ss-admin]' => ['light', 'dark'],
    ];

    /**
     * The token root each appearance reads its PALETTE value of `--ss-on-brand` from — i.e. the ink
     * a family gets when no re-point reaches it. `:root` rather than `[data-ss-theme="light"]` for
     * the reason above: light mode carries no theme attribute, so `:root` is what resolves.
     */
    private const APPEARANCE_ROOTS = [
        'light' => ':root',
        'dark' => '[data-ss-theme="dark"]',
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
     * EXACTLY ONE RE-POINT PER APPEARANCE, AND THE SET IS RATCHETED IN BOTH DIRECTIONS. A third
     * would mean more than two answers to "what ink goes on a brand fill", which is how the
     * one-hyphen defect happened; a missing one means an appearance's repair is gone.
     *
     * THE TWO OVERLAP ON THE DARK ADMIN SHELL AND THAT IS DELIBERATE, not an accident to tidy
     * away. They carry the IDENTICAL value, so the intersection has one answer and the dark rule
     * is left byte-for-byte as the committed `D-25` repair wrote it. Neither is redundant:
     * `[data-ss-theme="dark"]` reaches a dark page that is not the admin shell, and
     * `[data-ss-admin]` reaches a light one that is. Collapsing them in either direction NARROWS
     * the repair, and `test_no_re_point_reaches_outside_the_admin_shell_or_a_dark_scope` plus the
     * per-appearance resolution test are what would say so.
     */
    public function test_the_design_system_declares_exactly_one_chrome_re_point_per_appearance(): void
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
            2,
            $overrides,
            'the design system should declare `--ss-on-brand` at its three token roots and '
            . 're-point it in exactly TWO places — the host chrome, once per appearance. Found '
            . "these non-root declaration sites:\n  " . implode("\n  ", $overrides)
        );

        /* AND THE TWO ARE THE TWO CONFINEMENTS, named rather than counted: two rules both
           confined to dark would satisfy a count of two while light stayed unrepaired. */
        $confinements = [];
        foreach ($overrides as $prelude) {
            foreach ($this->selectorsOf($prelude) as $selector) {
                $confinements[$this->confinementOf($selector)] = true;
            }
        }
        $this->assertSame(
            array_keys(self::CONFINEMENTS),
            array_keys($confinements),
            'the two re-points are not one per confinement. `[data-ss-theme="dark"]` repairs the '
            . 'dark appearance and `[data-ss-admin]` repairs the light one (and harmlessly repeats '
            . 'the dark); having two of either leaves an appearance painting its palette value.'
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

    public function test_every_re_point_names_every_selector_family_that_carries_the_host_brand_fill(): void
    {
        foreach ($this->rePointPreludes() as $prelude) {
            $families = [];
            foreach ($this->selectorsOf($prelude) as $selector) {
                $families[] = $this->familyOf($selector);
            }

            foreach (self::CHROME_FAMILIES as $family) {
                $this->assertContains(
                    $family,
                    $families,
                    "the re-point `{$prelude}` does not cover `{$family}`. Every one of these is "
                    . 'an element the host fills with the merchant brand and then paints from '
                    . '`--ss-on-brand`; leaving one out leaves that family on its palette ink '
                    . 'while the others read as repaired.'
                );
            }

            $this->assertCount(
                count(self::CHROME_FAMILIES),
                $families,
                'a re-point covers selectors this file does not account for. Each one is an '
                . 'element whose ink is being changed on every merchant screen, so it needs a '
                . "reason here rather than only in CSS. Found in `{$prelude}`:\n  "
                . implode("\n  ", $families)
            );
        }
    }

    /**
     * NEITHER RE-POINT MAY ESCAPE THE ADMIN SHELL OR A DARK SCOPE, and this is the test that keeps
     * the light extension from reaching the storefront. `store-syria-ds.css` is loaded by
     * `front_end/layouts/app.blade.php` and `layouts/guest.blade.php` as well as by the admin, and
     * NEITHER of those carries `data-ss-admin` — which is the entire reason that attribute exists.
     * An unconfined re-point would change the ink on a storefront `.btn-primary`, whose ground this
     * slice has not measured and whose appearance the owner's decision does not cover.
     */
    public function test_no_re_point_reaches_outside_the_admin_shell_or_a_dark_scope(): void
    {
        foreach ($this->rePointPreludes() as $prelude) {
            foreach ($this->selectorsOf($prelude) as $selector) {
                $this->assertArrayHasKey(
                    $this->confinementOf($selector),
                    self::CONFINEMENTS,
                    "`{$selector}` carries no confinement this file knows. A chrome re-point must "
                    . 'begin `[data-ss-theme="dark"]` or `[data-ss-admin]`; anything else can '
                    . 'reach a storefront or guest page, which also load this sheet.'
                );
            }
        }
    }

    /**
     * THE REGRESSION THE OVERRIDE COULD EASILY CAUSE, asserted as its own test rather than trusted.
     * Widening the override to `.dash-container` or `.modal` would reach `.ss-btn--primary`, whose
     * fill is the cyan — and white on the cyan is 2.09:1, worse than the defect being repaired.
     */
    public function test_no_re_point_reaches_the_design_systems_own_brand_filled_components(): void
    {
        foreach ($this->rePointPreludes() as $prelude) {
            foreach (['.ss-btn', '.ss-badge', '.ss-chip', '.dash-container', '.modal', '.dash-content:', 'body'] as $forbidden) {
                $this->assertStringNotContainsString(
                    $forbidden,
                    $prelude,
                    "a re-point's selector list contains `{$forbidden}`, which can reach a "
                    . 'component filled from `--ss-brand`. White on the dark brand cyan is '
                    . '2.09:1 — a worse failure than the 2.58:1 this repair exists to close.'
                );
            }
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
    public function test_both_arms_of_every_re_point_clear_aa_on_the_shipped_brand(): void
    {
        $blue = $this->rgb(StoreSyriaBrand::CHROME_DEFAULT);
        $values = $this->rePointValues();

        $this->assertCount(
            count(self::CONFINEMENTS),
            $values,
            'there is not one re-point value per appearance; see '
            . 'test_the_design_system_declares_exactly_one_chrome_re_point_per_appearance.'
        );

        foreach ($values as $prelude => $value) {
            $this->assertMatchesRegularExpression(
                '/^var\(\s*--ss-onbrand\s*,\s*(#[0-9a-fA-F]{3,8})\s*\)$/',
                $value,
                "the re-point `{$prelude}` has value `{$value}`. It must be "
                . '`var(--ss-onbrand, <fallback>)`: `--ss-onbrand` is the per-merchant ink the '
                . 'layout computes by measured WCAG ratio, and a literal here would be correct '
                . 'only for the brand somebody happened to measure.'
            );

            preg_match('/^var\(\s*--ss-onbrand\s*,\s*(#[0-9a-fA-F]{3,8})\s*\)$/', $value, $m);

            $this->assertGreaterThanOrEqual(
                self::AA,
                $this->ratio($this->rgb($m[1]), $blue),
                "the FALLBACK of `{$prelude}` (`{$m[1]}`) does not clear AA on the shipped brand. "
                . 'The fallback is what paints when the layout script is blocked, so it is a real arm.'
            );
        }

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
        foreach ($this->allBrands() as $label => $hex) {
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

    // =============================================================================================
    //  THE LIGHT EXTENSION — the ink the sheet RESOLVES, per brand and per appearance
    // =============================================================================================

    /**
     * THE CLAIM THE OWNER'S TWO CONDITIONS REDUCE TO, and the one assertion in this file that is
     * about the PRODUCT'S resolved ink rather than about the shape of a rule.
     *
     * For each appearance, each of the six families and each of the eleven brands, this works out
     * what `--ss-on-brand` resolves to AT THAT ELEMENT — the per-merchant ink where a re-point
     * reaches it, the appearance's palette value where none does — and measures it against the
     * brand. 132 cells, every one at or above AA.
     *
     * IT FAILS IN THE RIGHT DIRECTION. Before the light re-point existed, the light cells resolved
     * to the palette `#ffffff` and four brands came out at 2.19:1, 2.49:1, 2.59:1 and 3.66:1; the
     * message names the brand, the family and both candidate ratios, so a reader is told which
     * merchant's screen is unreadable rather than that a count moved.
     */
    public function test_the_ink_the_stylesheet_resolves_clears_aa_on_every_brand_in_both_appearances(): void
    {
        $brands = $this->allBrands();
        $failures = [];
        $cells = 0;

        foreach (array_keys(self::APPEARANCE_ROOTS) as $appearance) {
            foreach (self::CHROME_FAMILIES as $family) {
                foreach ($brands as $label => $hex) {
                    $cells++;
                    $ink = $this->resolvedInk($appearance, $family, $hex);
                    $ratio = $this->ratio($this->rgb($ink), $this->rgb($hex));

                    if ($ratio < self::AA) {
                        $failures[] = sprintf(
                            '%-5s  %-20s  %-60s  ink %s on %s = %.2f:1',
                            $appearance,
                            $label . ' (' . $hex . ')',
                            $family,
                            $ink,
                            $hex,
                            $ratio
                        );
                    }
                }
            }
        }

        /* THE POSITIVE CONTROL. A broken selector parser would visit nothing and this test would
           pass by measuring nothing at all -- the exact failure mode CLAUDE.md records for a
           census that reports one site where there are fifteen. */
        $this->assertSame(
            count(self::APPEARANCE_ROOTS) * count(self::CHROME_FAMILIES) * count($brands),
            $cells,
            'the resolution loop did not visit every appearance x family x brand cell.'
        );
        $this->assertSame(132, $cells, '2 appearances x 6 families x 11 brands is 132 cells.');

        $this->assertSame(
            [],
            $failures,
            "the ink the stylesheet resolves is below AA 4.5:1 on these host-chrome cells. Each "
            . "line is a real merchant screen: the family is filled with that brand and inked "
            . "with that value.\n  " . implode("\n  ", $failures)
        );
    }

    /**
     * WHY THE BRANDS THAT ALREADY PASSED CANNOT MOVE — asserted as a STRUCTURAL fact, because
     * "measured, not argued" for six brands is six measurements and this is a proof.
     *
     * The script takes whichever of white and `#11181c` has the HIGHER ratio on the brand. The two
     * are equal at one brand luminance, and at that crossover the ratio is 4.23:1 — strictly below
     * AA. So a brand white already cleared at 4.5:1 or better is necessarily on white's side of the
     * crossover, and the script returns white for it: the SAME value light mode painted before.
     *
     * A reader who widens the script's near-black, or moves AA, should run this first: if the
     * crossover ever rises above the threshold, the re-point could lower a passing brand's ratio
     * and the "unchanged" claim stops being true by construction.
     */
    public function test_the_script_rule_cannot_move_a_brand_that_white_already_cleared(): void
    {
        $inkLuminance = $this->luminance(self::INK);

        /* ratio(WHITE, L) == ratio(INK, L)  <=>  1.05 / (L + 0.05) == (L + 0.05) / (Link + 0.05) */
        $crossover = sqrt(1.05 * ($inkLuminance + 0.05)) - 0.05;
        $atCrossover = 1.05 / ($crossover + 0.05);

        $this->assertSame(
            4.23,
            round($atCrossover, 2),
            'the two candidate inks no longer cross at 4.23:1, so the reasoning below needs re-deriving.'
        );
        $this->assertLessThan(
            self::AA,
            $atCrossover,
            'white and the near-black now cross AT OR ABOVE AA, so a brand that white already '
            . 'cleared could be handed the near-black instead and come out LOWER than before. The '
            . 'owner\'s condition that the already-passing brands are unchanged would no longer '
            . 'hold by construction, and the re-point would need a different rule.'
        );

        /* AND THE SAME THING OVER THE REAL BRANDS, so the algebra is checked against the product. */
        foreach ($this->allBrands() as $label => $hex) {
            $white = $this->ratio(self::WHITE, $this->rgb($hex));

            if ($white < self::AA) {
                continue;
            }

            $this->assertSame(
                '#ffffff',
                $this->scriptInk($hex),
                "white clears AA on {$label} ({$hex}) at " . round($white, 2) . ':1, but the '
                . 'script hands that brand a different ink — so the re-point CHANGES a screen that '
                . 'was already passing.'
            );
        }
    }

    /**
     * THE OWNER'S SECOND CONDITION, AS A MEASUREMENT OVER THE ELEVEN BRANDS, and ratcheted in both
     * directions: seven brands keep the exact ink they had and four get a different one. An
     * assertion that only checked the seven would pass if the repair did nothing at all.
     */
    public function test_seven_brands_keep_the_exact_light_ink_they_had_and_four_change(): void
    {
        $before = strtolower($this->paletteInk('light'));
        $unchanged = [];
        $changed = [];

        foreach ($this->allBrands() as $label => $hex) {
            $after = strtolower($this->resolvedInk('light', '.btn-primary', $hex));
            $wasAa = $this->ratio($this->rgb($before), $this->rgb($hex)) >= self::AA;

            if ($after === $before) {
                $unchanged[$label] = $hex;
                $this->assertTrue(
                    $wasAa,
                    "{$label} ({$hex}) keeps the ink it had, but that ink was BELOW AA on it. "
                    . 'Leaving a failing brand alone is the defect, not the repair.'
                );
                continue;
            }

            $changed[$label] = $hex;
            $this->assertFalse(
                $wasAa,
                "{$label} ({$hex}) is handed a DIFFERENT ink although the one it had already "
                . 'cleared AA. The owner\'s condition is that the passing brands are untouched.'
            );
        }

        $this->assertCount(
            7,
            $unchanged,
            'not seven brands come out with the ink light mode already painted. Found: '
            . json_encode($unchanged)
        );
        $this->assertCount(
            4,
            $changed,
            'not four brands are repaired. The owner\'s table names theme-2 (2.19:1), theme-8 '
            . '(2.49:1), theme-3 (2.59:1) and theme-6 (3.66:1). Found: ' . json_encode($changed)
        );
    }

    /**
     * THE FOUR REPAIRED BRANDS' OWN FIGURES, PINNED — because they are quoted in
     * `CAPTURE-MATRIX.md` §2A and in this file's own prose, and a duplicated figure is only safe if
     * something checks it.
     *
     * THE SECOND COLUMN IS NOT THE ONE THE AUTHORISING BRIEF GAVE, and the difference is an ink
     * rather than a rounding. That brief gave 7.57, 6.65, 6.39 and 4.53, which are exact matches for
     * `#04222a` on these grounds — the DESIGN SYSTEM's dark brand ink, i.e. the value this slice
     * exists to stop painting on the host's brand fill. The script's near-black is `#11181c`, and
     * `custom.css`'s own `F9` comment already records the resulting worst case as "the worst becomes
     * 4.90:1", which is `theme-6` below. The brief understated the repair on all four and no
     * conclusion moves: every one clears AA under either ink.
     */
    public function test_the_four_repaired_brands_land_on_the_measured_figures(): void
    {
        $expected = [
            'theme-2' => ['#75c251', 2.19, 8.19],
            'theme-3' => ['#10B77F', 2.59, 6.92],
            'theme-6' => ['#008ecc', 3.66, 4.90],
            'theme-8' => ['#c0a145', 2.49, 7.19],
        ];
        $brands = $this->allBrands();

        foreach ($expected as $label => [$hex, $before, $after]) {
            $this->assertSame(
                strtolower($hex),
                strtolower($brands[$label] ?? ''),
                "`{$label}` is no longer `{$hex}` in the host stylesheet, so every figure quoted for "
                . 'it is against a different colour.'
            );

            $ground = $this->rgb($hex);

            $this->assertSame(
                $before,
                round($this->ratio(self::WHITE, $ground), 2),
                "white on {$label} is no longer {$before}:1 — the figure CAPTURE-MATRIX.md quotes as "
                . 'what light mode painted before this arm.'
            );
            $this->assertSame(
                $after,
                round($this->ratio($this->rgb($this->scriptInk($hex)), $ground), 2),
                "the repaired ink on {$label} is no longer {$after}:1 — the figure "
                . 'CAPTURE-MATRIX.md quotes as the result.'
            );
            $this->assertSame('#11181c', $this->scriptInk($hex), "{$label} is no longer repaired at all.");
        }
    }

    /**
     * THE PLATFORM DEFAULT IS WHAT THE RENDERED HALF OF THIS SLICE ACTUALLY MEASURED, so it is
     * pinned by name: 6.42:1 in light, before and after, because white wins on it.
     */
    public function test_the_platform_default_still_resolves_to_white_at_six_point_four_two_in_light(): void
    {
        $ink = strtolower($this->resolvedInk('light', '.dash-content .list-group-item.active', StoreSyriaBrand::CHROME_DEFAULT));

        $this->assertSame('#ffffff', $ink, 'the shipped brand no longer resolves to white in light mode.');
        $this->assertSame(
            6.42,
            round($this->ratio($this->rgb($ink), $this->rgb(StoreSyriaBrand::CHROME_DEFAULT)), 2),
            'the shipped brand no longer measures 6.42:1 in light — which is the figure the '
            . 'committed captures of this slice record, so one of the two is now wrong.'
        );
    }

    /**
     * A RE-POINT THAT NOTHING READS IS A REPAIR THAT PARSES AND PAINTS NOTHING, and this codebase
     * has shipped that exact shape before: `min-block-size` on an inline anchor, and `display: grid`
     * under the host's `!important` ID rule. So every family is checked to have a `color`
     * declaration reading `--ss-on-brand` that REACHES the appearance being repaired.
     *
     * The sidebar families and `.btn-primary` are painted by `custom.css` from an UNCONFINED `body`
     * prelude, so they reach both appearances. The tab rail is painted by this sheet and was
     * dark-only, which is why the light arm had to be added.
     */
    public function test_every_family_takes_its_ink_from_the_token_in_both_appearances(): void
    {
        $sheets = [self::DS_SHEET, self::HOST_CHROME_SHEET, self::HOST_CHROME_SHEET_RTL];
        $missing = [];

        foreach (array_keys(self::APPEARANCE_ROOTS) as $appearance) {
            foreach (self::CHROME_FAMILIES as $family) {
                if (! $this->someSheetInksFamilyFromToken($sheets, $appearance, $family)) {
                    $missing[] = $appearance . '  ' . $family;
                }
            }
        }

        $this->assertSame(
            [],
            $missing,
            "no sheet paints these families' ink from `--ss-on-brand` in this appearance, so the "
            . "re-point is declared and inert for them:\n  " . implode("\n  ", $missing)
        );
    }

    /**
     * THE PREMISE BEHIND THE LIGHT TAB-RAIL ARM. Bootstrap inks `.list-group-item.active` from its
     * OWN token, `--bs-list-group-active-color`, declared `#ffffff` on `.list-group` — so in light
     * mode that element never reads `--ss-on-brand` and re-pointing it alone would have left the
     * tab rail exactly as it was while the sidebar beside it changed.
     *
     * If the host ever starts reading our token here, this premise fails and the light arm in
     * `store-syria-ds.css` becomes redundant rather than load-bearing.
     */
    public function test_premise_bootstrap_inks_the_light_tab_rail_from_its_own_token_and_not_from_ours(): void
    {
        $host = $this->stripCss(self::HOST_THEME_SHEET);

        $this->assertMatchesRegularExpression(
            '/(^|})\s*\.list-group-item\.active\s*\{[^}]*color:\s*var\(--bs-list-group-active-color\)/s',
            $host,
            'the host no longer inks `.list-group-item.active` from `--bs-list-group-active-color`. '
            . 'Re-measure which property the light tab rail reads before trusting the arm this '
            . 'slice added for it.'
        );
        $this->assertMatchesRegularExpression(
            '/--bs-list-group-active-color:\s*#ffffff/i',
            $host,
            '`--bs-list-group-active-color` is no longer white, so the light tab rail is not the '
            . 'white-on-brand pair this slice measured.'
        );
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

    /**
     * LIGHT MODE'S PALETTE VALUE IS UNTOUCHED, AND THAT IS THE POINT: the repair is a re-point for
     * six selectors, not a palette change. `--ss-on-brand` still means "ink on `--ss-brand`" and
     * `--ss-brand` in light is `--ss-blue-600`, so moving this value would break every design
     * system component filled from the brand in order to fix host chrome that is not.
     *
     * AND THIS VALUE IS WHY THE LIGHT RE-POINT WAS NEEDED. White on the shipped brand is the 6.42:1
     * the first run measured, which is why light READ clean; white on `theme-2` is 2.19:1, which is
     * what nobody had measured.
     */
    public function test_light_modes_palette_ink_is_unchanged_and_is_why_the_re_point_was_needed(): void
    {
        $light = strtolower($this->paletteInk('light'));

        $this->assertSame('#ffffff', $light, 'light `--ss-on-brand` moved; it is the design system brand ink.');
        $this->assertSame(
            6.42,
            round($this->ratio($this->rgb($light), $this->rgb(StoreSyriaBrand::CHROME_DEFAULT)), 2),
            'light mode no longer measures 6.42:1 on the shipped brand.'
        );

        $belowAa = [];
        foreach ($this->allBrands() as $label => $hex) {
            $ratio = $this->ratio($this->rgb($light), $this->rgb($hex));
            if ($ratio < self::AA) {
                $belowAa[$label] = round($ratio, 2);
            }
        }

        $this->assertCount(
            4,
            $belowAa,
            'the palette ink light mode falls back to no longer fails AA on exactly four of the '
            . 'eleven brands. That count is the reason the light re-point exists; if it has '
            . "changed, re-derive the repair rather than editing this number. Found: "
            . json_encode($belowAa)
        );
    }

    /** The rendered half has to be re-runnable, or the figures in this file cannot be argued with. */
    public function test_the_live_harnesses_behind_the_rendered_figures_are_committed(): void
    {
        foreach ([
            'tests/Support/bin/measure-superadmin-premium-live.cjs',
            'docs/development/phase-6/evidence/d25-p0516-shared-chrome-2026-11-30/measure-shared-chrome.cjs',
            'docs/development/phase-6/evidence/d25-p0516-shared-chrome-2026-11-30/CAPTURE-MATRIX.md',
            /* the light arm: the probe that answers "is the ink wired", which no arithmetic can,
               and the mutation tool that produced its table. */
            'docs/development/phase-6/evidence/d25-p0516-shared-chrome-2026-11-30/verify-light-repoint.cjs',
            'docs/development/phase-6/evidence/d25-p0516-shared-chrome-2026-11-30/mutate-light-arm.py',
            'docs/development/phase-6/evidence/d25-p0516-shared-chrome-2026-11-30/logs/light-repoint-before.txt',
            'docs/development/phase-6/evidence/d25-p0516-shared-chrome-2026-11-30/logs/light-repoint-after.txt',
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

    /**
     * Every non-root rule that re-points `--ss-on-brand`, as its prelude.
     *
     * @return list<string>
     */
    private function rePointPreludes(): array
    {
        $preludes = array_keys($this->rePointValues());

        $this->assertNotEmpty(
            $preludes,
            'store-syria-ds.css re-points `--ss-on-brand` nowhere outside its token roots, so the '
            . 'host chrome still takes the ink solved for the design system brand: in dark that is '
            . 'rgb(4,34,42) on rgb(51,93,168), measured 2.58:1 against AA 4.5:1, and in light it is '
            . 'plain white on the merchant brand, 2.19:1 on `theme-2`.'
        );

        return $preludes;
    }

    /**
     * Each re-point's prelude mapped to the value it gives `--ss-on-brand`.
     *
     * @return array<string, string>
     */
    private function rePointValues(): array
    {
        $values = [];

        foreach ($this->rules(self::DS_SHEET) as [$prelude, $body]) {
            if ($this->isTokenRoot($prelude)) {
                continue;
            }
            if (preg_match('/(?:^|[;{\s])--ss-on-brand\s*:\s*([^;]+);/', $body, $m)) {
                $values[$prelude] = trim($m[1]);
            }
        }

        return $values;
    }

    /**
     * The confinement prefix of one selector — the part before the first descendant combinator —
     * or the selector itself when it has none (which is what makes an unconfined rule loud rather
     * than silently global).
     */
    private function confinementOf(string $selector): string
    {
        $selector = trim(preg_replace('/\s+/', ' ', $selector) ?? '');
        $space = strpos($selector, ' ');

        return $space === false ? $selector : substr($selector, 0, $space);
    }

    /** One selector with its confinement prefix removed, i.e. the family it names. */
    private function familyOf(string $selector): string
    {
        $selector = trim(preg_replace('/\s+/', ' ', $selector) ?? '');

        return trim(substr($selector, strlen($this->confinementOf($selector))));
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
     * EVERY BRAND A MERCHANT CAN BE ON that this file can name: the ten presets the host ships,
     * parsed from its own stylesheet, plus the platform default.
     *
     * IT IS NOT EVERY BRAND A MERCHANT CAN HAVE. `StoreColour` also accepts an arbitrary CSS colour
     * from the picker, so the eleven are the enumerable ones and the picker is covered by the
     * script's ARITHMETIC rather than by a list — which is the whole reason the repair reads a
     * computed token instead of a lookup table.
     *
     * @return array<string, string>
     */
    private function allBrands(): array
    {
        $brands = $this->hostPresetBrands();

        $this->assertCount(
            10,
            $brands,
            'the host stylesheet no longer ships exactly ten `theme-N` presets, so the figures in '
            . 'this file and in CAPTURE-MATRIX.md cover a different set than the product offers.'
        );

        $brands['platform default'] = StoreSyriaBrand::CHROME_DEFAULT;

        return $brands;
    }

    /** The palette value of `--ss-on-brand` for one appearance — the ink when no re-point reaches. */
    private function paletteInk(string $appearance): string
    {
        $root = self::APPEARANCE_ROOTS[$appearance];

        return $this->tokensIn($root)['--ss-on-brand']
            ?? $this->fail("`{$root}` declares no `--ss-on-brand`.");
    }

    /**
     * THE LAYOUT SCRIPT'S OWN RULE, re-run here rather than restated: of white and the near-black,
     * whichever has the higher measured ratio on the brand.
     * `test_premise_the_layout_still_computes_the_ink_by_measured_contrast` is what keeps this
     * honest if the product's script changes.
     */
    private function scriptInk(string $brandHex): string
    {
        $ground = $this->rgb($brandHex);

        return $this->ratio(self::WHITE, $ground) >= $this->ratio(self::INK, $ground)
            ? '#ffffff'
            : '#11181c';
    }

    /**
     * WHAT `--ss-on-brand` RESOLVES TO at one family's element, in one appearance, on one brand.
     *
     *   a re-point reaches it   ->  its value. `var(--ss-onbrand, <fallback>)` means the runtime
     *                               ink, i.e. the script's pick, because an inline style on <html>
     *                               wins over the sheet's declaration; the FALLBACK arm is measured
     *                               separately by test_both_arms_of_every_re_point_clear_aa_...
     *   nothing reaches it      ->  the appearance's palette value, inherited from the token root.
     */
    private function resolvedInk(string $appearance, string $family, string $brandHex): string
    {
        $value = $this->rePointValueReaching($appearance, $family);

        if ($value === null) {
            return $this->paletteInk($appearance);
        }

        if (preg_match('/^var\(\s*--ss-onbrand\s*,\s*#[0-9a-fA-F]{3,8}\s*\)$/', $value) === 1) {
            return $this->scriptInk($brandHex);
        }

        return $value;
    }

    /** The value a re-point gives one family in one appearance, or null when none reaches it. */
    private function rePointValueReaching(string $appearance, string $family): ?string
    {
        foreach ($this->rePointValues() as $prelude => $value) {
            foreach ($this->selectorsOf($prelude) as $selector) {
                if ($this->familyOf($selector) !== $family) {
                    continue;
                }
                $reaches = self::CONFINEMENTS[$this->confinementOf($selector)] ?? [];
                if (in_array($appearance, $reaches, true)) {
                    return $value;
                }
            }
        }

        return null;
    }

    /**
     * Does any of these sheets give this family a `color` declaration reading `--ss-on-brand`, from
     * a prelude that reaches this appearance?
     *
     * A prelude with NO `data-ss-theme` reaches both appearances — that is `custom.css`'s `body …`
     * arms. One confined to `[data-ss-theme="dark"]` reaches dark only. Nothing is confined to
     * light, for the reason `CONFINEMENTS` records.
     *
     * @param list<string> $sheets
     */
    private function someSheetInksFamilyFromToken(array $sheets, string $appearance, string $family): bool
    {
        /* The family tail, as a regex, tolerant of the whitespace a minifier or an author varies:
           `> .dash-link` and `>.dash-link` are the same selector. */
        $tail = preg_quote($family, '/');
        $tail = str_replace(['\ >\ ', '\ '], ['\s*>\s*', '\s+'], $tail);

        foreach ($sheets as $sheet) {
            foreach ($this->rules($sheet) as [$prelude, $body]) {
                if (! preg_match('/(?:^|[;{\s])color:\s*var\(\s*--ss-on-brand/', $body)) {
                    continue;
                }

                foreach ($this->selectorsOf($prelude) as $selector) {
                    if (! preg_match('/' . $tail . '(\s|$)/', $selector . ' ')) {
                        continue;
                    }

                    $dark = str_contains($selector, 'data-ss-theme="dark"');

                    if ($appearance === 'dark' || ! $dark) {
                        return true;
                    }
                }
            }
        }

        return false;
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
