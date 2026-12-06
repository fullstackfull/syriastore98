<?php

namespace Tests\Feature\Theme;

use App\Models\Addon;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Store;
use App\Models\ThemeCustomizeOrder;
use App\Models\User;
use App\Support\Theme\StorefrontSectionOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `P03-B-06` / owner question `I18` — THE REORDER SCREEN OFFERS THE SECTIONS THE THEME REALLY HAS.
 * =================================================================================================
 *
 * WHAT WAS WRONG, AND WHY NOTHING BROKE. `ThemeCustomizeController::changeOrder()` seeded the
 * screen from `pages.json`'s `orders` string, and that string does not describe the theme. Measured
 * before this change, against each theme's own `main_file.blade.php`:
 *
 *     stylique/home   9 tokens offered; FOUR (top_category, more_offer, article, logos) name no
 *                     top-level block of the theme, and FOUR real orderable sections (logo,
 *                     collection, blog, service) were never offered
 *     techzonix/home  the SAME nine-token string, copied into a theme with different sections:
 *                     top_category, bestseller and logos are not its blocks; collections, logo and
 *                     offer were not offered
 *     greentic/home   no `is_order` at all, so the page was absent from "Jump To Page", the screen
 *                     offered nothing, and the feature did not exist for a greentic merchant
 *
 * So a merchant dragged rows naming sections their shop does not have, saved, was told *"Order
 * change successfully."* — and the page did not move, because
 * {@see StorefrontSectionOrder::permute()} drops a token that names no block. A feature that
 * silently does nothing is the hardest kind to notice, which is why this shipped and why it was
 * filed as a product question (`I18`) rather than as the data defect it is: nobody has to decide
 * which sections a theme renders, because the theme's own template already says.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS IS AN HTTP TEST AND NOT A CENSUS OVER THE CATALOGUE
 * -------------------------------------------------------------------------------------------------
 *
 * `StorefrontSectionOrderPermutationTest` already compares `StorefrontSectionOrder::SECTIONS`
 * against the `@push` names in all three templates, in both directions — so the catalogue is known
 * to describe the markup. What that cannot see is whether the EDITOR reads it: the screen's list
 * survives a permission gate, `ThemeEditorGate`, a theme-catalogue lookup, `pages.json`, a saved-row
 * lookup and a Blade fallback (`order.blade.php`'s `if (empty($orders)) { $orders = $page['orders'];
 * }`) before it reaches the DOM. Every one of those could put `pages.json`'s string back. This
 * drives the real route as a merchant holding `Manage Themes` and reads the rows the browser gets.
 *
 * FIVE WAYS THIS FILE COULD PASS WITHOUT PROVING ANYTHING, each closed by a named case:
 *
 *   1. EMPTY CHROME AT 200. `layouts/app.blade.php` `@yield`s, so a view can render perfect
 *      furniture and no content at HTTP 200 (`SlotLayoutViewsRenderTest` exists for exactly that).
 *      {@see self::test_each_themes_order_screen_renders_rows_at_all} asserts a non-empty row list
 *      per theme before anything else looks at their names.
 *   2. ZERO ROWS READING AS AGREEMENT. `explode(',', '')` yields ONE empty token, so a screen that
 *      offers nothing still renders a row. The identity assertions compare against a non-empty
 *      literal per theme, so a collapsed list fails by name.
 *   3. THE ASSERTION THAT IS THE CODE UNDER TEST. Expecting `orderableFor()` here would compare the
 *      catalogue with itself through a round trip and pass for any catalogue, correct or not. Each
 *      theme's expectation is a LITERAL in this file, written from the theme's template, and
 *      {@see self::test_the_literals_here_are_the_catalogues_own} is the single equality that ties
 *      the two together — so a change to either end fails by name.
 *   4. A SCREEN THAT OFFERS THE RIGHT SECTIONS AND REFUSES THEM ON SAVE. `updateOrder()` validates
 *      the posted tokens against "declared UNION real sections"; a token the screen now offers
 *      could be outside it, and the merchant's first save would be refused by the product's own
 *      data. {@see self::test_saving_exactly_what_the_screen_offers_is_accepted} posts each theme's
 *      rendered value back and asserts the stored row, not the flash.
 *   5. A SEED THAT CLOBBERS A SAVED CHOICE. The default list is only for a store with no row.
 *      {@see self::test_a_saved_ordering_is_redisplayed_rather_than_reseeded} saves a row holding a
 *      legacy phantom token and asserts the screen gives it back verbatim.
 *
 * The three literals below are the themes' own orderable sections in RENDER order, which is
 * load-bearing rather than tidy: a merchant who opens this screen and saves without dragging
 * anything must get their page back unchanged, and in render order that save is the identity.
 */
class ThemeSectionOrderScreenOffersRealSectionsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Each theme's real orderable home sections, in render order, read from its main_file.blade.php.
     *
     * Written out rather than computed. See reason 3 in the class docblock.
     */
    private const OFFERED = [
        'stylique' => [
            'slider', 'logo', 'collection', 'product', 'category',
            'bestseller', 'testimonial', 'blog', 'service',
        ],
        'techzonix' => [
            'slider', 'category', 'collections', 'logo', 'product',
            'more_offer', 'offer', 'testimonial', 'article',
        ],
        'greentic' => [
            'slider', 'category', 'bestseller_product', 'top_category', 'logos',
            'featured_product', 'more_offer', 'testimonial', 'article',
        ],
    ];

    /**
     * Tokens `pages.json` used to offer that name no top-level block of the theme.
     *
     * Asserted ABSENT by name, because "the list is right" and "the list no longer contains the
     * four rows that did nothing" are different statements and the second is the merchant-visible
     * half. greentic is not here: its screen offered nothing at all, which is its own case.
     */
    private const PHANTOM = [
        'stylique' => ['top_category', 'more_offer', 'article', 'logos'],
        'techzonix' => ['top_category', 'bestseller', 'logos'],
    ];

    private User $merchant;

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->merchant = User::forceCreate([
            'name' => 'Section Order Merchant', 'email' => 'p03b06-order-m@example.test',
            'password' => bcrypt('x'), 'type' => 'admin', 'created_by' => 1,
            'email_verified_at' => now(), 'language' => 'en',
        ]);

        $this->store = Store::create([
            'name' => 'Section Order Store', 'email' => 'p03b06-order-s@example.test',
            'slug' => 'p03b06-order-store', 'theme_id' => 'stylique',
            'created_by' => $this->merchant->id, 'is_active' => 1, 'default_language' => 'en',
        ]);

        $this->merchant->current_store = $this->store->id;
        $this->merchant->save();

        /* Without an active Addon row the theme screens render chrome and no theme at all. */
        foreach (array_keys(self::OFFERED) as $theme) {
            Addon::create(['theme_id' => $theme, 'status' => '1']);
        }

        $permission = Permission::firstOrCreate(
            ['name' => 'Manage Themes'], ['display_name' => 'Manage Themes']
        );

        /* forceCreate because create() drops store_id; mirrors ThemeOrderKeyboardPathTest. */
        $role = Role::forceCreate([
            'name' => 'p03b06-order-role', 'display_name' => 'Section Order Role',
            'guard_name' => 'web', 'created_by' => $this->merchant->creatorId(),
            'store_id' => $this->merchant->current_store,
        ]);

        $role->givePermission($permission);
        $this->merchant->addRole($role);

        /* User is Cachable; without this the request sees the role-less row. */
        $this->merchant->flushCache();
        $this->merchant = $this->merchant->fresh();
    }

    /* =============================================================================== instruments */

    private function render(string $theme, string $page = 'home'): string
    {
        $response = $this->actingAs($this->merchant->fresh())
            ->get("/theme-customize/{$theme}/pages/order/{$page}");

        $response->assertOk();

        return (string) $response->getContent();
    }

    private function dom(string $html): \DOMXPath
    {
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new \DOMXPath($doc);
    }

    /** The section rows the screen offers, by the `data-id` the form posts. */
    private function offeredRows(string $theme, string $page = 'home'): array
    {
        $xpath = $this->dom($this->render($theme, $page));

        $nodes = $xpath->query(
            "//ul[contains(concat(' ', normalize-space(@class), ' '), ' sortable ')]/li"
        );

        $ids = [];

        foreach ($nodes ?: [] as $node) {
            $ids[] = $node->getAttribute('data-id');
        }

        return $ids;
    }

    /** The value the form would post if the merchant pressed Save Changes without dragging. */
    private function hiddenValue(string $theme, string $page = 'home'): string
    {
        $xpath = $this->dom($this->render($theme, $page));
        $hidden = $xpath->query("//input[@name='orders']");

        $this->assertSame(1, $hidden->length,
            "The {$theme} order screen does not render exactly one hidden `orders` input, so "
            . 'there is nothing for the form to post.');

        return (string) $hidden->item(0)->getAttribute('value');
    }

    /* ============================================================== the premise, asserted first */

    /**
     * WITHOUT THIS EVERY IDENTITY ASSERTION BELOW IS A STATEMENT ABOUT AN EMPTY LIST.
     *
     * Reasons 1 and 2 in the class docblock. A 200 proves the chrome rendered, not that the card
     * has rows, and one empty row is what an empty `orders` string produces.
     */
    #[Test]
    public function test_each_themes_order_screen_renders_rows_at_all(): void
    {
        foreach (array_keys(self::OFFERED) as $theme) {
            $rows = $this->offeredRows($theme);

            $this->assertNotEmpty($rows,
                "The {$theme} reorder screen rendered no section rows. Every assertion in this "
                . 'file is about those rows, so an empty card must fail here rather than turn the '
                . 'rest green.');

            $this->assertNotContains('', $rows,
                "The {$theme} reorder screen rendered a row with an empty `data-id`, which is what "
                . '`explode(\',\', \'\')` produces — the screen is offering nothing, not something.');
        }
    }

    /* ============================================================ what the screen actually says */

    /**
     * THE CLAUSE `I18` WAS FILED FOR: the screen offers the theme's sections, in render order.
     */
    #[Test]
    public function test_each_theme_offers_its_own_sections_in_render_order(): void
    {
        foreach (self::OFFERED as $theme => $expected) {
            $this->assertSame($expected, $this->offeredRows($theme),
                "The {$theme} reorder screen is not offering that theme's own orderable sections "
                . 'in render order. Either it has gone back to `pages.json`\'s `orders` string, '
                . 'which does not describe the theme, or the catalogue and the template have '
                . 'drifted.');
        }
    }

    /**
     * AND THE ROWS THAT DID NOTHING ARE GONE, BY NAME.
     *
     * The merchant-visible half of the defect: four rows on stylique and three on techzonix named
     * sections the theme does not render, so dragging them changed nothing. An assertion that the
     * list is right would also pass if the phantoms were merely reordered into it.
     */
    #[Test]
    public function test_no_theme_offers_a_section_it_does_not_render(): void
    {
        foreach (self::PHANTOM as $theme => $phantoms) {
            $rows = $this->offeredRows($theme);

            foreach ($phantoms as $phantom) {
                $this->assertNotContains($phantom, $rows,
                    "The {$theme} reorder screen still offers `{$phantom}`, which names no "
                    . 'top-level block of that theme. A merchant can drag it, is told the save '
                    . 'succeeded, and the page does not move.');
            }
        }

        /*
         * The same statement from the other side, for every theme at once: a row the renderer has
         * no block for cannot take effect, so no row may name one.
         */
        foreach (array_keys(self::OFFERED) as $theme) {
            $blocks = StorefrontSectionOrder::blocksFor($theme, 'home');

            foreach ($this->offeredRows($theme) as $row) {
                $this->assertContains($row, $blocks,
                    "The {$theme} reorder screen offers `{$row}`, which is not a block of that "
                    . "theme's home page, so dragging it cannot change the storefront.");
            }
        }
    }

    /**
     * GREENTIC'S HOME PAGE IS OFFERED AT ALL — the half that was not a wrong list but a missing one.
     *
     * `pages.json` carried no `is_order` for greentic, and the view's "Jump To Page" list is built
     * from `@if(isset($page['is_order']) && $page['is_order'] == true)`, so the page was absent from
     * the navigation and `updateOrder()`'s `orderablePage()` refused any save for it. A greentic
     * merchant could not reorder their shop at all.
     */
    #[Test]
    public function test_greentics_home_page_is_offered_in_the_page_navigation(): void
    {
        $xpath = $this->dom($this->render('greentic'));

        $links = $xpath->query(
            "//ul[contains(concat(' ', normalize-space(@class), ' '), ' ss-navlist ')]"
            . "/li/a[contains(@href, '/theme-customize/greentic/pages/order/home')]"
        );

        $this->assertSame(1, $links->length,
            'greentic/home is not offered in the reorder screen\'s page navigation, so a greentic '
            . 'merchant has no way to reach the feature.');

        $this->assertSame('page', $links->item(0)->getAttribute('aria-current'),
            'The greentic/home link does not mark itself as the current page, so a screen reader '
            . 'user cannot tell which page the rows below belong to.');
    }

    /* ======================================================= the save the screen's own list makes */

    /**
     * REASON 4: A SCREEN THAT OFFERS THE RIGHT SECTIONS AND REFUSES THEM ON SAVE IS NOT FIXED.
     *
     * `updateOrder()` accepts "what `pages.json` declares" UNION "the sections that really exist",
     * and the screen now offers sections the first half does not contain — so this posts each
     * theme's rendered value back unchanged, which is what a merchant who opens the page and
     * presses Save does, and asserts the STORED ROW rather than the flash message. A refusal also
     * redirects back, so the flash is the one thing that cannot distinguish the two outcomes.
     */
    #[Test]
    public function test_saving_exactly_what_the_screen_offers_is_accepted(): void
    {
        foreach (self::OFFERED as $theme => $expected) {
            $value = $this->hiddenValue($theme);

            $this->assertSame(implode(',', $expected), $value,
                "The {$theme} screen's hidden input does not carry the rows it rendered, so Save "
                . 'Changes would post something other than what is on screen.');

            $this->actingAs($this->merchant->fresh())
                ->post("/theme-customize/{$theme}/order/update", [
                    'page_slug' => 'home',
                    'orders' => $value,
                ]);

            $row = ThemeCustomizeOrder::withoutGlobalScopes()
                ->where('store_id', $this->store->id)
                ->where('theme_id', $theme)
                ->where('page_slug', 'home')
                ->first();

            $this->assertNotNull($row,
                "Saving {$theme}/home's own default ordering stored nothing. The screen offers "
                . 'sections `pages.json` does not declare, so `acceptableOrdering()` must accept '
                . 'them through the real-sections half of its union — otherwise a merchant\'s '
                . 'first save is refused by the product\'s own data.');

            $this->assertSame($value, (string) $row->orders,
                "The stored ordering for {$theme}/home is not what the screen posted.");
        }
    }

    /**
     * AND THAT SAVE IS THE IDENTITY, which is the property that makes the seed safe to ship.
     *
     * In render order, permuting by the full orderable list reproduces the theme's own sequence —
     * so a merchant who opens the screen to look at it and presses Save does not silently relayout
     * their shop. Asserted here against the SCREEN's value rather than against the catalogue,
     * because it is the screen's list that a merchant can post.
     */
    #[Test]
    public function test_saving_the_screens_own_list_leaves_the_page_sequence_unchanged(): void
    {
        foreach (array_keys(self::OFFERED) as $theme) {
            $blocks = StorefrontSectionOrder::blocksFor($theme, 'home');

            $this->assertSame(
                $blocks,
                StorefrontSectionOrder::permute(
                    $blocks,
                    StorefrontSectionOrder::orderableFor($theme, 'home'),
                    $this->hiddenValue($theme)
                ),
                "Saving the {$theme} reorder screen's own default list would change the page's "
                . 'block sequence. A merchant who opened the screen and saved without dragging '
                . 'anything would find their shop relaid out.'
            );
        }
    }

    /**
     * REASON 5: THE SEED IS FOR A STORE WITH NO ROW, AND MUST NOT TOUCH ONE THAT HAS SAVED.
     *
     * The saved row here deliberately holds a LEGACY PHANTOM TOKEN (`logos`), because that is what
     * a store that reordered before this change really has stored. It must come back verbatim: the
     * renderer drops the token it cannot place, which is a rendering decision, and rewriting a
     * merchant's stored choice on display would make the screen disagree with the shop.
     */
    #[Test]
    public function test_a_saved_ordering_is_redisplayed_rather_than_reseeded(): void
    {
        $saved = 'logos,slider,logo,collection,product,category,bestseller,testimonial,blog,service';

        ThemeCustomizeOrder::withoutGlobalScopes()->create([
            'store_id' => $this->store->id,
            'theme_id' => 'stylique',
            'page_slug' => 'home',
            'orders' => $saved,
        ]);

        $this->assertSame($saved, $this->hiddenValue('stylique'),
            'The reorder screen replaced the store\'s saved ordering with the theme default. The '
            . 'seed must only apply when there is no row.');

        $this->assertSame(explode(',', $saved), $this->offeredRows('stylique'),
            'The rendered rows are not the store\'s saved ordering, so the screen is showing one '
            . 'thing and the hidden input another.');
    }

    /* ====================================================== both directions, on the new surface */

    /**
     * THE SCREEN THIS SLICE MADE REACHABLE MUST WORK IN ARABIC TOO.
     *
     * greentic's reorder page did not exist before this change, so its RTL render has never been
     * asserted by anything — `ThemeOrderKeyboardPathTest` drives stylique. Two things are checked
     * because they fail in opposite ways: the page must really be RTL (and the premise below is
     * the measured trap — `$setting['currantLang']` comes from `users.language`, NOT the session,
     * so `withSession(['LANGUAGE' => 'ar'])` alone renders an LTR page and an RTL assertion written
     * that way checks nothing), and the rows must NOT mirror. Up is up in Arabic: only the inline
     * axis flips, so the section sequence and each row's [up, down] control pair stay in the same
     * document order as in English.
     */
    #[Test]
    public function test_greentics_screen_is_right_to_left_in_arabic_without_mirroring_the_rows(): void
    {
        $this->merchant->language = 'en';
        $this->merchant->save();
        $this->merchant->flushCache();

        $ltr = $this->offeredRows('greentic');

        $this->merchant->language = 'ar';
        $this->merchant->save();
        $this->merchant->flushCache();

        $html = $this->render('greentic');

        $this->assertStringContainsString('dir="rtl"', $html,
            'PREMISE: the Arabic render of greentic\'s reorder screen is not right-to-left, so '
            . 'everything below is measuring an LTR page.');

        $xpath = $this->dom($html);

        $rows = $xpath->query(
            "//ul[contains(concat(' ', normalize-space(@class), ' '), ' sortable ')]/li"
        );

        $ids = [];
        $problems = [];

        foreach ($rows ?: [] as $row) {
            $ids[] = $row->getAttribute('data-id');

            $controls = [];

            foreach ($xpath->query('.//*[@data-ss-order-move]', $row) ?: [] as $control) {
                $controls[] = $control->getAttribute('data-ss-order-move');
            }

            if ($controls !== ['up', 'down']) {
                $problems[] = $row->getAttribute('data-id') . ': controls appear as ['
                    . implode(', ', $controls) . '] in document order, not [up, down]';
            }
        }

        $this->assertSame($ltr, $ids,
            'The Arabic render offers greentic\'s sections in a different order than the English '
            . 'one. The sequence is the shop\'s own layout, not a reading direction.');

        $this->assertSame([], $problems,
            "The move controls are reordered or relabelled under RTL:\n  "
            . implode("\n  ", $problems)
            . "\n\nUp is up in Arabic. Only the inline axis mirrors.");
    }

    /* ================================================================= the tie to the catalogue */

    /**
     * REASON 3: the one equality that ties this file's literals to the statement the storefront
     * reads. Without it the three literals here and the catalogue could drift apart and both of
     * them could be wrong; with it, a change to either end fails by name.
     */
    #[Test]
    public function test_the_literals_here_are_the_catalogues_own(): void
    {
        foreach (self::OFFERED as $theme => $expected) {
            $this->assertSame($expected, StorefrontSectionOrder::orderableFor($theme, 'home'),
                "This file's expectation for {$theme} is no longer the orderable list the "
                . 'storefront renderer permutes. One of the two moved.');
        }

        $this->assertSame(
            array_keys(StorefrontSectionOrder::SECTIONS),
            array_keys(self::OFFERED),
            'The catalogue covers a different set of themes than this file drives, so a shipped '
            . 'theme\'s reorder screen is going unasserted.'
        );
    }
}
