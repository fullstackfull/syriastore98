<?php

namespace Tests\Unit\Ui;

use Illuminate\Pagination\AbstractPaginator;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * A BARE `->links()` IN THE MERCHANT ADMIN RENDERS LARAVEL'S TAILWIND PAGINATOR, AND THE MERCHANT
 * ADMIN HAS NO TAILWIND. IN DARK MODE THAT MEASURED 1.21:1.
 * =================================================================================================
 *
 * FOUND BY MEASUREMENT, 2026-12-01, by the four-combination merchant-admin sweep over 61 surfaces
 * (`measure-merchant-admin-sweep.cjs`, 244 of 244 cells, 0 premise failures, APP_DEBUG off):
 *
 *     /warehouses/stock   dark
 *     TEXT  1.21:1 (needs 4.5)  rgb(232,234,237) on rgb(255,255,255)
 *           span.relative.inline-flex.items-center.px-4.py-2.text-sm.font-med   "pagination.previous"
 *     TEXT  3.07:1 (needs 4.5)  rgb(120,148,198) on rgb(255,255,255)
 *           a.relative.inline-flex.items-center.px-4.py-2.ml-3.text-sm.fon      "pagination.next"
 *
 * THE CAUSE IS A DEFAULT, NOT A COLOUR. `AbstractPaginator::$defaultView` is
 * `pagination::tailwind` in Laravel 11 -- asserted below rather than assumed, because a framework
 * upgrade could change it and this file's whole argument rests on it. CLAUDE.md records that the
 * merchant admin is "Blade + the vendored Bootstrap 5 WorkDo theme + public/css/store-syria-ds.css
 * -- NOT Tailwind": `@vite` appears in zero views and there is no `public/build`, so the Tailwind
 * BUILD toolchain is installed and never loaded. Every utility class in that paginator view
 * therefore styles nothing...
 *
 * ...EXCEPT THE ONES BOOTSTRAP HAPPENS TO SHARE, WHICH IS WHY THIS IS WORSE THAN "UNSTYLED".
 * `bg-white` and `border` are Bootstrap 5 utilities as well, so the paginator paints a WHITE
 * background in both themes while its text colour comes from the dark theme's cascade. White on
 * near-white is not a styling gap, it is unreadable: measured at 1.21:1, the same family as the
 * 1.00:1 white-on-white option names CLAUDE.md records.
 *
 * THE PROJECT ALREADY HAS THE ANSWER AND FIVE VIEWS USE IT. `layouts.global-pagination` is a
 * Bootstrap-and-design-system paginator with `aria-label`s and `currentColor` SVGs, named
 * explicitly by customer/grid, users/index, order/grid, store/index and product/list. The six bare
 * call sites were the outliers, not the convention.
 *
 * WHY ONLY ONE SURFACE REPORTED IT. `@if ($paginator->hasPages())` -- five of the six bare call
 * sites were on fixture data that fits one page, so they rendered nothing at all. The defect was
 * latent on five screens and visible on one; a census over the SOURCE is the only instrument that
 * sees all six, which is why the gate below is a census and not a render.
 */
class MerchantAdminPaginatorViewTest extends TestCase
{
    use StripsSourceComments;

    /**
     * The storefront is another workstream's and its themes DO load Tailwind -- the runtime JIT
     * CDN, measured injecting 270-294 rules inline (CLAUDE.md, Phase 03 M2). A Tailwind paginator
     * is not wrong there, so this census stops at the merchant admin.
     */
    private const EXCLUDED_PREFIXES = [
        'resources/views/front_end/',
        'resources/views/vendor/pagination/',
    ];

    public function test_premise_the_framework_default_paginator_view_is_the_tailwind_one(): void
    {
        $this->assertSame(
            'pagination::tailwind',
            AbstractPaginator::$defaultView,
            'the framework default is no longer the Tailwind view, so a bare `->links()` may now be '
            . 'harmless and this whole file is asserting the wrong thing. Re-measure before relaxing it.'
        );
    }

    public function test_premise_the_merchant_admin_paginator_view_exists_and_is_not_tailwind(): void
    {
        $view = $this->sourceWithoutComments('resources/views/layouts/global-pagination.blade.php');

        $this->assertStringContainsString(
            'hasPages()',
            $view,
            'layouts/global-pagination.blade.php is not a paginator view, so every call site this '
            . 'file points at is pointing at nothing'
        );
        /* THE COUNT, NOT THE PRESENCE. Six `aria-label`s: two arrow buttons in each of the two
           branches plus the four page-item anchors. `assertStringContainsString('aria-label')`
           passes with five of six left, which is exactly CLAUDE.md's recorded 44px failure -- an
           assertion not scoped to the thing that moved survives a mutation that removes it.
           Measured 2026-12-01; if a legitimate change moves it, move the number and say why. */
        $this->assertSame(
            6,
            preg_match_all('/aria-label=/', $view),
            'the number of accessible labels in the admin paginator has moved. The arrows are '
            . 'icon-only SVGs and the page items are bare numbers, so each one that goes missing '
            . 'is a control that announces nothing.'
        );
        $this->assertStringNotContainsString(
            'inline-flex',
            $view,
            'the admin paginator has started carrying Tailwind utility classes, which style nothing '
            . 'in a Bootstrap admin'
        );
    }

    /**
     * THE CENSUS. Every `->links(` in a merchant-admin view must NAME its paginator view.
     *
     * Measured on the stripped source, because CLAUDE.md records eight occasions where a census
     * that reads comments was satisfied -- or broken -- by prose about the thing it measures, and
     * this file's own docblock contains the string `->links()`.
     */
    public function test_no_merchant_admin_view_falls_through_to_the_default_paginator(): void
    {
        $offenders = [];

        foreach ($this->adminViews() as $relative) {
            $source = $this->sourceWithoutComments($relative);

            if (! str_contains($source, '->links(')) {
                continue;
            }

            /* A named view is `->links('…')` or `->links("…")`, possibly after whitespace. Anything
               else -- `->links()`, or a variable -- falls through to $defaultView. */
            preg_match_all('/->links\(\s*([^)]*)\)/', $source, $calls, PREG_SET_ORDER);

            foreach ($calls as $call) {
                $argument = trim($call[1]);

                if ($argument === '' || ! preg_match('/^[\'"]/', $argument)) {
                    $offenders[] = $relative . ': ->links(' . $argument . ')';
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "A bare `->links()` renders `pagination::tailwind`, and the merchant admin has no\n"
            . "Tailwind build. Bootstrap's own `bg-white` still paints, so in dark mode the\n"
            . "paginator measured 1.21:1 on /warehouses/stock. Name a paginator view --\n"
            . "`layouts.global-pagination` is the one five other admin screens use. Call sites:\n  "
            . implode("\n  ", $offenders)
        );
    }

    /**
     * The premise of the census above: it really did read the files the defect was in. A census
     * whose file list silently went empty reports zero offenders and reads as a pass.
     */
    public function test_premise_the_census_reads_the_views_that_paginate(): void
    {
        $seen = $this->adminViews();

        foreach ([
            'resources/views/warehouses/stock.blade.php',
            'resources/views/finance/index.blade.php',
            'resources/views/finance/withdrawals.blade.php',
            'resources/views/recovery_queue/index.blade.php',
            'resources/views/customer_segments/show.blade.php',
            'resources/views/users/index.blade.php',
        ] as $file) {
            $this->assertContains($file, $seen, $file . ' is not in the census list');
        }

        $paginating = array_values(array_filter(
            $seen,
            fn (string $v): bool => str_contains($this->sourceWithoutComments($v), '->links(')
        ));

        $this->assertGreaterThanOrEqual(
            10,
            count($paginating),
            'the census found implausibly few paginating admin views; it is not reading the tree'
        );
    }

    /** @return list<string> every merchant-admin Blade file, repository-relative */
    private function adminViews(): array
    {
        $root = dirname(__DIR__, 3);
        $out = [];

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/resources/views', \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $file) {
            if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $relative = ltrim(str_replace($root, '', $file->getPathname()), '/');

            foreach (self::EXCLUDED_PREFIXES as $prefix) {
                if (str_starts_with($relative, $prefix)) {
                    continue 2;
                }
            }
            $out[] = $relative;
        }
        sort($out);

        return $out;
    }
}
