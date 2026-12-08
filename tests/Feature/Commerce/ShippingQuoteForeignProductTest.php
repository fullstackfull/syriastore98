<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Product;
use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\ModuleSchemaInvariant;
use Tests\Support\StripsSourceComments;

/**
 * P4-F077 — THE SHIPPING QUOTE PRICES ITSELF FROM ANOTHER TENANT'S CATALOGUE.
 * =================================================================================================
 *
 * The third of the four shipping/tax rows `GAP-144` left open. No test named `P4-F077` existed
 * anywhere under `tests/` before this file. The row's wording is *"Delivery Syria branch weighs a
 * line with an unscoped `Product::find()`"*; measured, the statement occurs **three** times in
 * `CartController::get_shipping_method()` — once in the weight branch and twice in the
 * digital-product classification that follows it — and all three decide money.
 *
 * WHY IT IS LIVE, established rather than assumed. `Product` carries `StoreScope` and is **absent
 * from `config/tenancy.php`'s `scoped_models`**, so `StoreScope::isActiveFor()` short-circuits and
 * no predicate is added for any principal (`CLAUDE.md` §1 — and `getGlobalScopes()` answering
 * `[StoreScope]` is why checking that asks the wrong question). The remaining question is whether a
 * basket can name a foreign product, and it can: `ForeignProductCartChainTest`'s own header records
 * that the poisoned `carts` row **survives** the refusal that stops it being ordered, and both cart
 * readers keep such a line in the priced basket — `ApiController::cart_list()` and
 * `Cart::cart_list_cookie()` drop only lines whose product or variant has been **deleted**
 * (`GAP-241` / `GAP-245`), never a foreign one. So `product_list` reaches this method holding it.
 *
 * TWO MONEY CONSEQUENCES, each driven below with figures that differ before and after.
 *
 *  1. THE WEIGHT. The `Delivery Syria` arm is `$totalWeight * $shippingMethods->cost`, and
 *     `$totalWeight` sums `$product->product_weight` over every line. A foreign line therefore
 *     prices this store's carriage from another merchant's weights.
 *  2. THE DIGITAL CLASSIFICATION, which is the sharper one because it moves the charge in the
 *     direction the shopper notices. The method zeroes shipping only when EVERY line is digital.
 *     A foreign PHYSICAL line in an otherwise digital-only basket therefore keeps the carriage on
 *     the bill — this store's digital-only shopper is charged for delivery because a row naming
 *     another tenant's product is in their basket.
 *
 * AND THIS METHOD IS NOT A READ. Its own `P01-COMMERCE-SEC-01` note records that the figure it
 * computes becomes `cartlist_final_price` — the payable, and for AuthorizeNet the amount captured
 * from the card. That is why the quote's inputs are a tenancy boundary and not a display detail.
 *
 * THE FIX IS THE DECISION THIS METHOD ALREADY TOOK ONE BRANCH ABOVE, not a new one: `GAP-243`
 * scoped the `DeliveryAddress` read in the same handler, and `ApiController::delivery_charge` —
 * the API twin of this very quote — already skips a cart line naming another store's product
 * through `productOfCartLineStore()`. This change moves that single decision into
 * `App\Support\Commerce\CartLineProduct` so the web and API quotes cannot drift, which is the
 * lesson `F263`'s two mutually-redundant predicates recorded.
 *
 * EVERY ASSERTION IS ON THE QUOTED FIGURE, and every refusal case is followed by a control on an
 * identical fixture proving the same method DOES charge — without which "it quoted less" is also
 * what an empty basket, an unresolved store and a 500 produce.
 */
class ShippingQuoteForeignProductTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const COOKIE = 'f077-guest-basket';

    private Store $storeA;

    private Store $storeB;

    private int $countryId;

    private int $stateId;

    /**
     * THE CLASS OF DIGITAL PRODUCT MODEL THIS FIXTURE'S BASKETS MAKE THE CART READER ASK ABOUT.
     *
     * Spelled here rather than inline so the premise assertion and the repair name the same thing.
     * `Cart::cart_list_cookie()` branches on `class_exists()` of exactly this string.
     */
    private const DIGITAL_IMAGE_MODEL = '\\Workdo\\DigitalProduct\\app\\Models\\DigitalProductImage';

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * `GAP-840` -- THE PREDICATE BELOW STOPPED BEING MEASURED IN THE FULL SUITE, AND THE CAUSE
         * WAS ANOTHER TEST CLASS RATHER THAN ANYTHING IN THIS ONE.
         * ---------------------------------------------------------------------------------------
         * Two of this file's cases build a basket whose lines are `product_type = 'digital'` --
         * they have to, because the money consequence this file exists to measure is the
         * digital-only classification. `Cart::cart_list_cookie()` then asks
         * `class_exists('\Workdo\DigitalProduct\app\Models\DigitalProductImage')` and, when the
         * answer is true, selects from `digital_product_images`.
         *
         * Run alone, that answer is FALSE: no module is loaded, the handler takes the else-branch
         * and this file is 8 passed. Run after any class that loads the DigitalProduct module --
         * `tests/Feature/Security/DigitalProductOwnershipTest` is the one that bisected to it --
         * the answer is TRUE for the rest of the process, because
         * `PackageServiceProvider::loadAddons()` calls `addPsr4()` on the process-global Composer
         * ClassLoader and the class is then DECLARED (both measured). The table, however, was
         * created inside that other class's own `RefreshDatabase` transaction and rolled back with
         * it. So the handler reaches a table that is not there and answers HTTP 500 --
         *
         *   php artisan test tests/Feature/Security/DigitalProductOwnershipTest.php \
         *                    tests/Feature/Commerce/ShippingQuoteForeignProductTest.php
         *     -> 2 failed, "the quote endpoint raised a 500, so nothing below measures the predicate"
         *
         * -- and `quotedShipping()`'s own 500 guard then says, correctly, that nothing below it
         * measured the cross-tenant predicate. The file read as present and covered nothing.
         *
         * THE REPAIR IS ON THE SCHEMA SIDE BECAUSE THE CLASS SIDE CANNOT BE REPAIRED. A declared
         * class is `class_exists() === true` for ever, with no autoloader consulted, so neither
         * un-registering the prefix nor flushing the module caches (the two fixes `GAP-840` itself
         * proposes) can reach this. `Tests\Support\ModuleSchemaInvariant` instead puts the process
         * back into the only state production is ever in -- a module whose classes resolve is a
         * module whose tables exist -- and its docblock carries the full measurement.
         *
         * THIS IS NOT A SKIP AND NOT A TOLERANCE. Every case below still drives the real handler
         * through the real digital classification and asserts the real quoted figure; what it can
         * no longer do is depend on which other file ran first.
         */
        $invariant = ModuleSchemaInvariant::ensure('DigitalProduct', self::DIGITAL_IMAGE_MODEL);

        $this->assertSame([], $invariant['skipped'], 'a DigitalProduct migration does not follow '
            . 'the `create_<table>_table` convention, so ModuleSchemaInvariant did not run it and '
            . 'the module schema is only half restored. Name the table explicitly rather than '
            . 'letting this file run against a partial schema.');

        $this->assertFalse(
            $invariant['resolves'] && ! \Illuminate\Support\Facades\Schema::hasTable('digital_product_images'),
            'the DigitalProduct model resolves in this process but `digital_product_images` is '
            . 'absent, which is a state no installed environment is ever in. Every digital basket '
            . 'below would raise a 500 out of `Cart::cart_list_cookie()` and the cross-tenant '
            . 'shipping predicate this file exists to measure would go unmeasured while the file '
            . 'still read as covering it -- `GAP-840`.'
        );

        $this->countryId = (int) DB::table('countries')->insertGetId(['name' => 'Testland ' . uniqid()]);
        $this->stateId = (int) DB::table('states')->insertGetId([
            'name' => 'Teststate ' . uniqid(),
            'country_id' => $this->countryId,
        ]);

        $this->storeA = $this->aStore('f077-store-a');
        $this->storeB = $this->aStore('f077-store-b');
    }

    private function aStore(string $slug): Store
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant, ['slug' => $slug, 'default_language' => 'en']);
        $merchant->current_store = $store->id;
        $merchant->save();

        return $store;
    }

    /**
     * @param  string  $type  'simple' or 'digital' — the column the classification loops read.
     */
    private function aProduct(Store $store, string $name, int $weight, string $type = 'simple'): Product
    {
        $product = Product::forceCreate([
            'name' => $name,
            'slug' => \Illuminate\Support\Str::slug($name) . '-' . uniqid(),
            'price' => 100.00,
            'sale_price' => 100.00,
            'product_stock' => 50,
            'track_stock' => 1,
            'product_weight' => $weight,
            'product_type' => $type,
            'variant_product' => 0,
            'store_id' => $store->id,
            'created_by' => $store->created_by,
        ]);
        (new Product)->flushCache();

        return $product;
    }

    /** A guest basket row in store A, naming whichever product it is given. */
    private function basketLine(Product $product, int $qty = 1): void
    {
        Cart::forceCreate([
            'cookie_session_id' => self::COOKIE,
            'customer_id' => 0,
            'product_id' => $product->id,
            'variant_id' => 0,
            'qty' => $qty,
            'price' => 100.00,
            'store_id' => $this->storeA->id,
        ]);
        (new Cart)->flushCache();
    }

    /** Store A's own `Delivery Syria` method, at a cost per unit of weight. */
    private function deliverySyriaMethod(string $cost): ShippingMethod
    {
        $zone = ShippingZone::create([
            'zone_name' => 'Store A zone',
            'country_id' => $this->countryId,
            'state_id' => $this->stateId,
            'shipping_method' => 'Delivery Syria',
            'store_id' => $this->storeA->id,
        ]);

        $method = ShippingMethod::create([
            'method_name' => 'Delivery Syria',
            'zone_id' => $zone->id,
            'cost' => $cost,
            'calculation_type' => 'fixed',
            'shipping_requires' => '1',
            'store_id' => $this->storeA->id,
        ]);
        (new ShippingMethod)->flushCache();

        return $method;
    }

    private function aFlatRateMethod(string $cost): ShippingMethod
    {
        $zone = ShippingZone::create([
            'zone_name' => 'Store A pickup zone',
            'country_id' => $this->countryId,
            'state_id' => $this->stateId,
            'shipping_method' => 'Local pickup',
            'store_id' => $this->storeA->id,
        ]);

        $method = ShippingMethod::create([
            'method_name' => 'Local pickup',
            'zone_id' => $zone->id,
            'cost' => $cost,
            'calculation_type' => 'fixed',
            'shipping_requires' => '1',
            'store_id' => $this->storeA->id,
        ]);
        (new ShippingMethod)->flushCache();

        return $method;
    }

    /** The guest's own POST to store A's quote endpoint. No `actingAs` on any guard. */
    private function quote(ShippingMethod $method): \Illuminate\Testing\TestResponse
    {
        return $this->withCookie('cart', self::COOKIE)
            ->post('/' . $this->storeA->slug . '/shipping-method', [
                'method_id' => $method->id,
                'countryId' => $this->countryId,
                'stateId' => $this->stateId,
            ]);
    }

    private function quotedShipping(\Illuminate\Testing\TestResponse $response, string $what): float
    {
        $this->assertNotSame(500, $response->getStatusCode(),
            "{$what}: the quote endpoint raised a 500, so nothing below measures the predicate");
        $this->assertNotSame(404, $response->getStatusCode(),
            "{$what}: no route matched the quote POST");

        $body = $response->json();

        $this->assertIsArray($body, "{$what}: the quote answered no JSON body");
        $this->assertArrayHasKey('total_final_price', $body,
            "{$what}: the quote carries no shipping figure, so the assertion cannot see anything");

        return (float) $body['total_final_price'];
    }

    // ---------------------------------------------------------------------------------------
    //  1. THE WEIGHT
    // ---------------------------------------------------------------------------------------

    /**
     * THE PREMISE OF EVERY WEIGHT CASE. Without this one, a quote of 5.00 in the case below could
     * mean "the foreign weight was refused" or "this branch never reads a weight at all", and the
     * two readings cannot be told apart from one figure.
     */
    #[Test]
    public function test_premise_the_delivery_syria_arm_really_does_price_from_weight(): void
    {
        $own = $this->aProduct($this->storeA, 'A heavy own product', 3);
        $this->basketLine($own);

        $quoted = $this->quotedShipping($this->quote($this->deliverySyriaMethod('5')), 'weight premise');

        $this->assertEqualsWithDelta(15.00, $quoted, 0.001,
            'premise: 3 units of weight at a cost of 5 must quote 15. If this is 5 or 0 the branch '
            . 'is not weighing anything and every weight assertion in this file is vacuous.');
    }

    #[Test]
    public function test_a_delivery_syria_quote_does_not_weigh_another_tenants_product(): void
    {
        $own = $this->aProduct($this->storeA, 'A light own product', 1);
        $foreign = $this->aProduct($this->storeB, 'B heavy foreign product', 10);

        $this->basketLine($own);
        $this->basketLine($foreign);

        $quoted = $this->quotedShipping($this->quote($this->deliverySyriaMethod('5')), 'foreign weight');

        $this->assertEqualsWithDelta(5.00, $quoted, 0.001,
            "store A's carriage was priced from store B's product weight: 1 unit of this store's "
            . 'own weight at 5 is 5.00, and 11 units including the foreign line is 55.00.');
    }

    #[Test]
    public function test_the_control_a_basket_of_this_stores_own_products_is_still_weighed_in_full(): void
    {
        $this->basketLine($this->aProduct($this->storeA, 'A own one', 1));
        $this->basketLine($this->aProduct($this->storeA, 'A own ten', 10));

        $quoted = $this->quotedShipping($this->quote($this->deliverySyriaMethod('5')), 'own weight control');

        $this->assertEqualsWithDelta(55.00, $quoted, 0.001,
            'the predicate refused this store\'s OWN lines, which would under-charge every '
            . 'legitimate multi-line basket — the opposite defect.');
    }

    // ---------------------------------------------------------------------------------------
    //  2. THE DIGITAL CLASSIFICATION
    // ---------------------------------------------------------------------------------------

    /**
     * THE SHARPER HALF. The method zeroes carriage only when EVERY line is digital, so a foreign
     * PHYSICAL line keeps the charge on a basket that is digital as far as this store is
     * concerned.
     */
    #[Test]
    public function test_another_tenants_physical_product_cannot_keep_the_carriage_on_a_digital_basket(): void
    {
        $this->basketLine($this->aProduct($this->storeA, 'A own download', 0, 'digital'));
        $this->basketLine($this->aProduct($this->storeB, 'B foreign crate', 10, 'simple'));

        $quoted = $this->quotedShipping($this->quote($this->aFlatRateMethod('25')), 'foreign physical line');

        $this->assertEqualsWithDelta(0.00, $quoted, 0.001,
            "store A's shopper was charged carriage on a basket holding nothing but a download, "
            . "because a row naming store B's physical product was classified alongside it.");
    }

    #[Test]
    public function test_the_control_a_digital_only_basket_of_this_stores_own_products_ships_free(): void
    {
        $this->basketLine($this->aProduct($this->storeA, 'A own download only', 0, 'digital'));

        $quoted = $this->quotedShipping($this->quote($this->aFlatRateMethod('25')), 'own digital control');

        $this->assertEqualsWithDelta(0.00, $quoted, 0.001,
            'premise: a digital-only basket must ship free, or the case above cannot distinguish '
            . 'the predicate from a branch that never zeroes anything.');
    }

    #[Test]
    public function test_the_control_a_physical_basket_of_this_stores_own_products_is_still_charged(): void
    {
        $this->basketLine($this->aProduct($this->storeA, 'A own crate', 2, 'simple'));

        $quoted = $this->quotedShipping($this->quote($this->aFlatRateMethod('25')), 'own physical control');

        $this->assertEqualsWithDelta(25.00, $quoted, 0.001,
            'the control proves the zeroing above is a decision about the lines and not the '
            . 'method: this store\'s own physical basket must still be charged.');
    }

    // ---------------------------------------------------------------------------------------
    //  3. THE THIRD COPY IS INERT, AND THAT IS WHY IT NEEDS A SOURCE CENSUS AND NOT A FIGURE
    // ---------------------------------------------------------------------------------------

    /**
     * MEASURED, AND IT CHANGES WHAT CAN HONESTLY BE CLAIMED ABOUT THE THIRD SITE.
     *
     * `get_shipping_method` carries the digital classification TWICE: once on the arm where a
     * shipping method resolved, and once on the `else` arm where none did. On that second arm
     * `$shipping_final_price` and `$total_shipping_price` are assigned **nowhere but inside the
     * zeroing block itself**, so the response's figure is `?? 0` either way — the classification
     * there decides nothing. A behavioural test therefore CANNOT catch a mutation of that copy,
     * and a mutation table that reported it caught would be measuring the first copy.
     *
     * What remains real about it is the READ: an unscoped `Product::find()` on a basket line still
     * reaches another tenant's row, which is the statement the next person copies. So it is pinned
     * the way this project pins a decision pasted into several places — at the source, over the
     * whole method, with comments stripped, because BOTH the fix's own comments quote the
     * vulnerable statement verbatim while explaining what was removed and a plain grep is
     * satisfied by the prose describing the bug.
     *
     * The premise half asserts the stripping is load-bearing, so this case cannot pass by reading
     * an empty string.
     */
    #[Test]
    public function test_no_copy_of_the_shipping_quote_resolves_a_basket_line_with_an_unscoped_lookup(): void
    {
        $source = $this->sourceWithoutComments('app/Http/Controllers/CartController.php');

        $start = strpos($source, 'function get_shipping_method');
        $this->assertNotFalse($start, 'premise: the method this file is about still exists');

        $end = strpos($source, 'function get_shipping_data', $start);
        $this->assertNotFalse($end, 'premise: the method after it still exists, so the slice ends');

        $method = substr($source, $start, $end - $start);

        $this->assertStringNotContainsString('Product::find($item->product_id)', $method,
            'a copy of the shipping quote is back to resolving a basket line with an unscoped '
            . 'Product::find(). Product is absent from config/tenancy.php\'s scoped_models, so '
            . 'that reaches every tenant\'s catalogue. Use CartLineProduct::ofStore().');

        $this->assertSame(3, substr_count($method, 'CartLineProduct::ofStore('),
            'the quote had exactly three basket-line lookups when P4-F077 was fixed — the weight '
            . 'branch and both digital classifications. A different count means a site was added '
            . 'or removed and this census no longer covers the method.');
    }

    #[Test]
    public function test_premise_the_comment_stripping_the_census_depends_on_is_load_bearing(): void
    {
        $raw = file_get_contents(base_path('app/Http/Controllers/CartController.php'));
        $stripped = $this->sourceWithoutComments('app/Http/Controllers/CartController.php');

        $this->assertStringContainsString('Product::find($item->product_id)', $raw,
            'premise: the fix\'s own comments quote the statement they removed, so a census over '
            . 'the RAW source would be satisfied by prose about the bug. If this fails the '
            . 'stripping is no longer load-bearing and the case above proves less than it says.');
        $this->assertStringNotContainsString('Product::find($item->product_id)', $stripped,
            'the stripping did not remove the quoted statement, so the census is reading comments');
    }
}
