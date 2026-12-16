<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * `P03-A-02` / `P03-E-01` — THE STOREFRONT HAD NO ARABIC TYPEFACE, IN ANY OF ITS THREE THEMES.
 * =================================================================================================
 *
 * THE OWNER DECIDED THE TYPEFACE ON 2026-11-04 AND THE STOREFRONT NEVER RECEIVED IT.
 * `docs/design-system/TYPOGRAPHY-DECISION.md` self-hosts IBM Plex Sans Arabic for both scripts and
 * requires no runtime Google Fonts. Its own delivery table lists the surfaces that still linked an
 * external font host when it was written, and one of those rows is this one:
 *
 *     | `front_end/layouts/app` | Google Fonts (Poppins) | 03 (storefront). Out of this phase. |
 *
 * So this is not a new design decision. It is the storefront arm of an existing owner decision,
 * and the row that says so is in the decision document itself.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS MEASURED, AND WHY FOUR MILESTONES OF HARNESSES COULD NOT SEE IT
 * -------------------------------------------------------------------------------------------------
 *
 * Every Phase 03 instrument reads COMPUTED STYLE, and `getComputedStyle(el).fontFamily` returns the
 * DECLARED STACK -- the list the author wrote. It is identical whether the first family covers the
 * text or the glyphs fall through the whole stack to the device's generic `sans-serif`. A
 * screenshot of a fallback face also looks like a screenshot of a face. So nothing in the
 * repository had ever asked the only question that distinguishes them: which family did the
 * renderer actually use.
 *
 * `docs/development/phase-3/tools/verify-storefront-typeface.cjs` asks it, through CDP's
 * `CSS.getPlatformFontsForNode`. Measured 2026-12-16 over 32 page loads -- 4 storefronts x 2
 * locales x 4 routes, `APP_DEBUG` off, 0 failed loads, 0 premise failures:
 *
 *     ARABIC glyphs   168 in a declared family,  3,048 UNDECLARED
 *     LATIN  glyphs 15,730 in a declared family, 17,703 UNDECLARED
 *
 * Every Arabic glyph on all three themes was rasterised by `DejaVu Sans` -- this container's
 * generic `sans-serif`, and a different family on every other operating system. stylique's LATIN
 * was undeclared too: it names `Roboto` in its Tailwind config, nothing on the page loads Roboto,
 * and 9,477 glyphs came out as `Liberation Sans`.
 *
 * After: **0 undeclared glyphs of either script on all 32 rows**, and the Latin family set is
 * UNCHANGED on all 16 techzonix and greentic rows (`Inter` stays `Inter`, `Poppins` stays
 * `Poppins`). Pixel diff over 48 captures agrees in the direction that could have refuted it:
 * techzonix and greentic English are **0.00%** changed on every one of their 12 English captures,
 * and only their Arabic moves. `docs/development/phase-3/evidence/p03-arabic-typeface-2026-12-16/`.
 *
 * -------------------------------------------------------------------------------------------------
 * THE MECHANISM WAS CHOSEN BY MEASUREMENT, AND THE FIRST CHOICE WAS REFUTED IN A PROBE
 * -------------------------------------------------------------------------------------------------
 *
 * The elegant fix is a `unicode-range` graft: declare an Arabic-only `@font-face` under the
 * family name the theme ALREADY uses, so every element that names it gets Arabic with no cascade
 * work at all. Probed in Chromium, both directions, on one document:
 *
 *     Latin in family `Inter`, no graft   -> `Inter`            (the system copy)
 *     Latin in family `Inter`, graft      -> `Liberation Sans`  <- the graft SUPPRESSED it
 *     Arabic in family `Inter`, no graft  -> `DejaVu Sans`
 *     Arabic in family `Inter`, graft     -> `IBM Plex Sans Arabic`
 *
 * A family with any `@font-face` rule no longer admits the local font of that name, so grafting
 * onto `Inter` or `Roboto` would have taken away the Latin face on exactly the devices that have
 * one -- invisible on a container that has neither. Appending a family to the stack cannot do
 * that, and a census first established that it is sufficient: on every page of every theme
 * EXACTLY ONE computed stack carries Arabic text, and it is the theme's own body family.
 *
 * -------------------------------------------------------------------------------------------------
 * EVERY ASSERTION HERE READS SOURCE WITH COMMENTS STRIPPED, AND THAT IS NOT BOILERPLATE
 * -------------------------------------------------------------------------------------------------
 *
 * The change's own comments spell out `Poppins`, `Roboto`, `IBM Plex Sans Arabic` and
 * `fonts.googleapis.com` -- the four strings this file censuses -- because they explain what was
 * removed and why. A census that read them would pass with the code deleted, which is the trap
 * `Tests\Support\StripsSourceComments` exists for, arriving in the change that documents it.
 */
class StorefrontArabicTypefaceTest extends TestCase
{
    use StripsSourceComments;

    /**
     * The family the owner's decision names. Written once; every assertion reads this.
     */
    private const FAMILY = 'IBM Plex Sans Arabic';

    /**
     * The storefront's font declaration sites, found by a comment-stripped census of `themes/` and
     * `resources/views/front_end/` rather than listed from memory -- `test_the_census_finds_no_font
     * _declaration_site_outside_this_map` re-runs that census and fails if a new one appears.
     *
     * The value is the theme's OWN Latin family, which must stay FIRST: taking it away is the
     * regression the probe above measured, and keeping it is what leaves techzonix and greentic
     * byte-identical in English.
     */
    private const DECLARATION_SITES = [
        'themes/stylique/assets/js/custom.js' => 'Roboto',
        'themes/techzonix/assets/css/main-style.css' => 'Inter',
        'themes/greentic/assets/css/main-style.css' => 'Poppins',
        'themes/techzonix/views/front_end/layouts/app.blade.php' => 'Inter',
    ];

    /** The shopper-facing rich-text surfaces, whose iframe inherits no stylesheet from the page. */
    private const EDITOR_VIEWS = [
        'resources/views/front_end/pages/add_tickets.blade.php',
        'resources/views/front_end/pages/support_ticket_edit.blade.php',
        'resources/views/front_end/pages/reply_support_ticket.blade.php',
    ];

    /**
     * The three layouts a shopper really loads. There are FOUR copies of
     * `front_end/layouts/app.blade.php` -- these plus the `resources/views` fallback -- and the
     * theme's own wins through `Theme::set()`, so a layout-level change is made four times. The
     * fallback is held separately because it is the one that renders for no store and the one
     * that links no design system; see the test that asserts both.
     */
    private const THEME_LAYOUTS = [
        'themes/stylique/views/front_end/layouts/app.blade.php',
        'themes/techzonix/views/front_end/layouts/app.blade.php',
        'themes/greentic/views/front_end/layouts/app.blade.php',
    ];

    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    #[Test]
    public function test_every_theme_font_declaration_names_the_self_hosted_arabic_family(): void
    {
        foreach (self::DECLARATION_SITES as $relative => $latinFamily) {
            $code = $this->sourceWithoutComments($relative);

            $this->assertStringContainsString(
                self::FAMILY,
                $code,
                "{$relative} does not name " . self::FAMILY . ", so every Arabic glyph on this theme "
                . 'falls through its stack to whatever the device calls sans-serif. Measured before '
                . 'this was added: 3,048 undeclared Arabic glyphs over 32 storefront page loads.'
            );

            $this->assertStringContainsString(
                $latinFamily,
                $code,
                "{$relative} no longer names {$latinFamily}. The theme's own Latin face must stay "
                . 'in the stack: removing it is what the rejected unicode-range graft did, and it '
                . 'takes the typeface away on exactly the devices that have one.'
            );
        }
    }

    #[Test]
    public function test_the_theme_latin_family_is_declared_before_the_arabic_one(): void
    {
        /*
         * ORDER IS THE WHOLE DESIGN. Per-glyph fallback means a Latin character finds the theme's
         * own face first and an Arabic character, which that face does not cover, finds the Arabic
         * companion. Reversing the two would re-set every theme's Latin in one family and erase
         * the difference between three themes a merchant chooses between.
         */
        foreach (self::DECLARATION_SITES as $relative => $latinFamily) {
            $code = $this->sourceWithoutComments($relative);
            $latinAt = strpos($code, $latinFamily);
            $arabicAt = strpos($code, self::FAMILY);

            $this->assertIsInt($latinAt, "{$relative}: {$latinFamily} absent");
            $this->assertIsInt($arabicAt, '{$relative}: ' . self::FAMILY . ' absent');
            $this->assertLessThan(
                $arabicAt,
                $latinAt,
                "{$relative} declares " . self::FAMILY . " BEFORE {$latinFamily}, which would set "
                . "this theme's Latin in the shared family and erase its identity."
            );
        }
    }

    #[Test]
    public function test_the_named_family_is_one_the_design_system_really_self_hosts(): void
    {
        /*
         * NAMING A FAMILY IS NOT DELIVERING ONE -- which is the entire defect this change closes,
         * so asserting the name alone would repeat it. `store-syria-ds.css` must declare the face
         * and the file it points at must exist.
         */
        $ds = $this->sourceWithoutComments('public/css/store-syria-ds.css');
        $this->assertStringContainsString('@font-face', $ds);
        $this->assertStringContainsString(self::FAMILY, $ds);

        preg_match_all('{url\("\.\./(fonts/store-syria/[^"]+\.woff2)"\)}', $ds, $m);
        $this->assertNotEmpty($m[1], 'store-syria-ds.css declares no self-hosted woff2 at all.');

        $arabicSubsets = 0;
        foreach (array_unique($m[1]) as $file) {
            $this->assertFileExists(
                $this->root() . '/public/' . $file,
                "store-syria-ds.css points at {$file}, which is not on disk, so the family it "
                . 'names is delivered on no page.'
            );
            if (str_contains($file, '-arabic-')) {
                $arabicSubsets++;
            }
        }
        $this->assertGreaterThanOrEqual(
            4,
            $arabicSubsets,
            'Fewer than four Arabic subsets are self-hosted; the weights the storefront renders '
            . '(400/500/600/700) would not all resolve.'
        );
    }

    #[Test]
    public function test_every_storefront_layout_links_the_stylesheet_that_delivers_the_faces(): void
    {
        /*
         * THE PREMISE. Appending a family reaches nothing unless the `@font-face` rules are on the
         * page, and they arrive only through `store-syria-ds.css`. If a layout ever stops linking
         * it the stacks above would still read correctly and the typeface would silently be gone
         * again -- the same invisible failure, one layer out.
         *
         * THE LINK IS NOT IN THE LAYOUT AND ASSERTING ON THE LAYOUT ALONE WOULD HAVE BEEN WRONG:
         * M2-A put it in `front_end.partials.appearance`, which each layout includes, so the
         * delivery path is two files and both halves are asserted here.
         */
        $partial = $this->sourceWithoutComments('resources/views/front_end/partials/appearance.blade.php');
        $this->assertStringContainsString(
            'store-syria-ds.css',
            $partial,
            'The appearance partial no longer links store-syria-ds.css, so none of the self-hosted '
            . 'faces reaches any storefront page and the family all three themes name resolves to '
            . 'nothing.'
        );

        foreach (self::THEME_LAYOUTS as $layout) {
            $code = $this->sourceWithoutComments($layout);
            $this->assertStringContainsString(
                'front_end.partials.appearance',
                $code,
                "{$layout} does not include the partial that links store-syria-ds.css, so the "
                . 'self-hosted faces never reach this theme and its Arabic falls back again.'
            );
        }

        /*
         * THE FOURTH LAYOUT IS THE EXCEPTION AND IT IS ASSERTED AS ONE, BOTH WAYS. The fallback
         * `resources/views/front_end/layouts/app.blade.php` omits the partial -- its own comment
         * records that, measured 2026-11-25, and the reason it was not corrected: `Theme::set()`
         * always prepends a theme root because `config('theme.active')` is always set, so this
         * layout renders for no store. Re-measured here on 2026-12-16 from the other end: the
         * empty-`theme_id` fixture store serves `themes/stylique/...` stylesheets and
         * `css/store-syria-ds.css`, i.e. stylique's layout, so stylique's declaration is what
         * covers it.
         *
         * Asserting the omission rather than skipping it means the day somebody makes this layout
         * reachable, or adds the partial to it, this case says so instead of staying quiet.
         */
        $this->assertStringNotContainsString(
            'front_end.partials.appearance',
            $this->sourceWithoutComments('resources/views/front_end/layouts/app.blade.php'),
            'The fallback layout now includes the appearance partial. That may well be right, but '
            . 'it changes the premise recorded in its own comment and in this test, so both need '
            . 're-reading rather than a silent pass.'
        );
    }

    #[Test]
    public function test_the_three_layouts_that_named_no_google_family_no_longer_fetch_one(): void
    {
        /*
         * A comment-stripped census of `themes/` and `resources/views/front_end/` finds exactly ONE
         * declaration of `Poppins` in the whole storefront and it is greentic's. The other three
         * layouts were downloading a typeface no rule of theirs could use, on every page load,
         * against the owner's no-runtime-Google-Fonts requirement.
         */
        foreach (['themes/stylique/views/front_end/layouts/app.blade.php',
                  'themes/techzonix/views/front_end/layouts/app.blade.php',
                  'resources/views/front_end/layouts/app.blade.php'] as $layout) {
            $this->assertStringNotContainsString(
                'fonts.googleapis.com',
                $this->sourceWithoutComments($layout),
                "{$layout} fetches a Google font again. No rule in this theme names the family it "
                . 'fetches, so the request delivers nothing and costs a third-party round trip.'
            );
        }
    }

    #[Test]
    public function test_greentic_keeps_the_one_google_link_that_is_load_bearing(): void
    {
        /*
         * THE OTHER DIRECTION, AND IT IS NOT SYMMETRY FOR ITS OWN SAKE. greentic really does render
         * in Poppins -- measured, 2,344 Latin glyphs on its home page -- and it is the only theme
         * whose stylesheet names that family. Removing its link to tidy up a request would drop its
         * only delivered face and change a theme's identity on a performance argument nobody made.
         * Without this case, deleting all four links would pass the test above.
         */
        $code = $this->sourceWithoutComments('themes/greentic/views/front_end/layouts/app.blade.php');
        $this->assertStringContainsString('fonts.googleapis.com', $code);
        $this->assertStringContainsString('Poppins', $code);
    }

    #[Test]
    public function test_the_rich_text_editors_carry_the_face_and_not_only_its_name(): void
    {
        /*
         * TinyMCE renders into an IFRAME, which inherits no stylesheet from the host page, so the
         * eight faces `store-syria-ds.css` already puts on every storefront page are NOT available
         * inside it. This is the one storefront surface where naming the family would have been
         * exactly the no-op the whole change exists to remove -- and the Arabic in it is the
         * shopper's own words.
         */
        foreach (self::EDITOR_VIEWS as $view) {
            $code = $this->sourceWithoutComments($view);
            $this->assertStringContainsString('content_style', $code);
            /*
             * BOTH HALVES, SEPARATELY, AND THE MUTATION BATTERY IS WHY. The first draft asserted
             * only that the file CONTAINS the family somewhere, and two mutations survived it:
             * the family appears in the `@font-face` descriptor AND in the body rule, so removing
             * it from the body rule left the string in the file and the case green with the
             * editor's Arabic falling back exactly as before. A substring assertion over a file
             * cannot tell two roles apart; each role is now asserted where it has to be.
             *
             * AND THE FIRST REPAIR OF THAT HOLE WAS ITSELF BROKEN, IN THE DIRECTION THAT READS AS
             * A PERFECT CATCHER. The body-rule pattern was written `{body \{ font-family:[^}]*…}`
             * -- a `{…}`-delimited pattern whose character class holds a BARE `}`. PHP's bracket
             * delimiters count `{`/`}` nesting and know nothing of character classes, so that `}`
             * ENDED the pattern: `preg_match()` raised *Unknown modifier ']'* and returned
             * **false**, which `assertMatchesRegularExpression` reads as "no match". The assertion
             * was therefore RED ON CORRECT SOURCE -- and every mutation of this view read as
             * CAUGHT, because a permanently-failing test is red when mutated too. The subject here
             * is CSS, which is made of braces, so a brace delimiter is the wrong choice: all three
             * patterns use `~`. The control that would have caught it is a CLEAN-SOURCE baseline,
             * which the shared `mutate.py` runner does not take; this change's own battery now
             * takes one first and says so.
             */
            /*
             * EVERY `@font-face` THIS EDITOR DECLARES MUST NAME THE FAMILY -- a count, not a
             * presence check, and the difference is one the mutation battery measured. Asserting
             * that SOME `@font-face` names the family passed while the 400-weight one was renamed
             * to a family nothing hosts, because the 700-weight one still named it: the shopper's
             * Arabic BODY text would have fallen back while headings rendered correctly, which is
             * the partial failure a presence check cannot see. The editor declares faces for this
             * family and nothing else, so the safe set is "all of them", and a face added for
             * some other family is a change somebody makes on purpose.
             */
            $declared = preg_match_all('~@font-face\{font-family:"~', $code);
            $ours = preg_match_all(
                '~@font-face\{font-family:"' . preg_quote(self::FAMILY, '~') . '"~', $code);

            $this->assertGreaterThan(0, $ours,
                "{$view} declares no face for " . self::FAMILY . ' inside the editor iframe, where '
                . 'the page\'s own @font-face rules do not reach. The family would resolve to '
                . 'nothing and the Arabic would fall back exactly as before.');

            $this->assertSame($declared, $ours, sprintf(
                '%s declares %d @font-face rule(s) in its editor and only %d name%s %s, so at '
                . 'least one weight resolves to a family nothing hosts and that weight\'s Arabic '
                . 'falls back while the others render.',
                $view, $declared, $ours, $ours === 1 ? 's' : '', self::FAMILY
            ));

            foreach (['400', '700'] as $weight) {
                $this->assertStringContainsString(
                    "font-weight:{$weight};", $code,
                    "{$view} declares no {$weight} weight for " . self::FAMILY . ', so the editor '
                    . 'synthesises it from another weight or falls back for that one.'
                );
                $this->assertStringContainsString(
                    "ibm-plex-sans-arabic-arabic-{$weight}.woff2", $code,
                    "{$view} names a {$weight} weight that points at no self-hosted subset."
                );
            }
            $this->assertMatchesRegularExpression(
                '~body \{ font-family:[^}]*' . preg_quote(self::FAMILY, '~') . '~',
                $code,
                "{$view} declares the face but its editor BODY rule does not name "
                . self::FAMILY . ', so the face is downloaded and used by nothing.'
            );
            $this->assertMatchesRegularExpression(
                '~fonts/store-syria/ibm-plex-sans-arabic-arabic-\d{3}\.woff2~',
                $code,
                "{$view} declares a face that does not point at a self-hosted Arabic subset."
            );
        }
    }

    #[Test]
    public function test_the_census_finds_no_font_declaration_site_outside_this_map(): void
    {
        /*
         * THE SAFE SET. The map above is three files; this re-runs the census that produced it, so
         * a theme that grows a second font declaration -- or a fourth theme -- cannot ship with the
         * Arabic hole the first three had. Enumerating what IS covered and failing on anything else
         * is the discipline CLAUDE.md requires, because a list of known-bad spellings is always
         * short by the one nobody thought of.
         */
        $found = [];
        $empty = 0;
        foreach ($this->storefrontStyleSources() as $relative) {
            /*
             * A FILE WITH NO CODE IN IT IS NOT A CENSUS FAILURE, and the shared stripper refuses
             * an empty result on purpose -- it cannot tell "this file is all comment" from "my
             * regex ate the file", and the second makes every absence assertion a free pass.
             *
             * Eight storefront sources really do carry no code: three hook points are zero bytes
             * and five section views are entirely a `{{-- --}}` comment saying where their content
             * moved. None can declare a font, so each is skipped -- and the COUNT is asserted, so
             * this exemption cannot quietly grow into a hole a real declaration hides in.
             *
             * `hasCode()` is an emptiness PROBE and not a second reading path: every assertion in
             * this file still reads through the shared trait.
             */
            if (! $this->hasCode($relative)) {
                $empty++;
                continue;
            }
            $code = $this->sourceWithoutComments($relative);
            if (preg_match('{font-family\s*:|fontFamily\s*:|\bsans\s*:\s*\[}', $code) === 1) {
                $found[] = $relative;
            }
        }

        $this->assertSame(
            8,
            $empty,
            'The number of storefront sources carrying no code changed. Each one is skipped by the '
            . 'census above, so a file that becomes all-comment stops being checked for a font '
            . 'declaration and could hide one.'
        );

        $expected = array_merge(array_keys(self::DECLARATION_SITES), self::EDITOR_VIEWS);
        sort($expected);
        sort($found);

        $this->assertSame(
            $expected,
            $found,
            "The set of storefront font-declaration sites has changed. Every site in it must name "
            . self::FAMILY . ' after the theme\'s own family, or Arabic falls back there. New '
            . 'sites found: ' . implode(', ', array_diff($found, $expected))
            . ' / sites gone: ' . implode(', ', array_diff($expected, $found))
        );
    }

    /**
     * Does this source have anything but comments in it? An emptiness probe only -- see the note
     * at its one call site. Blade comments first, because `{{-- --}}` may legally contain `/* *\/`.
     */
    private function hasCode(string $relative): bool
    {
        $raw = (string) file_get_contents($this->root() . '/' . $relative);
        $raw = (string) preg_replace('{\{\{--.*?--\}\}}s', '', $raw);
        $raw = (string) preg_replace('{/\*.*?\*/}s', '', $raw);

        return trim($raw) !== '';
    }

    /**
     * First-party storefront sources that can carry a font declaration. The vendored
     * `all.min.css` and `swiper-bundle.min.css` are excluded by name: they are third-party
     * bundles whose `@font-face` blocks are icon and vendor fonts, not the body face, and they
     * are not ours to edit.
     */
    private function storefrontStyleSources(): array
    {
        $out = [];
        foreach (['themes', 'resources/views/front_end'] as $dir) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->root() . '/' . $dir,
                    \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $file) {
                $path = $file->getPathname();
                if (! preg_match('{\.(css|js|blade\.php)$}', $path)) {
                    continue;
                }
                /*
                 * THE VENDORED BUNDLES ARE EXCLUDED BY NAME AND NOT BY A `$` ANCHOR, because the
                 * first spelling of this list anchored on the end of the path and so matched
                 * `swiper-bundle.min.js` while missing `swiper-bundle.min.css` -- the census then
                 * reported six "new declaration sites" that are all third-party. Each of these is
                 * a bundle we do not edit: `all.min.css` and `swiper-bundle.*` carry icon and
                 * vendor `@font-face` blocks, and `tailwind.js` is the runtime JIT CDN, whose own
                 * default theme names a font stack that no storefront rule reaches.
                 */
                if (preg_match('{(all\.min\.css|swiper-bundle|tailwind\.js|\.min\.js)}', $path)) {
                    continue;
                }
                $out[] = ltrim(str_replace($this->root(), '', $path), '/');
            }
        }

        return $out;
    }
}
