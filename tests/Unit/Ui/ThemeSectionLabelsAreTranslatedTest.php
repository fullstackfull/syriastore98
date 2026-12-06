<?php

namespace Tests\Unit\Ui;

use App\Support\Theme\StorefrontSectionOrder;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P03-B-06` — EVERY SECTION A MERCHANT CAN REORDER HAS AN ARABIC NAME.
 * =================================================================================================
 *
 * WHAT WAS WRONG. `order.blade.php` built its row label mechanically —
 * `ucfirst(str_replace('_', ' ', $sectionKey))` — and then interpolated it into translated frames:
 * `__('Move :section up', ['section' => $sectionLabel])`. The SENTENCE was bilingual and the NOUN
 * inside it never was, so an Arabic merchant read one Latin word in the middle of an RTL phrase,
 * in the row text, in both buttons' titles, in both buttons' accessible names and in the live
 * region the script writes after every move.
 *
 * WHY IT SHIPS WITH THIS SLICE RATHER THAN AFTER IT. The screen used to offer five tokens a
 * merchant mostly recognised and four that did nothing. `P03-B-06` makes it the theme's nine real
 * sections on three themes — `bestseller_product`, `featured_product`, `collections`, `offer`,
 * `logo`, `collection`, `blog`, `service` are all newly visible — and greentic had no reorder
 * screen at all before this change. Shipping a screen into existence with nine English words on
 * it is not shipping the feature.
 *
 * -------------------------------------------------------------------------------------------------
 * THREE WAYS THIS FILE COULD PASS WITHOUT PROVING ANYTHING
 * -------------------------------------------------------------------------------------------------
 *
 *   1. AN EMPTY POPULATION. The set of tokens under test is derived from
 *      `StorefrontSectionOrder::SECTIONS` itself, so a catalogue that lost a theme would shrink the
 *      population silently. {@see self::test_the_population_is_every_section_of_every_theme} pins
 *      the count and the theme list.
 *   2. A KEY THAT EXISTS IN `ar.json` HOLDING THE ENGLISH SOURCE STRING. `__()` falls back to the
 *      key, so a present-but-untranslated entry and an absent one render identically. The Arabic
 *      case compares the resolved string against the English one and requires them to DIFFER, and
 *      additionally requires Arabic script — a value of `"x"` would otherwise pass.
 *   3. MEASURING `labelFor()` AND NOT THE SCREEN. A translated helper nothing calls is no better
 *      than none. The Blade tie is asserted here as a source statement, and the rendered DOM is
 *      driven by `ThemeSectionOrderScreenOffersRealSectionsTest`'s Arabic case; between them the
 *      helper, the call site and the page are covered.
 *
 * THE FALLBACK IS ASSERTED TOO, in both directions: a saved row can legitimately hold a token no
 * theme declares any more — the four phantom tokens `pages.json` used to offer are exactly that —
 * and such a row must still render a name rather than a blank.
 */
class ThemeSectionLabelsAreTranslatedTest extends TestCase
{
    /**
     * Every section token the three themes render, with the English name a merchant reads.
     *
     * Sorted by token because {@see self::tokens()} is, so the key order is itself an assertion
     * that the population has not changed. Written out rather than read from
     * `StorefrontSectionOrder::LABELS`: an expectation computed from the code under test would
     * pass for any map, correct or not.
     */
    private const EXPECTED_EN = [
        'article' => 'Articles',
        'bestseller' => 'Best sellers',
        'bestseller_product' => 'Best sellers',
        'blog' => 'Blog',
        'category' => 'Categories',
        'collection' => 'Collection',
        // [p-f-storefront integration 2026-12-06] the two placed-collection slots all three themes
        // render, inherited from the integration branch's collection-placement feature (p-f did not
        // carry them). They sort here because '_' (0x5f) precedes 's' (0x73), so collection <
        // collection_featured < collection_secondary < collections.
        'collection_featured' => 'Featured collection',
        'collection_secondary' => 'Secondary collection',
        'collections' => 'Collections',
        'featured_product' => 'Featured products',
        'logo' => 'Brand logos',
        'logos' => 'Brand logos',
        'more_offer' => 'More offers',
        'offer' => 'Offer banner',
        'product' => 'Products',
        'product_list' => 'Add-on product sections',
        'service' => 'Service highlights',
        'slider' => 'Slider',
        'subscribe' => 'Newsletter',
        'testimonial' => 'Customer reviews',
        'top_category' => 'Top categories',
    ];

    /** Every block of every theme's home page, deduplicated. The population under test. */
    private function tokens(): array
    {
        $tokens = [];

        foreach (array_keys(StorefrontSectionOrder::SECTIONS) as $theme) {
            foreach (StorefrontSectionOrder::blocksFor($theme, 'home') as $block) {
                $tokens[$block] = true;
            }
        }

        $out = array_keys($tokens);
        sort($out);

        return $out;
    }

    /* ============================================================== the premise, asserted first */

    /**
     * REASON 1. Without this the population is whatever the catalogue happens to hold, and a
     * catalogue that lost a theme would make every case below true of a smaller set.
     */
    #[Test]
    public function test_the_population_is_every_section_of_every_theme(): void
    {
        $this->assertSame(
            ['stylique', 'techzonix', 'greentic'],
            array_keys(StorefrontSectionOrder::SECTIONS),
            'The catalogue no longer covers the three shipped themes, so the label population '
            . 'below is incomplete and every assertion in this file is about a subset.'
        );

        $this->assertSame(array_keys(self::EXPECTED_EN), $this->tokens(),
            'The set of section tokens the three themes render has changed. A new token needs an '
            . 'entry in StorefrontSectionOrder::LABELS and a line in both language files, or a '
            . 'merchant sees its raw spelling.');
    }

    /* ================================================================================== English */

    /**
     * THE ENGLISH NAMES ARE WRITTEN, NOT DERIVED — and this is the case that says what they are.
     *
     * A MECHANICAL LABEL IS WRONG IN ENGLISH BEFORE IT IS WRONG IN ARABIC, which is the half that
     * is easy to miss: `product` names the product GRID, `logo` and `logos` both name the
     * brand-logo strip, `bestseller` and `bestseller_product` are one section under two themes'
     * spellings, and `offer` is a banner. "Product", "Logo" and "Bestseller product" are not what
     * a merchant is looking at.
     *
     * A FIRST DRAFT OF THIS CASE ASSERTED THE WRONG PROPERTY and the run said so: it required every
     * label to DIFFER from `ucfirst(str_replace('_', ' ', $token))`, and went red on `blog`,
     * `collection`, `collections` and `slider` — four tokens whose correct English name simply IS
     * the mechanical form. "Not derived" is not a property of the output; it is a property of where
     * the output comes from. So the names are written out here instead, which also pins the four
     * that a derivation would get right by accident.
     */
    #[Test]
    public function test_every_section_has_the_written_english_name(): void
    {
        app()->setLocale('en');

        $actual = [];

        foreach ($this->tokens() as $token) {
            $actual[$token] = StorefrontSectionOrder::labelFor($token);
        }

        $this->assertSame(self::EXPECTED_EN, $actual,
            'The English name of at least one page section has changed. These strings are the '
            . 'translation keys as well as the labels, so a change here needs the matching line in '
            . 'both language files or the Arabic screen falls back to English.');
    }

    /* =================================================================================== Arabic */

    /**
     * REASON 2. `__()` returns the KEY when a translation is missing, so "present in ar.json" and
     * "translated" are different facts and only the second one matters. Two checks: the Arabic
     * string must differ from the English one, and it must actually contain Arabic script.
     */
    #[Test]
    public function test_every_section_has_an_arabic_name(): void
    {
        app()->setLocale('en');

        $english = [];

        foreach ($this->tokens() as $token) {
            $english[$token] = StorefrontSectionOrder::labelFor($token);
        }

        app()->setLocale('ar');

        $problems = [];

        foreach ($this->tokens() as $token) {
            $label = StorefrontSectionOrder::labelFor($token);

            if ($label === $english[$token]) {
                $problems[] = "{$token}: Arabic renders as the English \"{$label}\"";

                continue;
            }

            if (preg_match('/\p{Arabic}/u', $label) !== 1) {
                $problems[] = "{$token}: \"{$label}\" contains no Arabic script";
            }
        }

        $this->assertSame([], $problems,
            "These sections have no Arabic name, so an Arabic merchant reads a Latin word inside "
            . "an RTL phrase:\n  " . implode("\n  ", $problems));

        app()->setLocale('en');
    }

    /* ================================================================================ fallbacks */

    /**
     * A LEGACY PHANTOM TOKEN STILL GETS A ROW NAME.
     *
     * `top_category` on stylique, `logos` on techzonix and the rest were offered by `pages.json`
     * for as long as the screen existed, so a store that reordered before this change has one in
     * its saved row, and `ThemeCustomizeController::changeOrder()` redisplays a saved row verbatim.
     * A blank row would be worse than an untranslated one. Both phantoms named here happen to have
     * real entries because another theme renders them, so the case uses a token no theme has.
     */
    #[Test]
    public function test_an_unknown_token_still_renders_a_name(): void
    {
        $this->assertSame('Some future section',
            StorefrontSectionOrder::labelFor('some_future_section'),
            'A token with no entry renders no name, so a saved row holding it would show a blank '
            . 'row that cannot be identified or moved deliberately.');

        $this->assertSame('', StorefrontSectionOrder::labelFor('  '),
            'An empty token should produce an empty label rather than a stray character; the '
            . 'view filters empty tokens out before it gets here, and this is the second guard.');
    }

    /* ============================================================== REASON 3: the screen uses it */

    /**
     * THE CALL SITE, ASSERTED. A translated helper nothing calls is no better than none, and the
     * mechanical expression this replaced is one `str_replace` away from coming back.
     */
    #[Test]
    public function test_the_order_screen_reads_the_label_map(): void
    {
        $view = file_get_contents(base_path('resources/views/theme_customize/order.blade.php'));

        /* The file discusses the old expression in prose, so the census must not read comments. */
        $code = preg_replace('/\{\{--.*?--\}\}/s', '', (string) $view);

        $this->assertStringContainsString(
            'StorefrontSectionOrder::labelFor($sectionKey)',
            (string) $code,
            'The reorder screen no longer asks StorefrontSectionOrder for its row labels.'
        );

        $this->assertStringNotContainsString(
            "ucfirst(str_replace('_', ' ', \$sectionKey))",
            (string) $code,
            'The reorder screen derives its row label from the token again, so the noun inside '
            . 'every translated frame on the page is English.'
        );
    }
}
