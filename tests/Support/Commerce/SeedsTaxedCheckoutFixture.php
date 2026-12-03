<?php

namespace Tests\Support\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\DeliveryAddress;
use App\Models\Product;
use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Models\Tax;
use App\Models\TaxMethod;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * A taxed storefront store, shopper, basket and shipping method — the fixture `GAP-143`'s
 * measurements are made on, in one place rather than copied per test file.
 *
 * EXTRACTED RATHER THAN COPIED FOR A MEASURED REASON. `GAP-1397` and `GAP-1398` are two further
 * paths that carry the same defect as `GAP-143` (a), and each needs this same store. A third and
 * fourth copy of a 120-line fixture is the same hazard as a third copy of a figure: they drift,
 * and the one that drifts is the one nobody re-measures. `TaxBandDoubleApplicationMeasurementTest`
 * deliberately keeps its OWN copy with its own values — that file exists to re-measure the finding
 * independently — so this trait is used by the paths discovered after it, not by it.
 *
 * Every premise this fixture depends on is asserted here, so a test using it cannot pass because
 * the store, the band or the carriage silently failed to exist.
 */
trait SeedsTaxedCheckoutFixture
{
    protected $ssMerchant;

    protected $ssStore;

    protected $ssShopper;

    protected $ssProduct;

    protected $ssTax;

    protected $ssMethod;

    protected $ssAddress;

    protected int $ssCountry = 0;

    protected int $ssState = 0;

    protected int $ssCity = 0;

    protected float $ssUnit = 0.0;

    protected int $ssQty = 0;

    protected float $ssRate = 0.0;

    protected float $ssShip = 0.0;

    /**
     * @param  array<string,string>  $taxOptions  rows for `tax_options`; the EXCLUSIVE pair is
     *                                            `['price_type' => 'exclusive', 'shop_price' => 'exclusive']`
     *                                            and the inclusive one `['inclusive', 'including']`
     */
    protected function seedTaxedCheckout(float $unit, int $qty, float $rate, float $ship, array $taxOptions = []): void
    {
        $this->ssUnit = $unit;
        $this->ssQty = $qty;
        $this->ssRate = $rate;
        $this->ssShip = $ship;

        Mail::fake();

        /* Several handlers memoise the platform admin for an hour and CACHE_STORE=array outlives
           the fixture, so a store created after the first request would be invisible. */
        Cache::forget('admin_details');
        Cache::forget('super_admin_details');

        $ref = 'gw' . random_int(100000, 999999);

        /* NEITHER STORE 1 NOR ITS OWNER'S USER ID: `getCurrentStore()` hands some principals the
           literal 1 and `Utility::Setting()`'s unauthenticated fallback reads `created_by = 1,
           store_id = 1`, so on a fixture where those are one number a handler resolving the wrong
           one would still answer correctly. */
        $this->makeStore($this->makeMerchant());
        $this->makeMerchant();

        $this->ssMerchant = $this->makeMerchant();
        $this->ssStore = $this->makeStore($this->ssMerchant, ['default_language' => 'en']);
        $this->ssMerchant->current_store = $this->ssStore->id;

        $this->assertGreaterThan(1, (int) $this->ssStore->id, 'premise: the store under test is not store 1');
        $this->assertNotSame((int) $this->ssStore->id, (int) $this->ssStore->created_by,
            'premise: the store id is not its owner\'s user id either');

        /* `plans.shipping_method = 'on'` IS THE GATE ON CARRIAGE: with it off, `processShipping()`
           returns `delivery_price = 0` without calling `get_shipping_method()` at all. */
        $planId = (int) DB::table('plans')->insertGetId([
            'name' => 'taxcheckout-' . $ref, 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'shipping_method' => 'on',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->ssMerchant->plan_id = $planId;
        $this->ssMerchant->save();
        Cache::forget('admin_details');

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => $this->ssMerchant->id,
                'store_id' => $this->ssStore->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        (new \App\Models\Setting)->flushCache();

        foreach ($taxOptions as $name => $value) {
            DB::table('tax_options')->insert([
                'name' => $name, 'value' => $value, 'store_id' => $this->ssStore->id,
                'created_by' => $this->ssMerchant->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        /* MINTED, NOT INVENTED: the tax and address tables carry foreign keys on the jurisdiction
           columns, so arbitrary integers insert nothing and every figure would read off an empty
           payload. */
        $this->ssCountry = (int) DB::table('countries')->insertGetId(
            ['name' => 'GW-' . $ref, 'created_at' => now(), 'updated_at' => now()]);
        $this->ssState = (int) DB::table('states')->insertGetId(
            ['name' => 'GW-ST-' . $ref, 'country_id' => $this->ssCountry, 'created_at' => now(), 'updated_at' => now()]);
        $this->ssCity = (int) DB::table('cities')->insertGetId(
            ['name' => 'GW-CT-' . $ref, 'country_id' => $this->ssCountry, 'state_id' => $this->ssState,
                'created_at' => now(), 'updated_at' => now()]);

        $this->ssShopper = Customer::forceCreate([
            'first_name' => 'Gateway', 'last_name' => 'Shopper',
            'email' => 'gateway-' . $ref . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('x'), 'store_id' => $this->ssStore->id,
            'status' => 1, 'register_type' => 'email',
        ]);

        /* THE RATE LIVES ON `tax_methods`, NOT ON `taxes`: `taxes` carries only a name and a store. */
        $this->ssTax = Tax::forceCreate(['name' => 'GW VAT', 'store_id' => $this->ssStore->id]);

        TaxMethod::forceCreate([
            'name' => 'GW band', 'tax_rate' => (string) $rate, 'tax_id' => $this->ssTax->id,
            'country_id' => $this->ssCountry, 'state_id' => $this->ssState, 'city_id' => $this->ssCity,
            'priority' => '1', 'store_id' => $this->ssStore->id,
        ]);
        (new Tax)->flushCache();
        (new TaxMethod)->flushCache();

        /* `products.tax_id` IS LOAD-BEARING: the tax is resolved from the PRODUCT's class, so a
           Tax row and a matching TaxMethod are not enough on their own. */
        $this->ssProduct = Product::forceCreate([
            'name' => 'GW product', 'slug' => 'gateway-' . $ref,
            'price' => $unit, 'sale_price' => $unit, 'product_stock' => 500, 'track_stock' => 1,
            'variant_product' => 0, 'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $this->ssStore->id, 'created_by' => $this->ssStore->created_by,
            'tax_id' => (string) $this->ssTax->id,
        ]);

        $zone = ShippingZone::create([
            'zone_name' => 'GW zone', 'country_id' => $this->ssCountry, 'state_id' => $this->ssState,
            'shipping_method' => '1', 'store_id' => $this->ssStore->id,
        ]);

        /* `Local pickup` IS LOAD-BEARING: `get_shipping_method()` selects the cost arm by comparing
           this free-text column with three hardcoded English names and charges 0 for anything else
           (GAP-262), so a name the handler honours is what makes carriage measurable at all. */
        $this->ssMethod = ShippingMethod::create([
            'method_name' => 'Local pickup', 'zone_id' => $zone->id, 'cost' => $ship,
            'calculation_type' => 'fixed', 'shipping_requires' => '1', 'store_id' => $this->ssStore->id,
        ]);
        (new ShippingZone)->flushCache();
        (new ShippingMethod)->flushCache();

        $this->ssAddress = DeliveryAddress::forceCreate([
            'customer_id' => $this->ssShopper->id, 'store_id' => $this->ssStore->id,
            'full_name' => 'Gateway Shopper', 'phone' => '0100000000', 'title' => 'home',
            'address' => 'GW Street', 'postcode' => 12345, 'default_address' => 1, 'type' => 0,
            'country_id' => $this->ssCountry, 'state_id' => $this->ssState, 'city_id' => $this->ssCity,
        ]);

        Cart::forceCreate([
            'customer_id' => $this->ssShopper->id, 'product_id' => $this->ssProduct->id,
            'variant_id' => 0, 'qty' => $qty, 'price' => $unit, 'store_id' => $this->ssStore->id,
        ]);
        (new Cart)->flushCache();

        /*
         * THE PREMISE IS CONFIGURATION-DEPENDENT AND IS ASSERTED IN THE RIGHT DIRECTION FOR EACH.
         *
         * `Product::ProductPrice()` embeds the band UNLESS the inclusive PAIR is set
         * (`price_type == 'inclusive' AND shop_price == 'including'`) -- read from the method, not
         * assumed. Asserting the exclusive identity on an inclusive fixture would fail against
         * correct code, and asserting nothing would let an untaxed fixture produce a vacuous pass.
         */
        $inclusivePair = ($taxOptions['price_type'] ?? null) === 'inclusive'
            && ($taxOptions['shop_price'] ?? null) === 'including';

        $this->assertSame(
            $inclusivePair ? round($unit, 2) : round($unit * (1 + $rate / 100), 2),
            round((float) Product::ProductPrice($this->ssStore->slug, $this->ssProduct->id, 0), 2),
            $inclusivePair
                ? 'premise: an inclusive store\'s typed price is final, so the engine adds nothing'
                : 'premise: the pricing engine embeds the band in the line price, which is the '
                    . 'whole reason a second application is possible. If this fails the fixture is '
                    . 'not taxed and every figure below is vacuous.'
        );
    }

    /**
     * `actingAs($c, 'customers')` also calls `shouldUse('customers')`, which makes `auth()->user()`
     * — the DEFAULT guard, which `getCurrentStore()` reads — the Customer. In production the
     * default guard is `web` with nobody in it. Putting it back is what makes this a production
     * shopper (`CLAUDE.md`, `PlatformUploaderDoorsTest::asAShopper`).
     */
    protected function asTaxedShopper(): self
    {
        $this->actingAs($this->ssShopper, 'customers');
        $this->app['auth']->shouldUse('web');

        return $this;
    }

    /** @return array<string, mixed> */
    protected function taxedBillingInfo(): array
    {
        return [
            'firstname' => 'Gateway', 'lastname' => 'Shopper', 'email' => $this->ssShopper->email,
            'billing_user_telephone' => '0100000000', 'billing_address' => 'GW Street',
            'billing_postecode' => '12345', 'billing_country' => $this->ssCountry,
            'billing_state' => $this->ssState, 'billing_city' => $this->ssCity,
            'billing_company_name' => '', 'delivery_address' => 'GW Street',
            'delivery_postcode' => '12345', 'delivery_country' => $this->ssCountry,
            'delivery_state' => $this->ssState, 'delivery_city' => $this->ssCity,
        ];
    }

    /** The three cart reads a browser makes before it posts the checkout. */
    protected function primeTaxedCheckout(): void
    {
        $shippingData = $this->asTaxedShopper()->post('/' . $this->ssStore->slug . '/get-shipping-data', [
            'address_id' => $this->ssAddress->id, 'countryId' => $this->ssCountry,
            'stateId' => $this->ssState, 'cityId' => $this->ssCity,
            'coupon_code' => '', 'total_coupon_amount' => '',
        ]);
        $this->assertSame(200, $shippingData->status(), 'premise: get-shipping-data answered 200');

        $method = $this->asTaxedShopper()->post('/' . $this->ssStore->slug . '/shipping-method', [
            'method_id' => $this->ssMethod->id, 'billing_address_id' => $this->ssAddress->id,
            'countryId' => $this->ssCountry, 'stateId' => $this->ssState, 'cityId' => $this->ssCity,
        ]);
        $this->assertSame(200, $method->status(), 'premise: shipping-method answered 200');

        $tax = $this->asTaxedShopper()->post('/' . $this->ssStore->slug . '/get-tax-data', [
            'product_id' => $this->ssProduct->id, 'billing_address_id' => $this->ssAddress->id,
            'countryId' => $this->ssCountry, 'stateId' => $this->ssState, 'cityId' => $this->ssCity,
            'total_coupon_amount' => '',
            'billing_info' => [
                'delivery_country' => $this->ssCountry, 'delivery_state' => $this->ssState,
                'delivery_city' => $this->ssCity,
            ],
        ]);
        $this->assertSame(200, $tax->status(), 'premise: get-tax-data answered 200');
    }

    /** @param  array<string,mixed>  $extra */
    protected function postTaxedCheckout(string $paymentType, array $extra = [])
    {
        return $this->asTaxedShopper()->post('/' . $this->ssStore->slug . '/process-order', array_merge([
            'slug' => $this->ssStore->slug, 'store_id' => $this->ssStore->id,
            'customer_id' => $this->ssShopper->id, 'payment_type' => $paymentType,
            'method_id' => $this->ssMethod->id, 'billing_address_id' => $this->ssAddress->id,
            'billing_info' => $this->taxedBillingInfo(),
        ], $extra));
    }
}
