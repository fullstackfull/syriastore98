<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PHASE 03 — THE TWO AXE BEST-PRACTICE RULES THE STOREFRONT STILL FAILED, AND ONLY TWO.
 * =================================================================================================
 *
 * `PHASE-03-M2-PREMIUM-STOREFRONTS.md` §4.2 records FOUR open axe best-practice rules, each
 * "pre-existing, still owed", and says they "need landmark and heading restructuring across three
 * vendored themes ... its own slice with its own verification". This is that slice, and the first
 * thing it produced was a correction to its own brief.
 *
 * MEASURED 2026-12-01 BEFORE ANY CHANGE, `verify-a11y-matrix.cjs` over the five-store fixture --
 * 232 page loads, 5 stores x 2 locales x 4 appearance states x (4 fixed routes + product detail +
 * checkout), axe-core 4.10.2, `APP_DEBUG=false`, every load rendering the appearance and direction
 * it was asked for:
 *
 *     heading-order      144 nodes / 144 rows
 *     region              96 nodes /  96 rows
 *     landmark-unique      0   <- the record says 12
 *     landmark-one-main    0   <- the record says 6
 *
 * **TWO OF THE FOUR WERE ALREADY CLEAN.** `landmark-one-main` fires when a document has no main
 * landmark OR more than one; GAP-095 put `<main id="ss-main">` into all four layout copies, which
 * closed it, and the M2 table was written from a measurement taken before that. So the owed work
 * was half what the record said -- which is the argument for re-measuring a recorded finding
 * rather than building from it. The node counts for the two real ones differ from the record's
 * 119 and 17 as well, because the matrix has since grown from 4 routes / 160 loads to 6 / 232.
 *
 * WHAT THE TWO ACTUALLY ARE, read off the offending nodes rather than inferred:
 *
 *   region (96) -- the ANNOUNCEMENT BAR. `techzonix` and `greentic` include
 *     `front_end/partison/announcement.blade.php` from `<body>`, before the `<header>`, and its
 *     root was a plain `<div>`: content outside every landmark, so axe reports its first
 *     content-bearing descendant (`> p` in techzonix, the contact-info `<div>` in greentic). One
 *     node on every load of every route for those two themes -- 2 themes x 2 locales x 4 states x
 *     6 routes = 96, exactly. `stylique` ships no announcement partial, which is why its three
 *     stores were clean and the figure is 96 and not 240.
 *
 *   heading-order (144) -- the FOOTER COLUMN TITLES. All three footers opened their columns with
 *     `<h4>`, and the heading before them is the page's last `<h2>`, so h2 -> h4 skips h3. One
 *     node per load, on every route where the preceding heading is an h2. By route:
 *     /cart 40, /checkout 40, /login 40, /home 16, /product-list 8, /product/{slug} 0 -- i.e. on
 *     `stylique`'s home the last content heading is already an h3, so h3 -> h4 is legal and those
 *     loads were clean. That is why the fix cannot be "add an h3 somewhere": the defect is the
 *     footer's own rank.
 *
 * WHY A SOURCE TEST WHEN A BROWSER MEASURED IT. The sweep needs a seeded five-store fixture, a dev
 * server and a browser; it does not run in CI. Three things rot invisibly without this file:
 *
 *   1. THE THREE-COPY PROBLEM. Each theme ships its own `partison/` directory, so a footer fix is
 *      three separate edits and a rendered test only ever sees the theme that rendered.
 *   2. A FIX BY DELETION. Dropping `@include('front_end.partison.announcement')` from a layout
 *      would take `region` to zero by removing the bar from the product. The include is asserted.
 *   3. THE RANK CREEPING BACK. An `h4` carrying `class="text-lg font-semibold"` renders identically
 *      to an `h2` carrying the same classes, because Tailwind's preflight resets every heading to
 *      `font-size: inherit` / `font-weight: inherit` and the three theme stylesheets declare no h2
 *      or h4 rule at all (only h6). MEASURED rather than argued, by
 *      `tools/measure-footer-heading-boxes.cjs` over 3 stores x 3 viewports, BOTH re-taggings
 *      flipped back together with their mtimes preserved and `view:clear` run both ways:
 *      **33 element measurements compared (27 footer headings + 6 announcement bars), 30 with a
 *      changed tag, 0 differing in x/y/width/height, font-size, font-weight, line-height,
 *      margins, colour, display, position or background-colour.** So re-introducing h4 -- or
 *      taking the landmark back to a bare container -- is invisible to every pixel comparison and
 *      to every human reviewer, and only a test can see it.
 *
 * AND THE NOTES IN THE BLADE FILES DO NOT QUOTE THE TAGS THEY DESCRIBE. They did when first
 * written, and it bit within the hour: the script measuring the bounding boxes above flipped
 * `h2` back to `h4` with a regex and reported THREE matches in a file holding ONE real heading,
 * because the explanatory comment above it carried the other two. The test below is safe -- it
 * strips `{{-- --}}` first -- but no file should rely on every future census doing that, so the
 * comments say `h2` and not the angle-bracketed form.
 *
 * COMMENTS ARE STRIPPED. `StripsSourceComments` does NOT remove `{{-- --}}` (it handles PHP
 * tokens, `/* * /` and `//` only), and this very docblock's sibling comments in the Blade files
 * quote the tags they are about -- `<h4>` and `<div class="announcement-bar">` both appear in
 * explanatory notes beside the fix. CLAUDE.md records eight false readings of exactly this shape.
 */
class StorefrontLandmarkAndHeadingOrderTest extends TestCase
{
    /** The themes that ship an announcement bar. `stylique` deliberately does not. */
    private const ANNOUNCEMENT_THEMES = ['techzonix', 'greentic'];

    /** Every theme ships its own footer, so a footer fix is three edits. */
    private const FOOTER_THEMES = ['stylique', 'techzonix', 'greentic'];

    /** All four layout copies; the theme's own wins at runtime via `prependLocation()`. */
    private const LAYOUTS = [
        'stylique' => 'themes/stylique/views/front_end/layouts/app.blade.php',
        'greentic' => 'themes/greentic/views/front_end/layouts/app.blade.php',
        'techzonix' => 'themes/techzonix/views/front_end/layouts/app.blade.php',
        'fallback' => 'resources/views/front_end/layouts/app.blade.php',
    ];

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    /** A view's source with Blade comments removed, so a `{{-- --}}` note cannot satisfy a rule. */
    private function blade(string $relative): string
    {
        $path = $this->root() . '/' . $relative;

        $this->assertFileExists($path);

        $source = (string) file_get_contents($path);

        $this->assertNotSame('', $source, $relative . ' read as empty');

        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);
    }

    public static function announcementThemes(): array
    {
        return array_combine(self::ANNOUNCEMENT_THEMES, array_map(
            static fn (string $t): array => [$t],
            self::ANNOUNCEMENT_THEMES
        ));
    }

    public static function footerThemes(): array
    {
        return array_combine(self::FOOTER_THEMES, array_map(
            static fn (string $t): array => [$t],
            self::FOOTER_THEMES
        ));
    }

    /**
     * THE PREMISE. Every assertion below is a search over a file; a census that reads nothing
     * passes every `assertStringNotContainsString` it makes. This asserts the subjects exist and
     * that the comment stripper has not eaten the markup it is supposed to leave behind.
     */
    #[Test]
    public function premise_the_subject_files_exist_and_carry_markup(): void
    {
        foreach (self::ANNOUNCEMENT_THEMES as $theme) {
            $source = $this->blade("themes/{$theme}/views/front_end/partison/announcement.blade.php");

            $this->assertStringContainsString('announcement-bar', $source,
                "{$theme}'s announcement partial no longer carries the announcement-bar class, so "
                . 'every assertion about it below is searching a file it no longer describes.');
        }

        foreach (self::FOOTER_THEMES as $theme) {
            $source = $this->blade("themes/{$theme}/views/front_end/partison/footer.blade.php");

            $this->assertMatchesRegularExpression('/<footer\b/i', $source,
                "{$theme}'s footer partial has no <footer> element, so the contentinfo landmark "
                . 'these heading assertions assume is gone.');
            $this->assertMatchesRegularExpression('/<h[1-6]\b/i', $source,
                "{$theme}'s footer has no headings at all -- the heading-order subject is absent, "
                . 'so a pass here means nothing was measured.');
        }
    }

    /**
     * `region`. The announcement bar sits outside `<header>` and outside `<main>`, so it must BE a
     * landmark or its content is page content in no region at all.
     *
     * A NAMED `<section>` rather than `<aside>`, and the choice is recorded because both would
     * satisfy axe. `<aside>` maps to `complementary`, which announces the bar as tangential
     * CONTENT; it carries the site's shipping promise, language switcher and currency switcher,
     * which are site chrome. `<section aria-label=...>` maps to `region`, named, which is the
     * remedy axe's own rule documentation gives.
     *
     * AND IT MUST NOT BE A SECOND `<header>`: a `<header>` that is not inside article/aside/main/
     * nav/section is a `banner`, the page already has one, and two unnamed banners is the
     * `landmark-unique` rule -- which this slice measured at ZERO and must not introduce.
     */
    #[Test]
    #[DataProvider('announcementThemes')]
    public function the_announcement_bar_is_a_named_landmark(string $theme): void
    {
        $relative = "themes/{$theme}/views/front_end/partison/announcement.blade.php";
        $source = $this->blade($relative);

        $this->assertMatchesRegularExpression(
            '/<section\b[^>]*\bclass="[^"]*\bannouncement-bar\b[^"]*"/i',
            $source,
            "{$relative}: the announcement bar's root element must be a section. Measured "
            . '2026-12-01, the two themes\' bars as plain divs produced ALL 96 of the storefront '
            . 'matrix\'s `region` findings -- 48 each, one on every load of every one of the six '
            . 'routes, for every locale and appearance state.'
        );

        $this->assertMatchesRegularExpression(
            '/<section\b[^>]*\bannouncement-bar\b[^>]*\saria-label="\{\{\s*__\(/i',
            $source,
            "{$relative}: the <section> needs a TRANSLATED aria-label. A <section> with no "
            . 'accessible name has role `generic`, not `region`, so it is not a landmark and the '
            . 'finding comes straight back -- and a hard-coded English name would be announced in '
            . 'English on every Arabic page, which is the defect M2 fixed in 21 other places.'
        );

        $this->assertDoesNotMatchRegularExpression(
            '/<header\b/i',
            $source,
            "{$relative}: the announcement bar must not be a <header>. Outside article/aside/main/"
            . 'nav/section a <header> is a `banner`, the page already has one from the header '
            . 'partial, and two would be a `landmark-unique` finding where this slice measured 0.'
        );
    }

    /**
     * A FIX BY DELETION IS STILL A ZERO. Removing the include would take `region` to 0 by removing
     * the bar from the product, which is not what was asked for.
     */
    #[Test]
    #[DataProvider('announcementThemes')]
    public function the_layout_still_includes_the_announcement_bar(string $theme): void
    {
        $layout = $this->blade(self::LAYOUTS[$theme]);

        $this->assertStringContainsString(
            "@include('front_end.partison.announcement')",
            $layout,
            self::LAYOUTS[$theme] . ': the announcement include is gone. `region` reaching 0 by '
            . 'deleting the bar is not the fix this slice made.'
        );
    }

    /**
     * `heading-order`. The footer's column titles are the page's last headings and the heading
     * before them is an `<h2>`, so an `<h4>` there skips `<h3>`.
     *
     * THE ASSERTION IS "NO h4, h5 OR h6 ANYWHERE IN THE FOOTER", which is stronger than the
     * measured defect and deliberately so: the defect is about the SKIP, and a rule phrased as
     * "the first footer heading is an h2" would pass a file whose second column had quietly
     * become an h4 behind it. The footers hold two or three sibling columns of equal rank; there
     * is no legitimate reason for one of them to be four levels deep.
     */
    #[Test]
    #[DataProvider('footerThemes')]
    public function no_storefront_footer_heading_skips_a_level(string $theme): void
    {
        $relative = "themes/{$theme}/views/front_end/partison/footer.blade.php";
        $source = $this->blade($relative);

        preg_match_all('/<h([1-6])\b/i', $source, $m);

        $levels = array_map('intval', $m[1]);

        $this->assertNotEmpty($levels, "{$relative}: no headings found -- nothing was measured.");

        $deep = array_values(array_filter($levels, static fn (int $l): bool => $l >= 4));

        $this->assertSame([], $deep,
            "{$relative}: heading level(s) " . implode(', ', array_map(
                static fn (int $l): string => "h{$l}", $deep
            )) . ' in the footer. The heading before the footer is the page\'s last <h2>, so an '
            . '<h4> there skips <h3>: measured 2026-12-01, that single rank produced 144 of 144 '
            . 'axe `heading-order` findings across the five-store matrix. Footer column titles '
            . 'are <h2>; the Tailwind utility classes carry the size, so the rank is invisible '
            . 'in the pixels and only a test can see it.');
    }

    /**
     * THE RANK IS NOT DECORATION. A reader "tidying" the footer back to h4 for visual reasons
     * would find nothing in the pixels to stop them, so the sizing classes are asserted to stay
     * where they are: the <h2> must still carry an explicit text-size utility, because without it
     * Tailwind preflight leaves the column title at body size and the change WOULD be visible.
     */
    #[Test]
    #[DataProvider('footerThemes')]
    public function every_footer_heading_carries_its_own_size_utility(string $theme): void
    {
        $relative = "themes/{$theme}/views/front_end/partison/footer.blade.php";
        $source = $this->blade($relative);

        preg_match_all('/<h[1-6]\b[^>]*>/i', $source, $m);

        foreach ($m[0] as $tag) {
            $this->assertMatchesRegularExpression(
                '/class="[^"]*\btext-(xs|sm|base|lg|xl|2xl|3xl|4xl|5xl)\b/i',
                $tag,
                "{$relative}: `{$tag}` has no explicit text-size utility. Tailwind's preflight "
                . 'resets every heading to `font-size: inherit`, so the rank alone paints nothing '
                . '-- which is exactly why changing h4 to h2 was invisible, and exactly why a '
                . 'heading that LOSES its size class would suddenly render at body size.'
            );
        }
    }
}
