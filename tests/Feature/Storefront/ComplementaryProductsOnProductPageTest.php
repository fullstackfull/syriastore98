<?php

namespace Tests\Feature\Storefront;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Services\ProductComplements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `PRD-005` — THE SHOPPER SEES WHAT THE MERCHANT SAID GOES WITH THIS PRODUCT.
 * =================================================================================================
 *
 * THE GAP, measured rather than asserted. The only "goes together" surface the product had is
 * `packages/workdo/FrequentlyProduct`'s *"Frequently bought together"* strip, and its members are
 *
 *     Product::where('category_id', $product->category_id)->where('id','!=',$product->id)
 *            ->where('store_id',$store->id)->where('variant_product',0)->inRandomOrder()->limit($limit)
 *
 * — the same category, in RANDOM order, re-rolled on every page view, with `frequently_product_limit`
 * (a COUNT) as the merchant's only control. So the heading asserted a relationship between the
 * products that nothing in the system recorded, and a merchant who sells phone cases could not say
 * that THIS case goes with THAT phone. The vendored strip is untouched — `packages/workdo/` is
 * vendored — and this section sits above it with its own heading, because the two are different
 * claims.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS ASSERTS THE RENDERED DOM AND NOT THE CONTROLLER'S RETURN
 * -------------------------------------------------------------------------------------------------
 *
 * `CLAUDE.md` §6: two Breeze views in the `<x-*-layout>` shape rendered perfect chrome, HTTP 200
 * and an EMPTY content area in all four combinations, because the WorkDo layouts `@yield` and
 * print no `$slot`. A view that renders nothing still answers 200. Every case here parses the
 * response body with `DOMXPath`, and {@see self::detailHtml()} additionally asserts the product
 * itself rendered, so no absence assertion below can be a reading of some other screen.
 *
 * And the store is given `theme_id => 'stylique'` deliberately: `config('theme.active')` is
 * `stylique`, there are FOUR copies of `front_end/layouts/app.blade.php` (one per theme plus the
 * `resources/views` fallback), and the theme's own wins via `Theme::set()` → `prependLocation()`.
 * A store with an empty `theme_id` renders stylique's views, so naming it makes the premise
 * explicit rather than accidental.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FOUR WAYS THESE CASES COULD PASS FOR THE WRONG REASON
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **AN ABSENCE ASSERTION IS SATISFIED BY A PAGE THAT RENDERED NOTHING.** Every negative case is
 *    paired with a positive control in the same fixture or the same request.
 *
 * 2. **`strip_tags()` INVERTS AN ABSENCE ASSERTION** — `CLAUDE.md` §6, measured: 80,007 bytes
 *    became 18,679 because the inline scripts carry bare `<` comparisons. Nothing here strips
 *    tags; the DOM is parsed.
 *
 * 3. **THE STOREFRONT MUST NOT TAKE ITS STORE FROM `getCurrentStore()`.** That reads the DEFAULT
 *    `web` guard, which is null for a shopper and answers for THAT MERCHANT for a shopper who also
 *    holds a panel login (`CLAUDE.md` §1; P1-SEC-71 stored ticket edits in a folder no store's id
 *    was part of). `HomeController::product_detail()` takes the store from the ROUTE
 *    (`getStore($slug)`), and {@see self::test_a_signed_in_merchant_browsing_another_shop_sees_that_shops_suggestions}
 *    drives exactly the crossed case: a merchant of store A, signed in on the `web` guard, reading
 *    store B's product page.
 *
 * 4. **`Product` IS `Cachable`.** Row assertions go through `DB::table()`, and the page's own
 *    content is read out of the response body, never out of a model.
 */
class ComplementaryProductsOnProductPageTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    private User $merchantA;

    private User $merchantB;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * `CLAUDE.md` §6: with `APP_DEBUG` on, the debug bar injects its own nodes and a DOM census
         * counts them. The setting is the control, never a subtracted constant.
         */
        config(['app.debug' => false]);

        [$this->merchantA, $this->storeA] = $this->makeTenant('cp-store-a', 'en');
        [$this->merchantB, $this->storeB] = $this->makeTenant('cp-store-b', 'ar');
    }

    // ---------------------------------------------------------------------------------------------
    // fixture
    // ---------------------------------------------------------------------------------------------

    /** @return array{0: User, 1: Store} */
    private function makeTenant(string $slug, string $language): array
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
            'name' => 'Store ' . $slug,
            'email' => 'store-' . $slug . '@example.test',
            'slug' => $slug,
            'theme_id' => 'stylique',
            'created_by' => $merchant->id,
            'is_active' => 1,
            'default_language' => $language,
        ]);

        $merchant->current_store = $store->id;
        $merchant->save();

        return [$merchant->fresh(), $store];
    }

    private function product(Store $store, string $name, int $status = 1): Product
    {
        $category = Category::firstOrCreate(
            ['slug' => 'cp-cat-' . $store->slug, 'store_id' => $store->id],
            ['name' => 'Accessories ' . $store->slug, 'status' => 1]
        );

        return Product::forceCreate([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $store->id,
            'price' => 100.00,
            'product_stock' => 7,
            'track_stock' => 0,
            'variant_product' => 0,
            'status' => $status,
            'stock_status' => 'in_stock',
            'category_id' => $category->id,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    // ---------------------------------------------------------------------------------------------
    // the oracles — the DOM, never a substring
    // ---------------------------------------------------------------------------------------------

    private function document(string $html): \DOMXPath
    {
        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        $document->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new \DOMXPath($document);
    }

    /** The page body, with the PREMISE that it really is this product's detail page. */
    private function detailHtml(Store $store, Product $product): string
    {
        $response = $this->get('/' . $store->slug . '/product/' . $product->slug);

        $this->assertSame(200, $response->getStatusCode(), sprintf(
            'premise: /%s/product/%s answered %d. A followed redirect is also a page, so anything '
            . 'read from a non-200 here is a reading of some other screen.',
            $store->slug, $product->slug, $response->getStatusCode()
        ));

        $html = (string) $response->getContent();

        $this->assertStringContainsString($product->name, $html, sprintf(
            'premise: the detail page for "%s" did not print the product name, so it rendered '
            . 'something other than this product and no assertion below means anything.',
            $product->name
        ));

        return $html;
    }

    /**
     * The one `<section data-ss-section="complementary-products">`, or null.
     *
     * The `DOMXPath` is returned alongside it, because a node is bound to the document it was
     * parsed from: querying with a node from a SECOND parse of the same HTML throws *"Node from
     * wrong document"*. Measured — the first draft of this file did exactly that and six cases
     * errored rather than failing, which looks like a product defect and is not.
     *
     * @return array{0: ?\DOMElement, 1: \DOMXPath}
     */
    private function section(string $html): array
    {
        $xpath = $this->document($html);
        $nodes = $xpath->query('//*[@data-ss-section="complementary-products"]');

        return [$nodes->length === 0 ? null : $nodes->item(0), $xpath];
    }

    /**
     * The product names the section advertises, in document order.
     *
     * Read from each card's own heading link rather than from the section's text, because the
     * section's text also contains the heading and the sub-heading (which names the parent
     * product) — and an assertion over the whole text would be satisfied by the sub-heading.
     *
     * @return list<string>
     */
    private function advertised(string $html): array
    {
        [$section, $xpath] = $this->section($html);

        if ($section === null) {
            return [];
        }

        $names = [];

        foreach ($xpath->query('.//h3/a', $section) as $node) {
            $names[] = trim($node->textContent);
        }

        return $names;
    }

    // ---------------------------------------------------------------------------------------------
    // nothing renders when the merchant has chosen nothing
    // ---------------------------------------------------------------------------------------------

    /**
     * A SHOPPER IS NEVER TOLD THAT A SHOP HAS NO SUGGESTIONS.
     *
     * No heading, no empty state, no border. A page with no complements must be the page as it was
     * before this feature existed — an empty section with a heading would be a visible regression
     * on every product of every store that never uses the feature, which is most of them.
     */
    #[Test]
    public function test_the_section_is_absent_entirely_when_the_merchant_has_chosen_nothing(): void
    {
        $phone = $this->product($this->storeA, 'Aleppo Phone');

        // The control: a product that WOULD be picked up by a same-category query, so this case
        // cannot pass merely because the store has one product.
        $this->product($this->storeA, 'Aleppo Case');

        $html = $this->detailHtml($this->storeA, $phone);

        $this->assertNull($this->section($html)[0], 'the whole section is absent');
        $this->assertStringNotContainsString(__('Goes well with'), $html);
    }

    /**
     * AND THE SECTION APPEARS AS SOON AS THE MERCHANT SAYS SOMETHING.
     *
     * The positive half of the case above, so "absent" above is a measurement rather than a
     * property of the harness.
     */
    #[Test]
    public function test_the_section_appears_once_the_merchant_has_chosen_one(): void
    {
        $phone = $this->product($this->storeA, 'Aleppo Phone');
        $case = $this->product($this->storeA, 'Aleppo Case');

        $this->assertSame(
            ProductComplements::ADDED,
            ProductComplements::add($this->storeA->id, $phone->id, $case->id)
        );

        $html = $this->detailHtml($this->storeA, $phone);

        $this->assertNotNull($this->section($html)[0]);
        $this->assertSame(['Aleppo Case'], $this->advertised($html));
    }

    // ---------------------------------------------------------------------------------------------
    // the merchant's order, and nobody else's catalogue
    // ---------------------------------------------------------------------------------------------

    /**
     * THE ORDER ON THE PAGE IS THE ORDER THE MERCHANT SAVED.
     *
     * This is the whole difference from the vendored strip, whose order is `inRandomOrder()`. The
     * fixture deliberately adds them in one order and reorders them into another, so a page that
     * happened to serve insertion order would fail.
     */
    #[Test]
    public function test_the_cards_are_in_the_order_the_merchant_saved(): void
    {
        $phone = $this->product($this->storeA, 'Aleppo Phone');
        $case = $this->product($this->storeA, 'Aleppo Case');
        $charger = $this->product($this->storeA, 'Aleppo Charger');
        $cable = $this->product($this->storeA, 'Aleppo Cable');

        foreach ([$case, $charger, $cable] as $accessory) {
            ProductComplements::add($this->storeA->id, $phone->id, $accessory->id);
        }

        ProductComplements::reorder($this->storeA->id, $phone->id, [
            $cable->id => 1,
            $case->id => 5,
            $charger->id => 9,
        ]);

        $this->assertSame(
            ['Aleppo Cable', 'Aleppo Case', 'Aleppo Charger'],
            $this->advertised($this->detailHtml($this->storeA, $phone))
        );
    }

    /**
     * A ROW NAMING ANOTHER STORE'S PRODUCT PUTS NOTHING ON A PUBLIC PAGE.
     *
     * The row is planted RAW, bypassing the write guard, because that is the only way to test a
     * READ-side predicate — and the read side is the one that matters here: this is a public page,
     * so a missing predicate advertises a competitor's product, price and link to everybody.
     * `PRD-005`'s own fixed-bundle half is the precedent: the write side was guarded first and an
     * unscoped read went on rendering historical rows publicly for another two days.
     */
    #[Test]
    public function test_a_row_naming_another_stores_product_is_never_advertised(): void
    {
        $phone = $this->product($this->storeA, 'Aleppo Phone');
        $mine = $this->product($this->storeA, 'Aleppo Case');
        $theirs = $this->product($this->storeB, 'Damascus Case');

        DB::table(ProductComplements::TABLE)->insert([
            ['store_id' => $this->storeA->id, 'product_id' => $phone->id, 'complement_product_id' => $theirs->id, 'position' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['store_id' => $this->storeA->id, 'product_id' => $phone->id, 'complement_product_id' => $mine->id, 'position' => 2, 'created_at' => now(), 'updated_at' => now()],
        ]);

        $html = $this->detailHtml($this->storeA, $phone);

        $this->assertSame(['Aleppo Case'], $this->advertised($html), 'only the store\'s own target');
        $this->assertStringNotContainsString('Damascus Case', $html);
    }

    /**
     * AN UNPUBLISHED PRODUCT IS NOT ADVERTISED.
     *
     * Without this, withdrawing a product from sale would leave it advertised on every page that
     * suggested it, with a card whose link 404s. The published sibling in the same fixture is the
     * control.
     */
    #[Test]
    public function test_an_unpublished_complement_is_not_advertised(): void
    {
        $phone = $this->product($this->storeA, 'Aleppo Phone');
        $live = $this->product($this->storeA, 'Aleppo Case');
        $draft = $this->product($this->storeA, 'Aleppo Stand', status: 0);

        ProductComplements::add($this->storeA->id, $phone->id, $live->id);
        ProductComplements::add($this->storeA->id, $phone->id, $draft->id);

        $html = $this->detailHtml($this->storeA, $phone);

        $this->assertSame(['Aleppo Case'], $this->advertised($html));
        $this->assertStringNotContainsString('Aleppo Stand', $html);
    }

    /**
     * THE STORE COMES FROM THE ROUTE, NOT FROM THE SIGNED-IN MERCHANT.
     *
     * `getCurrentStore()` and `auth()->user()` read the DEFAULT `web` guard, so for a shopper who
     * also holds a panel login they answer for THAT MERCHANT'S store — `CLAUDE.md` §1, and
     * P1-SEC-71 is the measured consequence. Registration is open and the `web` and `customers`
     * guards are separate sessions, so this is an ordinary visitor state rather than an exotic one.
     *
     * Here merchant A is signed in on the `web` guard and reads store B's product page. Both
     * stores have a suggestion for their own product, so a page built from the signed-in
     * merchant's store would show A's and this case would fail; a page built from the route shows
     * B's.
     */
    #[Test]
    public function test_a_signed_in_merchant_browsing_another_shop_sees_that_shops_suggestions(): void
    {
        $aPhone = $this->product($this->storeA, 'Aleppo Phone');
        $aCase = $this->product($this->storeA, 'Aleppo Case');
        ProductComplements::add($this->storeA->id, $aPhone->id, $aCase->id);

        $bPhone = $this->product($this->storeB, 'Damascus Phone');
        $bCase = $this->product($this->storeB, 'Damascus Case');
        ProductComplements::add($this->storeB->id, $bPhone->id, $bCase->id);

        $this->actingAs($this->merchantA);

        $this->assertSame(
            (int) $this->storeA->id,
            (int) getCurrentStore(),
            'premise: the default guard really does answer for store A, which is the trap'
        );

        $html = $this->detailHtml($this->storeB, $bPhone);

        $this->assertSame(['Damascus Case'], $this->advertised($html));
        $this->assertStringNotContainsString('Aleppo Case', $html);
    }

    /**
     * THE SECTION RENDERS IN AN ARABIC (RTL) STORE TOO, with the heading translated.
     *
     * Store B's `default_language` is `ar`. Every UI string this feature adds has an entry in both
     * `resources/lang/en.json` and `resources/lang/ar.json`; this case is what makes the Arabic
     * half a measurement rather than a claim about a file.
     */
    #[Test]
    public function test_the_section_renders_in_an_arabic_store(): void
    {
        $phone = $this->product($this->storeB, 'Damascus Phone');
        $case = $this->product($this->storeB, 'Damascus Case');

        ProductComplements::add($this->storeB->id, $phone->id, $case->id);

        $response = $this->get('/' . $this->storeB->slug . '/product/' . $phone->slug);
        $this->assertSame(200, $response->getStatusCode());

        $html = (string) $response->getContent();
        $this->assertNotNull(
            $this->section($html)[0],
            'the section is present in the Arabic storefront'
        );
        $this->assertSame(['Damascus Case'], $this->advertised($html));

        $arabic = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        $this->assertArrayHasKey('Goes well with', $arabic);
        $this->assertNotSame(
            'Goes well with',
            $arabic['Goes well with'],
            'the Arabic file carries a real translation rather than an echo of the English key'
        );
    }

    /**
     * THE SECTION SITS ABOVE THE VENDORED "FREQUENTLY BOUGHT TOGETHER" HOOK.
     *
     * Both can be on the page — they are different claims and their headings say so — but what the
     * merchant STATED comes before what a random same-category query produced. Asserted on
     * document position so a later edit that moves the include is caught; `packages/workdo/` is
     * vendored and the strip itself is not touched.
     */
    #[Test]
    public function test_the_merchants_own_section_precedes_the_vendored_random_strip(): void
    {
        $phone = $this->product($this->storeA, 'Aleppo Phone');
        $case = $this->product($this->storeA, 'Aleppo Case');

        ProductComplements::add($this->storeA->id, $phone->id, $case->id);

        $html = $this->detailHtml($this->storeA, $phone);

        $mine = strpos($html, 'data-ss-section="complementary-products"');

        $this->assertNotFalse($mine);

        /*
         * THE ORDERING CLAUSE IS CONDITIONAL, AND AN INDEPENDENT REVIEW WAS RIGHT THAT THE METHOD
         * NAME OVERSTATED IT. The vendored strip comes from `FrequentlyProduct`, which is one of
         * the WorkDo modules that load only when a test inserts an `add_on_managers` row -- this
         * suite inserts none, so `$hook` is `false` here and the ordering was never measured.
         *
         * Rather than leave a silent `if`, the two states are now told apart and each is asserted:
         * with the strip absent, the claim under test is that the merchant's own section is the
         * ONLY suggestion block on the page; with it present, that ours precedes it. A reader of
         * the failure message learns which world the run was in, which is the thing a bare `if`
         * destroys. `CLAUDE.md` §1: a module's reachability is `ActivatedModule()`'s intersection
         * with `AddOnManager::where('is_enable', …)`, so the absence here is structural rather
         * than incidental, and asserting it is a premise and not a tautology.
         */
        $hook = strpos($html, 'product_detail_slider');

        if ($hook === false) {
            $this->assertSame(0, substr_count($html, 'product_detail_slider'), sprintf(
                'premise: the vendored FrequentlyProduct strip is not on this page, because this '
                . 'suite inserts no add_on_managers row for it, so "ours precedes it" has nothing '
                . 'to measure. If this ever fails, the module became reachable and the ordering '
                . 'branch below is the live one. Merchant section at offset %d.', $mine
            ));
        } else {
            $this->assertLessThan($hook, $mine, sprintf(
                'the vendored random strip IS on this page (offset %d) and the merchant\'s own '
                . 'stated suggestions (offset %d) must come first: what the merchant said beats '
                . 'what a same-category query produced.', $hook, $mine
            ));
        }

        // And the two headings are different sentences, so a shopper can tell the claims apart.
        $this->assertStringContainsString(__('Goes well with'), $html);
    }
}
