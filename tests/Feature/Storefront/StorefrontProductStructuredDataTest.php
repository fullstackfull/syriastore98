<?php

namespace Tests\Feature\Storefront;

use App\Models\Category;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * P03-MP-01 — `Product` STRUCTURED DATA, AND THE INDEXING DIRECTIVE THAT GOES WITH IT.
 * =================================================================================================
 *
 * THE OBLIGATION. The owner-approved plan's Phase 03 bullet — `master-plan/
 * MASTER-PRODUCT-PLAN-v1.0-BASE.md`, section `03-B` تجربة العميل, decision family
 * `CUST-001`…`CUST-008`, last bullet — is five words: SEO, indexing, performance, images,
 * **structured data**. `GAP-117` built the `Organization` half and declared the `Product` half
 * out of scope **for a reason that this file tests rather than repeats**:
 *
 *     "A `Product` block is only useful with `offers`, and a marked-up price that disagrees with
 *      the displayed one is a commercial misrepresentation rather than a markup bug. […] It needs
 *      the price to come from ONE place first."
 *
 * The premise was right and the conclusion was avoidable. The displayed price DOES come from one
 * place: `front_end/hooks/product_price.blade.php` (one copy, no theme overrides it — measured)
 * renders `Product::ProductPrice($slug, $id, $variant_id, $base)`, and `$base` is the hook's own
 * two-branch choice between `sale_price` and `price`. So the remedy is not a refactor of the money
 * path — which this package must not touch — but an **asserted agreement**: the structured data
 * calls the SAME `Product::ProductPrice()` with the SAME base, and
 * `test_the_marked_up_price_is_the_price_the_shop_displays` parses the number out of the rendered
 * `.product_final_price` and compares it. If the hook's branch is ever changed, the test fails
 * instead of the markup silently lying to a crawler.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SECOND FINDING, AND IT IS A LEAK RATHER THAN A MARKUP GAP.
 *
 * `page.product` is in `StorefrontSeo::INDEXABLE_ROUTES`, and `HomeController::product_detail()`
 * resolves its product with `where('slug', …)->where('store_id', …)` and **no `status`
 * predicate** — so an UNPUBLISHED product has a live, publicly reachable detail page that was
 * served `<meta name="robots" content="index, follow">`. Meanwhile `SitemapController` filters
 * `status = 1`, so the two surfaces of the same feature disagreed: the sitemap withheld the URL
 * and the page invited the crawler in. A merchant who unpublishes a product has withdrawn it from
 * their shop; a search engine publishing it anyway is the product contradicting them.
 *
 * This change does NOT add a `status` predicate to the read. That read is inside the 26 the
 * `J36` owner decision covers (`CUST-003`), and an order already placed must still resolve its
 * product after the merchant unpublishes it. A `noindex` directive changes no query, no response
 * body and no shopper's experience: it changes one meta attribute. The same reasoning applies to
 * `product_type`, which every storefront LISTING filters to null while `product_detail` does not.
 *
 * -------------------------------------------------------------------------------------------------
 * TENANCY. `Product` carries `StoreScope` and is **absent from `config/tenancy.php`'s
 * `scoped_models`**, so `StoreScope::isActiveFor()` short-circuits and the scope adds NO predicate
 * for any principal — `getGlobalScopes()` answering `[StoreScope]` is the wrong question to ask.
 * CLAUDE.md records this as the S19 cross-tenant stock drain. A `Product::where('slug', …)->first()`
 * here would have published store A's product name, price and availability inside store B's
 * `<head>` the moment the two stores shared a product slug.
 * `test_a_shared_product_slug_never_marks_up_the_other_stores_product` is the case that reddens if
 * the `store_id` predicate is removed, and it is driven with a slug that really is shared.
 */
class StorefrontProductStructuredDataTest extends TestCase
{
    use RefreshDatabase;

    private Store $storeA;

    private Store $storeB;

    private User $merchantA;

    private User $merchantB;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        [$this->merchantA, $this->storeA] = $this->makeTenant('Aleppo Soap House', 'ld-store-a', 'en');
        [$this->merchantB, $this->storeB] = $this->makeTenant('Damascene Brocade', 'ld-store-b', 'ar');
    }

    /** @return array{0: User, 1: Store} */
    private function makeTenant(string $name, string $slug, string $language): array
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
            'name' => $name,
            'email' => 'store-' . $slug . '@example.test',
            'slug' => $slug,
            'theme_id' => 'stylique',
            'created_by' => $merchant->id,
            'is_active' => 1,
            'default_language' => $language,
        ]);

        $merchant->current_store = $store->id;
        $merchant->save();

        return [$merchant, $store];
    }

    private function product(Store $store, User $merchant, array $overrides = []): Product
    {
        $category = Category::forceCreate([
            'name' => 'Soap ' . $store->slug,
            'slug' => 'soap-' . $store->slug,
            'store_id' => $store->id,
            'status' => 1,
        ]);

        return Product::forceCreate(array_merge([
            'name' => 'Laurel Soap Bar',
            'slug' => 'laurel-soap-bar',
            'price' => 120.00,
            'sale_price' => 90.00,
            'product_stock' => 7,
            'track_stock' => 0,
            'variant_product' => 0,
            'status' => 1,
            'stock_status' => 'in_stock',
            'category_id' => $category->id,
            'average_rating' => 4,
            'store_id' => $store->id,
            'created_by' => $merchant->id,
        ], $overrides));
    }

    // ---------------------------------------------------------------------------------------------
    // the oracles — the DOM, never a substring. The question is what a crawler PARSES.
    // ---------------------------------------------------------------------------------------------

    private function document(string $html): \DOMXPath
    {
        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new \DOMXPath($document);
    }

    /** @return array<int,array<string,mixed>> every ld+json block on the page, decoded */
    private function jsonLdOf(string $html): array
    {
        $blocks = [];

        foreach ($this->document($html)->query('//script[@type="application/ld+json"]') as $element) {
            $decoded = json_decode($element->textContent, true);
            $this->assertIsArray(
                $decoded,
                'An ld+json block did not decode as JSON, so a crawler reads nothing: '
                . $element->textContent
            );
            $blocks[] = $decoded;
        }

        return $blocks;
    }

    /** @return array<string,mixed>|null the one `Product` node, or null */
    private function productNodeOf(string $html): ?array
    {
        foreach ($this->jsonLdOf($html) as $block) {
            if (($block['@type'] ?? null) === 'Product') {
                return $block;
            }
        }

        return null;
    }

    private function robotsOf(string $html): ?string
    {
        foreach ($this->document($html)->query('//meta[@name="robots"]') as $element) {
            return trim($element->getAttribute('content'));
        }

        return null;
    }

    private function detailHtml(Store $store, Product $product): string
    {
        $response = $this->get('/' . $store->slug . '/product/' . $product->slug);

        $this->assertSame(200, $response->getStatusCode(), sprintf(
            '/%s/product/%s answered %d. A redirect that has been followed is also a page, so '
            . 'anything read from a non-200 here is a reading of some other screen.',
            $store->slug, $product->slug, $response->getStatusCode()
        ));

        return (string) $response->getContent();
    }

    /** The number the shop itself prints, parsed out of the price hook's own element. */
    private function displayedFinalPrice(string $html): float
    {
        $nodes = $this->document($html)->query('//*[contains(@class, "product-price-amount")]'
            . '//*[contains(@class, "product_final_price")]');

        $this->assertGreaterThan(0, $nodes->length,
            'The product detail page rendered no `.product_final_price` inside '
            . '`.product-price-amount`, so there is no displayed price to compare the markup '
            . 'against and this test would otherwise pass by measuring nothing.');

        $text = trim($nodes->item(0)->textContent);

        /* Strip the currency symbol and the thousands separator the formatter inserted; what is
           left is the figure. `preg_replace` and not a cast: `(float) '$1,162.50'` is 0.0. */
        $digits = preg_replace('/[^0-9.]/', '', str_replace(',', '', $text));

        $this->assertNotSame('', (string) $digits,
            "The displayed price element held no digits: '{$text}'");

        return (float) $digits;
    }

    /*
    |--------------------------------------------------------------------------
    | 1 — the block exists, and says the things a Product node must say
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function test_a_published_products_page_carries_a_product_node_naming_that_product(): void
    {
        $product = $this->product($this->storeA, $this->merchantA);

        $node = $this->productNodeOf($this->detailHtml($this->storeA, $product));

        $this->assertNotNull($node,
            'A published product detail page emitted no `Product` structured data at all, so the '
            . 'plan bullet\'s "البيانات المنظمة" is delivered for the shop and not for the thing '
            . 'the shop sells.');

        $this->assertSame('https://schema.org', $node['@context'] ?? null);
        $this->assertSame('Laurel Soap Bar', $node['name'] ?? null);
        $this->assertSame(
            route('page.product', [$this->storeA->slug, $product->slug]),
            $node['url'] ?? null,
            'The Product node\'s url must be the page\'s own canonical URL, or a crawler is told '
            . 'the product lives somewhere else.'
        );
    }

    #[Test]
    public function test_the_offer_states_a_price_a_currency_and_availability(): void
    {
        $product = $this->product($this->storeA, $this->merchantA);

        $node = $this->productNodeOf($this->detailHtml($this->storeA, $product));
        $offer = $node['offers'] ?? null;

        $this->assertIsArray($offer,
            'The Product node carries no `offers`. Google\'s product rich result requires one, '
            . 'and a Product block without a price is the half that is no use.');

        $this->assertSame('Offer', $offer['@type'] ?? null);
        $this->assertSame('USD', $offer['priceCurrency'] ?? null,
            'The offer currency must be the store\'s own ISO code from `defult_currancy`, not a '
            . 'hard-coded one.');
        $this->assertSame('https://schema.org/InStock', $offer['availability'] ?? null);
        $this->assertArrayHasKey('price', $offer);
    }

    /*
    |--------------------------------------------------------------------------
    | 2 — the marked-up price IS the displayed price. The whole reason this was deferred.
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function test_the_marked_up_price_is_the_price_the_shop_displays(): void
    {
        $product = $this->product($this->storeA, $this->merchantA);

        $html = $this->detailHtml($this->storeA, $product);
        $node = $this->productNodeOf($html);

        $this->assertNotNull($node, 'No Product node to compare.');

        $this->assertSame(
            round($this->displayedFinalPrice($html), 2),
            round((float) ($node['offers']['price'] ?? -1), 2),
            'THE MARKED-UP PRICE AND THE DISPLAYED PRICE DISAGREE. That is a commercial '
            . 'misrepresentation rather than a markup bug, and it is exactly the risk that kept '
            . 'this block out of GAP-117. Both must come from `Product::ProductPrice()` with the '
            . 'same base, which is the hook view\'s choice between `sale_price` and `price`.'
        );
    }

    #[Test]
    public function test_a_product_with_no_sale_price_marks_up_its_full_price(): void
    {
        $product = $this->product($this->storeA, $this->merchantA, ['sale_price' => 0]);

        $html = $this->detailHtml($this->storeA, $product);
        $node = $this->productNodeOf($html);

        $this->assertNotNull($node);
        $this->assertSame(
            round($this->displayedFinalPrice($html), 2),
            round((float) ($node['offers']['price'] ?? -1), 2),
            'With no sale price the hook renders `price`; the markup must follow the same branch.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 3 — availability, and the case where no price may be claimed at all
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function test_an_out_of_stock_product_says_out_of_stock(): void
    {
        $product = $this->product($this->storeA, $this->merchantA, [
            'stock_status' => 'out_of_stock',
            'track_stock' => 0,
        ]);

        $node = $this->productNodeOf($this->detailHtml($this->storeA, $product));

        $this->assertNotNull($node);
        $this->assertSame('https://schema.org/OutOfStock', $node['offers']['availability'] ?? null,
            'The page itself prints "Out of Stock" for this product, so the markup claiming '
            . 'InStock would contradict the page a crawler is reading it from.');
    }

    #[Test]
    public function test_a_variant_product_marks_up_no_offer_at_all(): void
    {
        $product = $this->product($this->storeA, $this->merchantA, ['variant_product' => 1]);

        /* THE WHOLE VARIANT FIXTURE IS PART OF THE CASE. A `variant_product = 1` row with no
           attribute, no options and no `product_variants` renders HTTP 500 —
           `front_end/common/product/variant.blade.php` iterates a null `$variant` — so without
           these rows this test would be reading an error page and reporting "no offers" for
           entirely the wrong reason. Built the way `VariantOptionsRenderTest` builds it. */
        $attributeId = (int) \Illuminate\Support\Facades\DB::table('product_attributes')->insertGetId([
            'name' => 'Size', 'slug' => 'size', 'store_id' => $this->storeA->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        foreach (['S' => 0, 'M' => 1, 'L' => 2] as $term => $order) {
            \Illuminate\Support\Facades\DB::table('product_attribute_options')->insert([
                'attribute_id' => $attributeId, 'terms' => $term, 'order' => $order,
                'store_id' => $this->storeA->id, 'created_at' => now(), 'updated_at' => now(),
            ]);

            \Illuminate\Support\Facades\DB::table('product_variants')->insert([
                'product_id' => $product->id, 'variant' => $term,
                'sku' => 'SOAP-' . $term, 'price' => 90, 'stock' => 5,
                'store_id' => $this->storeA->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        /* Through Eloquent, so the `Cachable` flush happens: a raw `DB::table()` update would
           leave the page reading the pre-write row (CLAUDE.md, three measured false readings). */
        $product->product_attribute = json_encode([[
            'attribute_id' => (string) $attributeId,
            'values' => ['S', 'M', 'L'],
            'visible_attribute_' . $attributeId => 1,
            'for_variation_' . $attributeId => 1,
        ]]);
        $product->save();

        $node = $this->productNodeOf($this->detailHtml($this->storeA, $product));

        $this->assertNotNull($node,
            'A variant product still has a name and a URL worth describing.');

        $this->assertArrayNotHasKey('offers', $node,
            'THE PRICE HOOK RENDERS A LITERAL ZERO FOR A VARIANT PRODUCT '
            . '(`product_price.blade.php`, the `variant_product != 0` arm), because the real '
            . 'figure arrives by AJAX when a variant is chosen. Marking up either that zero or a '
            . 'recomputed range would publish a price the first paint does not show, so no offer '
            . 'is claimed.');
    }

    /*
    |--------------------------------------------------------------------------
    | 4 — the indexing directive: an unpublished product is not a published page
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function test_an_unpublished_products_page_is_withheld_from_the_index(): void
    {
        $product = $this->product($this->storeA, $this->merchantA, ['status' => 0]);

        $html = $this->detailHtml($this->storeA, $product);

        $this->assertSame('noindex, follow', $this->robotsOf($html),
            'AN UNPUBLISHED PRODUCT HAS A LIVE, PUBLICLY REACHABLE DETAIL PAGE — '
            . '`product_detail()` has no `status` predicate — and it was served `index, follow` '
            . 'while `SitemapController` withheld the same URL. A merchant who unpublishes a '
            . 'product has withdrawn it; the search index must not keep publishing it.');
    }

    #[Test]
    public function test_an_unpublished_products_page_marks_up_no_product_node(): void
    {
        $product = $this->product($this->storeA, $this->merchantA, ['status' => 0]);

        $this->assertNull(
            $this->productNodeOf($this->detailHtml($this->storeA, $product)),
            'Structured data is only emitted on an indexable page, so an unpublished product must '
            . 'describe itself to nobody.'
        );
    }

    #[Test]
    public function test_a_module_owned_product_kind_is_withheld_from_the_index(): void
    {
        $product = $this->product($this->storeA, $this->merchantA, ['product_type' => 'digital']);

        $this->assertSame('noindex, follow',
            $this->robotsOf($this->detailHtml($this->storeA, $product)),
            'Every host storefront LISTING filters `product_type` to null; `product_detail` does '
            . 'not, so these are reachable by direct URL only. A sitemap must claim what the shop '
            . 'claims, and so must a robots directive.');
    }

    #[Test]
    public function test_a_published_products_page_is_still_indexable(): void
    {
        $product = $this->product($this->storeA, $this->merchantA);

        $this->assertSame('index, follow',
            $this->robotsOf($this->detailHtml($this->storeA, $product)),
            'The withholding must be narrow. A published product is a store\'s public content and '
            . 'a `noindex` here would remove every product page from the index.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | 5 — tenancy. `Product` is NOT in `scoped_models`, so the predicate is the whole control.
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function test_a_shared_product_slug_never_marks_up_the_other_stores_product(): void
    {
        /* THE OTHER STORE'S ROW IS INSERTED FIRST, AND THAT ORDERING IS THE WHOLE TEST.
           Written the other way round this case PASSED WITH THE `store_id` PREDICATE REMOVED —
           measured, as mutation 1 of `mutate-p03-mp01-product-ld.py`, which reported SURVIVED
           until this comment's change. A predicate-less `Product::where('slug', …)->first()`
           returns the LOWEST id, so with store B's row created first the unprotected query
           happened to return the right product and the test proved nothing. */
        $theirs = $this->product($this->storeA, $this->merchantA, [
            'name' => 'Somebody Elses Product',
            'slug' => 'shared-slug',
            'price' => 7.00,
            'sale_price' => 0,
        ]);

        $mine = $this->product($this->storeB, $this->merchantB, [
            'name' => 'بروكار دمشقي',
            'slug' => 'shared-slug',
            'price' => 500.00,
            'sale_price' => 0,
        ]);

        $node = $this->productNodeOf($this->detailHtml($this->storeB, $mine));

        $this->assertNotNull($node);
        $this->assertSame('بروكار دمشقي', $node['name'] ?? null, sprintf(
            'Store B\'s page marked up store A\'s product (id %d). `Product` carries `StoreScope` '
            . 'and is ABSENT from `scoped_models`, so the scope adds no predicate for anybody and '
            . 'an explicit `store_id` is the only control there is.',
            $theirs->id
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | 6 — the script body is a different sink from an attribute
    |--------------------------------------------------------------------------
    */

    #[Test]
    public function test_a_product_name_cannot_close_the_script_element(): void
    {
        $product = $this->product($this->storeA, $this->merchantA, [
            'name' => 'Soap</script><script>alert(1)</script>',
        ]);

        $html = $this->detailHtml($this->storeA, $product);

        $this->assertStringNotContainsString('</script><script>alert(1)', $html,
            'A raw `</script>` in a merchant-supplied product name closed the JSON-LD element and '
            . 'spilled the rest into the document as markup. `e()` is the WRONG tool inside '
            . '`<script>`: the HTML parser does not decode entities there. `JSON_HEX_TAG` is what '
            . 'encodes `<` and `>` into valid JSON no HTML parser can read as a tag.');

        $node = $this->productNodeOf($html);

        $this->assertNotNull($node, 'The block must still decode as JSON after escaping.');
        $this->assertSame('Soap</script><script>alert(1)</script>', $node['name'] ?? null,
            'The escaping must round-trip: a crawler should read the real name back.');
    }
}
