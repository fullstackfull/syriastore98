<?php

namespace Tests\Feature\Storefront;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Store;
use App\Models\Testimonial;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `CUST-005` — THE SHOPPER CAN READ THE REVIEWS, NOT JUST THE AVERAGE.
 * =================================================================================================
 *
 * THE GAP. `front_end/pages/product-detail.blade.php` rendered **no per-review surface at all**.
 * Its only rating markup is a five-star block printing `products.average_rating`, and that block is
 * itself commented out (`App\Support\Storefront\StorefrontSeo::productStructuredData()`'s docblock
 * records the same fact from the other side, as its reason for claiming no `aggregateRating`). So a
 * shopper could be told a product scores 4 and could not read one word of why — which is most of
 * what a review system is for, and `CUST-005` («التقييمات الموثقة») asks for *verified* reviews, a
 * clause that cannot mean anything to a shopper who cannot see a review.
 *
 * Everything the badge needs already existed and had no reader: `testimonials.verified_purchase` /
 * `verified_order_id` (`GAP-312`'s migration), `App\Support\Commerce\VerifiedPurchase` (the fact),
 * both storefront writers stamping it, and the merchant DataTable's own badge. The **storefront**
 * was the one surface that never showed it.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THIS ASSERTS THE RENDERED DOM AND NOT THE CONTROLLER'S RETURN
 * -------------------------------------------------------------------------------------------------
 *
 * `CLAUDE.md` §6: two Breeze views in the `<x-*-layout>` shape rendered perfect chrome, HTTP 200 and
 * an **empty content area** in all four combinations, because the WorkDo layouts `@yield` and print
 * no `$slot`. A view that renders nothing still answers 200. Every case below therefore parses the
 * response body with `DOMXPath` and asserts on nodes, and {@see self::detailHtml()} additionally
 * asserts the PRODUCT itself rendered, so "no reviews found" cannot be a reading of some other page.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FIVE WAYS THIS COULD PASS FOR THE WRONG REASON, AND WHAT IS DONE ABOUT EACH
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **`Testimonial` HAS NO GLOBAL SCOPE AND IS NOT IN `scoped_models`** — `CLAUDE.md` §1's "no
 *    scope at all" row, and the mechanism by which `GAP-242` deleted any store's review. A read
 *    keyed on `product_id` alone therefore serves every tenant's rows for a shared product id.
 *    {@see self::test_a_review_of_another_stores_product_row_is_never_rendered} drives exactly that
 *    and is the case that reddens if the `store_id` predicate is dropped.
 *
 * 2. **`testimonials.user_id` POINTS AT TWO DIFFERENT TABLES AND THE MODEL'S OWN RELATION PICKS THE
 *    WRONG ONE.** The storefront writers (`Api\ApiController::product_rating()` and `::add_review()`)
 *    assign a **`customers.id`**; the merchant-panel writer (`TestimonialController::store()`) assigns
 *    a **`users.id`** — the signed-in panel principal's — and until `GAP-335-R1` (2026-12-14) assigned
 *    NOTHING, so every row it had ever written carries the column's migration default of **1**, the
 *    platform operator (`2024_03_19_104643_add_user_id_column_in_testimonials_table.php`; the default
 *    itself is unchanged and those rows still carry it). `Testimonial::UserData()` is
 *    `hasOne(User::class, 'id', 'user_id')` — the **platform users** table, unscoped. The admin API
 *    serves `$Review->UserData->name` off it and served `->email` too until `GAP-335-R1` narrowed the
 *    address to authors of the review's own store, which is the cross-tenant PII read `GAP-335`
 *    names. {@see self::test_the_author_is_never_read_out_of_the_users_table} pins
 *    that this storefront surface does not repeat it; an author resolved through `users` would pass
 *    every other case in this file.
 *
 * 3. **A `Testimonial::where(...)->get()` IN A TEST IS NOT A READ OF THE TABLE.** `Testimonial` is
 *    `Cachable`. Row assertions here go through `DB::table('testimonials')`, and the page's own
 *    content is read from the response body rather than from a model.
 *
 * 4. **AN ABSENCE ASSERTION IS SATISFIED BY A PAGE THAT RENDERED NOTHING.** Every negative case in
 *    this file is paired with a positive control in the same request or the same fixture — a second
 *    review that MUST appear — so "the badge is absent" cannot be a reading of an empty tab.
 *
 * 5. **`strip_tags()` INVERTS AN ABSENCE ASSERTION** (`CLAUDE.md` §6, measured: 80,007 bytes became
 *    18,679 because inline scripts carry bare `<` comparisons). Nothing here strips tags; the
 *    escaping case asserts on the parsed text content of a known node and on the raw body.
 *
 * @see \App\Support\Commerce\ProductReviews            the store-scoped read this surface uses
 * @see \App\Support\Commerce\VerifiedPurchase          the fact the badge reports
 * @see \Tests\Feature\Commerce\VerifiedPurchaseReviewTest  the writers that record it
 */
class StorefrontProductReviewsRenderTest extends TestCase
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
         * `CLAUDE.md` §6: with `APP_DEBUG` on, the debug bar injects its own nodes into the page and
         * a DOM census counts them. The setting is the control, never a subtracted constant.
         */
        config(['app.debug' => false]);

        [$this->merchantA, $this->storeA] = $this->makeTenant('Aleppo Soap House', 'rv-store-a', 'en');
        [$this->merchantB, $this->storeB] = $this->makeTenant('Damascene Brocade', 'rv-store-b', 'ar');
    }

    // ---------------------------------------------------------------------------------------------
    // fixture
    // ---------------------------------------------------------------------------------------------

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

    private function shopper(Store $store, string $firstName, string $lastName = 'Shopper'): Customer
    {
        return Customer::forceCreate([
            'first_name' => $firstName,
            'last_name' => $lastName,
            'email' => strtolower($firstName) . '-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('x'),
            'store_id' => $store->id,
            'status' => 1,
            'register_type' => 'email',
        ]);
    }

    /**
     * A review row, written with `forceCreate` so an unfillable key cannot be silently dropped.
     *
     * `verified_purchase` is passed EXPLICITLY as null / 0 / 1 by each caller, because the three
     * states are the thing under test and `Testimonial`'s own default would hide the distinction.
     */
    private function review(Store $store, Product $product, array $attributes = []): Testimonial
    {
        return Testimonial::forceCreate(array_merge([
            'category_id' => $product->category_id,
            'product_id' => $product->id,
            'store_id' => $store->id,
            'rating_no' => 5,
            'title' => 'Excellent soap',
            'description' => 'It lathers beautifully and the scent lasts.',
            'status' => 1,
            'user_id' => 1,
            'verified_purchase' => null,
            'verified_order_id' => null,
        ], $attributes));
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

    /**
     * The page body, with the PREMISE that it really is this product's detail page.
     *
     * The product-name assertion is what stops every "it is absent" case below from being a reading
     * of a redirect, an error page or an empty content area (trap 4 / `CLAUDE.md` §6).
     */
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
            'premise: the product detail page for "%s" did not even print the product name, so it '
            . 'rendered something other than this product and no absence assertion below means '
            . 'anything.', $product->name
        ));

        return $html;
    }

    /** @return array<int,\DOMElement> one node per rendered review */
    private function reviewNodes(string $html): array
    {
        $nodes = [];

        foreach ($this->document($html)->query('//*[contains(concat(" ", normalize-space(@class), " "), " storefront-review ")]') as $node) {
            $nodes[] = $node;
        }

        return $nodes;
    }

    /** The one rendered review whose `data-review-id` is this row's, or null. */
    private function reviewNode(string $html, int $reviewId): ?\DOMElement
    {
        foreach ($this->reviewNodes($html) as $node) {
            if ((string) $node->getAttribute('data-review-id') === (string) $reviewId) {
                return $node;
            }
        }

        return null;
    }

    private function textOfChild(\DOMElement $review, string $class): ?string
    {
        $found = (new \DOMXPath($review->ownerDocument))->query(
            './/*[contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")]',
            $review
        );

        return $found->length === 0 ? null : trim($found->item(0)->textContent);
    }

    // =============================================================================================
    // 0 — premises
    // =============================================================================================

    /**
     * **THE SINGLE-COPY PREMISE, AND IT IS NOT A GIVEN HERE.**
     *
     * `CLAUDE.md` §6 records that `front_end/layouts/app.blade.php` exists FOUR times — one per
     * theme plus the `resources/views` fallback — and that the theme's own wins via `Theme::set()`
     * → `prependLocation()`, so a layout-level change made once is a change made in one theme.
     * The product-detail view and the tab table it includes are NOT in that class: no theme ships a
     * copy, so the single edit this change makes is the whole change.
     *
     * Asserted rather than assumed, because the day a theme does ship one, a reviewer reading this
     * file would otherwise believe the surface is covered for every store when it is covered for
     * none of them.
     */
    #[Test]
    public function test_no_theme_ships_its_own_copy_of_the_product_detail_view_or_its_tab_table(): void
    {
        $themes = array_map('basename', array_filter(glob(base_path('themes/*')), 'is_dir'));

        $this->assertNotEmpty($themes, 'premise: there are themes to look in at all.');

        foreach ($themes as $theme) {
            foreach (['front_end/pages/product-detail.blade.php', 'front_end/theme_common_table.blade.php'] as $view) {
                $this->assertFileDoesNotExist(
                    base_path('themes/' . $theme . '/views/' . $view),
                    sprintf(
                        'themes/%s/views/%s now exists. A theme view WINS over the resources/views '
                        . 'fallback (Theme::set() -> prependLocation()), so the review list this '
                        . 'file tests is not rendered for any store using that theme. The change '
                        . 'must be made in every copy, and this premise updated.',
                        $theme, $view
                    )
                );
            }
        }
    }

    // =============================================================================================
    // 1 — the review itself reaches the shopper
    // =============================================================================================

    /** A published review renders with its text, its author and its date. */
    #[Test]
    public function test_a_published_review_renders_with_its_text_author_and_date(): void
    {
        $product = $this->product($this->storeA, $this->merchantA);
        $shopper = $this->shopper($this->storeA, 'Nadia');

        $row = $this->review($this->storeA, $product, [
            'user_id' => $shopper->id,
            'title' => 'Excellent soap',
            'description' => 'It lathers beautifully and the scent lasts.',
            'rating_no' => 5,
            'verified_purchase' => null,
        ]);

        $node = $this->reviewNode($this->detailHtml($this->storeA, $product), $row->id);

        $this->assertNotNull($node,
            'A published review of this store\'s own product rendered NO per-review node on the '
            . 'product page. This is CUST-005\'s gap: the shopper is shown an average and cannot '
            . 'read a single review.');

        $this->assertSame('Excellent soap', $this->textOfChild($node, 'storefront-review-title'),
            'the review\'s own title must be the one rendered.');
        $this->assertSame('It lathers beautifully and the scent lasts.',
            $this->textOfChild($node, 'storefront-review-body'),
            'the review\'s prose is the thing a shopper came to read.');
        $this->assertSame('Nadia', $this->textOfChild($node, 'storefront-review-author'),
            'the author must be the CUSTOMER the review names.');

        $date = $this->textOfChild($node, 'storefront-review-date');
        $this->assertNotNull($date, 'a review with no date cannot be judged for recency.');
        $this->assertNotSame('', $date, 'the date node rendered empty.');
    }

    /** Two reviews of the same product both render; the list is a LIST. */
    #[Test]
    public function test_every_published_review_of_the_product_renders_not_only_the_first(): void
    {
        $product = $this->product($this->storeA, $this->merchantA);

        $first = $this->review($this->storeA, $product, ['title' => 'First impression']);
        $second = $this->review($this->storeA, $product, ['title' => 'Second impression']);

        $html = $this->detailHtml($this->storeA, $product);

        $this->assertNotNull($this->reviewNode($html, $first->id));
        $this->assertNotNull($this->reviewNode($html, $second->id),
            'only one review rendered. `Testimonial::ProductReview()` — the dead host helper — reads '
            . '`->first()`, and a list that shows one row is the same defect wearing a different '
            . 'hat.');
    }

    /** A product with no reviews says so, rather than rendering a silent empty box. */
    #[Test]
    public function test_a_product_with_no_reviews_renders_an_empty_state(): void
    {
        $product = $this->product($this->storeA, $this->merchantA);

        $html = $this->detailHtml($this->storeA, $product);

        $this->assertSame([], $this->reviewNodes($html), 'premise: there are no reviews to render.');

        $empty = $this->document($html)->query(
            '//*[contains(concat(" ", normalize-space(@class), " "), " storefront-review-empty ")]'
        );

        $this->assertGreaterThan(0, $empty->length,
            'a product with no reviews must say so. An empty tab is indistinguishable from a '
            . 'broken one.');
    }

    // =============================================================================================
    // 2 — the verified-purchase marker, which is the requirement's own word
    // =============================================================================================

    /**
     * ONE REQUEST, THREE ROWS, THREE STATES. The positive control sits in the same response as the
     * two negatives, so "no badge" cannot be a reading of a tab that rendered nothing (trap 4).
     */
    #[Test]
    public function test_the_verified_marker_shows_for_an_attested_purchase_and_for_nothing_else(): void
    {
        $product = $this->product($this->storeA, $this->merchantA);

        $verified = $this->review($this->storeA, $product, [
            'title' => 'Bought and used', 'verified_purchase' => 1, 'verified_order_id' => 4321,
        ]);
        $assessedAndNot = $this->review($this->storeA, $product, [
            'title' => 'Never bought it', 'verified_purchase' => 0,
        ]);
        $neverAssessed = $this->review($this->storeA, $product, [
            'title' => 'Written before the column existed', 'verified_purchase' => null,
        ]);

        $html = $this->detailHtml($this->storeA, $product);

        $badge = function (int $id) use ($html): ?string {
            $node = $this->reviewNode($html, $id);
            $this->assertNotNull($node, sprintf('premise: review %d rendered at all.', $id));

            return $this->textOfChild($node, 'storefront-review-verified');
        };

        $this->assertNotNull($badge($verified->id),
            'verified_purchase = 1 is the one state the badge is FOR. CUST-005 asks for verified '
            . 'reviews; without this marker the requirement is a column nobody can see.');

        $this->assertNull($badge($assessedAndNot->id),
            'verified_purchase = 0 means assessed and found wanting. A badge here asserts a '
            . 'purchase that was looked for and not found.');

        $this->assertNull($badge($neverAssessed->id),
            'verified_purchase NULL means NOBODY LOOKED — every row written before the column '
            . 'existed, and every merchant-panel row. The migration\'s docblock is explicit that '
            . 'NULL is the absence of a record and not a third value, and that no backfill may '
            . 'assert a verification nobody performed.');
    }

    // =============================================================================================
    // 3 — tenancy. `Testimonial` has NO scope at all.
    // =============================================================================================

    /**
     * **THE CASE THAT REDDENS IF THE STORE PREDICATE IS DROPPED.**
     *
     * `Testimonial` carries no `StoreScope` and is absent from `config/tenancy.php`'s
     * `scoped_models`, so a read keyed on `product_id` alone returns every tenant's rows. Store B's
     * review is written against store A's product id on purpose — that is exactly the row shape
     * `GAP-313` measured a merchant planting on another store's product — and store A's own review
     * is the positive control in the same response.
     */
    #[Test]
    public function test_a_review_of_another_stores_product_row_is_never_rendered(): void
    {
        $productA = $this->product($this->storeA, $this->merchantA);

        $ours = $this->review($this->storeA, $productA, ['title' => 'A genuine Aleppo review']);

        /* Store B's row, naming store A's product id. Only `store_id` can refuse it. */
        $theirs = $this->review($this->storeB, $productA, [
            'title' => 'Planted by the other tenant', 'store_id' => $this->storeB->id,
        ]);

        $html = $this->detailHtml($this->storeA, $productA);

        $this->assertNotNull($this->reviewNode($html, $ours->id),
            'premise: this store\'s own review DOES render, so the absence below measures the '
            . 'store predicate and not an empty tab.');

        $this->assertNull($this->reviewNode($html, $theirs->id),
            'store B\'s testimonial row reached store A\'s product page. `Testimonial` has NO '
            . 'global scope (CLAUDE.md §1), so the explicit store_id predicate is the WHOLE '
            . 'control, not defence in depth.');

        $this->assertStringNotContainsString('Planted by the other tenant', $html,
            'and its text must not reach the page by any other route either.');
    }

    /**
     * **THE AUTHOR MUST NEVER BE READ OUT OF `users`.**
     *
     * `testimonials.user_id` holds a `customers.id` when a storefront writer wrote the row and the
     * migration default `1` when the merchant panel did. `Testimonial::UserData()` resolves it
     * against **`User`** — the platform-wide, unscoped operators-and-merchants table — and the admin
     * API already prints `UserData->name` and `UserData->email` off it. Dereferencing that relation
     * on a PUBLIC page would publish another tenant's merchant name, and the row is reachable by id
     * alone.
     *
     * The fixture makes the two readings DISAGREE (trap 9 of the skill's list): the customer and the
     * `users` row deliberately share an id, and the names differ, so a test on a fixture where they
     * happened to coincide could not tell the implementations apart.
     */
    #[Test]
    public function test_the_author_is_never_read_out_of_the_users_table(): void
    {
        $product = $this->product($this->storeA, $this->merchantA);

        /*
         * THE TWO READINGS MUST DISAGREE, OR THE CASE CANNOT TELL THEM APART (skill §6.9).
         *
         * Both ids are forced to the SAME high number that no fixture above has issued: a
         * `customers` row and a `users` row that are different people sharing an integer. An
         * earlier draft deleted the `users` row at the shopper's auto-increment id instead — and
         * that id was store A's own MERCHANT, so the store stopped resolving and the page answered
         * 404 while every assertion below "passed" by never running. Forcing the collision upward
         * touches nothing the fixture depends on.
         */
        $sharedId = 9001;

        $shopper = Customer::forceCreate([
            'id' => $sharedId,
            'first_name' => 'Nadia',
            'last_name' => 'Shopper',
            'email' => 'nadia-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('x'),
            'store_id' => $this->storeA->id,
            'status' => 1,
            'register_type' => 'email',
        ]);

        User::forceCreate([
            'id' => $sharedId,
            'name' => 'Rival Merchant Private Name',
            'email' => 'rival-' . $sharedId . '@example.test',
            'password' => bcrypt('x'),
            'type' => 'admin',
            'created_by' => 1,
        ]);

        $this->assertSame($sharedId, (int) $shopper->id,
            'premise: the customer really did take the forced id.');
        $this->assertSame(
            'Rival Merchant Private Name',
            (string) DB::table('users')->where('id', $sharedId)->value('name'),
            'premise: a users row with the reviewing customer\'s id exists and names somebody else, '
            . 'so the two readings of user_id disagree and this case can tell them apart.'
        );
        $this->assertNotSame((int) $this->merchantA->id, $sharedId,
            'premise: the collision id is not store A\'s own merchant, so nothing the page needs '
            . 'to resolve was disturbed to build it.');

        $row = $this->review($this->storeA, $product, ['user_id' => $shopper->id]);

        $html = $this->detailHtml($this->storeA, $product);
        $node = $this->reviewNode($html, $row->id);

        $this->assertNotNull($node, 'premise: the review rendered.');

        $this->assertSame('Nadia', $this->textOfChild($node, 'storefront-review-author'),
            'the author must come from `customers`, scoped to this store.');

        $this->assertStringNotContainsString('Rival Merchant Private Name', $html,
            'the platform `users` row sharing that id reached a PUBLIC storefront page. This is '
            . 'the GAP-335 read primitive: Testimonial::UserData() is hasOne(User::class) and the '
            . 'admin API already serves name AND email off it.');
    }

    /** A customer of ANOTHER store with the same id never names this store's review either. */
    #[Test]
    public function test_a_customer_of_another_store_is_not_named_as_the_author(): void
    {
        $product = $this->product($this->storeA, $this->merchantA);
        $foreign = $this->shopper($this->storeB, 'Faridaofstoreb');

        $row = $this->review($this->storeA, $product, ['user_id' => $foreign->id]);

        $html = $this->detailHtml($this->storeA, $product);

        $this->assertNotNull($this->reviewNode($html, $row->id), 'premise: the review rendered.');

        $this->assertStringNotContainsString('Faridaofstoreb', $html,
            'a `customers` row belonging to store B was named as the author of a review on store '
            . 'A\'s page. `Customer` IS in scoped_models, but `null_tenant => open` means the '
            . 'global scope adds NO predicate when no tenant resolves — which is every anonymous '
            . 'storefront request. The explicit store_id predicate is the control.');
    }

    // =============================================================================================
    // 4 — moderation, and stored text
    // =============================================================================================

    /**
     * A deactivated review does not render.
     *
     * This is not a new rule: `HomeController::landing_page()` already reads this table with
     * `where('store_id', …)->where('status', 1)`, and the storefront writers hard-code `status = 1`.
     * The merchant panel's own form offers the merchant a status, which is the whole point of their
     * having one.
     */
    #[Test]
    public function test_a_deactivated_review_is_not_rendered(): void
    {
        $product = $this->product($this->storeA, $this->merchantA);

        $live = $this->review($this->storeA, $product, ['title' => 'Live review', 'status' => 1]);
        $hidden = $this->review($this->storeA, $product, ['title' => 'Hidden by the merchant', 'status' => 0]);

        $html = $this->detailHtml($this->storeA, $product);

        $this->assertNotNull($this->reviewNode($html, $live->id),
            'premise: a live review DOES render, so the absence below is moderation and not an '
            . 'empty tab.');
        $this->assertNull($this->reviewNode($html, $hidden->id),
            'a review the merchant deactivated is still on the shopper\'s page.');
        $this->assertStringNotContainsString('Hidden by the merchant', $html);
    }

    /**
     * STORED TEXT IS A SINK. The title, the prose and the author name are reviewer-supplied and
     * reach a public page; `Blade`'s `{{ }}` is the filter and `{!! !!}` must never appear here.
     *
     * Asserted on the RAW body — `CLAUDE.md` §6 records `strip_tags()` silently inverting exactly
     * this kind of absence assertion — and paired with a positive assertion that the text really
     * did render, so an escaped page and a blank page are told apart.
     */
    #[Test]
    public function test_reviewer_supplied_text_is_escaped(): void
    {
        $product = $this->product($this->storeA, $this->merchantA);
        $shopper = $this->shopper($this->storeA, '<script>alert(1)</script>');

        $row = $this->review($this->storeA, $product, [
            'user_id' => $shopper->id,
            'title' => '<img src=x onerror=alert(2)>',
            'description' => '<b onclick="alert(3)">bold claim</b>',
        ]);

        $html = $this->detailHtml($this->storeA, $product);
        $node = $this->reviewNode($html, $row->id);

        $this->assertNotNull($node, 'premise: the review rendered at all.');

        $this->assertSame('<img src=x onerror=alert(2)>', $this->textOfChild($node, 'storefront-review-title'),
            'premise: the title really did render — so the absence assertions below are about '
            . 'escaping and not about a blank node.');

        foreach (['<img src=x onerror=alert(2)>', '<b onclick="alert(3)">', '<script>alert(1)</script>'] as $payload) {
            $this->assertStringNotContainsString($payload, $html, sprintf(
                'reviewer-supplied text reached the page unescaped: %s. Stored review text is '
                . 'printed on a PUBLIC page with no sanitiser between the column and the browser.',
                $payload
            ));
        }
    }

    // =============================================================================================
    // 5 — bilingual. A missing Arabic key renders the English string to an Arabic shopper.
    // =============================================================================================

    /**
     * Every user-visible string this surface adds has a key in BOTH `en.json` and `ar.json`.
     *
     * A missing Arabic key is silent: Laravel's JSON translator falls back to the key itself, so an
     * Arabic shopper reads the English sentence and nothing errors. The keys are listed here rather
     * than scraped out of the Blade, because a scrape would be satisfied by whatever the Blade
     * happens to contain — including nothing.
     */
    #[Test]
    public function test_every_string_this_surface_adds_is_translated_into_arabic(): void
    {
        $keys = [
            'Reviews',
            'Verified purchase',
            'No reviews yet.',
            'Be the first to review this product.',
            'out of 5',
        ];

        foreach (['en', 'ar'] as $locale) {
            $path = base_path('resources/lang/' . $locale . '.json');
            $this->assertFileExists($path);

            $catalogue = json_decode((string) file_get_contents($path), true);
            $this->assertIsArray($catalogue, $path . ' is not readable JSON.');

            foreach ($keys as $key) {
                $this->assertArrayHasKey($key, $catalogue, sprintf(
                    '"%s" has no key in %s.json. A missing Arabic key renders the ENGLISH string to '
                    . 'an Arabic shopper with no error anywhere.', $key, $locale
                ));
                $this->assertNotSame('', trim((string) $catalogue[$key]), sprintf(
                    '"%s" is present but empty in %s.json, which prints nothing at all.', $key, $locale
                ));
            }
        }

        /* And the Arabic must actually BE Arabic, not the English string copied across. */
        $arabic = json_decode((string) file_get_contents(base_path('resources/lang/ar.json')), true);

        foreach ($keys as $key) {
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', (string) $arabic[$key], sprintf(
                '"%s" in ar.json holds no Arabic letter — "%s". A key copied across untranslated '
                . 'is the same user-visible defect as a missing one, and passes a presence check.',
                $key, $arabic[$key]
            ));
        }
    }

    /** The review list renders on an Arabic store too, inside a right-to-left document. */
    #[Test]
    public function test_the_review_list_renders_for_an_arabic_store(): void
    {
        $product = $this->product($this->storeB, $this->merchantB, ['slug' => 'laurel-soap-bar-ar']);
        $shopper = $this->shopper($this->storeB, 'ليلى');

        $row = $this->review($this->storeB, $product, [
            'user_id' => $shopper->id,
            'title' => 'صابون ممتاز',
            'description' => 'رغوة وفيرة ورائحة تدوم.',
            'verified_purchase' => 1,
            'verified_order_id' => 99,
        ]);

        $html = $this->detailHtml($this->storeB, $product);
        $node = $this->reviewNode($html, $row->id);

        $this->assertNotNull($node, 'the review list must render for an Arabic store as well.');
        $this->assertSame('صابون ممتاز', $this->textOfChild($node, 'storefront-review-title'));
        $this->assertSame('ليلى', $this->textOfChild($node, 'storefront-review-author'));
        $this->assertNotNull($this->textOfChild($node, 'storefront-review-verified'),
            'the verified marker must render in Arabic too.');

        $direction = $this->document($html)->query('//html/@dir');
        $this->assertGreaterThan(0, $direction->length, 'premise: the layout declares a direction.');
        $this->assertSame('rtl', trim($direction->item(0)->nodeValue),
            'premise: an Arabic store renders a right-to-left document, so the markup above was '
            . 'checked in the direction an Arabic shopper reads it.');
    }
}
