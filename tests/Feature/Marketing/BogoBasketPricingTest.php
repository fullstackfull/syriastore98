<?php

namespace Tests\Feature\Marketing;

use App\Models\Cart;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\DeliveryAddress;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Support\Promotions\BogoRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-003` — THE PROMOTION THROUGH THE REAL BASKET, AND THE ORDER THE SHOPPER IS CHARGED.
 * =================================================================================================
 *
 * `BogoBasketAllocatorTest` proves the arithmetic and `BogoPromotionTest` proves the rule. Neither
 * touches a basket, and a promotion that is right in a unit test and absent from the checkout is
 * exactly the shape of the defect this requirement row recorded for a year.
 *
 * SO THIS FILE DRIVES THE SHIPPED PATHS, AND IT TOOK TWO SURFACES RATHER THAN ONE BECAUSE THE
 * OBVIOUS ONE DOES NOT CARRY THE FIGURE.
 *
 *  - `POST {slug}/cart-list-sidebar` (`CartController::cart_list_sidebar()`) is the basket reader's
 *    own door: its guest arm calls `Cart::cart_list_cookie()` and its signed-in arm calls
 *    `ApiController::cart_list()`, which are exactly the two readers the promotion is wired into,
 *    and its `sub_total` is the cart's `final_price` -- the figure the shopper is shown and charged.
 *    It also renders the three cart views, so the same request proves the arithmetic AND that the
 *    shopper was told about it.
 *  - `POST {slug}/applycoupon` is used ONLY for the coupon interaction. **It does not report the
 *    promotion at all**, which cost this file a red run worth recording: `apply_coupon()` builds and
 *    returns its OWN `$coupon_array`, not the cart's `$cart_array`, so `total_bogo_price` is absent
 *    from that response however correctly the basket was priced. What it DOES carry is
 *    `original_price`, the spend baseline it decided on, and that baseline is the POST-promotion
 *    subtotal -- which is the one thing the ordering rule needs.
 *  - `POST {slug}/process-order` places a real COD order through the web checkout, which prices
 *    through the same reader, so `orders.final_price` can be compared with what the basket showed.
 *
 * NO OUTBOUND CALL IS MADE FROM ANY OF THEM: the order is COD, so no gateway is reached.
 *
 * -------------------------------------------------------------------------------------------------
 * THE FOUR CLAIMS, AND WHY EACH NEEDS A BASKET RATHER THAN A UNIT
 * -------------------------------------------------------------------------------------------------
 *
 *  1. VARIANT LINES QUALIFY. The row said BOGO does not apply to variant products at all, because
 *     the vendored engine is skipped for them. Only a real basket with a real `ProductVariant` can
 *     show that the first-party rule reaches them.
 *  2. BOGO RESOLVES FIRST. The owner's ruling, and it is observable in exactly one place: the
 *     coupon's spend gate. A coupon whose `minimum_spend` sits BETWEEN the pre- and post-promotion
 *     subtotal is accepted in one order of resolution and refused in the other, which is why
 *     {@see self::test_a_coupon_is_measured_against_what_is_left_to_pay()} drives both directions.
 *  3. THE GUEST AND THE SIGNED-IN SHOPPER ARE CHARGED THE SAME. CLAUDE.md records a measured
 *     asymmetry between these two readers that charged two shoppers differently for one basket, so
 *     a change wired into both is only correct if both are driven.
 *  4. THE SHOPPER IS CHARGED THE FIGURE THEY WERE SHOWN. The owner's ruling asks for this
 *     explicitly, and the per-line-versus-preview divergence has already been real on the coupon
 *     path.
 */
final class BogoBasketPricingTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const UNIT_PRICE = 100.00;

    private const PROBE_CODE_PREFIX = 'BOGOPROBE';

    private $merchant;

    private $store;

    private $shopper;

    private $product;

    private $address;

    private int $country = 0;

    private int $state = 0;

    private int $city = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        Mail::fake();

        Cache::forget('admin_details');
        Cache::forget('super_admin_details');

        $ref = $this->uniqueFixtureRef();

        /*
         * THE STORE UNDER TEST IS NEITHER STORE 1 NOR ITS OWNER'S USER ID. `getCurrentStore()` hands
         * some principals the literal 1, so on a fixture where the three are one number a handler
         * reading the wrong one would still answer correctly.
         */
        $this->makeStore($this->makeMerchant());
        $this->makeMerchant();

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        $this->merchant->current_store = $this->store->id;

        $this->merchant->plan_id = (int) DB::table('plans')->insertGetId([
            'name' => 'bogo-' . $ref, 'price' => 0, 'themes' => '[]', 'storage_limit' => '100',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->merchant->save();
        Cache::forget('admin_details');

        $this->assertGreaterThan(1, (int) $this->store->id, 'premise: not store 1');

        /* MINTED, NOT INVENTED: `delivery_addresses` carries foreign keys on these columns. */
        $this->country = (int) DB::table('countries')->insertGetId(
            ['name' => 'BOGO-' . $ref, 'created_at' => now(), 'updated_at' => now()]);
        $this->state = (int) DB::table('states')->insertGetId(
            ['name' => 'BOGO-ST-' . $ref, 'country_id' => $this->country, 'created_at' => now(), 'updated_at' => now()]);
        $this->city = (int) DB::table('cities')->insertGetId(
            ['name' => 'BOGO-CT-' . $ref, 'country_id' => $this->country, 'state_id' => $this->state,
             'created_at' => now(), 'updated_at' => now()]);

        $this->shopper = Customer::withoutGlobalScopes()->forceCreate([
            'first_name' => 'Bogo', 'last_name' => 'Shopper',
            'email' => 'bogo-' . $ref . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('placeholder-password-for-tests-only'),
            'store_id' => $this->store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        $this->product = Product::forceCreate([
            'name' => 'BOGO shirt', 'slug' => 'bogo-' . $ref,
            'price' => self::UNIT_PRICE, 'sale_price' => self::UNIT_PRICE,
            'product_stock' => 50, 'track_stock' => 1, 'variant_product' => 0,
            'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $this->store->id, 'created_by' => $this->store->created_by,
        ]);

        $this->address = DeliveryAddress::forceCreate([
            'customer_id' => $this->shopper->id, 'store_id' => $this->store->id,
            'full_name' => 'Bogo Shopper', 'phone' => '0100000000', 'title' => 'home',
            'address' => 'Bogo Street', 'postcode' => 12345, 'default_address' => 1, 'type' => 0,
            'country_id' => $this->country, 'state_id' => $this->state, 'city_id' => $this->city,
        ]);
    }

    private function asAShopper(): self
    {
        $this->actingAs($this->shopper, 'customers');
        $this->app['auth']->shouldUse('web');

        return $this;
    }

    private function promotion(array $overrides = []): BogoRule
    {
        $values = $overrides + [
            'enabled' => true,
            'buyQty' => 2,
            'freeQty' => 1,
            'scope' => BogoRule::SCOPE_PRODUCT,
            'maxFreeUnits' => 10,
        ];

        return BogoRule::saveFor(
            (int) $this->store->id,
            (int) $this->merchant->id,
            (bool) $values['enabled'],
            (int) $values['buyQty'],
            (int) $values['freeQty'],
            (string) $values['scope'],
            (int) $values['maxFreeUnits'],
        );
    }

    /** `qty` units of the product, owned by the signed-in shopper. */
    private function signedInBasket(int $qty, int $variantId = 0): Cart
    {
        return Cart::withoutGlobalScopes()->forceCreate([
            'customer_id' => $this->shopper->id,
            'product_id' => $this->product->id,
            'variant_id' => $variantId,
            'qty' => $qty,
            'price' => self::UNIT_PRICE,
            'store_id' => $this->store->id,
        ]);
    }

    /** The guest twin: the same basket behind a `cart` cookie. */
    private function guestBasket(int $qty): string
    {
        $identifier = substr(str_pad('bogo' . $this->uniqueFixtureRef() . str_repeat('x', 40), 40, 'x'), 0, 40);

        Cart::withoutGlobalScopes()->forceCreate([
            'customer_id' => 0,
            'product_id' => $this->product->id,
            'variant_id' => 0,
            'qty' => $qty,
            'price' => self::UNIT_PRICE,
            'store_id' => $this->store->id,
            'cookie_session_id' => $identifier,
        ]);

        return $identifier;
    }

    /**
     * A COUPON WORTH NOTHING, USED AS A PROBE.
     *
     * `apply_coupon` reports the spend baseline it decided on as `original_price`, and that baseline
     * is the POST-promotion subtotal -- which is the figure this file needs to read. A probe worth
     * 0.00 changes no total, so every figure asserted through it is the basket's own.
     */
    private function probeCoupon(float $discount = 0.0, ?int $minimumSpend = null): string
    {
        $code = self::PROBE_CODE_PREFIX . '-' . strtoupper(bin2hex(random_bytes(4)));

        Coupon::withoutGlobalScopes()->forceCreate(array_filter([
            'coupon_name' => 'Bogo probe',
            'coupon_code' => $code,
            'coupon_type' => 'flat',
            'discount_amount' => $discount,
            'minimum_spend' => $minimumSpend,
            'coupon_limit' => 0,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'status' => 1,
            'store_id' => $this->store->id,
        ], static fn ($value) => $value !== null));

        return $code;
    }

    private function applyAsShopper(string $code)
    {
        return $this->asAShopper()->postJson('/' . $this->store->slug . '/applycoupon', [
            'coupon_code' => $code,
        ]);
    }

    private function applyAsGuest(string $code, string $basket)
    {
        return $this->withCookie('cart', $basket)
            ->postJson('/' . $this->store->slug . '/applycoupon', ['coupon_code' => $code]);
    }

    private function figure($response, string $key): float
    {
        $value = $response->json('data.' . $key);

        $this->assertNotNull($value, "no [{$key}] in " . json_encode($response->json()));

        return (float) str_replace(',', '', (string) $value);
    }

    /**
     * THE BASKET AS THE SHOPPER SEES IT, through whichever reader their session selects.
     *
     * `$basket` null signs the shopper in and takes `ApiController::cart_list()`; a cookie value
     * takes the guest's `Cart::cart_list_cookie()`. One helper for both so a case cannot
     * accidentally drive one reader while claiming to compare two.
     */
    private function basket(?string $basket = null)
    {
        $request = $basket === null
            ? $this->asAShopper()
            : $this->withCookie('cart', $basket);

        return $request->post('/' . $this->store->slug . '/cart-list-sidebar', []);
    }

    /** What the shopper is asked to pay for the merchandise, read off that surface. */
    private function payable($response): float
    {
        $this->assertSame(1, $response->json('status'), (string) $response->json('message'));

        $value = $response->json('sub_total');

        $this->assertNotNull($value, 'the basket reported no subtotal at all');

        return (float) str_replace(',', '', (string) $value);
    }

    /**
     * THE PROMOTION AS IT IS PRINTED, parsed out of the checkout view the same request rendered.
     *
     * Read from the HTML rather than from a JSON key on purpose: the owner's ruling asks that the
     * shopper be charged the figure the preview SHOWED, and a key nobody prints is not a preview.
     * Returns null when no promotion row was rendered, so "nothing was shown" and "0.00 was shown"
     * are different answers.
     */
    private function promotionShown($response, string $view = 'checkout_html_2'): ?float
    {
        $html = (string) $response->json($view);

        $this->assertNotSame('', $html, "the sidebar rendered no [{$view}]");

        if (! preg_match('/bogo_amount_currency[^>]*>(.*?)<\/span>/s', $html, $match)) {
            return null;
        }

        $printed = preg_replace('/[^0-9.]/', '', $match[1]);

        $this->assertNotSame('', (string) $printed,
            'a promotion row was rendered with no figure in it: ' . trim($match[1]));

        return (float) $printed;
    }

    /** The tax the checkout prints, parsed out of the same rendered view. */
    private function taxShown($response): float
    {
        $html = (string) $response->json('checkout_html_2');

        $this->assertTrue((bool) preg_match('/final_tax_price[^>]*>(.*?)<\/span>/s', $html, $match),
            'the checkout printed no tax row at all');

        return (float) preg_replace('/[^0-9.]/', '', $match[1]);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Premises
     * ---------------------------------------------------------------------------------------------
     */

    public function test_premise_no_vendored_module_is_loaded_so_these_are_the_first_party_readers(): void
    {
        /*
         * CLAUDE.md: most WorkDo modules load only if a test inserts an `add_on_managers` row, so
         * with the table empty the basket readers take their first-party branches -- which are the
         * ones this change touches. Without this premise a green run here could be measuring a
         * vendored path that no production store is on either.
         */
        $this->assertSame(0, (int) DB::table('add_on_managers')->count());
        $this->assertFalse(BogoRule::standsDownFor((int) $this->store->id),
            'the vendored pricing engine is the authority on this fixture, so the promotion would '
            . 'stand down and every case below would hold vacuously');
    }

    public function test_premise_the_basket_prices_at_the_full_subtotal_with_no_promotion(): void
    {
        $this->signedInBasket(3);

        $basket = $this->basket();

        $this->assertSame(300.00, $this->payable($basket),
            'three units at 100.00 do not price at 300.00, so every figure below is read against '
            . 'the wrong baseline');
        $this->assertNull($this->promotionShown($basket),
            'a store that has saved no promotion is printing a promotion row');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The promotion in the basket
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_qualifying_basket_is_priced_with_the_cheapest_unit_free(): void
    {
        $this->promotion();
        $this->signedInBasket(3);

        $basket = $this->basket();
        $payable = $this->payable($basket);

        $this->assertSame(200.00, $payable,
            'buy two get one free on three 100.00 units is 100.00 off, so the basket is 200.00');
        $this->assertSame(100.00, $this->promotionShown($basket),
            'the shopper was charged the promoted figure but shown a different saving');

        /*
         * MINOR UNITS, in the form the owner asked for: a figure that does not survive a round to
         * two places is not a price anybody can be charged. `$x * 100` is NOT the check -- CLAUDE.md
         * records `0.07 * 100 === 7.000000000000001`.
         */
        $this->assertSame(round($payable, 2), $payable);

        /* And the same request's second view agrees, so the cart page and the checkout cannot
           disagree about what the promotion gave. */
        $this->assertSame(100.00, $this->promotionShown($basket, 'checkout_html'));
        $this->assertSame(100.00, $this->promotionShown($basket, 'html'));

        /*
         * THE SENTENCE, THROUGH THE SIGNED-IN READER. The bilingual case below drives the GUEST
         * reader, so without this the `ApiController::cart_list()` half of the two-reader wiring
         * could stop telling a signed-in shopper anything and no case would notice -- which a
         * mutation on exactly that line proved.
         */
        $this->assertStringContainsString('Buy 2, get 1 free', (string) $basket->json('checkout_html_2'));
    }

    public function test_a_basket_that_does_not_qualify_is_priced_in_full(): void
    {
        $this->promotion();
        $this->signedInBasket(2);

        $basket = $this->basket();

        $this->assertSame(200.00, $this->payable($basket),
            'two units under a buy-two-get-one rule are one short of a group, and a group is '
            . 'buy + free = three units');
        $this->assertNull($this->promotionShown($basket));
    }

    public function test_two_variants_of_one_product_qualify_together(): void
    {
        /*
         * THE CASE THE REQUIREMENT ROW WAS ABOUT. The vendored engine is skipped for a line with a
         * `variant_id` -- and contains the string `variant` zero times -- so BOGO never reached a
         * variant basket. Two sizes, one unit each, buy one get one: under the default scope they
         * are two units of one product and the cheaper one is free.
         */
        $this->promotion(['buyQty' => 1, 'freeQty' => 1]);

        /*
         * `price` AND `stock`, measured off the migration rather than guessed. The first draft wrote
         * `original_price`/`final_price`/`variant_stock` -- names this project's cart ARRAY uses --
         * and SQLite refused the insert. `Product::ProductPrice()` prices a variant line from
         * `product_variants.price`, so that is the column the figures below have to be in.
         */
        $large = ProductVariant::forceCreate([
            'product_id' => $this->product->id,
            'variant' => 'Large',
            'sku' => 'BOGO-L-' . $this->uniqueFixtureRef(),
            'price' => 120.00,
            'stock' => 10,
            'store_id' => $this->store->id,
        ]);

        $small = ProductVariant::forceCreate([
            'product_id' => $this->product->id,
            'variant' => 'Small',
            'sku' => 'BOGO-S-' . $this->uniqueFixtureRef(),
            'price' => 80.00,
            'stock' => 10,
            'store_id' => $this->store->id,
        ]);

        /*
         * A REAL VARIANT PRODUCT, not just `variant_product = 1`. The cart views print the variant's
         * attribute names through `ProductVariant::variantlist()`, which `json_decode`s
         * `products.product_attribute` and iterates it unguarded -- so a product flagged as having
         * variants but carrying no attribute JSON is a 500 in the sidebar, which is how this case
         * first failed. Seeded here so the view renders the way it does for a real variant basket.
         */
        $attribute = (int) DB::table('product_attributes')->insertGetId([
            'name' => 'Size', 'slug' => 'size-' . $this->uniqueFixtureRef(),
            'store_id' => $this->store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->product->variant_product = 1;
        $this->product->product_attribute = json_encode([['attribute_id' => $attribute]]);
        $this->product->save();

        Cart::withoutGlobalScopes()->forceCreate([
            'customer_id' => $this->shopper->id, 'product_id' => $this->product->id,
            'variant_id' => $large->id, 'qty' => 1, 'price' => 120.00, 'store_id' => $this->store->id,
        ]);

        Cart::withoutGlobalScopes()->forceCreate([
            'customer_id' => $this->shopper->id, 'product_id' => $this->product->id,
            'variant_id' => $small->id, 'qty' => 1, 'price' => 80.00, 'store_id' => $this->store->id,
        ]);

        $basket = $this->basket();

        $this->assertSame(80.00, $this->promotionShown($basket),
            'a basket of two variants of one product was given nothing (null), or the wrong unit '
            . 'was made free -- the cheapest qualifying unit is the 80.00 one, which is the rule '
            . 'that is not gameable by reordering a cart');
        $this->assertSame(120.00, $this->payable($basket),
            '120.00 + 80.00 with the cheaper unit free is 120.00');
    }

    /**
     * A 10% EXCLUSIVE BAND ON THE PRODUCT, which is what makes the per-line write observable.
     */
    private function taxBand(): void
    {
        $taxId = (int) DB::table('taxes')->insertGetId([
            'name' => 'VAT', 'store_id' => $this->store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('tax_methods')->insert([
            'name' => 'VAT 10%', 'tax_id' => $taxId, 'tax_rate' => 10, 'priority' => 1,
            'store_id' => $this->store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->product->tax_id = $taxId;
        $this->product->save();
    }

    public function test_the_promotion_reduces_what_is_taxed_and_not_only_the_total(): void
    {
        /*
         * THE PER-LINE WRITE, AND THE ONLY PLACE IT IS OBSERVABLE.
         *
         * The wiring does two things: it reduces the BASKET total, and it carries the promotion as
         * each LINE's first discount in the array the coupon allocator and the tax band both read.
         * With no tax configured the second half is invisible -- the coupon's share is proportional,
         * so the coupon total comes out the same whichever figure the lines carry -- and a mutation
         * reverting it survived every other case in this file. A tax band is what makes it visible,
         * and it is a REAL requirement rather than a probe: a free item must not be taxed.
         *
         * THE ARITHMETIC. The band is exclusive, so `Product::ProductPrice()` already charges
         * 110.00 a unit; three units are 330.00 and the cheapest unit free leaves 220.00, of which
         * the tax is `220 - 220/1.1 = 20.00`. Taxing the pre-promotion line charges 30.00, and
         * handing the band's self-check a reduced price without the matching discount makes it
         * report the line as carrying no band at all and ADD 22.00 on top -- which is the defect
         * this slice measured and is why the figure is pinned rather than bounded.
         */
        $this->taxBand();
        $this->signedInBasket(3);

        $before = $this->basket();

        $this->assertSame(330.00, $this->payable($before), 'premise: the band is charged at all');
        $this->assertSame(30.00, $this->taxShown($before), 'premise: the tax on the full basket');

        $this->promotion();

        $after = $this->basket();

        $this->assertSame(220.00, $this->payable($after));
        $this->assertSame(110.00, $this->promotionShown($after));
        $this->assertSame(20.00, $this->taxShown($after),
            'the free item was still taxed, so the shopper pays tax on something they were given');
    }

    public function test_the_guest_readers_tax_is_reduced_by_the_promotion_too(): void
    {
        /*
         * THE TWIN, IN ITS OWN CASE RATHER THAN A SECOND LOOP ITERATION -- and the reason is a
         * false reading this file produced and then caught.
         *
         * `actingAs()` PERSISTS FOR THE REST OF THE TEST, and `cart_list_sidebar()` branches on
         * `auth('customers')->guest()`. So a case that drove the signed-in reader and then passed a
         * `cart` cookie took the SIGNED-IN arm both times: the "guest" assertions were measuring the
         * other reader, they passed, and a mutation reverting the guest reader's own tax call
         * SURVIVED. One reader per case is the shape that cannot do that.
         */
        $this->taxBand();
        $basket = $this->guestBasket(3);

        $before = $this->basket($basket);

        $this->assertSame(330.00, $this->payable($before), 'premise: the band is charged at all');
        $this->assertSame(30.00, $this->taxShown($before), 'premise: the tax on the full basket');

        $this->promotion();

        $after = $this->basket($basket);

        $this->assertSame(220.00, $this->payable($after));
        $this->assertSame(110.00, $this->promotionShown($after));
        $this->assertSame(20.00, $this->taxShown($after),
            'the guest pays tax on an item they were given, so the two readers charge differently');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The owner's ordering rule, observed where it is observable
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_coupon_is_measured_against_what_is_left_to_pay(): void
    {
        /*
         * THE DECISIVE CASE FOR THE ORDER OF RESOLUTION, and the only place the order is visible at
         * all: a coupon whose minimum basket sits BETWEEN the two subtotals. Three 100.00 units are
         * 300.00 before the promotion and 200.00 after it, and this coupon asks for 250.00.
         *
         *   coupon first  -> the gate sees 300.00 -> accepted -> the shopper gets both
         *   BOGO first    -> the gate sees 200.00 -> refused  -> which is the ruling
         *
         * BOTH DIRECTIONS ARE DRIVEN because the refusal alone could come from anything.
         */
        $code = $this->probeCoupon(20.00, 250);

        $this->signedInBasket(3);

        $withoutPromotion = $this->applyAsShopper($code);

        $this->assertSame(1, $withoutPromotion->json('status'),
            'the control failed: the coupon is refused on a 300.00 basket even with no promotion, '
            . 'so the refusal below would prove nothing');
        $this->assertSame(20.00, $this->figure($withoutPromotion, 'coupon_discount_amount'));

        $this->promotion();

        $withPromotion = $this->applyAsShopper($code);

        $this->assertSame(0, $withPromotion->json('status'),
            'the coupon was accepted on a basket that is only 200.00 once the promotion is taken '
            . 'off, so the coupon was resolved BEFORE the promotion');
        $this->assertStringContainsString('minimum spend', (string) $withPromotion->json('data.message'));
    }

    public function test_a_coupon_the_remaining_basket_still_earns_applies_on_top(): void
    {
        /*
         * THE OTHER HALF: resolving BOGO first does not mean a coupon stops working. A coupon with
         * no minimum applies to what is left, and the two discounts are reported separately so a
         * merchant can tell them apart in a reconciliation.
         */
        $this->promotion();
        $this->signedInBasket(3);

        $this->assertSame(100.00, $this->promotionShown($this->basket()),
            'premise: the promotion is live on this basket');

        $response = $this->applyAsShopper($this->probeCoupon(20.00));

        $this->assertSame(1, $response->json('status'), (string) $response->json('message'));
        $this->assertSame(20.00, $this->figure($response, 'coupon_discount_amount'));
        $this->assertSame(200.00, $this->figure($response, 'original_price'),
            'the coupon was measured against the pre-promotion subtotal');
        $this->assertSame(180.00, $this->figure($response, 'final_price'),
            '300.00 less 100.00 of promotion less 20.00 of coupon');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * The guest twin
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_guest_and_a_signed_in_shopper_are_charged_the_same(): void
    {
        /*
         * TWO READERS, ONE BASKET SHAPE. CLAUDE.md records a measured asymmetry between
         * `Cart::cart_list_cookie()` and `ApiController::cart_list()` that charged a shopper who
         * signed in more than the same shopper who did not. The promotion is wired into both, so
         * both are read here and the figures must be identical.
         */
        $this->promotion();

        $guest = $this->basket($this->guestBasket(3));

        $this->assertSame(200.00, $this->payable($guest),
            'the guest basket was given nothing, so the two readers disagree');
        $this->assertSame(100.00, $this->promotionShown($guest));

        $this->signedInBasket(3);
        $signedIn = $this->basket();

        $this->assertSame($this->payable($guest), $this->payable($signedIn),
            'a shopper is charged differently depending on whether they signed in');
        $this->assertSame($this->promotionShown($guest), $this->promotionShown($signedIn),
            'the two readers print different savings for one basket');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * What the shopper sees, and what they are charged
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_checkout_tells_the_shopper_about_the_promotion_in_their_own_language(): void
    {
        /*
         * A DISCOUNT A SHOPPER CANNOT SEE READS AS A PRICING MISTAKE. The row is rendered only when
         * the promotion took something off, which is why
         * `BilingualCartCheckoutHarnessTest::NOT_REACHED_BY_THIS_FIXTURE` declares the label -- and
         * this is the case that discharges that declaration by exercising it in both languages.
         */
        $this->promotion();
        $basket = $this->guestBasket(3);

        /*
         * READ THE HTML, NOT `json_encode()` OF IT. The first draft of this case asserted against
         * `json_encode($response->json())`, which escapes every Arabic character to `\uXXXX`, so
         * the Arabic half failed against a page that was rendering correctly. Measured.
         */
        $labels = [
            'en' => ['Promotion', 'You saved', 'Buy 2, get 1 free'],
            'ar' => ['عرض ترويجي', 'وفَّرت', 'اشترِ 2 واحصل على 1 مجانًا'],
        ];

        foreach ($labels as $language => $expected) {
            $this->store->default_language = $language;
            $this->store->save();

            $response = $this->basket($basket);

            $this->assertSame(200, $response->status());
            $this->assertSame(100.00, $this->promotionShown($response),
                "the promotion is not priced in [{$language}]");

            foreach (['checkout_html_2', 'checkout_html', 'html'] as $view) {
                $html = (string) $response->json($view);

                foreach ($expected as $label) {
                    $this->assertStringContainsString($label, $html,
                        "[{$view}] does not say [{$label}] in [{$language}], so a shopper sees a "
                        . 'total lower than the items with nothing to explain it');
                }
            }
        }
    }

    public function test_the_shopper_is_charged_the_figure_the_basket_showed_them(): void
    {
        /*
         * THE OWNER'S RULING ASKS FOR THIS EXPLICITLY, and the per-line-versus-preview divergence
         * has already been a real defect on the coupon path this week.
         *
         * `POST {slug}/process-order` is the shipped web checkout. It prices through
         * `ApiController::cart_list()` -- the same reader the basket figure came from -- so the two
         * CANNOT be read from one computation: the basket figure is read first, from a separate
         * request, and the order is compared with it afterwards.
         */
        $this->promotion();
        $this->signedInBasket(3);

        $preview = $this->basket();
        $shown = $this->payable($preview);

        $this->assertSame(200.00, $shown, 'premise: the basket showed the promoted figure');
        $this->assertSame(100.00, $this->promotionShown($preview),
            'premise: and it told the shopper where the 100.00 went');

        $this->asAShopper()->post('/' . $this->store->slug . '/process-order', [
            'slug' => $this->store->slug,
            'store_id' => $this->store->id,
            'customer_id' => $this->shopper->id,
            'payment_type' => 'cod',
            'billing_address_id' => $this->address->id,
            'billing_info' => [
                'firstname' => 'Bogo', 'lastname' => 'Shopper',
                'email' => $this->shopper->email,
                'billing_user_telephone' => '0100000000',
                'billing_address' => 'Bogo Street',
                'billing_postecode' => '12345',
                'billing_country' => $this->country,
                'billing_state' => $this->state,
                'billing_city' => $this->city,
                'billing_company_name' => '',
                'delivery_address' => 'Bogo Street',
                'delivery_postcode' => '12345',
                'delivery_country' => $this->country,
                'delivery_state' => $this->state,
                'delivery_city' => $this->city,
            ],
        ]);

        /* `Order` is in no `scoped_models` list, so nothing filters it; written anyway so a later
           addition to the allowlist cannot change what this read answers. */
        $order = Order::withoutGlobalScopes()
            ->where('store_id', $this->store->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($order, 'no order was placed, so nothing here is measured');

        $charged = (float) $order->getAttributes()['final_price'];

        $this->assertSame($shown, $charged,
            'the shopper was charged a figure the basket never showed them');
        $this->assertSame(round($charged, 2), $charged, 'the charge is not a payable figure');
    }
}
