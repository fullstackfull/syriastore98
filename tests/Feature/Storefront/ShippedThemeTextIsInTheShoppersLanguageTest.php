<?php

namespace Tests\Feature\Storefront;

use App\Models\ThemeCustomize;
use App\Support\Theme\ShippedThemeText;
use App\Support\Theme\ThemeFieldCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/** GAP-259 -- see {@see ShippedThemeText}. */
class ShippedThemeTextIsInTheShoppersLanguageTest extends SecurityTestCase
{
    use RefreshDatabase;

    public function test_a_text_the_merchant_never_changed_is_shown_in_arabic_and_their_own_text_as_written(): void
    {
        [, $store] = $this->makeTenant();
        $store->forceFill(['theme_id' => 'stylique', 'default_language' => 'ar'])->save();
        ThemeCustomize::create(['name' => 'register_last_name', 'value' => 'Family name please', 'type' => 'text', 'theme_id' => 'stylique', 'store_id' => $store->id]);
        // The same words, saved by a merchant who pressed Save on the whole form without touching them.
        ThemeCustomize::create(['name' => 'register_first_name', 'value' => 'First Name', 'type' => 'text', 'theme_id' => 'stylique', 'store_id' => $store->id]);

        $page = $this->withSession(['lang' => 'ar'])->get('/' . $store->slug . '/register')->assertOk();

        $page->assertSee('lang="ar"', false);
        $page->assertSee('الاسم الأول');
        $page->assertSee('معلومات شخصية');
        $page->assertDontSee('Personal Information</h2>', false);
        $page->assertSee('Family name please');
        $page->assertSee('روابط سريعة', false);
    }

    public function test_english_is_left_as_it_was_shipped(): void
    {
        app()->setLocale('en');

        foreach (ThemeFieldCatalog::themes() as $theme) {
            $shipped = include base_path("themes/{$theme}/default_data/settings.php");

            $this->assertSame($shipped, ShippedThemeText::forShopper($shipped, $theme), $theme);
        }
    }

    public function test_in_a_repeated_block_only_the_unchanged_parts_are_translated(): void
    {
        app()->setLocale('ar');
        $shipped = include base_path('themes/stylique/default_data/settings.php');
        $menus = json_decode($shipped['footer_menu_repeater'], true);
        $this->assertSame('Quick Links', $menus[0]['title'], 'The premise: the theme ships this title.');
        $menus[1]['title'] = 'Our friends';

        $shown = json_decode(ShippedThemeText::forShopper(['footer_menu_repeater' => json_encode($menus)], 'stylique')['footer_menu_repeater'], true);

        $this->assertSame('روابط سريعة', $shown[0]['title']);
        $this->assertSame('Our friends', $shown[1]['title']);
    }

    public function test_a_setting_that_is_not_a_text_keeps_its_value_and_its_type(): void
    {
        app()->setLocale('ar');

        foreach (ThemeFieldCatalog::themes() as $theme) {
            $shipped = include base_path("themes/{$theme}/default_data/settings.php");
            $shown = ShippedThemeText::forShopper($shipped, $theme);

            $this->assertSame(array_keys($shipped), array_keys($shown));
            foreach ($shipped as $name => $value) {
                $this->assertSame(gettype($value), gettype($shown[$name]), "{$theme}: {$name}");
                if (is_string($value) && preg_match('~^(themes/|https?:|#|on$|off$|[\d.]+$)~', $value)) {
                    $this->assertSame($value, $shown[$name], "{$theme}: {$name}");
                }
            }
        }
    }

    public function test_a_store_without_a_theme_gets_the_answer_of_the_default_theme(): void
    {
        app()->setLocale('ar');

        foreach ([null, '', '../../config', 'no-such-theme'] as $theme) {
            $this->assertSame('الاسم الأول', ShippedThemeText::forShopper(['register_first_name' => 'First Name'], $theme)['register_first_name']);
        }
    }

    public function test_the_buttons_and_headings_of_the_shopping_pages_all_have_arabic(): void
    {
        app()->setLocale('ar');
        $english = [];

        foreach (ThemeFieldCatalog::themes() as $theme) {
            $shipped = include base_path("themes/{$theme}/default_data/settings.php");
            foreach (ShippedThemeText::forShopper($shipped, $theme) as $name => $value) {
                if (preg_match('~^(login|register|forgot|reset|cart|checkout|order|track|address|account|wishlist|error)_~', $name)
                    && preg_match('~(title|button|btn|link|name|email|password|phone|summary|total|tax|apply|code)$~', $name)
                    && is_string($value) && preg_match('~[A-Za-z]{3}~', $value) && ! str_contains($value, '@')) {
                    $english[] = "{$theme}: {$name} = {$value}";
                }
            }
        }

        $this->assertSame([], $english);
    }
}
