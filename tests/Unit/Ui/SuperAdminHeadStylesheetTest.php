<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;

/**
 * P2.5-WAVE-4 (shell hygiene) — the super-admin head requests a stylesheet that exists.
 * ================================================================================================
 *
 * `partision/head.blade.php` is the `<head>` of the SUPER-ADMIN layout: it is included only by
 * `layouts/main.blade.php:9` (`@include('partision.head')`), the layout the nine operator screens
 * extend. It requested `asset('css/custome.css')` — a misspelling: `public/css/custome.css` does
 * not exist, so every operator page fired a 404 for it, while the real overrides sheet
 * `public/css/custom.css` (the one the merchant head `layouts/app.blade.php` loads in every branch
 * of its RTL/dark matrix) was never loaded on an operator screen at all.
 *
 * Corrected to `css/custom.css`, the file that exists and carries the overrides the operator head
 * meant to load. This is a source ratchet guarded by the two file-existence premises below, so it
 * cannot pass by naming some other non-existent path.
 *
 * NOT YET FIXED, deliberately, and recorded here so the next pass finds it: the same head's
 * stylesheet matrix (the dark/RTL branches) still emits `<link ... href="" id="main-style-link">`
 * in its `@else`, and in RTL-light it loads `style-rtl.css` without the base `style.css`. The
 * merchant head's four-branch matrix (`app.blade.php`, one `main-style-link` per branch, no empty
 * href) is the pattern to adopt, but adopting it changes which sheet paints each of the four
 * RTL/dark combinations and so needs a four-combination render to verify — out of scope for this
 * source-only slice.
 */
class SuperAdminHeadStylesheetTest extends TestCase
{
    private const HEAD = 'resources/views/partision/head.blade.php';
    private const LAYOUT = 'resources/views/layouts/main.blade.php';

    /** PREMISE. The head is the one the super-admin layout actually renders. */
    public function test_the_super_admin_layout_includes_this_head(): void
    {
        $this->assertStringContainsString(
            "@include('partision.head')",
            $this->read(self::LAYOUT),
            'main.blade.php no longer includes partision.head, so this ratchet guards nothing.'
        );
    }

    /** PREMISE. The corrected target exists and the misspelt one does not. */
    public function test_the_overrides_sheet_exists_and_the_misspelt_one_does_not(): void
    {
        $this->assertFileExists($this->path('public/css/custom.css'));
        $this->assertFileDoesNotExist($this->path('public/css/custome.css'));
    }

    public function test_the_head_requests_the_existing_overrides_sheet(): void
    {
        $blade = $this->withoutBladeComments($this->read(self::HEAD));

        $this->assertStringNotContainsString(
            'css/custome.css',
            $blade,
            'The head requests public/css/custome.css, which does not exist — a 404 on every '
                . 'operator page.'
        );

        $this->assertMatchesRegularExpression(
            "/asset\(\s*'css\/custom\.css'\s*\)/",
            $blade,
            'The head must load the real overrides sheet css/custom.css.'
        );
    }

    private function withoutBladeComments(string $blade): string
    {
        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $blade);
    }

    private function read(string $relative): string
    {
        $path = $this->path($relative);
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    private function path(string $relative): string
    {
        return dirname(__DIR__, 3) . '/' . $relative;
    }
}
