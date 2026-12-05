<?php

namespace Tests\Feature\Settings;

use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * THE MERCHANT CAN SEE WHAT A SEARCH ENGINE SEES.  `P03-MP-01` / `GAP-117`.
 * =================================================================================================
 *
 * The row's engineering remainder read "no merchant-facing surface". This drives the real route
 * (`POST /setting-form`, `tab_type=seo_setting`) as a real merchant and reads the rendered panel.
 *
 * THE STATUS CODE IS NOT THE ORACLE, AND THIS METHOD IS WHY. `SettingController::settingForm()`
 * ends in `catch (\Exception $e)` returning `{"is_success": false, "msg": "Something went wrong!"}`
 * at **HTTP 200** — so a branch that threw would answer 200 with no panel in it, and an
 * `assertStatus(200)` would photograph the failure as a pass. That is CLAUDE.md's "a refusal keyed
 * on a status code" trap arriving on the exact handler this panel is added to, and it has a
 * documented history here: a seed in this same method once answered `is_success: false` for EVERY
 * tab. Every case below asserts `is_success` is true and then asserts the panel's own content.
 *
 * BOTH DIRECTIONS ON EVERY VERDICT: an indexable store and a deactivated one, a store that
 * publishes language versions and one whose setting withholds them, a store within the cap. A panel
 * that only ever rendered the happy arm would be decoration.
 *
 * -------------------------------------------------------------------------------------------------
 * MUTATION BATTERY: 11 reverts, 11 CAUGHT, 0 SURVIVORS —
 * `tests/Support/bin/mutate-s-front-storefront-visibility.py`, run with
 * `StorefrontSitemapContentsTest`. It earned its keep three times over, and the run order is worth
 * recording because each finding came from the previous fix:
 *
 *  1. IT FOUND A FALSE READING IN THIS FILE. `test_the_panel_does_not_count_another_merchants_
 *     products` read clean with the products predicate's `store_id` removed — i.e. against a live
 *     cross-tenant leak — because its regex `/URLs published.*?\b8\b/s` reached past the total
 *     into the per-kind breakdown, where "Store pages: 8" supplies an `8` whatever the total says.
 *     The figures are now parsed and compared as integers.
 *  2. IT CAUGHT A DEFECT THIS LANE HAD INTRODUCED, once a case existed that could see it: the room
 *     left in `entriesFor()` was computed by an arrow function, which captures by VALUE, so the
 *     document's cap became per-kind instead of cumulative.
 *  3. ITS LAST SURVIVOR WAS KILLED RATHER THAN DECLARED. Swapping `publishedCounts()` for
 *     `availableCounts()` survived every case, because the two are EQUAL for any store below
 *     `StorefrontSeo::SITEMAP_MAX_URLS` and distinguishing them needs fifty thousand rows. The cap
 *     is now a constructor seam with the production value as its default, so
 *     `StorefrontSitemapContentsTest` drives the whole chain at a cap of 10 — which also made
 *     `isTruncated()` answer TRUE in a test for the first time.
 *
 * ONE BRANCH IS STILL UNRENDERED AND IS SAID RATHER THAN IMPLIED: the panel's truncation warning.
 * Its CONDITION and both its figures are asserted through the seam, but the alert markup itself is
 * only reached by a store that really overflows the production cap, and manufacturing 50,001 rows
 * in a fixture would cost more than it proves.
 */
class StorefrontVisibilityPanelTest extends TestCase
{
    use RefreshDatabase;

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->merchant, $this->store] = $this->makeMerchant('visibility-shop', 'en');
    }

    /** @return array{0:User,1:Store} */
    private function makeMerchant(string $slug, string $language, int $active = 1): array
    {
        $merchant = User::forceCreate([
            'name' => 'Merchant ' . $slug,
            'email' => $slug . '@example.test',
            'password' => bcrypt('x'),
            'type' => 'admin',
            'created_by' => 1,
            'email_verified_at' => now(),
        ]);

        $store = Store::forceCreate([
            'name' => 'Shop ' . $slug,
            'email' => 'store-' . $slug . '@example.test',
            'slug' => $slug,
            'theme_id' => 'stylique',
            'created_by' => $merchant->id,
            'is_active' => $active,
            'default_language' => $language,
        ]);

        $merchant->current_store = $store->id;
        $merchant->save();

        return [$merchant, $store];
    }

    /** The rendered SEO tab, with the handler's own success flag asserted first. */
    private function seoTab(?User $as = null): string
    {
        $response = $this->actingAs($as ?? $this->merchant)
            ->post('/setting-form', ['tab_type' => 'seo_setting']);

        $response->assertStatus(200);

        $payload = $response->json();

        $this->assertTrue(
            (bool) ($payload['is_success'] ?? false),
            'the handler answered its generic failure at HTTP 200: ' . ($payload['msg'] ?? '(no msg)')
        );

        return (string) ($payload['data']['content'] ?? '');
    }

    // ---------------------------------------------------------------------------------------------
    // the panel is there, and it carries the facts
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_the_seo_tab_shows_the_stores_sitemap_address(): void
    {
        $html = $this->seoTab();

        $this->assertStringContainsString('Search Engine Visibility', $html);

        $this->assertStringContainsString(
            route('storefront.sitemap', $this->store->slug),
            $html,
            'the merchant still has no way to learn the address they must submit to a search engine'
        );
    }

    #[Test]
    public function test_the_panel_counts_this_stores_own_published_urls(): void
    {
        $this->assertSame(
            8,
            $this->publishedTotalOf($this->seoTab()),
            'the eight parameterless store pages are the floor for a store with no catalogue'
        );

        Product::forceCreate([
            'name' => 'Aleppo soap',
            'slug' => 'aleppo-soap',
            'status' => 1,
            'track_stock' => 0,
            'price' => 10,
            'sale_price' => 10,
            'variant_product' => 0,
            'store_id' => $this->store->id,
            'created_by' => $this->merchant->id,
        ]);

        $html = $this->seoTab();

        $this->assertSame(9, $this->publishedTotalOf($html), 'publishing a product moved no figure');
        $this->assertSame(1, $this->kindCountOf($html, 'Products'));
    }

    /**
     * ANOTHER MERCHANT'S CATALOGUE IS NOT IN THIS MERCHANT'S FIGURE. `Product` carries `StoreScope`
     * and is absent from `config/tenancy.php`'s `scoped_models`, so the scope adds NO predicate for
     * any principal; the explicit `store_id` in `StorefrontSitemapContents` is the whole control.
     *
     * THE FIRST VERSION OF THIS CASE PASSED WITH THAT PREDICATE REMOVED, and the mutation battery
     * is what said so. It asserted `/URLs published.*?\b8\b/s` — and `.*?` reaches past the total
     * into the per-kind breakdown, where "Store pages: 8" supplies an `8` whatever the total says.
     * So the case read clean against a live cross-tenant leak. The figures are now PARSED and
     * compared as integers, which is the only form that cannot be satisfied by a different number
     * further down the page.
     */
    #[Test]
    public function test_the_panel_does_not_count_another_merchants_products(): void
    {
        [$other, $otherStore] = $this->makeMerchant('visibility-other', 'en');

        for ($i = 0; $i < 3; $i++) {
            Product::forceCreate([
                'name' => 'Other product ' . $i,
                'slug' => 'other-product-' . $i,
                'status' => 1,
                'track_stock' => 0,
                'price' => 10,
                'sale_price' => 10,
                'variant_product' => 0,
                'store_id' => $otherStore->id,
                'created_by' => $other->id,
            ]);
        }

        $html = $this->seoTab();

        $this->assertSame(
            0,
            $this->kindCountOf($html, 'Products'),
            "another store's three products are being counted into this merchant's figure"
        );

        $this->assertSame(8, $this->publishedTotalOf($html));

        $this->assertStringNotContainsString(
            'visibility-other',
            $html,
            "another store's slug reached this merchant's panel"
        );
    }

    // ---------------------------------------------------------------------------------------------
    // indexing — both arms
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_an_active_store_is_shown_as_indexable(): void
    {
        $html = $this->seoTab();

        $this->assertStringContainsString('Indexable', $html);
        $this->assertStringContainsString('index, follow', $html);
        $this->assertStringNotContainsString('is not being indexed', $html);
    }

    /**
     * THE SILENT FAILURE THIS PANEL EXISTS FOR. A deactivated store serves its whole storefront at
     * HTTP 200 — `ActiveTheme`'s `abort('403')` is commented out — with `noindex` on every page, so
     * the merchant sees a working shop and is absent from every search engine with no symptom.
     */
    #[Test]
    public function test_a_deactivated_store_is_told_why_it_is_not_indexed(): void
    {
        [$merchant] = $this->makeMerchant('visibility-off', 'en', active: 0);

        $html = $this->seoTab($merchant);

        $this->assertStringContainsString('is not being indexed', $html);
        $this->assertStringContainsString('noindex, follow', $html);
        $this->assertStringNotContainsString('>Indexable<', $html);
    }

    // ---------------------------------------------------------------------------------------------
    // language versions — both arms
    // ---------------------------------------------------------------------------------------------

    #[Test]
    public function test_a_store_with_a_language_code_is_shown_both_language_versions(): void
    {
        $html = $this->seoTab();

        $this->assertStringContainsString('Language versions', $html);

        $this->assertStringContainsString(
            'lang=ar',
            $html,
            'the Arabic version of an English store is not named, so the merchant cannot check it'
        );

        $this->assertStringContainsString('x-default', $html);
        $this->assertStringNotContainsString('No language versions are being published', $html);
    }

    /**
     * THE QUIET ONE. `PublicLocales::alternates()` returns the EMPTY SET for a default that is not
     * a well-formed language tag, on purpose — an `hreflang` that is not a language tag makes a
     * crawler discard the whole annotation — and the form that writes that column validates
     * nothing. So the store loses both language versions and, before this panel, nothing told the
     * merchant. The value is echoed back so they can recognise what they typed.
     */
    #[Test]
    public function test_a_store_whose_language_is_not_a_language_tag_is_told_so(): void
    {
        [$merchant] = $this->makeMerchant('visibility-junk', 'english');

        $html = $this->seoTab($merchant);

        $this->assertStringContainsString('No language versions are being published', $html);
        $this->assertStringContainsString('english', $html);
    }

    // ---------------------------------------------------------------------------------------------
    // Arabic
    // ---------------------------------------------------------------------------------------------

    /**
     * ARABIC IS DRIVEN, NOT ASSUMED. `__()` falls back to its own key, so a string with no `ar.json`
     * entry renders in English on an Arabic page and every English-reading test stays green — the
     * defect CLAUDE.md records as having reached the integration gate. The only instrument that can
     * see it is an Arabic render asserting Arabic bytes.
     *
     * The merchant's own `language` row is what `SetLocate` reads for a signed-in user, so this
     * drives the panel the way a real Arabic-reading merchant reaches it rather than by calling
     * `App::setLocale()` in the test body.
     */
    #[Test]
    public function test_every_string_the_panel_adds_has_an_arabic_translation(): void
    {
        $this->merchant->language = 'ar';
        $this->merchant->save();

        $html = $this->seoTab();

        foreach ([
            'ظهور المتجر في محركات البحث',
            'الفهرسة',
            'قابل للفهرسة',
            'خريطة الموقع',
            'العناوين المنشورة',
            'نسخ اللغات',
            'صفحات المتجر',
            'المقالات',
            'الصفحات المخصصة',
        ] as $arabic) {
            $this->assertStringContainsString(
                $arabic,
                $html,
                'a panel string rendered in English on an Arabic page, so it has no ar.json entry'
            );
        }

        /* The URL values stay LTR inside the Arabic document: a bidirectional reordering of an
           address makes it unreadable and uncopyable, which is why the view marks them. */
        $this->assertStringContainsString('dir="ltr"', $html);
    }

    // ---------------------------------------------------------------------------------------------
    // the gate
    // ---------------------------------------------------------------------------------------------

    /**
     * The panel inherits the tab's own gate and adds nothing: `StoreSettingsAccess::permits()` at
     * the top of `settingForm()` refuses before any tab is dispatched. Asserted rather than assumed,
     * because this panel publishes a store's sitemap URL and URL counts to whoever renders it, and
     * the sibling branches of this method have a recorded history of reads with no check
     * (`P1-SEC-19`, `F117`).
     */
    #[Test]
    public function test_a_staff_member_without_the_settings_permission_sees_no_panel(): void
    {
        $staff = User::forceCreate([
            'name' => 'Shop assistant',
            'email' => 'assistant@example.test',
            'password' => bcrypt('x'),
            'type' => 'staff',
            'created_by' => $this->merchant->id,
            'current_store' => $this->store->id,
            'email_verified_at' => now(),
        ]);

        $response = $this->actingAs($staff)->post('/setting-form', ['tab_type' => 'seo_setting']);

        $this->assertSame(403, $response->getStatusCode());

        $this->assertStringNotContainsString(
            'Search Engine Visibility',
            (string) $response->getContent()
        );
    }

    /** Collapse whitespace, so an assertion about adjacency is not defeated by Blade's indentation. */
    private function stripped(string $html): string
    {
        return (string) preg_replace('/\s+/', ' ', strip_tags($html));
    }

    /**
     * The total the panel prints, as an integer.
     *
     * Anchored on BOTH sides -- the label before it and the first breakdown label after it -- so the
     * match cannot slide onto one of the five per-kind figures. See
     * `test_the_panel_does_not_count_another_merchants_products` for what the unanchored version
     * cost.
     */
    private function publishedTotalOf(string $html): int
    {
        $this->assertMatchesRegularExpression(
            '/URLs published (\d+) Store pages:/',
            $this->stripped($html),
            'the panel is not printing a total at all'
        );

        preg_match('/URLs published (\d+) Store pages:/', $this->stripped($html), $m);

        return (int) $m[1];
    }

    /** One per-kind figure, by its own label. */
    private function kindCountOf(string $html, string $label): int
    {
        $this->assertMatchesRegularExpression(
            '/' . preg_quote($label, '/') . ': (\d+)/',
            $this->stripped($html),
            $label . ' is not in the breakdown'
        );

        preg_match('/' . preg_quote($label, '/') . ': (\d+)/', $this->stripped($html), $m);

        return (int) $m[1];
    }
}
