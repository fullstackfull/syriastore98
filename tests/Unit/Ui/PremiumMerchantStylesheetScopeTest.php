<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P2.5-F-02` — THE PREMIUM MERCHANT STYLESHEET STAYS A LEAF OF THE DESIGN SYSTEM.
 * =================================================================================================
 *
 * `public/css/store-syria-premium-merchant.css` exists because three lanes were redesigning
 * merchant surfaces at once and `store-syria-ds.css` is the file they would all have collided in.
 * A second stylesheet is only safe while it obeys two rules, and both are asserted here rather
 * than left to a reader's discipline:
 *
 *   1. EVERY VALUE IS A DESIGN-SYSTEM TOKEN. A raw colour anywhere in it is a second palette, and
 *      a second palette is how a dark theme gets a surface the token flip does not reach. The
 *      design system stays authoritative; this sheet composes with it and invents nothing.
 *   2. EVERY SELECTOR IS CONFINED BY AN `.ssp-` CLASS. A bare element or a host class here would
 *      reach every admin screen in the product, from a file that two of the sixty-one surfaces
 *      opt into. This is the stylesheet equivalent of the scoping rule CLAUDE.md records for
 *      censuses: "scope the search to the block", because an assertion over a whole 7,000-line
 *      sheet answers a different question.
 *
 * BOTH ASSERTIONS READ THE SHEET WITH ITS COMMENTS STRIPPED, for the reason CLAUDE.md gives in
 * the paragraph about a census satisfied by prose about the thing it measures: this file's own
 * comments quote measured `rgb(...)` values and name host selectors it deliberately does not
 * fight, and a naive scan reads every one of them as live code. One of those comments records a
 * measurement in exactly that shape, so the hazard is not hypothetical here.
 *
 * THE OPT-IN IS ASSERTED TOO. The sheet is pushed per screen, never added to `layouts/app.blade.php`
 * — an edit there would have been the collision this file was created to avoid — and it is
 * fingerprinted through `DesignSystemAssets::version()` like every other first-party stylesheet,
 * so a merchant's browser cannot serve yesterday's rules against today's markup.
 */
final class PremiumMerchantStylesheetScopeTest extends TestCase
{
    private const SHEET = 'public/css/store-syria-premium-merchant.css';
    private const INCLUDE_VIEW = 'resources/views/layouts/includes/store-syria-premium.blade.php';

    /** The sheet with every block comment removed. */
    private function rules(): string
    {
        $path = base_path(self::SHEET);

        $this->assertFileExists($path, self::SHEET . ' is missing: the premium surfaces load it.');

        $css = (string) preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents($path));

        $this->assertNotSame('', trim($css), 'Premise: the stylesheet is all comment and no rule.');

        return $css;
    }

    #[Test]
    public function test_the_sheet_invents_no_colour_of_its_own(): void
    {
        preg_match_all('/#[0-9a-fA-F]{3,8}\b|\brgba?\(|\bhsla?\(/', $this->rules(), $m);

        $this->assertSame(
            [],
            $m[0],
            self::SHEET . ' declares a literal colour. Every colour on a premium surface comes '
            . 'from a design-system token, because the dark theme is produced by flipping those '
            . 'tokens and a literal does not flip. Found: ' . implode(', ', array_unique($m[0]))
        );
    }

    #[Test]
    public function test_every_selector_is_confined_to_this_stylesheets_own_components(): void
    {
        $css = $this->rules();

        /* Strip at-rule preludes (media, supports) so only real selector lists remain. */
        $css = (string) preg_replace('/@[a-z-]+[^{;]*[{;]/i', '', $css);

        preg_match_all('/(?:^|\})\s*([^{}@]+?)\s*\{/s', $css, $m);

        $this->assertNotSame([], $m[1] ?? [], 'Premise: no selector list was recognised at all.');

        $unscoped = [];

        foreach ($m[1] as $selectorList) {
            foreach (explode(',', $selectorList) as $selector) {
                $selector = trim($selector);

                /* Between a closing brace and the next opening brace a stylesheet holds only a
                   selector list, never a declaration, so no filtering is needed here — and an
                   earlier draft of this loop carried a `:`-based skip that would have excused
                   every pseudo-class selector, including a bare `a:hover`. Mutation-tested by
                   tests/Support/bin/mutate-p25-f02-premium-merchant.py. */
                if ($selector !== '' && ! str_contains($selector, 'ssp-')) {
                    $unscoped[] = $selector;
                }
            }
        }

        $this->assertSame(
            [],
            $unscoped,
            self::SHEET . ' carries a selector that is not confined by an .ssp- class, so it '
            . 'reaches screens that never opted into this sheet: ' . implode(' | ', $unscoped)
        );
    }

    #[Test]
    public function test_the_sheet_is_opted_into_per_screen_and_is_fingerprinted(): void
    {
        $include = (string) file_get_contents(base_path(self::INCLUDE_VIEW));

        $this->assertStringContainsString(
            "asset('css/store-syria-premium-merchant.css')",
            $include,
            self::INCLUDE_VIEW . ' no longer links the premium stylesheet.'
        );

        $this->assertStringContainsString(
            "DesignSystemAssets::version('css/store-syria-premium-merchant.css')",
            $include,
            'The premium stylesheet is served without a content fingerprint, so a merchant who '
            . 'has the old file cached gets yesterday\'s rules against today\'s markup. Every '
            . 'other first-party sheet is versioned through DesignSystemAssets::version().'
        );

        $layout = (string) file_get_contents(base_path('resources/views/layouts/app.blade.php'));

        $this->assertStringNotContainsString(
            'store-syria-premium-merchant.css',
            $layout,
            'The premium stylesheet has been added to the shared admin layout. It is deliberately '
            . 'opted into per screen: the layout is the file three parallel lanes collide in, and '
            . 'a sheet loaded on all sixty-one surfaces is no longer scoped to the two it serves.'
        );
    }

    #[Test]
    public function test_the_screens_that_need_the_sheet_push_the_include(): void
    {
        foreach ([
            'resources/views/product/list.blade.php',
            'resources/views/reports/stock_report.blade.php',
            'resources/views/warehouses/index.blade.php',
        ] as $view) {
            $source = (string) preg_replace(
                '/\{\{--.*?--\}\}/s',
                '',
                (string) file_get_contents(base_path($view))
            );

            $this->assertStringContainsString(
                "@include('layouts.includes.store-syria-premium')",
                $source,
                $view . ' uses .ssp- classes but no longer pushes the stylesheet that defines '
                . 'them, so the screen renders unstyled markup — which answers HTTP 200 and '
                . 'passes every contrast and control census.'
            );
        }
    }
}
