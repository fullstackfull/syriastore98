<?php

namespace Tests\Feature\Storefront;

use App\Models\Blog;
use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Wishlist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * PHASE 03 `P03-A-03` — THE CART, THE CHECKOUT, THE WISHLIST AND THE ARTICLE PAGE POINT AN `<img>`
 * AT NOTHING, AND THE TWO INSTRUMENTS THAT EXIST CANNOT SEE IT.
 * =================================================================================================
 *
 * `StorefrontImageFallbackTest` measured and fixed this defect class on the home, collection and
 * product surfaces — *"83 `<img>` elements, 60 broken, and every one of those sixty had an EMPTY
 * src"* — and pins it with a source census keyed on a hand-written list of ELEVEN views. The four
 * storefront view trees carry an `<img>` in FORTY-FOUR. Everything off that list is unmeasured, and
 * the surfaces off it are precisely the ones `P03-A-03` names and that row's own evidence never
 * reached: cart and checkout.
 *
 * TWO THINGS THAT WERE WRONG, BOTH MEASURED HERE BEFORE ANYTHING WAS CHANGED.
 *
 * (1) THE CART'S FALLBACK IS A SINGLE SPACE, NOT AN EMPTY STRING, so an empty-src instrument reads
 *     clean through it. `ApiController::cart_list()` writes
 *     `… ? $value->product_data->cover_image_path : ' '` at four sites, and `get_file(' ')` does not
 *     take its `empty($path)` early return — a space is truthy — so it builds a URL for the path
 *     `' '`. The cart, the cart sidebar, the checkout panel and the customer's order list each
 *     render that through a bare `get_file()`, which is a 404 on every line of every basket holding
 *     a product whose picture the merchant has not uploaded. Not an empty src: a REQUEST, for a
 *     file that is not there. That is why this file's instrument asks whether the URL RESOLVES
 *     rather than whether it is blank.
 *
 * (2) THE DOCUMENT ROOT IS THE REPOSITORY ROOT, so resolution has two arms. There is an
 *     `index.php` and an `.htaccess` beside `composer.json`, and that `.htaccess` rewrites only
 *     `css|assets|market_assets|images|landing|uploads|storage|installer|js|vendor` into `public/`.
 *     A census that checked `public/` alone would call `/avatar.png` and
 *     `/themes/<t>/assets/images/...` broken when Apache really serves both from the repository
 *     root. Measured before this case was written; it is the difference between ten findings and
 *     the three that are real.
 *
 * AND THE ARTICLE PAGE PRINTS AN AUTHOR WHO CANNOT EXIST. `blogs` has no author column — read from
 * `2023_12_21_110736_create_blogs_table.php`, not guessed — and `article_page()` passes no `$user`,
 * so `{{ ucwords($user->name ?? 'Emma Wilson') }}` renders the literal "Emma Wilson" as the byline
 * of every article on every store. GAP-274 found that same name in this page's `alt` attribute and
 * fixed it there; the visible byline one line below was left, which is why it is a case here and
 * not a note.
 */
class StorefrontEmptyImageSrcTest extends SecurityTestCase
{
    use RefreshDatabase;

    /* =================================================================================
     * The instrument
     * ================================================================================= */

    /**
     * Every `<img src>` in a fragment that does not resolve to a file this repository ships.
     *
     * Blank, whitespace-only and same-host-but-absent are all reported, because all three reach the
     * browser as a broken picture and only the first is visible to an emptiness check. A src on
     * ANOTHER host is skipped: the Facebook pixel's `https://www.facebook.com/tr?id=…` is a
     * tracking beacon, not a picture this repository can be asked to contain.
     *
     * @return array<int, string> the offending src values, as written
     */
    private function unresolvableSources(string $html): array
    {
        preg_match_all('/<img\b[^>]*>/i', $html, $tags);

        $host = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
        $bad = [];

        foreach (($tags[0] ?? []) as $tag) {
            if (! preg_match('/\ssrc\s*=\s*"([^"]*)"/i', $tag, $m)
                && ! preg_match("/\ssrc\s*=\s*'([^']*)'/i", $tag, $m)) {
                $bad[] = '(no src attribute) ' . $tag;
                continue;
            }

            $raw = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5);

            if (trim($raw) === '') {
                $bad[] = '(blank) ' . trim($tag);
                continue;
            }

            if (str_starts_with($raw, 'data:')) {
                continue;
            }

            $srcHost = (string) parse_url($raw, PHP_URL_HOST);
            if ($srcHost !== '' && $host !== '' && $srcHost !== $host) {
                continue;
            }

            $path = ltrim((string) parse_url($raw, PHP_URL_PATH), '/');

            if ($path === '' || ! (file_exists(base_path($path)) || file_exists(public_path($path)))) {
                $bad[] = $raw;
            }
        }

        return array_values(array_unique($bad));
    }

    /* =================================================================================
     * Fixture
     * ================================================================================= */

    /** @return array{0: \App\Models\User, 1: \App\Models\Store} */
    private function tenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'emptysrc-' . uniqid(), 'price' => 0, 'themes' => '[]', 'storage_limit' => '100',
            'shipping_method' => 'off', 'modules' => '',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();
        Cache::forget('admin_details');

        return [$merchant, $store];
    }

    /** A product with NO uploaded picture — the state most of a new merchant's catalogue is in. */
    private function picturelessProduct($store): Product
    {
        return Product::forceCreate([
            'name' => 'emptysrc', 'slug' => 'emptysrc-' . uniqid(),
            'price' => 100.00, 'sale_price' => 80.00,
            'product_stock' => 500, 'track_stock' => 0, 'variant_product' => 0,
            'status' => 1, 'stock_status' => 'in_stock',
            'cover_image_path' => null,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
    }

    private function shopper($store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Em', 'last_name' => 'Pty', 'email' => 'emptysrc-' . uniqid() . '@e.test',
            'mobile' => '555' . random_int(100000, 999999), 'password' => bcrypt('x'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);
    }

    /* =================================================================================
     * The instrument answers the right question
     * ================================================================================= */

    /**
     * CALIBRATION, because every assertion below is an *absence* and an instrument that reports
     * nothing would satisfy all of them. All four shapes the storefront really emits are driven:
     * blank, the cart's single space, a path with no file, and a real file.
     */
    #[Test]
    public function test_the_instrument_sees_each_shape_the_storefront_really_emits(): void
    {
        $this->assertSame(['(blank) <img src="">'],
            $this->unresolvableSources('<img src="">'),
            'A blank src must be reported.');

        $this->assertNotSame([], $this->unresolvableSources('<img src="' . url(' ') . '">'),
            "The cart's single-space fallback must be reported: it is not blank, so an emptiness "
            . 'check reads clean through it.');

        $this->assertSame([url('assets/images/article-1.png')],
            $this->unresolvableSources('<img src="' . url('assets/images/article-1.png') . '">'),
            'A same-host path with no file behind it must be reported.');

        $this->assertSame([], $this->unresolvableSources('<img src="' . url('images/product-placeholder.png') . '">'),
            'A real file must NOT be reported, or every assertion below passes for the wrong reason.');

        $this->assertSame([], $this->unresolvableSources('<img src="https://www.facebook.com/tr?id=0">'),
            'A beacon on another host is not this repository\'s to contain.');

        /*
         * AND THE REPOSITORY-ROOT ARM, which a mutation proved was untested.
         *
         * Dropping it from `unresolvableSources()` left every assertion above green, because none
         * of them names a path served from the root. The storefront emits two whole FAMILIES of
         * them -- `/avatar.png` and `/themes/<t>/assets/...` -- so an instrument missing that arm
         * reports findings that are not there, which is the direction that wastes a reader's day.
         * The premise is asserted first: if either file turned up under `public/` as well, this
         * case would pass through the other arm and prove nothing.
         */
        foreach (['avatar.png', 'themes/greentic/assets/images/product-01.png'] as $atTheRoot) {
            $this->assertFileExists(base_path($atTheRoot),
                sprintf('premise: %s is served from the repository root.', $atTheRoot));
            $this->assertFileDoesNotExist(public_path($atTheRoot), sprintf(
                'premise: %s is NOT also under public/, so only the root arm can resolve it.', $atTheRoot));

            $this->assertSame([], $this->unresolvableSources('<img src="' . url($atTheRoot) . '">'), sprintf(
                '%s is served from the repository document root -- `index.php` and `.htaccess` sit '
                . 'beside composer.json, and that .htaccess rewrites only a named prefix list into '
                . 'public/. An instrument that checks public/ alone calls this broken.', $atTheRoot));
        }
    }

    /* =================================================================================
     * The cart and the checkout — two of P03-A-03's five named surfaces
     * ================================================================================= */

    #[Test]
    public function test_the_cart_and_checkout_panels_point_every_image_at_a_real_file(): void
    {
        [, $store] = $this->tenant();
        $product = $this->picturelessProduct($store);
        $shopper = $this->shopper($store);

        Cart::forceCreate([
            'customer_id' => $shopper->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => 1, 'price' => 80.00, 'store_id' => $store->id,
        ]);
        (new Cart)->flushCache();

        $this->actingAs($shopper, 'customers');
        $response = $this->post('/' . $store->slug . '/cart-list-sidebar', []);

        $this->assertSame(200, $response->status(), 'premise: the cart surfaces answered 200.');

        $json = (array) $response->json();
        $this->assertSame(1, (int) ($json['status'] ?? 0), 'premise: the basket read succeeded.');

        foreach (['html', 'checkout_html', 'checkout_html_2'] as $key) {
            $this->assertArrayHasKey($key, $json, sprintf('premise: the handler rendered %s.', $key));
            $html = (string) $json[$key];

            $this->assertStringContainsString('<img', $html, sprintf(
                'premise: %s carries a line image at all; without one this case asserts nothing.', $key));

            $this->assertSame([], $this->unresolvableSources($html), sprintf(
                '%s points a cart line image at a file that does not exist, for a product whose '
                . "picture the merchant has not uploaded. Offending: %s",
                $key, implode(' || ', $this->unresolvableSources($html))
            ));

            $this->assertStringContainsString('product-placeholder', $html, sprintf(
                '%s should show the product placeholder when the merchant has uploaded nothing.', $key));
        }
    }

    /* =================================================================================
     * The wishlist
     * ================================================================================= */

    #[Test]
    public function test_the_wishlist_panel_points_every_image_at_a_real_file(): void
    {
        [, $store] = $this->tenant();
        $product = $this->picturelessProduct($store);
        $shopper = $this->shopper($store);

        Wishlist::forceCreate([
            'customer_id' => $shopper->id, 'product_id' => $product->id, 'store_id' => $store->id,
        ]);

        $this->actingAs($shopper, 'customers');
        $response = $this->post('/' . $store->slug . '/wish-list', []);

        $this->assertSame(200, $response->status(), 'premise: the wishlist panel answered 200.');

        /*
         * DECODED, NOT READ RAW. This endpoint answers JSON carrying the markup, so the raw body
         * spells the attribute `src=\"\"`. The first version of this case read `getContent()` and
         * PASSED against a panel that was emitting a blank src — the assertion was looking for a
         * spelling the transport does not use.
         */
        $html = '';
        foreach ((array) $response->json() as $value) {
            if (is_string($value)) {
                $html .= $value;
            }
        }

        $this->assertStringContainsString('<img', $html, 'premise: the wishlist rendered a line image.');

        $this->assertSame([], $this->unresolvableSources($html), sprintf(
            'The wishlist points a line image at a file that does not exist. Offending: %s',
            implode(' || ', $this->unresolvableSources($html))
        ));
    }

    /* =================================================================================
     * The article page
     * ================================================================================= */

    private function article($store): Blog
    {
        return Blog::forceCreate([
            'title' => 'An article', 'slug' => 'emptysrc-article-' . uniqid(),
            'short_description' => 'x', 'content' => 'y',
            'cover_image_path' => null, 'store_id' => $store->id,
        ]);
    }

    #[Test]
    public function test_the_article_page_names_no_author_the_data_cannot_supply(): void
    {
        [, $store] = $this->tenant();
        $blog = $this->article($store);

        $response = $this->get('/' . $store->slug . '/article/' . $blog->slug);

        $this->assertSame(200, $response->status(), 'premise: the article page answered 200.');

        $html = (string) $response->getContent();

        $this->assertStringNotContainsString('Emma Wilson', $html,
            'The article page prints "Emma Wilson" as the byline. `blogs` has no author column and '
            . 'the handler passes no $user, so that is a fabricated name on every article of every '
            . 'store.');

        $this->assertStringContainsString((string) $store->name, $html,
            'With no author data the publisher is the store, and that is what the byline should name.');
    }

    #[Test]
    public function test_the_article_page_points_every_image_at_a_real_file(): void
    {
        [, $store] = $this->tenant();
        $blog = $this->article($store);

        $response = $this->get('/' . $store->slug . '/article/' . $blog->slug);
        $this->assertSame(200, $response->status(), 'premise: the article page answered 200.');

        $html = (string) $response->getContent();

        $this->assertSame([], $this->unresolvableSources($html), sprintf(
            'The article page points an <img> at a file that is not in the repository: %s',
            implode(' || ', $this->unresolvableSources($html))
        ));
    }
}
