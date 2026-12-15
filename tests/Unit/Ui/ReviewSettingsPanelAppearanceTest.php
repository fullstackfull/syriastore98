<?php

namespace Tests\Unit\Ui;

use Tests\TestCase;

/**
 * THE REVIEW-SETTINGS PANEL IS LEGIBLE AND DIRECTION-NEUTRAL. `CUST-005` / owner question `J19`.
 * =================================================================================================
 *
 * A SOURCE-AND-TOKEN INSTRUMENT, AND IT SAYS SO. It does not drive a browser: it reads the panel,
 * reads `public/css/store-syria-ds.css`, and asserts that every colour the panel paints comes from
 * a design-system token whose LIGHT and DARK values it then measures for contrast. That is a real
 * measurement of the real declared values, not a screenshot — so what remains outstanding is a
 * live capture in all four combinations, which is named in the report rather than implied here.
 *
 * WHY THAT IS WORTH ASSERTING AT ALL. `CLAUDE.md` §6 records option names rendering at **1.00:1
 * white-on-white** in dark mode on this admin, and `.ss-card`'s own comment records the mechanism:
 * the vendored theme's `--bs-body-color` is byte-identical in all four of its stylesheets, the dark
 * one included, so the host flips backgrounds and never flips text. Anything inside a card that
 * carries no `.ss-` class of its own inherits that. The panel therefore has to paint from tokens,
 * and *"it uses design-system classes"* is a claim worth checking rather than asserting.
 *
 * -------------------------------------------------------------------------------------------------
 * THE TWO AXES, AND WHY EACH IS KEYED THE WAY IT IS
 * -------------------------------------------------------------------------------------------------
 *
 * **SAFE SET, NOT DANGEROUS SPELLINGS** (`CLAUDE.md` §3). The class census whitelists: every class
 * token on the panel must be a design-system class the sheet DEFINES, or a member of a short
 * declared non-colour allowlist. A list of forbidden utilities would be short by the one nobody
 * thought of; this way an unthought-of class fails by default and somebody reads it.
 *
 * **SCOPED TO THE PANEL** (`CLAUDE.md` §3 again: an assertion over a whole 7,000-line stylesheet
 * answers *"does this string exist anywhere"*). The class scan reads one file.
 *
 * **COMMENTS STRIPPED, BOTH SYNTAXES.** The panel's own Blade comment explains the decision and
 * names the switch; the stylesheet's comments quote hex values at length. A census that reads
 * either is satisfied by prose about the thing it measures.
 *
 * @see \App\Support\Commerce\ReviewEligibility
 * @see \Tests\Feature\Commerce\ReviewPurchaseGateTest  the behaviour, rendered in both languages
 */
final class ReviewSettingsPanelAppearanceTest extends TestCase
{
    private const PANEL = 'resources/views/setting/review_setting.blade.php';

    private const SHEET = 'public/css/store-syria-ds.css';

    /**
     * Classes on the panel that are NOT design-system components, each with a reason.
     *
     * Every one of them is layout or behaviour and paints NOTHING, which is the property that makes
     * the exemption safe: the contrast cases below are about colour, and a class that declares no
     * colour cannot move a ratio.
     */
    private const NON_COMPONENT_CLASSES = [
        /* The vendored Bootstrap 5 grid. The admin is Bootstrap + the design system and not
           Tailwind (`CLAUDE.md` §6), and `row`/`col-*` are the host's layout primitives — used by
           every sibling settings panel, and carrying no colour of their own. */
        'row',
        'col-md-12',
        /* The shipped JS hook `public/js/custom.js` binds the settings form's submit to. It is not
           a style: GAP-526 is this repository's measured case of a class that was a live JS hook
           being silently discarded, and the switch component now forwards `class` for that reason.
           Dropping this one would leave the panel's button inert rather than ugly. */
        'btn-submit',
    ];

    /**
     * The four pairs the panel paints, as the sheet declares them.
     *
     * DECLARED HERE *AND* RE-READ FROM THE SHEET below, which is the pattern
     * `SuperAdminPremiumSurfaceTest` established: a contrast figure computed from values this file
     * invented would be a measurement of this file. Each entry is
     * `[ink token, ground token, resolved ink, resolved ground]`.
     */
    private const PAIRS = [
        'light body text on a card' => ['--ss-fg', '--ss-surface', '#1a1d23', '#ffffff'],
        'light hint text on a card' => ['--ss-fg-muted', '--ss-surface', '#5b5f66', '#ffffff'],
        'dark body text on a card' => ['--ss-fg', '--ss-surface', '#e8eaed', '#262b33'],
        'dark hint text on a card' => ['--ss-fg-muted', '--ss-surface', '#a7abb2', '#262b33'],
    ];

    private const AA = 4.5;

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** The panel with its Blade comments removed. */
    private function panel(): string
    {
        $raw = (string) file_get_contents($this->root() . '/' . self::PANEL);

        $this->assertNotSame('', trim($raw), 'premise: the panel exists and was read.');

        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $raw);
    }

    /** The stylesheet with its CSS comments removed. */
    private function sheet(): string
    {
        return (string) preg_replace(
            '~/\*.*?\*/~s',
            '',
            (string) file_get_contents($this->root() . '/' . self::SHEET)
        );
    }

    /** Every class token the panel's `class="..."` attributes carry, as a set. */
    private function classes(string $panel): array
    {
        preg_match_all('/class\s*=\s*"([^"]*)"/', $panel, $m);

        $tokens = [];

        foreach ($m[1] ?? [] as $attribute) {
            foreach (preg_split('/\s+/', trim($attribute)) as $token) {
                if ($token !== '') {
                    $tokens[$token] = true;
                }
            }
        }

        $tokens = array_keys($tokens);
        sort($tokens);

        return $tokens;
    }

    private function luminance(string $hex): float
    {
        $hex = ltrim($hex, '#');
        $channels = [];

        foreach ([0, 2, 4] as $offset) {
            $value = hexdec(substr($hex, $offset, 2)) / 255;
            $channels[] = $value <= 0.03928
                ? $value / 12.92
                : (($value + 0.055) / 1.055) ** 2.4;
        }

        return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
    }

    private function contrast(string $a, string $b): float
    {
        $la = $this->luminance($a);
        $lb = $this->luminance($b);

        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    // =============================================================================================
    //  premises
    // =============================================================================================

    /** The contrast maths, against two ratios that can be checked by hand. */
    public function test_premise_the_contrast_function_is_right(): void
    {
        $this->assertSame(21.0, round($this->contrast('#000000', '#ffffff'), 2));
        $this->assertSame(1.0, round($this->contrast('#262b33', '#262b33'), 2));
    }

    /**
     * THE DECLARED TOKEN VALUES ARE THE SHEET'S OWN, IN BOTH THEMES.
     *
     * Without this the four ratios below would be a measurement of `self::PAIRS` rather than of the
     * product, and would keep passing after somebody darkened a token.
     */
    public function test_premise_the_declared_token_values_are_the_sheets_own(): void
    {
        $sheet = $this->sheet();

        /* The light palette is declared on `:root` and `[data-ss-theme="light"]` together, and the
           dark one in its own block (the sheet's own §-comment says so). The two blocks are cut out
           rather than searched whole-file, which is the scoped-search rule. */
        $dark = $this->block($sheet, '[data-ss-theme="dark"]');
        $light = $this->block($sheet, '[data-ss-theme="light"]');

        $this->assertNotSame('', $dark, 'premise: the sheet still has a dark arm at all. If it has '
            . 'gone, the admin has no dark mode and these four ratios are two.');
        $this->assertNotSame('', $light, 'premise: the sheet still has an explicit light arm.');

        /* One level of indirection: the light arm points at primitives, the dark arm states hexes.
           Resolved against the primitive block, which is the only `var()` chain these four use. */
        foreach (self::PAIRS as $label => [$inkToken, $groundToken, $ink, $ground]) {
            $arm = str_starts_with($label, 'dark') ? $dark : $light;

            foreach ([[$inkToken, $ink], [$groundToken, $ground]] as [$token, $expected]) {
                $this->assertSame(
                    strtolower($expected),
                    strtolower($this->resolve($sheet, $arm, $token)),
                    sprintf('%s: `%s` is no longer %s in the sheet. Re-measure the ratio below '
                        . 'before changing this file.', $label, $token, $expected)
                );
            }
        }
    }

    /** The declaration of one `[data-ss-theme=...]` block, from its selector to its closing brace. */
    private function block(string $sheet, string $selector): string
    {
        $at = strpos($sheet, $selector . ' {');

        if ($at === false) {
            return '';
        }

        $end = strpos($sheet, "\n}", $at);

        return $end === false ? '' : substr($sheet, $at, $end - $at);
    }

    /** A token's value in one theme arm, following at most one `var()` into the primitives. */
    private function resolve(string $sheet, string $arm, string $token): string
    {
        if (preg_match('/' . preg_quote($token, '/') . ':\s*([^;]+);/', $arm, $m) !== 1) {
            return '';
        }

        $value = trim($m[1]);

        if (preg_match('/^var\(\s*(--[\w-]+)\s*\)$/', $value, $inner) === 1) {
            if (preg_match('/' . preg_quote($inner[1], '/') . ':\s*([^;]+);/', $sheet, $primitive) !== 1) {
                return '';
            }

            return trim($primitive[1]);
        }

        return $value;
    }

    // =============================================================================================
    //  the panel
    // =============================================================================================

    /**
     * EVERY CLASS ON THE PANEL IS A DESIGN-SYSTEM CLASS THE SHEET DEFINES, OR A DECLARED EXCEPTION.
     *
     * The safe-set axis. A utility class, a host theme class or a typo fails here by default, which
     * is the whole reason the population is "what the panel carries" rather than "what is known to
     * be bad".
     */
    public function test_every_class_on_the_panel_is_defined_by_the_design_system(): void
    {
        $sheet = $this->sheet();
        $classes = $this->classes($this->panel());

        $this->assertGreaterThanOrEqual(8, count($classes),
            'premise: the scanner found the panel\'s classes. A census over an empty set passes '
            . 'vacuously, which is how a scanner that stopped matching reports a clean result.');

        $undefined = [];

        foreach ($classes as $class) {
            if (in_array($class, self::NON_COMPONENT_CLASSES, true)) {
                continue;
            }

            if (preg_match('/\.' . preg_quote($class, '/') . '(?![\w-])/', $sheet) !== 1) {
                $undefined[] = $class;
            }
        }

        $this->assertSame([], $undefined, sprintf(
            'the panel carries class(es) the design system does not define: %s. Either use a '
            . 'component the sheet declares, or add the class to `NON_COMPONENT_CLASSES` with the '
            . 'reason it paints nothing. An undefined class on this admin inherits the vendored '
            . 'theme\'s body colour, which is byte-identical in its dark sheet -- that is the '
            . '1.00:1 defect CLAUDE.md records, and it renders perfectly in light mode.',
            implode(', ', $undefined)
        ));
    }

    /** No literal colour and no inline style: the panel must paint from tokens or not at all. */
    public function test_the_panel_declares_no_colour_of_its_own(): void
    {
        $panel = $this->panel();

        foreach (['#', 'rgb(', 'rgba(', 'hsl(', 'style='] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $panel, sprintf(
                'the panel contains `%s`. A hex, an `rgb()` or an inline style is a colour that '
                . 'cannot flip with the theme, and the dark arm of the sheet is what flips.',
                $forbidden
            ));
        }
    }

    /**
     * NO PHYSICAL DIRECTION ANYWHERE ON THE PANEL.
     *
     * This admin is bilingual: Arabic is RTL and English LTR, and the layout mirrors. A `left`/
     * `right` anything — a utility, a property, an alignment — is correct in exactly one of the two.
     * The design system's own components use logical properties (`margin-inline-start` and so on),
     * which is why the panel can simply contain none.
     */
    public function test_the_panel_names_no_physical_direction(): void
    {
        $panel = strtolower($this->panel());

        foreach ([
            'text-left', 'text-right', 'text-start"', 'float-left', 'float-right',
            'ml-', 'mr-', 'pl-', 'pr-', 'margin-left', 'margin-right',
            'padding-left', 'padding-right', 'left:', 'right:',
        ] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $panel, sprintf(
                'the panel names the physical direction `%s`, so it is correct in one of the two '
                . 'reading directions and wrong in the other. Use a logical property, or a design '
                . 'system class that already does.', $forbidden
            ));
        }
    }

    /**
     * THE SWITCH IS IN A LABELLED GROUP AND ITS EXPLANATION IS WIRED TO IT.
     *
     * A lone switch with a sentence floating beside it is not a labelled control: a screen reader
     * reads the switch's own label and stops. The `<legend>` names the question the switch answers
     * and `aria-describedby` attaches the paragraph that says what turning it on does — and, just
     * as importantly, what it does NOT do.
     */
    public function test_the_switch_is_grouped_labelled_and_described(): void
    {
        $panel = $this->panel();

        $this->assertStringContainsString('<fieldset', $panel);
        $this->assertStringContainsString('<legend', $panel,
            'a `<fieldset>` with no `<legend>` is a border, not a group.');

        $this->assertSame(
            1,
            preg_match('/aria-describedby="([^"]+)"/', $panel, $m),
            'the fieldset must describe itself with the hint.'
        );

        $this->assertStringContainsString('id="' . $m[1] . '"', $panel,
            'the `aria-describedby` points at `' . $m[1] . '`, which this panel does not define. A '
            . 'dangling reference is worse than none: it resolves silently to nothing, so the '
            . 'explanation is simply never read out and no tool reports an error.');
    }

    // =============================================================================================
    //  the measurement
    // =============================================================================================

    /**
     * ALL FOUR PAIRS PASS WCAG AA, which is the two schemes times the two inks the panel uses.
     *
     * @dataProvider pairs
     */
    public function test_the_panel_is_legible_in_both_schemes(string $label, string $ink, string $ground): void
    {
        $ratio = round($this->contrast($ink, $ground), 2);

        $this->assertGreaterThanOrEqual(self::AA, $ratio, sprintf(
            '%s: %s on %s is %s:1, below AA. The hint is the one at risk -- it is the muted ink, '
            . 'and it carries the sentence that tells the merchant published reviews are not '
            . 'affected.', $label, $ink, $ground, $ratio
        ));
    }

    /** @return array<string, array{0:string,1:string,2:string}> */
    public static function pairs(): array
    {
        $out = [];

        foreach (self::PAIRS as $label => [, , $ink, $ground]) {
            $out[$label] = [$label, $ink, $ground];
        }

        return $out;
    }
}
