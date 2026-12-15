<?php

namespace Tests\Feature\Storefront;

use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductBrand;
use App\Models\ProductVariant;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `P03-E-04` — THE TWO HALVES THAT WERE VERIFIED ONLY BY INFERENCE.
 * =================================================================================================
 *
 * The requirement is *"Ensure plan gating, storefront session behavior and existing merchant-to-store
 * integration stay intact."* Plan gating got its own test on 2026-11-25
 * (`ThemeEditorPlanConstraintTest`). The row's `Gap` then said, in as many words, that the other two
 * were *"covered only indirectly, by the Feature suite holding its declared outcome set"*, and that
 * *"that is weaker than a targeted test and is stated rather than implied"*. This is the targeted
 * test. The row's `Status:` term is not moved by it.
 *
 * WHY THIS SURFACE AND NOT ANOTHER. `HomeController::product_page()` is the storefront page Phase 03
 * changed most, and this lane changed it: the facet panel, the price band and the brand predicate
 * all arrived in `CUST-003`/`CUST-005`, through `App\Support\Storefront\ProductFacets` and
 * `App\Support\Storefront\StorefrontProductQuery`. So the page carries both halves of the
 * requirement AND the newest code, which is the honest place to point a test at.
 *
 * -------------------------------------------------------------------------------------------------
 *  WHAT THE RAW-QUERY CENSUSES COULD NOT SAY, AND THIS CAN
 * -------------------------------------------------------------------------------------------------
 *
 * `RawQueryTenancyInventoryTest` counts those five new `DB::table()` reads and records that each
 * carries a `store_id` predicate. That is a census: it reads the source and sees a predicate. It
 * cannot tell whether the predicate names the RIGHT store, and `null_tenant => 'open'` means a
 * wrong one adds no error -- it widens silently. Two of the five are joins onto `products` for
 * `product_variants`, where the predicate is on the PARENT because the variant's own `store_id` is
 * nullable, and a join predicate is exactly the kind a census cannot evaluate.
 *
 * So the price-band case below is written as a MEASUREMENT OF THE EFFECT: store B's catalogue is
 * priced an order of magnitude above store A's, in both a plain product and a variant, and store
 * A's slider ceiling must be store A's own. If either read lost its predicate, the ceiling moves to
 * 9999 or 8888 and names which read it was.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE SESSION HALF, AND WHY `actingAs` ALONE WOULD PROVE NOTHING
 * -------------------------------------------------------------------------------------------------
 *
 * `CLAUDE.md` is explicit twice over: `actingAs($c, 'customers')` makes `customers` the DEFAULT
 * guard and so hides the whole defect class, and `getCurrentStore()`/`auth()->user()` read the
 * default guard -- null for a shopper, and for a visitor who also holds a panel login they answer
 * for THAT MERCHANT. Registration is open and the two guards are separate sessions, so one visitor
 * holding both is not a contrived state. Every case here therefore signs the shopper in on
 * `customers` and then puts the default guard BACK to `web`, which is the shape `asAShopper()`
 * exists for.
 *
 * The decisive case is the third: the same visitor holds a `web` merchant session for store B and
 * asks for store A's listing. If anything in the Phase 03 additions took its store from the panel
 * session rather than from the route, store A's page shows store B's catalogue -- and it would show
 * it to a logged-in shopper, i.e. a real person, not a test. The assertion is on
 * `viewData('store')` and on the two catalogues by name, not on a status code: a storefront page
 * answering 200 while serving the wrong tenant is the whole hazard.
 *
 * THE LANGUAGE CASE IS A VISITOR-FACING ONE IN ITS OWN RIGHT. A shopper who switches the storefront
 * to Arabic mid-visit must still be signed in afterwards -- `changelanguage` writes the locale and
 * redirects, and a session regenerated or a guard switched there would log the shopper out in the
 * one interaction a bilingual shop guarantees its users will perform. Asserted across the
 * redirect and on the page that follows it.
 */
class StorefrontSessionAndTenancyStayIntactTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $ownerA;
    private Store $storeA;
    private User $ownerB;
    private Store $storeB;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->ownerA, $this->storeA] = $this->makeTenant();
        [$this->ownerB, $this->storeB] = $this->makeTenant();

        /* Store A's own catalogue: one plain product and one variant product. */
        $this->makeProduct($this->storeA, $this->ownerA, 'Damascus Silk Scarf', '100');
        $variantA = $this->makeProduct($this->storeA, $this->ownerA, 'Aleppo Soap Set', '150', true);
        $this->makeVariant($variantA, $this->storeA, '200');

        /* Store B's, priced an order of magnitude up so a lost predicate is unmistakable. */
        $this->makeProduct($this->storeB, $this->ownerB, 'Foreign Gold Bar', '9999');
        $variantB = $this->makeProduct($this->storeB, $this->ownerB, 'Foreign Platinum Set', '7777', true);
        /* 11111 ON THE VARIANT, ABOVE THE 9999 PLAIN ONE, SO THE TWO FAILURE MODES ARE
           DISTINGUISHABLE. `priceBounds()` takes the maximum of two raw reads; if store A's
           ceiling ever reads 9999 the PLAIN read lost its `store_id` predicate, and if it reads
           11111 the JOIN lost `products.store_id`. The first draft put 8888 here, below the plain
           9999, so store B's own ceiling never came from the variant read at all and the premise
           case asserted the wrong number -- caught by that premise, which is what it is for. */
        $this->makeVariant($variantB, $this->storeB, '11111');

        $this->makeBrand($this->storeA, $this->ownerA, 'Brand Of Store A');
        $this->makeBrand($this->storeB, $this->ownerB, 'Brand Of Store B');
    }

    // =================================================================================================
    //  FIXTURES
    // =================================================================================================

    /**
     * `forceFill`, NOT `create`: `products.created_by` is NOT NULL and is not in `$fillable`, so
     * `Product::create()` throws a constraint violation. Measured while writing this file.
     */
    private function makeProduct(Store $store, User $owner, string $name, string $price, bool $variant = false): Product
    {
        $product = (new Product)->forceFill([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . $store->id,
            'price' => $price,
            'status' => 1,
            'store_id' => $store->id,
            'created_by' => $owner->id,
            'variant_product' => $variant ? 1 : 0,
            'product_type' => null,
            'track_stock' => 0,
            'stock_status' => 1,
            'product_stock' => 10,
            'tax_id' => '',
            'description' => 'fixture',
            'product_attribute' => null,
        ]);

        $product->save();

        return $product;
    }

    private function makeVariant(Product $product, Store $store, string $price): ProductVariant
    {
        $variant = (new ProductVariant)->forceFill([
            'product_id' => $product->id,
            'store_id' => $store->id,
            'variant' => 'Size / M',
            'price' => $price,
            'stock' => 5,
            'sku' => 'SKU-' . $product->id,
        ]);

        $variant->save();

        return $variant;
    }

    private function makeBrand(Store $store, User $owner, string $name): ProductBrand
    {
        $brand = (new ProductBrand)->forceFill([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name),
            'status' => 1,
            'store_id' => $store->id,
            'created_by' => $owner->id,
        ]);

        $brand->save();

        return $brand;
    }

    private function shopperOf(Store $store, User $owner): Customer
    {
        return Customer::create([
            'name' => 'Shopper ' . bin2hex(random_bytes(3)),
            'email' => 'shopper' . bin2hex(random_bytes(5)) . '@example.test',
            'password' => bcrypt('irrelevant'),
            'store_id' => $store->id,
            'created_by' => $owner->id,
        ]);
    }

    /**
     * SIGNED IN ON `customers` WITH THE DEFAULT GUARD PUT BACK TO `web`.
     *
     * Without the second line `customers` becomes the default guard and `getCurrentStore()` and
     * `auth()->user()` answer for the shopper -- which is not what a real request looks like and
     * hides the defect class `CLAUDE.md` calls the most productive one in this codebase.
     */
    private function asAShopper(Customer $customer): self
    {
        $this->actingAs($customer, 'customers');
        $this->app['auth']->shouldUse('web');

        return $this;
    }

    private function listing(Store $store, array $query = []): \Illuminate\Testing\TestResponse
    {
        $url = '/' . $store->slug . '/product-list';

        return $this->get($query === [] ? $url : $url . '?' . http_build_query($query));
    }

    // =================================================================================================
    //  PREMISES
    // =================================================================================================

    #[Test]
    public function test_premise_the_listing_renders_each_stores_own_catalogue(): void
    {
        $a = $this->listing($this->storeA);
        $a->assertStatus(200);
        $a->assertSee('Damascus Silk Scarf');

        $b = $this->listing($this->storeB);
        $b->assertStatus(200);
        $b->assertSee('Foreign Gold Bar');

        $this->assertSame(
            $this->storeB->id,
            (int) $b->viewData('store')->id,
            'PREMISE: the two fixtures are distinguishable and each route resolves its own store. '
            . 'Every isolation case below is vacuous if they are not.'
        );
    }

    #[Test]
    public function test_premise_the_price_band_is_measured_from_the_catalogue_and_not_a_constant(): void
    {
        $this->assertSame(
            200.0,
            (float) $this->listing($this->storeA)->viewData('max_price'),
            'PREMISE: store A\'s ceiling is its highest published price -- the VARIANT one at 200, '
            . 'above its plain product at 100 -- so this figure really comes from both reads. A '
            . 'hard-coded or zero ceiling would make the isolation case below pass for free.'
        );

        $this->assertSame(
            11111.0,
            (float) $this->listing($this->storeB)->viewData('max_price'),
            'PREMISE: and store B\'s is its own 11111 -- its VARIANT price, above its plain 9999 -- '
            . 'so both reads really contribute and the figure moves with the store.'
        );
    }

    // =================================================================================================
    //  THE MERCHANT-TO-STORE HALF
    // =================================================================================================

    #[Test]
    public function test_the_price_band_of_one_store_is_not_widened_by_another_stores_catalogue(): void
    {
        $max = (float) $this->listing($this->storeA)->viewData('max_price');

        $this->assertSame(200.0, $max,
            'STORE A\'S SLIDER CEILING CAME FROM ANOTHER TENANT\'S CATALOGUE. '
            . 'StorefrontProductQuery::priceBounds() makes two raw reads -- one on `products` and '
            . 'one joining `product_variants` to its parent -- and 9999 means the plain read lost '
            . 'its `store_id` predicate while 11111 means the join lost `products.store_id`. '
            . 'Neither is visible to a source census, which counts the predicate and cannot '
            . 'evaluate it, and `null_tenant => \'open\'` means a wrong predicate widens silently '
            . 'rather than erroring.');
    }

    #[Test]
    public function test_the_brand_filter_of_one_store_never_offers_another_stores_brands(): void
    {
        $brands = collect($this->listing($this->storeA)->viewData('brands'))->pluck('name')->all();

        $this->assertContains('Brand Of Store A', $brands,
            'PREMISE: store A\'s own brand is offered, so the absence below is isolation and not an '
            . 'empty panel.');
        $this->assertNotContains('Brand Of Store B', $brands,
            'The brand filter offered another tenant\'s brand. `ProductBrand` registers no global '
            . 'scope at all, so the only thing keeping this right is the predicate written at the '
            . 'call site.');
    }

    #[Test]
    public function test_a_panel_session_for_one_store_does_not_decide_which_store_the_storefront_serves(): void
    {
        /* The visitor is signed in to the MERCHANT panel for store B. */
        $this->actingAs($this->ownerB, 'web');

        $response = $this->listing($this->storeA);

        $response->assertStatus(200);

        $this->assertSame(
            $this->storeA->id,
            (int) $response->viewData('store')->id,
            'THE STOREFRONT TOOK ITS STORE FROM THE PANEL SESSION INSTEAD OF THE ROUTE. '
            . 'CLAUDE.md states the rule and the reason: getCurrentStore() reads the DEFAULT (web) '
            . 'guard, so for a visitor who also holds a merchant login it answers for that '
            . 'merchant, and P1-SEC-71 stored ticket edits in a folder no store\'s id was part of. '
            . 'A storefront handler takes its store from getStore($slug).'
        );

        $response->assertSee('Damascus Silk Scarf');
        $response->assertDontSee('Foreign Gold Bar');

        $this->assertSame(200.0, (float) $response->viewData('max_price'),
            'And the price band followed the panel session rather than the route.');
    }

    // =================================================================================================
    //  THE STOREFRONT SESSION HALF
    // =================================================================================================

    #[Test]
    public function test_a_shoppers_session_survives_the_listing_and_its_filters(): void
    {
        $shopper = $this->shopperOf($this->storeA, $this->ownerA);

        $this->asAShopper($shopper)->listing($this->storeA)->assertStatus(200);

        $this->assertTrue(auth('customers')->check(),
            'A shopper was signed out by loading the product listing.');
        $this->assertSame($shopper->id, auth('customers')->id(),
            'The listing changed which customer the session holds.');

        /* And again with every Phase 03 filter the panel can put in the URL. */
        $this->asAShopper($shopper)->listing($this->storeA, [
            'min_price' => 100,
            'max_price' => 150,
            'rating' => 4,
            'in_stock' => 1,
            'filter_product' => 'all',
        ])->assertStatus(200);

        $this->assertTrue(auth('customers')->check(),
            'A filtered listing signed the shopper out. The filter handlers were added in Phase 03 '
            . '(ProductFacets, StorefrontProductQuery), so this is the half of the requirement '
            . 'that names "storefront session behaviour".');
        $this->assertSame($shopper->id, auth('customers')->id());
    }

    #[Test]
    public function test_switching_the_storefront_language_does_not_sign_a_shopper_out(): void
    {
        $shopper = $this->shopperOf($this->storeA, $this->ownerA);

        $this->asAShopper($shopper)->get(route('changelanguage', 'ar'))->assertRedirect();

        $this->assertTrue(auth('customers')->check(),
            'THE LANGUAGE SWITCH SIGNED THE SHOPPER OUT. This is the one interaction a bilingual '
            . 'shop guarantees its users will perform, and a session regenerated or a guard '
            . 'switched here logs out every shopper who uses it.');

        $after = $this->asAShopper($shopper)->listing($this->storeA);
        $after->assertStatus(200);

        $this->assertTrue(auth('customers')->check(),
            'The shopper was signed out on the first page load after switching language.');
        $this->assertSame($shopper->id, auth('customers')->id());
    }

    #[Test]
    public function test_a_shoppers_session_does_not_leak_a_store_into_another_stores_listing(): void
    {
        /* A shopper registered on store A, browsing store B's shop. Both guards in play. */
        $shopper = $this->shopperOf($this->storeA, $this->ownerA);

        $response = $this->asAShopper($shopper)->listing($this->storeB);

        $response->assertStatus(200);

        $this->assertSame(
            $this->storeB->id,
            (int) $response->viewData('store')->id,
            'A shopper whose own `store_id` is store A was served store A on store B\'s URL. The '
            . 'route is the storefront\'s tenant, not the customer row.'
        );

        $response->assertSee('Foreign Gold Bar');
        $response->assertDontSee('Damascus Silk Scarf');

        $this->assertSame(11111.0, (float) $response->viewData('max_price'),
            'And the price band came from the shopper\'s own store rather than the one being '
            . 'browsed.');
    }
}
