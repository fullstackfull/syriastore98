<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\TestCase;

/**
 * P2.5-WAVE-4 (shell hygiene) — the super-admin footer names the product, not the vendor's demo.
 * ================================================================================================
 *
 * `partision/footer.blade.php` is the footer of the SUPER-ADMIN layout: it is included only by
 * `layouts/main.blade.php:62` (verified — the sole `@include('partision.footer')` in the tree),
 * which is the layout the nine operator screens extend. The merchant footer
 * (`partision/footerlink.blade.php`, pinned by {@see MerchantFooterBrandTest}) had already been
 * de-branded; this one still shipped the WorkDo vendored demo, visible on every operator screen:
 *
 *   - "© 2021, made with by Joseph for a better web." — a frozen year and a demo author's name;
 *   - four dead links ("Joseph William", "About Us", "Blog", "Library") whose `href="javascript:"`
 *     does nothing when clicked.
 *
 * It now renders one brand, the same way `footerlink.blade.php` and `guest.blade.php` already do:
 * `date('Y')` followed by the operator's own `footer_text` setting, or `config('platform.brand_name')`
 * when that setting is unset. D-40 settled that there is one brand across web and Flutter, so a
 * vendor's product name — or author — sitting in this repository's branding path is wrong.
 *
 * This is a source ratchet, deliberately not a render test: the defect is a string in a committed
 * Blade, and the four captures that proved it in the running application live under
 * `docs/development/phase-2.5/evidence/`. The `store-syria-nav.js` tail (P2-01-11) is load-bearing
 * for the operator sidebar and is asserted present so a de-brand cannot quietly drop it.
 */
class SuperAdminFooterBrandTest extends TestCase
{
    private const FOOTER = 'resources/views/partision/footer.blade.php';
    private const LAYOUT = 'resources/views/layouts/main.blade.php';

    /** PREMISE. The footer is the one the super-admin layout actually renders. */
    public function test_the_super_admin_layout_includes_this_footer(): void
    {
        $this->assertStringContainsString(
            "@include('partision.footer')",
            $this->read(self::LAYOUT),
            'main.blade.php no longer includes partision.footer, so this ratchet guards nothing.'
        );
    }

    public function test_the_footer_carries_no_vendor_demo_text(): void
    {
        $blade = $this->withoutBladeComments($this->read(self::FOOTER));

        foreach (['Joseph', 'made with by', 'better web'] as $needle) {
            $this->assertStringNotContainsString(
                $needle,
                $blade,
                "The vendored WorkDo demo text ('{$needle}') must not sit in the operator footer."
            );
        }
    }

    public function test_the_footer_has_no_dead_javascript_links(): void
    {
        $blade = $this->withoutBladeComments($this->read(self::FOOTER));

        $this->assertSame(
            0,
            preg_match('/href\s*=\s*"javascript:"/', $blade),
            'A link whose href is "javascript:" does nothing when clicked; the four demo links '
                . 'that carried it are removed.'
        );
    }

    public function test_the_footer_fallback_is_the_one_brand_not_the_vendors_product(): void
    {
        $blade = $this->withoutBladeComments($this->read(self::FOOTER));

        $this->assertStringNotContainsString(
            'E-CommerceGo',
            $blade,
            "A vendor's product name must not sit in this repository's branding path."
        );

        $this->assertStringContainsString(
            "config('platform.brand_name')",
            $blade,
            'The footer falls back to the one platform brand when no footer_text is set.'
        );
    }

    public function test_the_operator_setting_still_wins_over_the_brand_fallback(): void
    {
        $blade = $this->withoutBladeComments($this->read(self::FOOTER));

        // The operator's own footer_text, when set, is what renders — the brand is only the
        // fallback, matching footerlink.blade.php's behaviour on the merchant side.
        $this->assertStringContainsString(
            'footer_text',
            $blade,
            'The operator-configured footer_text must still be honoured ahead of the fallback.'
        );
    }

    /** Anti-vacuity: the footer markup and the load-bearing operator-nav tail are preserved. */
    public function test_the_footer_markup_and_nav_script_are_preserved(): void
    {
        $blade = $this->read(self::FOOTER);

        $this->assertStringContainsString('<footer class="dash-footer">', $blade);
        $this->assertStringContainsString('js/store-syria-nav.js', $blade);
    }

    private function withoutBladeComments(string $blade): string
    {
        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $blade);
    }

    private function read(string $relative): string
    {
        $path = dirname(__DIR__, 3) . '/' . $relative;
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }
}
