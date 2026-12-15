<?php

namespace Tests\Unit\Ui;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\StripsSourceComments;

/**
 * MKT-010 (b)(c)(d) — THE PRODUCT CARD'S CONVERSION RAIL, MIRRORED AND TRANSLATED, RATCHETED.
 * =================================================================================================
 *
 * `MKT-010` is "in-store conversion tools, linked to the themes". Its matrix cell named three
 * clauses as buildable with no owner decision, and measuring them on 2026-12-13 found the cell
 * stale on one, half-true on the second and right on the third. This test pins all three, because
 * each of them is the kind of fact that reads as settled and silently comes undone.
 *
 * (b) THE CELL IS STALE AND THIS TEST INVERTS IT. The cell read: *"NOT IMPLEMENTED — the
 * brand-colour token two of the three themes need is never declared, so modules that tint with it
 * fall back to a generic blue on those themes. Two declarations, each the RGB triplet of a colour
 * the theme already declares (`#39843c`, `#9952e0`). Small, no decision."* Measured: ALL THREE
 * themes declare `--primary-color-rgb`, and the two triplets the cell asked for are the two that
 * are there — greentic `57, 132, 60` is `#39843c` and techzonix `153, 82, 224` is `#9952e0`.
 * So the work was done and the cell was not updated. It is asserted here rather than merely
 * corrected in prose, because the consumers are VENDORED views
 * (`FrequentlyProduct`, `RecentlyViewedProducts`) that write
 * `rgba(var(--primary-color-rgb, 59, 130, 246), …)` — a FALLBACK TRIPLET, which is a generic blue.
 * A theme that loses its declaration therefore keeps rendering, in the wrong brand colour, with no
 * error anywhere: precisely a defect no status code and no census over `app/` can see.
 *
 * (c) THE THREE THEMES WERE FIXED AND THE FALLBACK COPY WAS NOT. `CLAUDE.md` records that a
 * storefront view exists in FOUR copies — one per theme plus the `resources/views` fallback — and
 * that the theme's own wins through `Theme::set()` → `prependLocation()`. `GAP-220` moved the rail
 * to the logical inset `end-4` in greentic, techzonix and stylique, each with a Chromium
 * measurement in its own comment, and left `resources/views/components/product-card.blade.php`
 * on the physical `right-4`. A fourth copy nobody renders is still a copy somebody will render:
 * the fallback is what a store resolves when no theme view matches, and the whole reason this
 * clause was worth fixing in three places is that one theme mirroring alone is a different layout
 * rather than a fix. The same census found greentic's LABEL badge on `left-4`, which mirrors
 * nothing either and sits on the same card as the rail — fixed in the same change, because a
 * ratchet that forbids one physical inset on a card while permitting the other is incoherent.
 *
 * (d) NO ARABIC COVERAGE RATCHET REACHED ANY OF THESE SURFACES. `ArabicUiCoverageTest::SURFACES`
 * is a list of `resources/views/<merchant screen>` globs; no entry matches
 * `resources/views/front_end/hooks/`, the card copies, or any theme's own `views` tree. So a
 * conversion string
 * added in English only would not fail CI on any of them. The glob is added HERE rather than in
 * that test because that census is the MERCHANT panel's and this is the storefront's; widening it
 * would change what a merchant-surface figure means. It closes a LATENT gap and turns nothing red:
 * measured 2026-12-13 across 34 files, **FIVE** distinct keys, **0** absent from `ar.json`
 * (`Add to Cart`, `Add to cart`, `Add to Wishlist`, `Remove from Wishlist`, `In Variant`).
 * That is the stated outcome, not a hope — a glob covers retroactively, so the only honest way
 * to add one is to measure its backlog first and say what it was.
 *
 * AND THE FIRST MEASUREMENT OF THAT BACKLOG SAID NINETEEN, which is the trap arriving a third
 * time in this one file. The probe that produced it stripped `{{-- --}}` and nothing else, so it
 * counted fourteen keys that live inside commented-out markup — a commented-out star rating, a
 * commented-out price block — and reported them as strings the product renders. The control case
 * below is keyed on FIVE for that reason, and the number is the stripped one. A census of this
 * kind is wrong in the direction that feels safe: it over-reports coverage, so the ratchet looks
 * stronger than it is and the day it weakens the figure still looks plausible.
 *
 * THE SENTENCE ABOVE DELIBERATELY DOES NOT SPELL THE THEME GLOB OUT. Written in full it ends
 * with the two characters that close a PHP docblock, so this file stopped parsing on the line
 * after it — `unexpected identifier "ar"`, reported against prose about `ar.json` and naming
 * no comment at all. That is `CLAUDE.md`'s census-reads-comments trap in its compiler form,
 * met while writing the test whose own docblock warns about it two paragraphs down.
 *
 * WHY A SOURCE TEST AND NOT A RENDERED ONE. The storefront loads Tailwind's RUNTIME JIT
 * (`themes/<theme>/assets/js/tailwind.js`), so whether `end-4` produces a rule at all is a property
 * of that bundled copy and was measured in Chromium by `GAP-220` — it is not re-measured here and
 * this test does not claim to. What it asserts is the half a source test can own: that no copy of
 * the card has gone back to a physical inset, and that every string on the rail has Arabic.
 * Comments are stripped with the shared trait, because three of the four files EXPLAIN the fix in
 * prose that quotes `right: 16px` and `right-4`, which is `CLAUDE.md`'s census-reads-comments trap
 * waiting in the one place it is most likely to fire.
 */
final class ConversionRailLogicalInsetTest extends TestCase
{
    use StripsSourceComments;

    /**
     * Every copy of the product card, in the order `CLAUDE.md` names them: the three themes, then
     * the `resources/views` fallback. Named explicitly rather than globbed, so a FIFTH copy does
     * not join the product silently — `test_every_card_copy_this_test_names_exists()` is the half
     * that keeps the list honest in the other direction.
     *
     * @var list<string>
     */
    private const CARD_COPIES = [
        'themes/greentic/views/components/product-card.blade.php',
        'themes/techzonix/views/components/product-card.blade.php',
        'themes/stylique/views/components/product-card.blade.php',
        'resources/views/components/product-card.blade.php',
    ];

    /**
     * The storefront surfaces the conversion rail is assembled from. `front_end/hooks/` is where
     * `Product::actionLinks()` renders, the card copies are where it is placed.
     *
     * @var list<string>
     */
    private const RAIL_SURFACES = [
        'resources/views/front_end/hooks/*.blade.php',
        'resources/views/components/product-card.blade.php',
        'themes/*/views/components/product-card.blade.php',
    ];

    /** The theme stylesheets that must declare the brand triplet, and the triplet each must carry. */
    private const BRAND_TRIPLETS = [
        'themes/greentic/assets/css/main-style.css' => '57, 132, 60',
        'themes/techzonix/assets/css/main-style.css' => '153, 82, 224',
        'themes/stylique/assets/css/main-style.css' => '248, 121, 108',
    ];

    private static function root(): string
    {
        return dirname(__DIR__, 3);
    }

    #[Test]
    public function test_every_card_copy_this_test_names_exists(): void
    {
        foreach (self::CARD_COPIES as $relative) {
            $this->assertFileExists(
                self::root() . '/' . $relative,
                "The card copy {$relative} is named by this test and is not on disk; the list is stale."
            );
        }

        $onDisk = glob(self::root() . '/themes/*/views/components/product-card.blade.php') ?: [];

        $this->assertCount(
            3,
            $onDisk,
            'A theme has gained or lost a product card. Add it to CARD_COPIES: a copy this test does '
            . 'not name is a copy whose inset nothing checks.'
        );
    }

    /**
     * MKT-010(c). A physical inset does not mirror, so in Arabic the rail stays on the left-hand
     * side of a card whose content has swapped — which is where the chat and WhatsApp rails live.
     */
    #[Test]
    public function test_no_card_copy_positions_anything_with_a_physical_inset(): void
    {
        $offenders = [];

        foreach (self::CARD_COPIES as $relative) {
            $code = $this->sourceWithoutComments($relative);

            foreach (explode("\n", $code) as $number => $line) {
                if (preg_match('/(?<![\w-])(left|right)-(\d+|auto|full|\[[^\]]+\])(?![\w-])/', $line, $m) === 1) {
                    $offenders[] = $relative . ':' . ($number + 1) . ' uses ' . $m[0];
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            "A physical Tailwind inset is back on a product card. Use the logical form — `start-*` "
            . "and `end-*`, which this theme's bundled runtime JIT maps to `inset-inline-*` — so the "
            . "rail swaps sides with `dir`:\n  " . implode("\n  ", $offenders)
        );
    }

    /** MKT-010(c), the other direction: the logical inset is actually PRESENT on every copy. */
    #[Test]
    public function test_every_card_copy_positions_its_rail_with_a_logical_inset(): void
    {
        foreach (self::CARD_COPIES as $relative) {
            $code = $this->sourceWithoutComments($relative);

            $this->assertMatchesRegularExpression(
                '/(?<![\w-])end-\d/',
                $code,
                "{$relative} declares no `end-*` inset. The absence check alone would pass for a card "
                . 'that had lost its positioned rail altogether, which is not the same fact.'
            );
        }
    }

    /**
     * MKT-010(b), the inversion. The vendored consumers pass a generic-blue fallback triplet, so a
     * theme that loses this declaration renders in the wrong brand colour and nothing fails.
     */
    #[Test]
    public function test_every_theme_declares_the_brand_colour_triplet_the_vendored_modules_tint_with(): void
    {
        foreach (self::BRAND_TRIPLETS as $relative => $triplet) {
            $css = preg_replace('#/\*.*?\*/#s', '', (string) file_get_contents(self::root() . '/' . $relative));

            $this->assertMatchesRegularExpression(
                '/--primary-color-rgb:\s*' . preg_quote($triplet, '/') . '\s*;/',
                (string) $css,
                "{$relative} must declare `--primary-color-rgb: {$triplet};`. Without it "
                . '`rgba(var(--primary-color-rgb, 59, 130, 246), …)` in the vendored module views '
                . 'paints a generic blue on this theme, silently.'
            );
        }
    }

    /** MKT-010(d). Every user-visible string on the rail's surfaces has an Arabic entry. */
    #[Test]
    public function test_every_string_on_the_conversion_rail_surfaces_has_an_arabic_entry(): void
    {
        $arabic = $this->arabic();
        $missing = [];

        foreach ($this->railKeys() as $key => $file) {
            if (! array_key_exists($key, $arabic)) {
                $missing[] = "[{$key}] in {$file}";
            }
        }

        $this->assertSame(
            [],
            $missing,
            "A storefront conversion string has no Arabic entry. A missing key renders the ENGLISH "
            . "string with HTTP 200 and no log line, so only this list says so:\n  "
            . implode("\n  ", $missing)
        );
    }

    /**
     * The control `ArabicUiCoverageTest` carries, for the same reason: a glob that matches nothing,
     * or an extractor that eats too much, makes the case above pass by finding no strings at all.
     */
    #[Test]
    public function test_the_rail_surfaces_are_scanned_and_yield_strings(): void
    {
        foreach (self::RAIL_SURFACES as $pattern) {
            $this->assertNotEmpty(
                glob(self::root() . '/' . $pattern) ?: [],
                "The glob {$pattern} matches no file, so it scans nothing."
            );
        }

        $this->assertGreaterThanOrEqual(
            5,
            count($this->railKeys()),
            'The rail surfaces yielded fewer translation keys than the five measured on 2026-12-13. '
            . 'Either strings were removed, or the extractor stopped seeing them — and in the second '
            . 'case the coverage case above is passing because it looks at nothing.'
        );
    }

    /** @return array<string,string> key => the first file it was seen in */
    private function railKeys(): array
    {
        $keys = [];

        foreach (self::RAIL_SURFACES as $pattern) {
            foreach (glob(self::root() . '/' . $pattern) ?: [] as $file) {
                $relative = str_replace(self::root() . '/', '', $file);

                /*
                 * FOUR OF THE THIRTY HOOK FILES HAVE NO CODE AT ALL, in two shapes, and the shared
                 * stripper refuses both — correctly, and for a reason worth keeping. `cart_sidebar`,
                 * `header_button` and `header_nav_link` are ZERO BYTES; `product_rating` is a single
                 * `{{-- … --}}` block holding a commented-out star rating and nothing else. The trait
                 * asserts it has not emptied a file, on the sound ground that a stripper which eats
                 * everything turns an absence assertion into a free pass, and it cannot tell that
                 * apart from a file that had no code to begin with.
                 *
                 * SO THE SKIP IS KEYED ON `__(` IN THE RAW BYTES, not on emptiness, and that is the
                 * narrower and the more honest predicate: a file with no `__(` anywhere has no
                 * translation key to find whatever stripping does to it, and a key that exists ONLY
                 * inside a comment is exactly the thing this census must not credit. Writing a second
                 * stripper here to answer the same question would be the duplicated-brace-walk hazard
                 * `CLAUDE.md` records, where the copy passed while scanning less.
                 */
                if (! str_contains((string) file_get_contents($file), '__(')) {
                    continue;
                }

                $code = $this->sourceWithoutComments($relative);

                foreach (["/__\(\s*'((?:[^'\\\\]|\\\\.)*)'/", "/__\(\s*\"((?:[^\"\\\\]|\\\\.)*)\"/"] as $expression) {
                    if (preg_match_all($expression, $code, $matches) === false) {
                        continue;
                    }

                    foreach ($matches[1] as $key) {
                        $key = str_replace("\\'", "'", $key);

                        if (trim($key) === '' || str_starts_with($key, ':')) {
                            continue;
                        }

                        $keys[$key] ??= $relative;
                    }
                }
            }
        }

        return $keys;
    }

    /** @return array<string,string> */
    private function arabic(): array
    {
        $path = self::root() . '/resources/lang/ar.json';
        $this->assertFileExists($path);

        $decoded = json_decode((string) file_get_contents($path), true);
        $this->assertIsArray($decoded, 'ar.json did not parse as a JSON object.');

        return $decoded;
    }
}
