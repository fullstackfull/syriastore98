<?php

namespace Tests\Feature\Storefront;

use App\Models\Blog;
use App\Models\Category;
use App\Models\Page;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Support\Storefront\StorefrontSitemapContents;
use App\Support\Storefront\StorefrontVisibility;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * THE MERCHANT'S COUNTS ARE THE DOCUMENT'S COUNTS.  `P03-MP-01` / `GAP-117`.
 * =================================================================================================
 *
 * `StorefrontVisibility` tells a merchant how many URLs their sitemap publishes. The figure would
 * be worthless — worse, misleading — if it were computed from predicates beside the ones the
 * document is built from, which is the duplicated-figure hazard CLAUDE.md records twice over. So
 * both readers call `StorefrontSitemapContents` and this file closes the loop by FETCHING THE REAL
 * ROUTE and counting the `<url>` elements in what a crawler receives.
 *
 * THE DRIFT CASE IS THE WHOLE FILE. An assertion that the panel reports 42 and the document
 * contains 42 is only worth something if a change to one predicate moves one figure and not the
 * other — so the fixture deliberately contains a row of every kind that each predicate excludes (a
 * draft page, a slugless category, an inactive product, a module-typed product) and a second
 * store's rows, and the totals are asserted to be EQUAL rather than each asserted against a
 * literal.
 *
 * THE CAP IS EXERCISED AS ARITHMETIC, NOT THROUGH THE ROUTE. Proving truncation against the real
 * `StorefrontSeo::SITEMAP_MAX_URLS` would need fifty thousand rows in a fixture, so `allocate()`
 * is a pure function of the counts and the cap and is driven at a cap of 10. That is the honest
 * split: the sequence that decides which rows survive is tested, the fifty-thousand-row document
 * is not manufactured.
 */
class StorefrontSitemapContentsTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private Store $other;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->makeStore('contents-a');
        $this->other = $this->makeStore('contents-b');

        $this->seedContent($this->store, 'a');
        $this->seedContent($this->other, 'b');
    }

    private function makeStore(string $slug): Store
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
            'is_active' => 1,
            'default_language' => 'en',
        ]);

        $merchant->current_store = $store->id;
        $merchant->save();

        return $store;
    }

    /**
     * One row of every kind that IS published, and one of every kind each predicate excludes. The
     * exclusions are what make the equality assertion below load-bearing.
     */
    private function seedContent(Store $store, string $tag): void
    {
        Category::forceCreate([
            'name' => 'Listed ' . $tag,
            'slug' => 'listed-cat-' . $tag,
            'status' => 1,
            'store_id' => $store->id,
        ]);

        Category::forceCreate([
            'name' => 'Hidden ' . $tag,
            'slug' => 'hidden-cat-' . $tag,
            'status' => 0,
            'store_id' => $store->id,
        ]);

        $this->makeProduct($store, 'Listed product ' . $tag, 'listed-product-' . $tag);
        $this->makeProduct($store, 'Inactive product ' . $tag, 'inactive-product-' . $tag, 0);
        $this->makeProduct($store, 'Module product ' . $tag, 'module-product-' . $tag, 1, 'digital');

        Blog::forceCreate([
            'title' => 'Article ' . $tag,
            'slug' => 'article-' . $tag,
            'short_description' => 'A short description.',
            'content' => '<p>Body.</p>',
            'store_id' => $store->id,
        ]);

        Page::forceCreate([
            'page_name' => 'Published page ' . $tag,
            'page_slug' => 'published-page-' . $tag,
            'page_content' => '<p>Body.</p>',
            'page_status' => 1,
            'store_id' => $store->id,
        ]);

        Page::forceCreate([
            'page_name' => 'Draft page ' . $tag,
            'page_slug' => 'draft-page-' . $tag,
            'page_content' => '<p>Body.</p>',
            'page_status' => 0,
            'store_id' => $store->id,
        ]);
    }

    private function makeProduct(
        Store $store,
        string $name,
        string $slug,
        int $status = 1,
        ?string $productType = null
    ): Product {
        return Product::forceCreate([
            'name' => $name,
            'slug' => $slug,
            'status' => $status,
            'product_type' => $productType,
            'track_stock' => 0,
            'price' => 10,
            'sale_price' => 10,
            'variant_product' => 0,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
    }

    /** @return array<int,string> every `<loc>` the document carries */
    private function documentLocations(Store $store): array
    {
        $response = $this->get('/' . $store->slug . '/sitemap.xml');

        $this->assertSame(200, $response->getStatusCode(), 'the sitemap route did not answer');

        preg_match_all('#<loc>(.*?)</loc>#', (string) $response->getContent(), $m);

        return $m[1];
    }

    #[Test]
    public function test_the_panels_total_equals_the_number_of_urls_the_document_publishes(): void
    {
        $locations = $this->documentLocations($this->store);

        $this->assertNotEmpty($locations, 'premise: the document is empty, so nothing is compared');

        $this->assertSame(
            count($locations),
            StorefrontVisibility::for($this->store)->publishedTotal(),
            'the merchant is shown a number of URLs the document does not contain'
        );
    }

    #[Test]
    public function test_every_kind_is_counted_as_the_document_lists_it(): void
    {
        $locations = $this->documentLocations($this->store);
        $counts = StorefrontVisibility::for($this->store)->publishedCounts();

        $this->assertSame(
            count(StorefrontSitemapContents::PAGE_ROUTES),
            $counts['pages']
        );

        // Each of these is keyed on the URL SHAPE the document really uses, so a route change moves
        // both sides or neither.
        $matching = static fn (array $all, string $needle): int => count(array_filter(
            $all,
            static fn (string $loc) => str_contains($loc, $needle)
        ));

        $this->assertSame($matching($locations, '/listed-cat-a'), $counts['categories']);
        $this->assertSame($matching($locations, '/listed-product-a'), $counts['products']);
        $this->assertSame($matching($locations, '/article-a'), $counts['articles']);
        $this->assertSame($matching($locations, '/published-page-a'), $counts['custom_pages']);

        $this->assertSame(1, $counts['categories']);
        $this->assertSame(1, $counts['products']);
        $this->assertSame(1, $counts['articles']);
        $this->assertSame(1, $counts['custom_pages']);
    }

    /**
     * THE TENANCY CASE. `Product`, `Category`, `Blog` and `Page` add no predicate for any
     * principal — the first two carry `StoreScope` and are absent from `scoped_models`, the last
     * two carry no scope at all — so the explicit `store_id` in each builder is the entire control.
     * Removing any one of them would make this store's panel count the other store's rows and its
     * document publish the other store's URLs.
     */
    #[Test]
    public function test_neither_the_counts_nor_the_document_reach_another_store(): void
    {
        foreach ($this->documentLocations($this->store) as $loc) {
            $this->assertStringNotContainsString('-b', $loc, 'the document reached store B');
        }

        $this->assertSame(
            StorefrontVisibility::for($this->store)->publishedCounts(),
            StorefrontVisibility::for($this->other)->publishedCounts(),
            'premise: the two stores hold the same shape of content, so a difference here would be'
            . ' a fixture problem rather than a leak'
        );

        $this->makeProduct($this->other, 'Extra for B', 'extra-for-b');

        $this->assertSame(
            1,
            StorefrontVisibility::for($this->store)->publishedCounts()['products'],
            'a product added to store B changed store A\'s count'
        );

        $this->assertSame(
            2,
            StorefrontVisibility::for($this->other)->publishedCounts()['products'],
            'premise: the new row is not being counted for its own store either'
        );
    }

    /**
     * The cap's arithmetic, at a cap small enough to exercise. The ORDER is what is being asserted:
     * pages first, then categories, products, articles and custom pages, which is the sequence the
     * document is written in and therefore which content is lost when a catalogue overflows.
     */
    #[Test]
    public function test_the_cap_truncates_in_the_order_the_document_is_written(): void
    {
        $available = [
            'pages' => 3,
            'categories' => 4,
            'products' => 100,
            'articles' => 5,
            'custom_pages' => 6,
        ];

        $this->assertSame(
            ['pages' => 3, 'categories' => 4, 'products' => 3, 'articles' => 0, 'custom_pages' => 0],
            StorefrontSitemapContents::allocate($available, 10)
        );

        $this->assertSame(
            $available,
            StorefrontSitemapContents::allocate($available, 1000),
            'nothing may be dropped while there is room'
        );

        $this->assertSame(
            ['pages' => 0, 'categories' => 0, 'products' => 0, 'articles' => 0, 'custom_pages' => 0],
            StorefrontSitemapContents::allocate($available, 0)
        );
    }

    /**
     * THE CAP IS CUMULATIVE, NOT PER KIND — and this case exists because the first version of
     * `entriesFor()` got that wrong in a way no test in the suite could see.
     *
     * It computed the room left with `static fn (): int => $cap - count($entries)`, and a PHP arrow
     * function captures by VALUE at creation, so every call answered the figure from before any
     * content was appended. `allocate()`'s arithmetic was right and the drift case above compares
     * the two only BELOW the cap, where nothing is truncated either way, so both stayed green
     * against a document that would have overflowed the protocol's limit and been rejected whole.
     *
     * Driving the real method at a cap of 10 is what closes it, and it is also the only place where
     * `availableCounts()` and `publishedCounts()` DIFFER — which is why the panel's own mutation
     * battery could declare its one survivor honestly instead of guessing.
     */
    #[Test]
    public function test_the_document_enforces_the_cap_cumulatively_and_not_per_kind(): void
    {
        /* Nine extra products and three extra categories, so every kind has rows to lose and the
           overflow cannot be attributed to one of them. */
        for ($i = 0; $i < 9; $i++) {
            $this->makeProduct($this->store, 'Capped product ' . $i, 'capped-product-' . $i);
        }

        for ($i = 0; $i < 3; $i++) {
            Category::forceCreate([
                'name' => 'Capped category ' . $i,
                'slug' => 'capped-cat-' . $i,
                'status' => 1,
                'store_id' => $this->store->id,
            ]);
        }

        $available = StorefrontSitemapContents::availableCounts($this->store);

        $this->assertGreaterThan(
            10,
            array_sum($available),
            'premise: the fixture does not exceed the cap being tested'
        );

        $entries = StorefrontSitemapContents::entriesFor($this->store, 10);

        $this->assertCount(
            10,
            $entries,
            'the document carries more URLs than the cap, which the sitemaps protocol rejects whole'
        );

        $byKind = [];

        foreach ($entries as $entry) {
            $byKind[$entry['kind']] = ($byKind[$entry['kind']] ?? 0) + 1;
        }

        $this->assertSame(
            array_filter(StorefrontSitemapContents::allocate($available, 10)),
            array_filter($byKind),
            'the document and the arithmetic the merchant is shown disagree about what is published'
        );

        $this->assertSame(
            StorefrontSitemapContents::allocate($available, 10),
            StorefrontSitemapContents::publishedCounts($this->store, 10),
            'the counts do not honour the cap they are given'
        );

        $this->assertNotSame(
            $available,
            StorefrontSitemapContents::publishedCounts($this->store, 10),
            'premise: available and published are equal here, so this case proves nothing'
        );

        /* THE MERCHANT'S OWN SUMMARY, through the same seam. `isTruncated()` had never answered
           TRUE in any test before this: below the cap there is nothing to truncate, so the panel's
           warning branch and these two figures were unexercised by construction. */
        $truncated = StorefrontVisibility::for($this->store, 10);

        $this->assertTrue($truncated->isTruncated());
        $this->assertSame(10, $truncated->publishedTotal());
        $this->assertSame(array_sum($available) - 10, $truncated->truncatedCount());
        $this->assertSame(10, $truncated->cap());

        $within = StorefrontVisibility::for($this->store);

        $this->assertFalse(
            $within->isTruncated(),
            'the same store is reported as truncated against the real cap, which it is nowhere near'
        );
    }

    #[Test]
    public function test_a_store_within_the_cap_is_not_reported_as_truncated(): void
    {
        $visibility = StorefrontVisibility::for($this->store);

        $this->assertFalse($visibility->isTruncated());
        $this->assertSame(0, $visibility->truncatedCount());
    }
}
