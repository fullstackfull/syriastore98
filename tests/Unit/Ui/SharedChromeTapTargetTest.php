<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * `P05-16` — THE THREE SHARED-CHROME CONTROLS UNDER THE 44px FLOOR.
 * =================================================================================================
 *
 * THE OWNER DECISION. `OWNER-DECISION-PACKAGE.md`, `DECIDED 2026-11-30 (batch six)`: *"Fix both —
 * contrast now, tap targets now."* — *"raise the three shared-chrome tap targets to the 44px floor
 * (sidebar search 188x39, rail toggle 30x30, breadcrumb link 35x20)"*. The same block records that
 * **the 44px floor is an OWNER FIGURE, not an engineering one**, which is why nothing in this file
 * derives it or argues it down.
 *
 * MEASURED HERE BEFORE ANYTHING WAS CHANGED, in the running admin as both principals, in all four
 * theme/direction combinations, `APP_DEBUG=false`
 * (`docs/development/phase-6/evidence/d25-p0516-shared-chrome-2026-11-30/logs/`):
 *
 *     #sideBarsearch          188x39 / 189x39     (the 1px is the Arabic/English label width)
 *     #vertical-nav-toggle    30x30               identical in all four
 *     a.ss-breadcrumb__link   34.97x19.5 "Home"   and 31.48-64.23 x 19 in Arabic
 *
 * Every figure in the owner's decision text was re-measured rather than carried forward, and all
 * three matched to the pixel.
 *
 * THIS IS NOT WCAG 2.5.8, AND CONFLATING THE TWO IS A RECORDED MISTAKE IN THIS REPOSITORY.
 * `SwitchTargetSizeTest` already says it: SC 2.5.8 Target Size (Minimum) asks 24x24, and
 * `audit-merchant-screens.cjs` flags anything under 44 for a non-anchor, "which is Apple's HIG
 * RECOMMENDATION, and mixes it with the 24px WCAG REQUIREMENT in one count". 44px here is the
 * owner's decision, met on its own terms; the 24px requirement is met a fortiori and is asserted
 * separately below so the two numbers cannot drift into each other.
 *
 * WHY EACH ASSERTION IS SCOPED TO ITS OWN BLOCK, stated because the alternative has really failed:
 * CLAUDE.md records that "a mutation dropping one component's 44px target survived because another
 * component had the same rule". So this file never asks "does the stylesheet contain 2.75rem"; it
 * resolves each of the three components to ITS OWN rule body, asserts the three bodies are
 * distinct, and asserts the floor inside each one. A mutation to any single component reddens one
 * named test.
 *
 * THE THREE REPAIRS ARE NOT THE SAME SHAPE, and each one's shape is the finding:
 *
 *   the search field   a `min-block-size`. Its height comes from Bootstrap's line-height plus
 *                      `custom.css`'s padding, neither of which this slice owns, so a minimum is
 *                      the smallest change that raises the box without restyling the field.
 *
 *   the rail toggle    `width`, `height` AND `line-height` together. The host hard-codes
 *                      `#vertical-nav-toggle { display: block !important }` in an ID rule, so no
 *                      class rule can make it a flex or grid box — `store-syria-ds.css` records
 *                      that a first version set `display: grid; place-items: center` and both
 *                      declarations were inert. The glyph is therefore centred by `line-height`,
 *                      and a repair that raised the box and left the line-height behind would put
 *                      a 44px button's icon 7px above its middle.
 *
 *   the breadcrumb     `min-inline-size`/`min-block-size` PLUS `display: inline-flex` and
 *                      `align-items: center`. An anchor is a non-replaced inline box, on which
 *                      `min-block-size` has NO EFFECT AT ALL — so the inline-flex is not styling,
 *                      it is the thing that makes the minimum apply. Logical properties, so one
 *                      declaration serves Arabic and English.
 *
 * OWNER VISUAL ACCEPTANCE OF THE CAPTURES HAS NOT OCCURRED. Nothing here records it.
 */
final class SharedChromeTapTargetTest extends TestCase
{
    use StripsSourceComments;

    private const DS_SHEET = 'public/css/store-syria-ds.css';
    private const SIDEBAR = 'resources/views/partision/sidebar.blade.php';
    private const BREADCRUMB = 'resources/views/components/ss/breadcrumb.blade.php';
    private const LAYOUT = 'resources/views/layouts/app.blade.php';

    /** The owner's figure, from the batch-six decision. Not derived, not negotiable here. */
    private const OWNER_FLOOR_PX = 44.0;

    /** WCAG 2.2 SC 2.5.8 Target Size (Minimum), AA — a different, weaker requirement. */
    private const WCAG_MIN_PX = 24.0;

    private const ROOT_FONT_PX = 16.0;

    private const TOKEN = '--ss-tap-target-min';

    /**
     * The three controls, each with the class the design system sizes it by.
     *
     * `.ss-chrome-search` and `.ss-chrome-search-row` are NEW classes on markup this slice owns.
     * They exist because `store-syria-ds.css` may not reach outside the design system —
     * `DesignSystemStylesheetScopeTest` requires every selector to be confined by an `.ss-` class
     * or a `data-ss-` attribute — and the field this slice must raise is the HOST's
     * `.sidebar-input .form-control`, styled from `public/css/custom.css`, which this slice does
     * not own. Putting the hook on the element is what keeps the sizing in the design system.
     */
    private const COMPONENTS = [
        'sidebar search' => '.ss-chrome-search',
        'rail toggle' => '.ss-rail-toggle',
        'breadcrumb link' => '.ss-breadcrumb__link',
    ];

    // =============================================================================================
    //  PREMISES — the three controls are shared chrome, so this really is every screen
    // =============================================================================================

    public function test_premise_all_three_controls_are_rendered_by_the_shared_layout(): void
    {
        $layout = $this->sourceWithoutComments($this->path(self::LAYOUT));

        $this->assertStringContainsString(
            "@include('partision.sidebar')",
            $layout,
            'the shared layout no longer includes the sidebar, so the search field and the rail '
            . 'toggle are not on every merchant screen and this slice\'s blast radius is wrong.'
        );
        $this->assertStringContainsString(
            '<x-ss.breadcrumb>',
            $layout,
            'the shared layout no longer renders the breadcrumb component.'
        );

        $sidebar = $this->sourceWithoutComments($this->path(self::SIDEBAR));
        $this->assertStringContainsString('id="sideBarsearch"', $sidebar);
        $this->assertStringContainsString('id="vertical-nav-toggle"', $sidebar);

        $breadcrumb = $this->sourceWithoutComments($this->path(self::BREADCRUMB));
        $this->assertStringContainsString('ss-breadcrumb__link', $breadcrumb);
    }

    /**
     * THE HOOKS ARE ON THE MARKUP, and the class list is read with Blade comments stripped —
     * CLAUDE.md records eight cases of a census satisfied by prose about the thing it measures,
     * one of them a Blade comment containing the literal it was hunting for. This file's own
     * docblock names `.ss-chrome-search` four times.
     */
    public function test_the_sidebar_search_and_its_row_carry_the_design_system_hooks(): void
    {
        $sidebar = $this->sourceWithoutComments($this->path(self::SIDEBAR));

        $this->assertMatchesRegularExpression(
            '/<div[^>]*class="[^"]*\bss-chrome-search-row\b[^"]*"[^>]*>/',
            $sidebar,
            'the search ROW carries no `ss-chrome-search-row` class. The magnifier is positioned '
            . 'absolutely against that row, so without the hook the design system cannot keep the '
            . 'icon on the field\'s centre line when the field grows.'
        );
        $this->assertMatchesRegularExpression(
            '/<input[^>]*\bid="sideBarsearch"[^>]*>/',
            $sidebar,
            'the sidebar search input is gone or renamed.'
        );
        $this->assertMatchesRegularExpression(
            '/<input[^>]*class="[^"]*\bss-chrome-search\b[^"]*"[^>]*id="sideBarsearch"'
            . '|<input[^>]*id="sideBarsearch"[^>]*class="[^"]*\bss-chrome-search\b[^"]*"/s',
            $sidebar,
            'the sidebar search input does not carry `ss-chrome-search`, so the design system rule '
            . 'that raises it to the floor matches nothing and the field stays 39px tall.'
        );
    }

    // =============================================================================================
    //  THE FLOOR
    // =============================================================================================

    public function test_the_floor_is_declared_once_as_a_token_and_meets_the_owners_figure(): void
    {
        $tokens = $this->tokensIn(':root');

        $this->assertArrayHasKey(
            self::TOKEN,
            $tokens,
            self::TOKEN . ' is not declared at `:root`. The three components read it, so without '
            . 'the declaration each falls back to nothing and every target returns to its old size.'
        );

        $px = $this->toPx($tokens[self::TOKEN]);

        $this->assertGreaterThanOrEqual(
            self::OWNER_FLOOR_PX,
            $px,
            sprintf(
                '%s is %.2fpx. The owner\'s batch-six decision sets the floor at %.0fpx; this is '
                . 'the one number in this slice that engineering may not lower.',
                self::TOKEN,
                $px,
                self::OWNER_FLOOR_PX
            )
        );

        /* Stated separately so the two numbers cannot drift into one another. */
        $this->assertGreaterThanOrEqual(self::WCAG_MIN_PX, $px);
    }

    /**
     * ONE TEST PER COMPONENT, ONE BLOCK PER TEST. The data provider is what makes the failure
     * message name the control: a single loop would report "a component is under the floor".
     *
     * @dataProvider components
     */
    public function test_each_control_reads_the_floor_inside_its_own_rule(string $label, string $selector): void
    {
        $block = $this->blockOf($selector);

        $this->assertMatchesRegularExpression(
            '/var\(\s*' . preg_quote(self::TOKEN, '/') . '\b/',
            $block,
            "the `{$label}` rule (`{$selector}`) does not read " . self::TOKEN . '. Measured before '
            . 'this slice: the search field 189x39, the toggle 30x30, the breadcrumb link 35x20 — '
            . 'all three under the owner\'s 44px floor on every merchant and operator surface.'
        );
    }

    /**
     * THE SIZING MUST NOT BE IN `em`, and this is not theoretical: `SwitchTargetSizeTest` records
     * a control that read 20px on a mock and 17.5px in the product because this admin's base font
     * is 14px, not 16px. All three of these sit in chrome whose local font size varies.
     *
     * @dataProvider components
     */
    public function test_no_control_is_sized_in_em(string $label, string $selector): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '/(min-)?(width|height|inline-size|block-size|line-height)\s*:\s*[\d.]+em\b/',
            $this->blockOf($selector),
            "the `{$label}` rule sizes a target in `em`, which tracks the local font size. This "
            . "admin's base is 14px, so the declared value is not the painted one."
        );
    }

    /**
     * THE GUARD AGAINST THE MEASURED MASKING. Three distinct bodies, so no component can satisfy
     * another's assertion. Without this, a sheet carrying the floor once and the three selectors
     * pointing at the same rule would pass every test above while two controls stayed small.
     */
    public function test_the_three_controls_are_sized_by_three_distinct_rules(): void
    {
        $bodies = [];
        foreach (self::COMPONENTS as $label => $selector) {
            $bodies[$label] = $this->blockOf($selector);
        }

        foreach ($bodies as $label => $body) {
            foreach ($bodies as $otherLabel => $otherBody) {
                if ($label === $otherLabel) {
                    continue;
                }
                $this->assertNotSame(
                    $body,
                    $otherBody,
                    "`{$label}` and `{$otherLabel}` resolve to the SAME rule body, so an assertion "
                    . 'about one is satisfied by the other. That is the exact shape of the masking '
                    . 'CLAUDE.md records: a mutation dropping one 44px target survived because '
                    . 'another component carried the same rule.'
                );
            }
        }
    }

    // =============================================================================================
    //  THE THREE SHAPES, each because the obvious repair is not enough on its own
    // =============================================================================================

    /**
     * `min-block-size` on an INLINE box does nothing at all, so the breadcrumb repair is two
     * declarations that have to arrive together. Measured before: 34.97 x 19.5.
     */
    public function test_the_breadcrumb_link_is_given_a_box_the_minimum_can_apply_to(): void
    {
        $block = $this->blockOf('.ss-breadcrumb__link');

        $this->assertMatchesRegularExpression(
            '/display\s*:\s*inline-flex/',
            $block,
            '`.ss-breadcrumb__link` is still an inline box. `min-block-size` has no effect on a '
            . 'non-replaced inline element, so the minimum would be declared and inert — the same '
            . 'failure as the rail toggle\'s inert `display: grid`, which this repository already '
            . 'recorded once.'
        );
        $this->assertMatchesRegularExpression(
            '/align-items\s*:\s*center/',
            $block,
            'the breadcrumb label is not centred in its raised box, so a 44px target would show '
            . 'the text pinned to the top of it.'
        );
    }

    /**
     * BOTH AXES, AND BOTH LOGICAL. The link is 35px wide in English and 31-64px wide in Arabic, so
     * the inline axis needs the minimum as much as the block axis does — and a physical
     * `min-width` would be the wrong edge in one of the two directions this admin ships.
     */
    public function test_the_breadcrumb_link_declares_both_axes_with_logical_properties(): void
    {
        $block = $this->blockOf('.ss-breadcrumb__link');

        foreach (['min-inline-size', 'min-block-size'] as $property) {
            $this->assertMatchesRegularExpression(
                '/' . preg_quote($property, '/') . '\s*:\s*var\(\s*' . preg_quote(self::TOKEN, '/') . '\b/',
                $block,
                "`.ss-breadcrumb__link` does not set `{$property}` from the floor token. Both axes "
                . 'were measured under 44px, in both languages.'
            );
        }

        $this->assertDoesNotMatchRegularExpression(
            '/min-(width|height)\s*:/',
            $block,
            'the breadcrumb link uses a physical minimum. The admin is bilingual Arabic RTL and '
            . 'English LTR; the logical properties are one declaration for both directions.'
        );
    }

    /**
     * THE RAIL TOGGLE'S THIRD DECLARATION IS THE ONE A REPAIR FORGETS. The host's
     * `#vertical-nav-toggle { display: block !important }` is an ID rule, so the button cannot be
     * made a centring box by any class; `store-syria-ds.css` says so where it sizes it. The glyph
     * is centred by `line-height`, and raising the box without it leaves the icon 7px high.
     */
    public function test_the_rail_toggle_raises_its_box_and_the_line_that_centres_its_glyph(): void
    {
        $block = $this->blockOf('.ss-rail-toggle');

        foreach (['width', 'height', 'line-height'] as $property) {
            $this->assertMatchesRegularExpression(
                '/(^|[;\s])' . preg_quote($property, '/') . '\s*:\s*var\(\s*' . preg_quote(self::TOKEN, '/') . '\b/',
                $block,
                "`.ss-rail-toggle` does not set `{$property}` from the floor token. The host forces "
                . '`display: block !important` on the id, so the icon is centred by `line-height` '
                . 'alone — a box raised without it puts the glyph above the middle of the button.'
            );
        }
    }

    /**
     * THE MAGNIFIER IS POSITIONED IN PIXELS AGAINST THE ROW, NOT CENTRED IN THE FIELD, so raising
     * the field moves the field's centre line away from the icon.
     *
     * `custom.css` pins it with `.sidebar-input i { position: absolute; top: 20px; ...
     * transform: translateY(-50%) }` — 20px was the centre of a 39px field whose own box starts at
     * the row's top edge. That file is not this slice's to edit, so the design system re-states the
     * offset from the SAME token that sets the height, which is what keeps the two from drifting.
     */
    public function test_the_search_magnifier_follows_the_field_it_sits_in(): void
    {
        $block = $this->blockOf('.ss-chrome-search-row > i');

        $this->assertMatchesRegularExpression(
            '/top\s*:\s*calc\(\s*var\(\s*' . preg_quote(self::TOKEN, '/') . '\s*\)\s*\/\s*2\s*\)/',
            $block,
            'the search magnifier is not re-centred from the floor token. `custom.css` pins it at '
            . '`top: 20px`, the centre of the OLD 39px field; with the field at 44px the icon sits '
            . '2px above the text it labels, and a later change to the token would widen that '
            . 'silently.'
        );
    }

    /** The rendered half has to be re-runnable, or the measurements above cannot be argued with. */
    public function test_the_live_harness_behind_the_measured_sizes_is_committed(): void
    {
        foreach ([
            'docs/development/phase-6/evidence/d25-p0516-shared-chrome-2026-11-30/measure-shared-chrome.cjs',
            'docs/development/phase-6/evidence/d25-p0516-shared-chrome-2026-11-30/CAPTURE-MATRIX.md',
        ] as $relative) {
            $this->assertFileExists(
                dirname(__DIR__, 3) . '/' . $relative,
                $relative . ' is gone, so the per-control target census behind this slice cannot be '
                . 're-run and the three figures become prose.'
            );
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function components(): array
    {
        $cases = [];
        foreach (self::COMPONENTS as $label => $selector) {
            $cases[$label] = [$label, $selector];
        }

        return $cases;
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

    /** @return list<array{0: string, 1: string}> */
    private function rules(): array
    {
        $css = (string) preg_replace(
            '#/\*.*?\*/#s',
            '',
            (string) file_get_contents($this->path(self::DS_SHEET))
        );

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

        $this->assertNotEmpty($rules, 'no rules parsed from ' . self::DS_SHEET . '; the parser is broken.');

        return $rules;
    }

    /**
     * The rule bodies whose selector list contains EXACTLY this selector.
     *
     * An exact match on a comma-separated member, never a substring: `.ss-breadcrumb__link` is a
     * substring of `.ss-breadcrumb__link:hover`, and a hover rule is not where a target size goes.
     */
    private function blockOf(string $selector): string
    {
        $bodies = [];

        foreach ($this->rules() as [$prelude, $body]) {
            $selectors = array_map('trim', explode(',', $prelude));
            if (in_array($selector, $selectors, true)) {
                $bodies[] = trim($body);
            }
        }

        $this->assertNotEmpty(
            $bodies,
            self::DS_SHEET . " declares no rule whose selector list is exactly `{$selector}`."
        );

        return implode("\n", $bodies);
    }

    /**
     * The custom properties a SELECTOR resolves to, merged in file order so the later declaration
     * wins -- the cascade's own rule at equal specificity.
     *
     * MEMBERSHIP, NOT PRELUDE EQUALITY, and that is a measured correction rather than a style
     * choice: this sheet declares its semantic tokens on `:root, [data-ss-theme="light"]`, one rule
     * with two selectors, so an equality test reports a token as ABSENT from `:root` while the
     * sheet declares it. Both of this slice's test files failed that way first.
     *
     * @return array<string, string>
     */
    private function tokensIn(string $selector): array
    {
        $tokens = [];

        foreach ($this->rules() as [$prelude, $body]) {
            if (! in_array($selector, array_map('trim', explode(',', $prelude)), true)) {
                continue;
            }
            preg_match_all('/(--[a-z0-9-]+)\s*:\s*([^;]+);/i', $body, $m, PREG_SET_ORDER);
            foreach ($m as $decl) {
                $tokens[$decl[1]] = trim($decl[2]);
            }
        }

        $this->assertNotEmpty($tokens, "no custom properties found on `{$selector}`.");

        return $tokens;
    }

    private function toPx(string $value): float
    {
        $value = trim($value);

        if (preg_match('/^([\d.]+)rem$/', $value, $m)) {
            return (float) $m[1] * self::ROOT_FONT_PX;
        }

        if (preg_match('/^([\d.]+)px$/', $value, $m)) {
            return (float) $m[1];
        }

        $this->fail(
            "cannot read `{$value}` as an absolute length. The floor must be expressed in `rem` or "
            . '`px`: a relative unit would make the target depend on whatever font size the '
            . 'surrounding chrome happens to have.'
        );
    }
}
