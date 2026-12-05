<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * `MKT-010` (b) — A CUSTOM PROPERTY A THEME USES AND NEVER DECLARES, IN ALL THREE THEMES.
 * =================================================================================================
 *
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `MKT-010` row, on the in-store conversion tools:
 *
 *   **(b) NOT IMPLEMENTED — the brand-colour token two of the three themes need is never declared.**
 *   *"Two declarations, each the RGB triplet of a colour the theme already declares (`#39843c`,
 *   `#9952e0`). Small, no decision."*
 *
 * -------------------------------------------------------------------------------------------------
 * WHY IT SILENTLY DOES NOTHING, WHICH IS WHY NOBODY SAW IT
 * -------------------------------------------------------------------------------------------------
 *
 * `rgba(var(--primary-color-rgb), 0.1)` with `--primary-color-rgb` undeclared is **invalid at
 * computed-value time**: the whole declaration is discarded, including its `!important`. No parse
 * error, no console warning, nothing in the markup to see.
 *
 * THE DIAGNOSIS IS NOT MINE AND IS NOT INFERRED — stylique's own sheet records it, beside the fix,
 * for the identical two lines:
 *
 *     `--primary-color-rgb`: "USED TWICE AT :696 AND :702 AND NEVER DEFINED, so both
 *     `rgba(var(--primary-color-rgb), .1)` box-shadows were invalid and silently did not render.
 *     Measured, and fixed here because it is the same two lines."
 *
 * AND THE TWO LINES ARE A FOCUS INDICATOR, which is what makes this more than cosmetic. Both
 * consumers in each theme pair the box-shadow with `outline: none !important`:
 *
 *     .select2-container--default .select2-search--dropdown .select2-search__field:focus {
 *         outline: none !important;
 *         border-color: var(--primary-color) !important;
 *         box-shadow: 0 0 0 2px rgba(var(--primary-color-rgb), 0.1) !important;   ← discarded
 *     }
 *
 * So on greentic and techzonix the native outline is removed and the ring meant to replace it never
 * paints; the focused control is left indicated by its border colour alone. Stated as a weakened
 * indicator rather than an absent one, because `border-color` is valid and does apply.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FIX IS A NOTATION CHANGE, NOT A COLOUR CHOICE — WHICH IS WHY IT NEEDS NO DESIGN DECISION
 * -------------------------------------------------------------------------------------------------
 *
 *   greentic   `--primary-color: #39843c`  ->  `57, 132, 60`
 *   techzonix  `--primary-color: #9952e0`  ->  `153, 82, 224`
 *
 * techzonix corroborates its own triplet: `--primary-light: rgba(153, 82, 224, 0.1)` is already
 * written out longhand in the same block, so the three numbers are the theme's, not this test's.
 *
 * **AND THE SOURCE HAD TO BE `--primary-color`, NOT `--primary-light`, WHICH IS A TRAP THIS FILE
 * RECORDS BECAUSE IT WAS NEARLY TAKEN.** greentic's `--primary-light` is `#4CAF501A` — RGB
 * 76, 175, 80, the pre-M2 green, left behind when the brand was deepened (its own comment says
 * *"deepened so the ink its markup uses is actually readable"*). Deriving greentic's triplet from
 * `--primary-light` would have painted the focus ring in the OLD brand colour, on the one theme
 * whose brand had moved — a plausible-looking fix that is wrong only on the theme it matters for.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS FILE EXISTS WHEN A TEST FOR THIS PROPERTY ALREADY DID
 * -------------------------------------------------------------------------------------------------
 *
 * `StorefrontDarkModeLayerTest::test_every_custom_property_stylique_uses_is_also_declared` asserts
 * exactly this, **for stylique only** — the method name says so. That is why stylique was fixed and
 * the other two kept the defect: a ratchet over one of three copies. CLAUDE.md records the same
 * shape for the four copies of the storefront layout, where *"a layout-level storefront change must
 * be made four times"*.
 *
 * That test is left exactly as it is. Its subject is wider than this one — every custom property
 * stylique uses — so folding it in here would narrow it, and the overlap for stylique is cheap
 * redundancy that this paragraph makes visible rather than accidental.
 */
final class StorefrontBrandTokenIsDeclaredInEveryThemeTest extends TestCase
{
    /** The three shipped storefront themes, each with the brand colour it declares. */
    private const THEMES = [
        'greentic' => '#39843c',
        'techzonix' => '#9952e0',
        'stylique' => '#f8796c',
    ];

    /**
     * CUSTOM PROPERTIES A THEME USES, DOES NOT DECLARE, AND WHOSE VALUE IS A DESIGN DECISION.
     *
     * Declared rather than filtered out, so each stays visible with its measured consequence. Both
     * are the SAME CLASS OF DEFECT as `--primary-color-rgb` and neither is derivable from anything
     * the theme already declares, which is the whole difference: the brand triplet is one colour
     * written two ways, while these two are colours nobody has chosen.
     *
     * @var array<string, array<string, string>>
     */
    private const NEEDS_A_DESIGN_DECISION = [
        'techzonix' => [
            /* `.search-bar button:hover { background-color: var(--primary-dark); }` — the
               declaration is discarded, so the search button's HOVER STATE does not change its
               background at all. greentic declares `--primary-dark: #367c39`, a hand-picked darker
               shade of its own brand; techzonix's equivalent shade of `#9952e0` is a choice about
               how much darker, not a conversion, so it is not taken here. */
            '--primary-dark' => 'the hover shade of #9952e0 is a design choice, not a conversion',
            /* `color: var(--black)` on the quantity input over a `#d9d9d980` ground. `color` IS an
               inherited property, so an invalid substitution computes to `inherit` rather than to
               `initial`: the text takes whatever colour it inherits instead of the intended one.
               Milder than the box-shadow case, and the plausible value (`--text-color`, which this
               theme DOES declare) is still somebody's decision rather than a derivation. */
            '--black' => 'the intended ink is undeclared; --text-color is a plausible value, not a derived one',
        ],
    ];

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    private static function sheet(string $theme): string
    {
        $path = self::root() . '/themes/' . $theme . '/assets/css/main-style.css';

        if (! is_file($path)) {
            return '';
        }

        /* COMMENTS STRIPPED. These sheets EXPLAIN the tokens they declare, and two of them quote a
           `--custom-property:` shape while doing it — the census-reads-comments trap CLAUDE.md
           records eight times over, and the reason stylique's own note about this very token would
           otherwise satisfy the assertion it is about. */
        return (string) preg_replace('/\/\*.*?\*\//s', '', (string) file_get_contents($path));
    }

    /** @return array{used: list<string>, declared: list<string>} */
    private static function properties(string $theme): array
    {
        $css = self::sheet($theme);

        preg_match_all('{var\((--[a-z0-9-]+)}i', $css, $used);
        preg_match_all('{^\s*(--[a-z0-9-]+)\s*:}mi', $css, $declared);

        return [
            'used' => array_values(array_unique($used[1])),
            'declared' => array_values(array_unique($declared[1])),
        ];
    }

    /**
     * THE PREMISE. Three sheets, each really parsed, each really using custom properties.
     *
     * Without it the assertions below are satisfied by three empty files — the shape CLAUDE.md
     * calls two empty arrays satisfying a set comparison.
     */
    #[Test]
    public function test_the_premise_all_three_sheets_are_read_and_use_custom_properties(): void
    {
        foreach (array_keys(self::THEMES) as $theme) {
            $properties = self::properties($theme);

            $this->assertGreaterThan(10, count($properties['used']),
                "[{$theme}] almost no `var()` uses were parsed, so the comparison below is vacuous");
            $this->assertGreaterThan(10, count($properties['declared']),
                "[{$theme}] almost no declarations were parsed");
            $this->assertContains('--primary-color', $properties['declared'],
                "[{$theme}] does not declare `--primary-color`, so this file's subject is gone");
        }
    }

    /**
     * EVERY THEME DECLARES THE BRAND TRIPLET IT USES — the clause (b) this file was written for.
     *
     * Asserted per theme and by name, so the failure says which theme and what to add rather than
     * handing a reader a set difference.
     */
    #[Test]
    public function test_every_theme_declares_the_brand_rgb_triplet_it_consumes(): void
    {
        foreach (self::THEMES as $theme => $brand) {
            $css = self::sheet($theme);

            if (! str_contains($css, 'var(--primary-color-rgb)')) {
                /* A theme that stops consuming it does not need it. Recorded rather than asserted,
                   because "nobody uses it" is a legitimate state and failing on it would force a
                   dead declaration. */
                $this->addToAssertionCount(1);

                continue;
            }

            $expected = self::tripletOf($brand);

            $this->assertContains('--primary-color-rgb', self::properties($theme)['declared'],
                "[{$theme}] reads `rgba(var(--primary-color-rgb), …)` and declares no "
                . '`--primary-color-rgb`, so every declaration that reads it is invalid at '
                . 'computed-value time and is DISCARDED — silently, `!important` included. Both '
                . "consumers are a `:focus` ring beside `outline: none !important`, so the focused "
                . 'control loses the ring meant to replace its native outline. Add '
                . "`--primary-color-rgb: {$expected};` beside `--primary-color: {$brand}` — the "
                . 'same colour in the notation `rgba()` needs, which is why this needs no design '
                . 'decision.');

            $this->assertMatchesRegularExpression(
                '/--primary-color-rgb\s*:\s*' . preg_quote($expected, '/') . '\s*;/',
                $css,
                "[{$theme}] declares `--primary-color-rgb` with a value that is not the triplet of "
                . "its own `--primary-color` ({$brand} is {$expected}). A ring in a colour the "
                . 'theme does not use is a different defect from no ring at all, and greentic is '
                . 'where it would land: its `--primary-light` still holds the PRE-deepening green '
                . '(#4CAF50 = 76, 175, 80), so deriving the triplet from that token instead of '
                . 'from `--primary-color` paints the old brand.'
            );
        }
    }

    /**
     * AND NOTHING ELSE IS UNDECLARED EXCEPT WHAT IS NAMED, WITH ITS REASON.
     *
     * The generalisation of the stylique-only ratchet. `--ss-*` belongs to the design system and
     * `--fa-*` to FontAwesome, exactly as that test exempts them; everything else is either
     * declared by the theme or listed in {@see self::NEEDS_A_DESIGN_DECISION}.
     */
    #[Test]
    public function test_no_theme_uses_an_undeclared_custom_property_except_the_declared_exceptions(): void
    {
        foreach (array_keys(self::THEMES) as $theme) {
            $properties = self::properties($theme);

            $undeclared = array_values(array_diff(
                $properties['used'],
                $properties['declared'],
                array_filter(
                    $properties['used'],
                    static fn (string $v): bool => str_starts_with($v, '--ss-') || str_starts_with($v, '--fa')
                ),
                array_keys(self::NEEDS_A_DESIGN_DECISION[$theme] ?? [])
            ));

            sort($undeclared);

            $this->assertSame([], $undeclared,
                "[{$theme}] uses these custom properties without declaring them, so every "
                . "declaration that reads one is discarded and does not render:\n  "
                . implode("\n  ", $undeclared)
                . "\n\nThere is no error and nothing to see in the markup. Declare each one, or "
                . 'list it in NEEDS_A_DESIGN_DECISION with the measured consequence and why its '
                . 'value is not derivable from something the theme already declares.');
        }
    }

    /**
     * THE EXCEPTION LIST IS STILL TRUE OF THE SHEETS — the other direction, and the one that rots.
     *
     * An exception for a property the theme now declares, or no longer uses, is a stale excuse: it
     * silently widens the test for whatever arrives next under that name. Both halves are asserted
     * because a declared exception is a claim about the code, not a permission slip.
     */
    #[Test]
    public function test_every_declared_exception_is_still_a_real_undeclared_use(): void
    {
        foreach (self::NEEDS_A_DESIGN_DECISION as $theme => $exceptions) {
            $this->assertArrayHasKey($theme, self::THEMES, "[{$theme}] is not a shipped theme");

            $properties = self::properties($theme);

            foreach ($exceptions as $property => $reason) {
                $this->assertContains($property, $properties['used'],
                    "[{$theme}] no longer uses [{$property}], so this exception excuses nothing "
                    . 'and should be deleted — leaving it widens the test for the next property '
                    . 'that arrives under that name');

                $this->assertNotContains($property, $properties['declared'],
                    "[{$theme}] now DECLARES [{$property}], so the exception is stale: the "
                    . 'decision it was waiting for has been taken. Delete the entry; the general '
                    . 'assertion covers it.');

                $this->assertNotSame('', trim($reason),
                    "[{$theme}] [{$property}] is excused with no reason");
            }
        }
    }

    /** `#rrggbb` to the `r, g, b` triplet `rgba()` needs. */
    private static function tripletOf(string $hex): string
    {
        $hex = ltrim($hex, '#');

        return implode(', ', [
            (string) hexdec(substr($hex, 0, 2)),
            (string) hexdec(substr($hex, 2, 2)),
            (string) hexdec(substr($hex, 4, 2)),
        ]);
    }

    /** The conversion itself, because the two values it produces are the whole of the fix. */
    #[Test]
    public function test_the_triplet_conversion(): void
    {
        $this->assertSame('57, 132, 60', self::tripletOf('#39843c'), 'greentic');
        $this->assertSame('153, 82, 224', self::tripletOf('#9952e0'), 'techzonix');
        $this->assertSame('248, 121, 108', self::tripletOf('#f8796c'), 'stylique');

        /* THE CORROBORATION: techzonix already writes its own triplet longhand, so the three
           numbers above are the theme's and not this test's. */
        $this->assertStringContainsString('rgba(153, 82, 224, 0.1)', self::sheet('techzonix'),
            'techzonix no longer writes its brand triplet longhand at `--primary-light`, which was '
            . 'the independent corroboration that 153, 82, 224 is its own value');

        /* AND THE TRAP: greentic's `--primary-light` is NOT its brand colour. */
        $this->assertStringContainsString('#4CAF501A', self::sheet('greentic'),
            'greentic\'s `--primary-light` no longer holds the pre-deepening green, so the trap '
            . 'this file records — deriving the triplet from `--primary-light` and painting the old '
            . 'brand — may no longer exist. Re-read before trusting the note.');
    }
}
