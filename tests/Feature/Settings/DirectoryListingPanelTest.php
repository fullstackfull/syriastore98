<?php

namespace Tests\Feature\Settings;

use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Support\Storefront\StorefrontDirectoryListing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * THE DIRECTORY CONTROL AS A MERCHANT REALLY MEETS IT.  `P03-MP-01` §8 bullet 8.
 * =================================================================================================
 *
 * `PlatformDirectoryListingTest` proves the mechanism: the index honours the choice, the door
 * refuses everyone it should, and the two readers agree. **None of that is reachable by a merchant
 * unless the control is on a screen**, and CLAUDE.md's §9 rule is explicit that a backend with no
 * UI is not a finished feature. So this file renders the real SEO tab, through the real tab
 * machinery, as the signed-in merchant, in both languages.
 *
 * -------------------------------------------------------------------------------------------------
 * THREE THINGS IT ASSERTS THAT A "DOES THE PANEL RENDER" TEST WOULD NOT
 * -------------------------------------------------------------------------------------------------
 *
 *  1. **The hidden `0`.** An unchecked checkbox posts NOTHING, so without a hidden field ahead of
 *     it the OFF state is unexpressible and a merchant could leave the directory and never return
 *     — or never leave at all. It is the single most breakable line of the form and the one a
 *     later tidy-up is most likely to delete, so it is asserted by position: the hidden input must
 *     come BEFORE the checkbox, which is what makes the later value win.
 *  2. **The checked state follows the stored row**, in both directions. A checkbox hard-coded
 *     `checked` renders identically for a listed store, and a merchant would see their own choice
 *     reversed every time they opened the tab.
 *  3. **The sentence that says this is not a way to hide a shop.** The feature's risk is a
 *     misunderstanding, not a bug: a merchant who reads "do not list my shop" as "hide my shop"
 *     will believe they are out of search results while their pages are still indexable. The panel
 *     says so in words, in both languages, and that sentence is load-bearing enough to assert.
 */
class DirectoryListingPanelTest extends TestCase
{
    use RefreshDatabase;

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->merchant = User::forceCreate([
            'name' => 'Directory merchant',
            'email' => 'directory-panel@example.test',
            'password' => bcrypt('x'),
            'type' => 'admin',
            'created_by' => 1,
            'email_verified_at' => now(),
        ]);

        $this->store = Store::forceCreate([
            'name' => 'Directory Shop',
            'email' => 'store-directory-panel@example.test',
            'slug' => 'directory-panel-shop',
            'theme_id' => 'stylique',
            'created_by' => $this->merchant->id,
            'is_active' => 1,
            'default_language' => 'en',
        ]);

        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();
    }

    /** The rendered SEO tab, with the handler's own success flag asserted first. */
    private function seoTab(): string
    {
        $response = $this->actingAs($this->merchant)
            ->post('/setting-form', ['tab_type' => 'seo_setting']);

        $response->assertStatus(200);

        $payload = $response->json();

        $this->assertTrue(
            (bool) ($payload['is_success'] ?? false),
            'the handler answered its generic failure at HTTP 200: ' . ($payload['msg'] ?? '(no msg)')
        );

        return (string) ($payload['data']['content'] ?? '');
    }

    private function unlist(): void
    {
        DB::table('settings')->insert([
            'name' => StorefrontDirectoryListing::SETTING,
            'value' => StorefrontDirectoryListing::NOT_LISTED,
            'store_id' => $this->store->id,
            'created_by' => $this->merchant->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        (new Setting)->flushCache();
    }

    private function speakArabic(): void
    {
        $this->merchant->language = 'ar';
        $this->merchant->save();
    }

    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_the_tab_offers_the_control_and_posts_it_to_the_right_door(): void
    {
        $html = $this->seoTab();

        $this->assertStringContainsString(route('storefront.directory.listing'), $html);
        $this->assertStringContainsString('name="store_sitemap_listed"', $html);
        $this->assertStringContainsString('_token', $html);
    }

    #[Test]
    public function test_the_hidden_zero_comes_before_the_checkbox_so_unlisting_is_expressible(): void
    {
        $html = $this->seoTab();

        $hidden = strpos($html, 'type="hidden" name="store_sitemap_listed" value="0"');
        $checkbox = strpos($html, 'id="store_sitemap_listed"');

        $this->assertNotFalse($hidden, 'the hidden 0 is gone, so an unchecked box posts nothing and OFF cannot be saved');
        $this->assertNotFalse($checkbox, 'the switch is gone');
        $this->assertLessThan($checkbox, $hidden, 'the hidden 0 must come FIRST: the later value is the one PHP keeps');
    }

    #[Test]
    public function test_a_listed_store_is_shown_as_listed_with_the_switch_on(): void
    {
        $html = $this->seoTab();

        $this->assertStringContainsString('Listed', $html);
        $this->assertStringContainsString('Your shop appears in the platform store directory', $html);

        $switch = $this->switchMarkup($html);
        $this->assertStringContainsString('checked', $switch);
    }

    #[Test]
    public function test_an_unlisted_store_is_shown_as_not_listed_with_the_switch_off(): void
    {
        $this->unlist();

        $html = $this->seoTab();

        $this->assertStringContainsString('Not listed', $html);
        $this->assertStringContainsString('Your shop does not appear in the platform store directory', $html);

        $switch = $this->switchMarkup($html);
        $this->assertStringNotContainsString('checked', $switch);
    }

    /** The checkbox element only, so `checked` elsewhere on a 26-tab screen cannot answer for it. */
    private function switchMarkup(string $html): string
    {
        $at = strpos($html, 'id="store_sitemap_listed"');
        $this->assertNotFalse($at, 'the switch is not on the page at all');

        $open = strrpos(substr($html, 0, $at), '<input');
        $close = strpos($html, '>', $at);

        $this->assertNotFalse($open);
        $this->assertNotFalse($close);

        return substr($html, $open, $close - $open + 1);
    }

    #[Test]
    public function test_the_panel_says_in_words_that_this_does_not_hide_the_shop(): void
    {
        $html = $this->seoTab();

        $this->assertStringContainsString('this does not hide your shop', $html);
        $this->assertStringContainsString('Your own sitemap address above keeps working', $html);
    }

    #[Test]
    public function test_every_string_this_control_adds_renders_in_arabic(): void
    {
        $this->speakArabic();

        $html = $this->seoTab();

        foreach ([
            'دليل المتاجر في المنصة',
            'مُدرج',
            'أدرج متجري في دليل المتاجر الخاص بالمنصة',
            'حفظ خيار الدليل',
            'لذا فإن هذا لا يخفي متجرك',
        ] as $arabic) {
            $this->assertStringContainsString(
                $arabic,
                $html,
                'a string of this control rendered in English on an Arabic page, so it has no ar.json entry'
            );
        }
    }

    #[Test]
    public function test_the_arabic_page_also_states_the_not_listed_case(): void
    {
        $this->unlist();
        $this->speakArabic();

        $html = $this->seoTab();

        $this->assertStringContainsString('غير مُدرج', $html);
        $this->assertStringContainsString('لا يظهر متجرك في دليل المتاجر الخاص بالمنصة', $html);
    }
}
