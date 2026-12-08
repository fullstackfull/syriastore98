<?php

namespace Tests\Feature\Storefront;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Store;
use App\Models\User;
use App\Models\Wishlist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * `CUST-005` / ITEMS 13 AND 14 — THE HEADER FAVOURITES BADGE, IN EVERY THEME AND FOR ONE STORE.
 * =================================================================================================
 *
 * TWO THINGS WERE MEASURED, and they belong together because fixing either alone leaves the badge
 * disagreeing with something:
 *
 * **ITEM 13 — the badge existed in ONE theme of three.** greentic and techzonix printed the
 * literal `0` and left it to `front-theme.js`, so a shopper with saved favourites was told they
 * had none until a script ran, and with no script at all for ever. stylique printed the real
 * number — and was the only theme the SCRIPT could not update, because its span carried
 * `cart-badge` and not the `wishlist-count` the asset sets. Each theme was broken in the half the
 * other two had right.
 *
 * **ITEM 14 — `Wishlist::WishCount()` had no `store_id` limb.** `where('customer_id', …)` and
 * nothing else, with `Wishlist` absent from `config/tenancy.php`'s `scoped_models` and carrying no
 * `StoreScope`, so there was no predicate underneath it either. The same shape on the LIST handler
 * beside it had already shown a customer store A's products inside store B's storefront.
 *
 * THE TRAP THIS SUITE IS BUILT AROUND, and it has cost this lane a surviving mutation before:
 * `Theme::set()` works by `prependLocation()`, so the view finder's path list **accumulates within
 * a process** and the first matching location wins. A `foreach` over the three themes inside ONE
 * test method therefore measures the FIRST theme three times. Laravel rebuilds the application
 * between test *methods*, so every per-theme claim here is a `#[DataProvider]` case — one theme
 * per method — and each case fingerprints the header it got, because "a badge rendered" and "THIS
 * theme's badge rendered" are different claims.
 *
 * AND THE SIGN-IN TRAP: `actingAs($customer, 'customers')` makes `customers` the DEFAULT guard,
 * which hides the `auth()->user()` confusion these handlers are vulnerable to. `asAShopper()`
 * signs in the way a browser does and asserts the default guard is empty.
 */
class ShopperFavouritesBadgeAcrossThemesTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: string}> */
    public static function themes(): array
    {
        return [
            'greentic' => ['greentic'],
            'stylique' => ['stylique'],
            'techzonix' => ['techzonix'],
        ];
    }

    /**
     * Something ONLY that theme's header contains, so a case cannot pass against another theme's
     * copy — the view-path accumulation trap on the class docblock.
     *
     * @return array<string, string>
     */
    private const FINGERPRINTS = [
        /*
         * MEASURED unique, one header file at a time -- a first draft used `bg-accent-dark` for
         * greentic, which ALL THREE headers carry, so that premise would have been satisfied by
         * the wrong theme's copy: the exact failure the premise exists to catch, in the premise.
         */
        'greentic' => 'hover:text-primary-dark transition relative ltr:ml-2',
        'stylique' => 'wish-header',
        'techzonix' => 'display: contents;',
    ];

    private function makeTenant(string $slug, string $language, string $theme): Store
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
            'theme_id' => $theme,
            'created_by' => $merchant->id,
            'is_active' => 1,
            'default_language' => $language,
        ]);

        $merchant->current_store = $store->id;
        $merchant->save();

        return $store;
    }

    private function shopper(Store $store, string $ref = 'one'): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Shopper',
            'last_name' => $ref,
            'email' => 'badge-' . $ref . '-' . $store->slug . '@example.test',
            'password' => bcrypt('x'),
            'store_id' => $store->id,
            'created_by' => $store->created_by,
            'status' => 1,
        ]);
    }

    private function asAShopper(Customer $customer): void
    {
        $this->actingAs($customer, 'customers');
        $this->app['auth']->shouldUse('web');

        $this->assertNull(auth()->user(), 'premise: the default guard still holds a principal');
        $this->assertSame((int) $customer->id, (int) auth('customers')->id());
    }

    private function favourite(Store $store, Customer $shopper, string $name): Product
    {
        $product = Product::forceCreate([
            'name' => $name,
            'slug' => Str::slug($name) . '-' . $store->id . '-' . Str::random(4),
            'price' => 40.00,
            'product_stock' => 2,
            'track_stock' => 0,
            'variant_product' => 0,
            'status' => 1,
            'stock_status' => 'in_stock',
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);

        DB::table('wishlists')->insert([
            'customer_id' => $shopper->id,
            'product_id' => $product->id,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $product;
    }

    private function document(string $html): \DOMXPath
    {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new \DOMXPath($dom);
    }

    /** The badge the SERVER rendered, with the premise that it is this theme's own header. */
    private function badge(Store $store, string $theme): string
    {
        $response = $this->get('/' . $store->slug . '/product-list');

        $this->assertSame(200, $response->getStatusCode(),
            'premise: a storefront page answered HTTP ' . $response->getStatusCode());

        $html = (string) $response->getContent();

        $this->assertStringContainsString(self::FINGERPRINTS[$theme], $html, sprintf(
            'premise: the page did not render %s\'s own header. `Theme::set()` prepends view '
            . 'locations and the first match wins, so a case that measures the wrong theme reads '
            . 'as a pass -- see the class docblock.',
            $theme
        ));

        $nodes = $this->document($html)->query('//*[contains(@class, "wishlist-count")]');

        $this->assertSame(1, $nodes->length, sprintf(
            '%s rendered %d elements carrying `wishlist-count`. One is the badge; none means the '
            . 'script has nothing to update and the server nothing to print into.',
            $theme,
            $nodes->length
        ));

        return trim($nodes->item(0)->textContent);
    }

    // =============================================================================================
    // item 13 — the badge is server-rendered, in all three themes
    // =============================================================================================

    /** THE REAL NUMBER, WITH NO SCRIPT, IN THIS THEME. */
    #[Test]
    #[DataProvider('themes')]
    public function test_the_badge_counts_a_shoppers_favourites_without_script(string $theme): void
    {
        $store = $this->makeTenant('badge-' . $theme, 'en', $theme);
        $shopper = $this->shopper($store);
        $this->asAShopper($shopper);

        $this->favourite($store, $shopper, 'Badge lamp');
        $this->favourite($store, $shopper, 'Badge rug');
        $this->favourite($store, $shopper, 'Badge screen');

        $this->assertSame('3', $this->badge($store, $theme), sprintf(
            '%s\'s header badge does not show the shopper\'s own favourites. Two themes printed '
            . 'the literal 0 and left it to the script, so with no script a shopper with three '
            . 'saved products was told they had none.',
            $theme
        ));
    }

    /** AND ZERO IS STILL ZERO — the complement, so the above cannot pass on a constant. */
    #[Test]
    #[DataProvider('themes')]
    public function test_the_badge_is_zero_for_a_shopper_with_no_favourites(string $theme): void
    {
        $store = $this->makeTenant('empty-' . $theme, 'en', $theme);
        $this->asAShopper($this->shopper($store));

        $this->assertSame('0', $this->badge($store, $theme));
    }

    /**
     * ITEM 14 THROUGH THE RENDERED PAGE: another store's favourites do not reach this badge.
     *
     * The same customer id holding a row at a second store is the shape the limb exists for —
     * `Wishlist` has no scope of any kind, so without it this badge counted platform-wide.
     */
    #[Test]
    #[DataProvider('themes')]
    public function test_the_badge_counts_this_stores_favourites_only(string $theme): void
    {
        $store = $this->makeTenant('scoped-' . $theme, 'en', $theme);
        $other = $this->makeTenant('elsewhere-' . $theme, 'en', $theme);

        $shopper = $this->shopper($store);
        $this->asAShopper($shopper);

        $this->favourite($store, $shopper, 'Local lamp');
        $this->favourite($other, $shopper, 'Distant lamp');
        $this->favourite($other, $shopper, 'Distant rug');

        $this->assertSame('1', $this->badge($store, $theme), sprintf(
            '%s\'s badge counted favourites saved at another store. `Wishlist` is absent from '
            . '`scoped_models` and has no `StoreScope`, so the method\'s own predicate is the '
            . 'whole isolation.',
            $theme
        ));
    }

    /** THE ARABIC STOREFRONT RENDERS IT TOO, under RTL. */
    #[Test]
    #[DataProvider('themes')]
    public function test_the_badge_renders_on_an_arabic_storefront(string $theme): void
    {
        $store = $this->makeTenant('arabic-' . $theme, 'ar', $theme);
        $shopper = $this->shopper($store);
        $this->asAShopper($shopper);

        $this->favourite($store, $shopper, 'Badge lamp');

        $response = $this->get('/' . $store->slug . '/product-list');
        $html = (string) $response->getContent();

        $this->assertMatchesRegularExpression('/<html[^>]+dir="rtl"/', $html,
            $theme . ' did not render RTL, so no judgement about this badge in Arabic means '
            . 'anything');

        $this->assertSame('1', $this->badge($store, $theme),
            $theme . "'s badge is wrong on an Arabic storefront");
    }

    /**
     * EVERY HEADER COPY CARRIES THE BADGE — a SAFE-SET enumeration over the files, not a hunt.
     *
     * AND THE FOURTH COPY: there is NO `resources/views/front_end/partison/header.blade.php`.
     * Measured — the directory does not exist. The fallback layout `@include`s
     * `front_end.partison.header`, which resolves to the ACTIVE theme's copy through
     * `prependLocation()`, so the dormant fallback has nothing of its own to keep in step. This
     * case asserts that absence, so the day a fallback header appears it must join the three
     * rather than ship a `0`.
     */
    #[Test]
    public function test_every_header_copy_prints_the_count(): void
    {
        foreach (array_keys(self::themes()) as $theme) {
            $path = base_path('themes/' . $theme . '/views/front_end/partison/header.blade.php');

            $this->assertFileExists($path, $theme . ' has no header');

            $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents($path));

            $this->assertStringContainsString('Wishlist::WishCount()', $source,
                $theme . "'s header does not print the favourites count at all, so its badge is "
                . 'whatever literal is in the markup until a script runs');
            $this->assertStringContainsString('wishlist-count', $source,
                $theme . "'s badge does not carry the class `front-theme.js` updates, so it cannot "
                . 'change after a shopper saves or removes a favourite');
        }

        $this->assertDirectoryDoesNotExist(base_path('resources/views/front_end/partison'),
            'a fallback copy of the storefront header now exists. It must print the count like '
            . 'the three themes do -- the fallback layout includes `front_end.partison.header`, '
            . 'and `config(\'theme.active\')` is stylique, so a store with an empty `theme_id` '
            . 'renders a theme\'s copy today and this absence is why there was nothing to fix.');
    }

    // =============================================================================================
    // item 14 — the method itself
    // =============================================================================================

    /** THE EXPLICIT ARGUMENT WINS, and it is the store's own rows. */
    #[Test]
    public function test_the_count_takes_the_store_it_is_given(): void
    {
        $store = $this->makeTenant('arg-store', 'en', 'stylique');
        $other = $this->makeTenant('arg-other', 'en', 'stylique');

        $shopper = $this->shopper($store);
        $this->asAShopper($shopper);

        $this->favourite($store, $shopper, 'Arg lamp');
        $this->favourite($other, $shopper, 'Arg distant');
        $this->favourite($other, $shopper, 'Arg distant two');

        $this->assertSame(1, Wishlist::WishCount($store->id));
        $this->assertSame(2, Wishlist::WishCount($other->id),
            'the argument is being ignored, so the limb is not doing the work');

        /* The raw table holds three rows for this one customer — trap: read it raw, since
           `Wishlist` is cached and a scoped read would answer about a resolved tenant. */
        $this->assertSame(3, DB::table('wishlists')->where('customer_id', $shopper->id)->count(),
            'premise: the fixture did not write three rows, so neither figure above means '
            . 'anything');
    }

    /** A SIGNED-OUT VISITOR COUNTS ZERO. */
    #[Test]
    public function test_the_count_is_zero_for_a_visitor_who_is_not_signed_in(): void
    {
        $store = $this->makeTenant('guest-store', 'en', 'stylique');
        $shopper = $this->shopper($store);

        $this->favourite($store, $shopper, 'Guest lamp');

        $this->assertSame(0, Wishlist::WishCount($store->id),
            'the count answered for a visitor with no session');
    }

    /**
     * WITH NO STORE TO BE RIGHT ABOUT, IT IS ZERO — not the platform-wide total.
     *
     * Called with no argument and no storefront route, which is the one way the method can fail to
     * resolve a store. 0 is a wrong number; the platform total would be another store's rows.
     */
    #[Test]
    public function test_the_count_refuses_to_answer_without_a_store(): void
    {
        $store = $this->makeTenant('routeless-store', 'en', 'stylique');
        $shopper = $this->shopper($store);
        $this->asAShopper($shopper);

        $this->favourite($store, $shopper, 'Routeless lamp');
        $this->favourite($store, $shopper, 'Routeless rug');

        $this->assertSame(0, Wishlist::WishCount(),
            'with no storefront route and no argument the count fell back to every store\'s rows, '
            . 'which is the disclosure this limb removes');

        $this->assertSame(2, Wishlist::WishCount($store->id),
            'premise: the rows exist, so the zero above is about resolution and not about data');
    }

    /** AND FROM A REAL STOREFRONT REQUEST THE ROUTE SUPPLIES IT — the shipped path. */
    #[Test]
    public function test_the_route_supplies_the_store_when_no_argument_is_given(): void
    {
        $store = $this->makeTenant('route-store', 'en', 'stylique');
        $other = $this->makeTenant('route-other', 'en', 'stylique');

        $shopper = $this->shopper($store);
        $this->asAShopper($shopper);

        $this->favourite($store, $shopper, 'Route lamp');
        $this->favourite($other, $shopper, 'Route distant');

        /*
         * The headers call `WishCount()` with NO argument — none of the three has `$store` in
         * scope — so this is the path every shipped badge takes, and it is `getRouteStoreId()`
         * rather than `getCurrentStore()`, which reads the `web` guard and would be null here.
         */
        $this->assertSame('1', $this->badge($store, 'stylique'),
            'the badge did not take its store from the request\'s own route');
    }
}
