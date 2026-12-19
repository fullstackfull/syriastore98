<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;

/**
 * P2.5-WAVE-4 (shell hygiene) — the super-admin head always loads a real base theme sheet.
 * ================================================================================================
 *
 * `partision/head.blade.php` is the `<head>` of the super-admin layout (`layouts/main.blade.php`).
 * Its theme matrix had two defects, both of which only a specific RTL/dark combination reveals:
 *
 *   1. The `@else` arm emitted `<link rel="stylesheet" href="" id="main-style-link">` — an EMPTY
 *      href, which the browser resolves to the current page URL and loads the HTML document as a
 *      stylesheet (zero rules, one wasted request). It fired whenever RTL or dark was on.
 *   2. RTL-light loaded only `style-rtl.css` as an ADDITIVE sheet and no base `style.css` at all,
 *      so an Arabic operator in light mode lost the base theme and got the empty link as the only
 *      `#main-style-link`.
 *
 * The merchant head (`layouts/app.blade.php`) already has the proven fix: a mutually-exclusive
 * four-branch matrix that sets `#main-style-link` to exactly ONE of the four COMPLETE theme
 * variants — `rtl-style-dark.css` (RTL+dark), `style-dark.css` (dark), `style-rtl.css` (RTL),
 * `style.css` (LTR light) — never empty, never two. This ratchet pins the super-admin head to the
 * same shape. Which sheet paints each combination is verified live against the render harness.
 */
class SuperAdminHeadStylesheetMatrixTest extends TestCase
{
    private const HEAD = 'resources/views/partision/head.blade.php';
    private const LAYOUT = 'resources/views/layouts/main.blade.php';

    private const VARIANTS = ['rtl-style-dark.css', 'style-dark.css', 'style-rtl.css', 'style.css'];

    /** PREMISE. The super-admin layout still includes this head partial. */
    public function test_the_super_admin_layout_includes_the_head(): void
    {
        $this->assertMatchesRegularExpression(
            '/@include\([\'"]partision\.head[\'"]/',
            $this->read(self::LAYOUT),
            'layouts/main.blade.php no longer includes partision.head, so this ratchet guards nothing.'
        );
    }

    public function test_no_main_style_link_has_an_empty_href(): void
    {
        $head = $this->read(self::HEAD);

        $this->assertDoesNotMatchRegularExpression(
            '/href=(""|\'\')\s+id=["\']main-style-link["\']/',
            $head,
            'The head still emits an empty-href #main-style-link, which loads the HTML page as a stylesheet.'
        );
    }

    public function test_each_theme_variant_is_wired_as_the_main_style_link(): void
    {
        $head = $this->read(self::HEAD);

        foreach (self::VARIANTS as $file) {
            $this->assertMatchesRegularExpression(
                '/asset\([\'"]assets\/css\/' . preg_quote($file, '/') . '[\'"]\)[^>]*id=["\']main-style-link["\']/',
                $head,
                "The theme variant {$file} is not wired as a #main-style-link branch, so one RTL/dark combination has no base sheet."
            );
        }
    }

    /** PREMISE. Each variant the matrix names is a real file on disk, not a path that 404s. */
    public function test_every_theme_variant_file_exists(): void
    {
        foreach (self::VARIANTS as $file) {
            $path = dirname(__DIR__, 3) . '/public/assets/css/' . $file;
            $this->assertFileExists($path, "public/assets/css/{$file} is missing, so its branch would 404.");
        }
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
