<?php

namespace Tests\Unit\Ui;

use DOMDocument;
use DOMXPath;
use Tests\TestCase;

/**
 * `PRD-005` — THE TWO SCREENS COMPLEMENTARY PRODUCTS ADDS, AS MARKUP AND AS STRINGS.
 * =================================================================================================
 *
 * WHAT EACH ASSERTION IS HERE FOR. None of this is covered by the behavioural suites, and each one
 * is a failure mode `CLAUDE.md` records as having actually shipped:
 *
 *  1. **A SCREEN WITH NO LINK IS NOT A FEATURE.** `PRD-003`'s customisation screen reached the
 *     product with four working routes, a passing handler suite and NO ENTRY POINT ANYWHERE — a
 *     merchant could not get to it. So the row action in `product/action.blade.php` is pinned
 *     here, with its accessible name, because the handler tests cannot see it.
 *
 *  2. **EVERY NEW STRING NEEDS AN `en` AND AN `ar` ENTRY.** `__()` falls back to its KEY, so an
 *     undeclared string makes the English screen right by accident and answers the Arabic one in
 *     English — invisible to any test that only checks "a message came back". The keys are
 *     extracted from the source rather than listed, so a string added later is covered the day it
 *     is added, and the Arabic value must differ from the key so an echoed placeholder fails.
 *
 *  3. **A FORM CANNOT BE NESTED INSIDE A FORM.** The merchant screen has two actions on one
 *     screen: save the order, and remove a row. The HTML parser closes the outer form at the inner
 *     `<form>`, so a nested remove form would silently drop every control after it out of the
 *     reorder submission. The remove forms therefore sit OUTSIDE and are reached by `form="…"`,
 *     and this is asserted on the PARSED DOM, which is the only thing that can tell nesting from
 *     the source's indentation.
 *
 *  4. **A GET THAT WRITES IS FLIPPED BY AN `<img src>`.** The removal is `DELETE`.
 *
 *  5. **COMMENTS ARE STRIPPED FROM EVERY SOURCE CENSUS.** `CLAUDE.md` records eight occasions on
 *     which a census was satisfied — or broken — by prose about the thing it measures, four of
 *     them in one day, and this file would be a ninth: the docblock above contains `__()` and the
 *     view's own comments name `form="…"` and `<form>` while explaining why they are placed as
 *     they are.
 *
 *  6. **A STOREFRONT UTILITY OUTSIDE `storefront-appearance.css`'s FIXED SET STAYS LIGHT ON A DARK
 *     PAGE.** The storefront runs the runtime Tailwind JIT CDN, so a utility beats the theme
 *     stylesheet on source order and only the utilities that layer re-points follow the
 *     appearance. That is how 18 contrast failures survived a stylesheet that had already been
 *     fixed. Every colour utility the new section uses is checked against the layer.
 */
final class ComplementaryProductsSurfaceTest extends TestCase
{
    private const MERCHANT_VIEW = 'resources/views/product_complement/index.blade.php';

    private const STOREFRONT_VIEW = 'resources/views/front_end/pages/complementary-products.blade.php';

    private const ACTION_VIEW = 'resources/views/product/action.blade.php';

    private const CONTROLLER = 'app/Http/Controllers/ProductComplementController.php';

    private const APPEARANCE = 'public/css/storefront-appearance.css';

    private function source(string $relative): string
    {
        $path = base_path($relative);

        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    /** Blade source with `{{-- --}}` comments removed — see point 5 in the class docblock. */
    private function bladeWithoutComments(string $relative): string
    {
        return (string) preg_replace('/\{\{--.*?--\}\}/s', '', $this->source($relative));
    }

    /** PHP source with every comment token removed. */
    private function phpWithoutComments(string $relative): string
    {
        $out = '';

        foreach (token_get_all($this->source($relative)) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    }

    /** @return list<string> every `__('…')` key in the given sources, comments stripped */
    private function translationKeys(array $relatives): array
    {
        $keys = [];

        foreach ($relatives as $relative) {
            $source = str_ends_with($relative, '.blade.php')
                ? $this->bladeWithoutComments($relative)
                : $this->phpWithoutComments($relative);

            // Single-quoted keys, with `\'` allowed — the screen has one ("product\'s page").
            preg_match_all("/__\(\s*'((?:[^'\\\\]|\\\\.)*)'/", $source, $matches);

            foreach ($matches[1] as $raw) {
                $keys[] = str_replace(["\\'", '\\\\'], ["'", '\\'], $raw);
            }
        }

        return array_values(array_unique($keys));
    }

    // ---------------------------------------------------------------------------------------------
    // 1. the entry point
    // ---------------------------------------------------------------------------------------------

    public function test_the_product_list_offers_a_way_into_the_screen(): void
    {
        $source = $this->bladeWithoutComments(self::ACTION_VIEW);

        $this->assertStringContainsString(
            "route('product-complement.index'",
            $source,
            'PRD-003 shipped a screen with four working routes and no entry point anywhere; a '
            . 'merchant who cannot reach a screen does not have the feature'
        );

        // The accessible name, because the action is an icon. An icon-only link with no name is
        // an unlabelled control to a screen reader, whatever it looks like.
        $this->assertMatchesRegularExpression(
            '/aria-label="\{\{\s*__\(/',
            (string) preg_replace('/\s+/', ' ', $this->extractAnchor($source)),
            'the row action carries a translated accessible name'
        );
    }

    /** The one anchor in `action.blade.php` that points at this screen. */
    private function extractAnchor(string $source): string
    {
        $offset = strpos($source, "route('product-complement.index'");

        $this->assertNotFalse($offset);

        $start = strrpos(substr($source, 0, $offset), '<a ');

        $this->assertNotFalse($start, 'the route is reached from an anchor');

        $end = strpos($source, '</a>', $start);

        $this->assertNotFalse($end);

        return substr($source, $start, $end - $start);
    }

    // ---------------------------------------------------------------------------------------------
    // 2. both languages
    // ---------------------------------------------------------------------------------------------

    public function test_every_string_this_feature_adds_is_declared_in_both_languages(): void
    {
        $keys = $this->translationKeys([
            self::MERCHANT_VIEW,
            self::STOREFRONT_VIEW,
            self::CONTROLLER,
        ]);

        $this->assertGreaterThan(
            20,
            count($keys),
            'premise: the extractor really found this surface\'s strings. A regex that matched '
            . 'nothing would make every assertion below vacuously true.'
        );

        $english = json_decode($this->source('resources/lang/en.json'), true);
        $arabic = json_decode($this->source('resources/lang/ar.json'), true);

        $this->assertIsArray($english);
        $this->assertIsArray($arabic);

        $missingEnglish = [];
        $missingArabic = [];
        $echoedArabic = [];

        foreach ($keys as $key) {
            if (! array_key_exists($key, $english)) {
                $missingEnglish[] = $key;
            }

            if (! array_key_exists($key, $arabic)) {
                $missingArabic[] = $key;

                continue;
            }

            if ($arabic[$key] === $key) {
                $echoedArabic[] = $key;
            }
        }

        $this->assertSame([], $missingEnglish, "undeclared in en.json:\n  " . implode("\n  ", $missingEnglish));
        $this->assertSame([], $missingArabic, "undeclared in ar.json:\n  " . implode("\n  ", $missingArabic));
        $this->assertSame(
            [],
            $echoedArabic,
            "ar.json echoes the English key, so the Arabic screen answers in English:\n  "
            . implode("\n  ", $echoedArabic)
        );
    }

    /**
     * AND NO KEY IS DECLARED AS ARABIC IN `en.json`.
     *
     * The two files are hand-edited in the same change, and a value pasted into the wrong one
     * would give an English-speaking merchant an Arabic screen with every other test still green.
     */
    public function test_the_english_file_answers_in_english(): void
    {
        $english = json_decode($this->source('resources/lang/en.json'), true);

        foreach ($this->translationKeys([self::MERCHANT_VIEW, self::STOREFRONT_VIEW, self::CONTROLLER]) as $key) {
            $this->assertSame(
                $key,
                $english[$key] ?? null,
                "en.json's value for \"{$key}\" is not the English string"
            );
        }
    }

    // ---------------------------------------------------------------------------------------------
    // 3 and 4. the two forms on one screen
    // ---------------------------------------------------------------------------------------------

    /*
     * POINTS 3 AND 4 ARE IN THE FEATURE SUITE, NOT HERE, AND THE REASON IS WORTH WRITING DOWN.
     *
     * `product_complement/index.blade.php` `@extends('layouts.app')`, and the WorkDo layout reads
     * the platform admin out of `users` through `Cache::remember('admin_details', …)` as part of
     * rendering its chrome. So ANY render of this screen needs a database, and a plain Unit test
     * answered *"no such table: users"* — which is a property of the layout rather than of this
     * screen. The DOM assertions therefore live in
     * {@see \Tests\Feature\Merchant\ComplementaryProductScreenTest}, where the screen is
     * rendered from the handler's own view with real rows, which is the stronger measurement
     * anyway: it exercises the real data path and the real Blade compiler at once.
     */

    // ---------------------------------------------------------------------------------------------
    // 6. the storefront's colour utilities follow the appearance
    // ---------------------------------------------------------------------------------------------

    public function test_every_colour_utility_the_storefront_section_uses_is_re_pointed_for_dark_mode(): void
    {
        $source = $this->bladeWithoutComments(self::STOREFRONT_VIEW);
        $appearance = $this->source(self::APPEARANCE);

        preg_match_all('/\b((?:bg|text|border|divide)-[a-z]+-\d{2,3}|bg-white|text-white)\b/', $source, $matches);

        $used = array_values(array_unique($matches[1]));

        $this->assertNotSame([], $used, 'premise: the section really does carry colour utilities');

        $unhandled = [];

        foreach ($used as $utility) {
            if (! preg_match('/\.' . preg_quote($utility, '/') . '\b/', $appearance)) {
                $unhandled[] = $utility;
            }
        }

        $this->assertSame(
            [],
            $unhandled,
            "these utilities are not re-pointed by storefront-appearance.css, so they stay light "
            . "on a dark page while reading correctly in every light-mode check:\n  "
            . implode("\n  ", $unhandled)
        );
    }
}
