<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\DeliveryAddress;
use App\Models\Product;
use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Models\Store;
use App\Models\Tax;
use App\Models\TaxMethod;
use App\Models\User;
use App\Services\OrderTotalReconciler;
use App\Support\Commerce\SingleTaxApplication;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `GAP-143` (a) / work-queue `S21.4` — THE DOUBLE TAX APPLICATION, RE-MEASURED INDEPENDENTLY.
 * =================================================================================================
 *
 * WHY A SECOND FILE BESIDE `Gap143ShippingTaxOrderTotalsTest`. That file pins the 267.00 as the
 * known-bad charge, on one fixture, with one derivation. This file was written to answer a
 * different question — *is the finding true, and how far does it reach* — and it is deliberately
 * NOT a copy of that one's fixture: every figure here is seeded with its own values and read back
 * raw, and the second fixture (3 x 50.00 at 20% with 15.00 of carriage) exists so that a
 * coincidence on 2 x 100.00 at 10% cannot explain the result.
 *
 * EVERY FIGURE BELOW WAS EXECUTED ON 2026-12-02 and each case states it in its own failure message.
 * Read raw through `DB::table('orders')` and not through Eloquent: `Order` is `Cachable`, and
 * `CLAUDE.md` records three measured false readings from exactly that.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT WAS MEASURED, IN ONE TABLE
 * -------------------------------------------------------------------------------------------------
 *                                                    product   tax   delivery   final   reconciles
 *   web cod, in jurisdiction  (2x100 @10% +25)        220.00  22.00     25.00  267.00   yes
 *   web cod, in jurisdiction  (3x50  @20% +15)        180.00  36.00     15.00  231.00   yes
 *   web cod, INCLUSIVE pricing(2x100 @10% +25)        200.00  18.18     25.00  243.18   yes
 *   web cod, OUTSIDE the band (2x100 @10% +25)        220.00   0.00     25.00  245.00   yes
 *   whatsapp, in jurisdiction (2x100 @10% +25)        242.00  22.00     25.00  245.00   NO
 *   api place_order, shipping OFF                     242.00   0.00      0.00  220.00   NO
 *   api place_order, shipping ON                      -- HTTP 500, TypeError, no row --
 *
 * THREE CONSEQUENCES, each its own case below.
 *
 * 1. **THE RECONCILING ROWS ARE THE WRONG ONES.** Every row that adds up overcharges; the two that
 *    do not add up charge correctly or undercharge. An arithmetic-consistency check cannot see this
 *    class of defect, and `OrderTotalReconciler` answers `matches: true` on the 267.00.
 *
 * 2. **245.00 IS THE PRODUCT'S OWN ANSWER, TWICE.** `whatsapp()` charges it on the same basket
 *    because it derives its total before any jurisdiction is known; and the COD writer charges it
 *    for a shopper outside the band, because the filter then adds nothing while `ProductPrice()`
 *    has already embedded the band. So the corrected total is not an engineering preference.
 *
 * 3. **INCLUSIVE PRICING OVERCHARGES TOO, AND THE GAP REGISTER DOES NOT RECORD IT.** With
 *    `price_type=inclusive` and `shop_price=including` the merchant has said the typed price
 *    already contains tax. `ProductPrice()` correctly adds nothing — and the cart then EXTRACTS the
 *    contained 18.18 and adds it on top: 200.00 + 18.18 + 25.00 = 243.18 where 225.00 is owed.
 *    A different mechanism from the exclusive case (extraction rather than compounding) with the
 *    same direction, and it is a SECOND finding.
 *
 * NOT FIXED HERE, AND NOT FIXABLE HERE. `CLAUDE.md` §2 reserves "material changes to
 * prices/payments" to the owner. `App\Support\Commerce\SingleTaxApplication` holds the corrected
 * derivation, is wired into nothing, and `Tests\Unit\Commerce\SingleTaxApplicationTest` asserts
 * both halves of that. The analysis, the writer map and the three questions that are the owner's
 * are in `docs/development/phase-4/PHASE-04-GAP-143-TAX-DOUBLE-APPLICATION.md`.
 *
 * THESE CASES PIN WHAT IS, NOT WHAT SHOULD BE. If the owner rules, they fail with the corrected
 * figures; invert them in the same change and cite the ruling. Do not relax them.
 */
final class TaxBandDoubleApplicationMeasurementTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $merchant;

    private Store $store;

    private Customer $shopper;

    private Product $product;

    private Tax $tax;

    private ShippingMethod $method;

    private DeliveryAddress $address;

    private int $country;

    private int $state;

    private int $city;

    private float $unit = 0.0;

    private int $qty = 0;

    private float $rate = 0.0;

    private float $ship = 0.0;

    /**
     * @param  array<string, string>  $taxOptions  rows for `tax_options`; EMPTY is the ordinary
     *                                             store, because nothing seeds that table and the
     *                                             inclusive behaviour needs the PAIR.
     */
    private function seedFixture(float $unit, int $qty, float $rate, float $ship, array $taxOptions = []): void
    {
        $this->unit = $unit;
        $this->qty = $qty;
        $this->rate = $rate;
        $this->ship = $ship;

        Mail::fake();

        /* Several handlers memoise the platform admin for an hour and CACHE_STORE=array outlives
           the fixture, so a store created after the first request would be invisible. */
        Cache::forget('admin_details');
        Cache::forget('super_admin_details');

        $ref = $this->uniqueFixtureRef();

        /*
         * THE STORE UNDER TEST IS NEITHER STORE 1 NOR ITS OWNER'S USER ID. `getCurrentStore()`
         * hands some principals the literal 1 and `Utility::Setting()`'s unauthenticated fallback
         * reads `created_by = 1, store_id = 1`, so on a fixture where those are one number a
         * handler resolving the wrong one would still answer correctly.
         */
        $this->makeStore($this->makeMerchant());   // store 1, owned by user 1
        $this->makeMerchant();                      // a user who owns nothing

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);
        $this->merchant->current_store = $this->store->id;

        $this->assertGreaterThan(1, (int) $this->store->id,
            'premise: the store under test is not store 1');
        $this->assertNotSame((int) $this->store->id, (int) $this->store->created_by,
            'premise: the store id is not its owner\'s user id either');

        /* `plans.shipping_method = 'on'` IS THE GATE ON THE WHOLE MEASUREMENT: with it off,
           `processShipping()` returns `delivery_price = 0` without calling `get_shipping_method()`. */
        $planId = (int) DB::table('plans')->insertGetId([
            'name' => 'taxdouble-' . $ref,
            'price' => 0,
            'themes' => '[]',
            'storage_limit' => '100',
            'shipping_method' => 'on',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->merchant->plan_id = $planId;
        $this->merchant->save();
        Cache::forget('admin_details');

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => $this->merchant->id,
                'store_id' => $this->store->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        (new \App\Models\Setting)->flushCache();

        foreach ($taxOptions as $name => $value) {
            DB::table('tax_options')->insert([
                'name' => $name, 'value' => $value, 'store_id' => $this->store->id,
                'created_by' => $this->merchant->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        /* MINTED, NOT INVENTED: the tax and address tables carry foreign keys on the jurisdiction
           columns, so arbitrary integers insert nothing and every figure would be read off an
           empty payload. */
        $this->country = (int) DB::table('countries')->insertGetId(
            ['name' => 'TD-' . $ref, 'created_at' => now(), 'updated_at' => now()]);
        $this->state = (int) DB::table('states')->insertGetId(
            ['name' => 'TD-ST-' . $ref, 'country_id' => $this->country, 'created_at' => now(), 'updated_at' => now()]);
        $this->city = (int) DB::table('cities')->insertGetId(
            ['name' => 'TD-CT-' . $ref, 'country_id' => $this->country, 'state_id' => $this->state,
                'created_at' => now(), 'updated_at' => now()]);

        $this->shopper = Customer::forceCreate([
            'first_name' => 'TaxDouble', 'last_name' => 'Shopper',
            'email' => 'taxdouble-' . $ref . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('x'), 'store_id' => $this->store->id,
            'status' => 1, 'register_type' => 'email',
        ]);

        /* THE RATE LIVES ON `tax_methods`, NOT ON `taxes`: `taxes` carries only a name and a store. */
        $this->tax = Tax::forceCreate(['name' => 'TD VAT', 'store_id' => $this->store->id]);

        TaxMethod::forceCreate([
            'name' => 'TD band', 'tax_rate' => (string) $rate, 'tax_id' => $this->tax->id,
            'country_id' => $this->country, 'state_id' => $this->state, 'city_id' => $this->city,
            'priority' => '1', 'store_id' => $this->store->id,
        ]);
        (new Tax)->flushCache();
        (new TaxMethod)->flushCache();

        /* `products.tax_id` IS LOAD-BEARING: `getProductTaxAmount()` is called with the PRODUCT's
           tax class, so a Tax row and a matching TaxMethod are not enough on their own. */
        $this->product = Product::forceCreate([
            'name' => 'TD product', 'slug' => 'taxdouble-' . $ref,
            'price' => $unit, 'sale_price' => $unit, 'product_stock' => 500, 'track_stock' => 1,
            'variant_product' => 0, 'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $this->store->id, 'created_by' => $this->store->created_by,
            'tax_id' => (string) $this->tax->id,
        ]);

        $zone = ShippingZone::create([
            'zone_name' => 'TD zone', 'country_id' => $this->country, 'state_id' => $this->state,
            'shipping_method' => '1', 'store_id' => $this->store->id,
        ]);

        /* `Local pickup` IS LOAD-BEARING. `get_shipping_method()` selects the cost arm by comparing
           this free-text column with three hardcoded English names and charges 0 for anything else
           (GAP-262), so a name the handler honours is what makes carriage measurable at all. */
        $this->method = ShippingMethod::create([
            'method_name' => 'Local pickup', 'zone_id' => $zone->id, 'cost' => $ship,
            'calculation_type' => 'fixed', 'shipping_requires' => '1', 'store_id' => $this->store->id,
        ]);
        (new ShippingZone)->flushCache();
        (new ShippingMethod)->flushCache();

        $this->address = DeliveryAddress::forceCreate([
            'customer_id' => $this->shopper->id, 'store_id' => $this->store->id,
            'full_name' => 'TaxDouble Shopper', 'phone' => '0100000000', 'title' => 'home',
            'address' => 'TD Street', 'postcode' => 12345, 'default_address' => 1, 'type' => 0,
            'country_id' => $this->country, 'state_id' => $this->state, 'city_id' => $this->city,
        ]);

        Cart::forceCreate([
            'customer_id' => $this->shopper->id, 'product_id' => $this->product->id,
            'variant_id' => 0, 'qty' => $qty, 'price' => $unit, 'store_id' => $this->store->id,
        ]);
        (new Cart)->flushCache();
    }

    /**
     * `actingAs($c, 'customers')` also calls `shouldUse('customers')`, which makes `auth()->user()`
     * — the DEFAULT guard, which `getCurrentStore()` reads — the Customer. In production the
     * default guard is `web` with nobody in it. Putting it back is what makes this a production
     * shopper (`CLAUDE.md`, `PlatformUploaderDoorsTest::asAShopper`).
     */
    private function asAShopper(): self
    {
        $this->actingAs($this->shopper, 'customers');
        $this->app['auth']->shouldUse('web');

        return $this;
    }

    /** @return array<string, mixed> */
    private function billingInfo(): array
    {
        return [
            'firstname' => 'TaxDouble', 'lastname' => 'Shopper', 'email' => $this->shopper->email,
            'billing_user_telephone' => '0100000000', 'billing_address' => 'TD Street',
            'billing_postecode' => '12345', 'billing_country' => $this->country,
            'billing_state' => $this->state, 'billing_city' => $this->city,
            'billing_company_name' => '', 'delivery_address' => 'TD Street',
            'delivery_postcode' => '12345', 'delivery_country' => $this->country,
            'delivery_state' => $this->state, 'delivery_city' => $this->city,
        ];
    }

    /**
     * The shipped web checkout, driven through all four endpoints in the order a browser drives
     * them, then the stored row read RAW.
     *
     * @return object|null the `orders` row as the database holds it
     */
    private function checkout(string $paymentType = 'cod'): ?object
    {
        $shippingData = $this->asAShopper()->post('/' . $this->store->slug . '/get-shipping-data', [
            'address_id' => $this->address->id, 'countryId' => $this->country,
            'stateId' => $this->state, 'cityId' => $this->city,
            'coupon_code' => '', 'total_coupon_amount' => '',
        ]);
        $this->assertNotSame(404, $shippingData->status(),
            'premise: get-shipping-data exists. A payload assertion is satisfied by a 404.');
        $this->assertSame(200, $shippingData->status(), 'premise: get-shipping-data answered 200');

        $method = $this->asAShopper()->post('/' . $this->store->slug . '/shipping-method', [
            'method_id' => $this->method->id, 'billing_address_id' => $this->address->id,
            'countryId' => $this->country, 'stateId' => $this->state, 'cityId' => $this->city,
        ]);
        $this->assertSame(200, $method->status(), 'premise: shipping-method answered 200');

        $tax = $this->asAShopper()->post('/' . $this->store->slug . '/get-tax-data', [
            'product_id' => $this->product->id, 'billing_address_id' => $this->address->id,
            'countryId' => $this->country, 'stateId' => $this->state, 'cityId' => $this->city,
            'total_coupon_amount' => '',
            'billing_info' => [
                'delivery_country' => $this->country, 'delivery_state' => $this->state,
                'delivery_city' => $this->city,
            ],
        ]);
        $this->assertSame(200, $tax->status(), 'premise: get-tax-data answered 200');

        $order = $this->asAShopper()->post('/' . $this->store->slug . '/process-order', array_merge([
            'slug' => $this->store->slug, 'store_id' => $this->store->id,
            'customer_id' => $this->shopper->id, 'payment_type' => $paymentType,
            'method_id' => $this->method->id, 'billing_address_id' => $this->address->id,
            'billing_info' => $this->billingInfo(),
        ]));
        $this->assertNotSame(404, $order->status(), 'premise: process-order exists');
        $this->assertNotSame(500, $order->status(),
            'the checkout crashed, so every figure below would be read off an empty table');

        return $this->storedOrder();
    }

    private function storedOrder(): ?object
    {
        return DB::table('orders')->where('store_id', $this->store->id)->orderByDesc('id')->first();
    }

    /** @return array<string, mixed> */
    private function reconcile(object $row): array
    {
        return (new OrderTotalReconciler())->reconcile([
            'product_price' => $row->product_price,
            'tax_price' => $row->tax_price,
            'delivery_price' => $row->delivery_price,
            'coupon_price' => $row->coupon_price,
        ], $row->final_price);
    }

    private function describe(?object $row): string
    {
        if (! $row) {
            return 'NO ORDERS ROW';
        }

        return sprintf(
            'product_price %s tax_price %s delivery_price %s coupon_price %s final_price %s',
            var_export($row->product_price, true), var_export($row->tax_price, true),
            var_export($row->delivery_price, true), var_export($row->coupon_price, true),
            var_export($row->final_price, true)
        );
    }

    // =============================================================================================
    //  THE CART PRIMITIVE — one argument, and every writer inherits it
    // =============================================================================================

    /**
     * THE CART PRIMITIVE, CORRECTED. Owner ruling 2026-12-03 §1 Q1 APPROVED.
     *
     * WHAT IT MEASURED BEFORE THE CORRECTION, kept because it is the whole defect in one
     * measurement and the historical impact assessment is computed from it. `cart_list` accumulated
     * `tax_price` by handing `Cart::getProductTaxAmount()` the line's `final_price` — which
     * `Product::ProductPrice()` has already made TAX-INCLUSIVE — and then built `total_sub_price`
     * as `cart_final_price + shipping + tax_price`, so the band was in the subtotal once and in the
     * tax figure again. Measured through `api/{slug}/cart-list` on 2 x 100.00 at 10%:
     *
     *     no jurisdiction posted   original 200.00  total_final_price 220.00  tax 0.00   sub 220.00
     *     jurisdiction posted      original 200.00  total_final_price 220.00  tax 22.00  sub 242.00
     *
     * WHAT IT MEASURES NOW. `total_final_price` is unchanged at 220.00 — the gross the shopper is
     * shown does not move, which is the ruling's *"Do not silently change displayed price
     * semantics"* — while `tax_price` is the band on the NET 200.00 (20.00, not the compounded
     * 22.00) and `total_sub_price` is the gross merchandise plus carriage with nothing added twice.
     *
     * THE CONTROL IS STILL THE LOAD-BEARING HALF: with no jurisdiction posted `total_final_price`
     * is already 220.00 while `tax_price` is 0.00, so the 220.00 cannot be read as "goods plus the
     * tax the next column reports" — which is what made the second application a second one.
     *
     * AND THE NEW IDENTITY IS ASSERTED HERE, at the primitive, because every order writer inherits
     * it: `net_product_price + tax_price + shipping == total_sub_price`. That is owner ruling §1 Q2
     * (`net_base`) expressed in the cart payload the writers read.
     */
    public function test_the_cart_applies_the_band_once_and_the_subtotal_identity_holds(): void
    {
        $this->seedFixture(100.00, 2, 10.0, 25.00);

        $token = $this->shopper->createToken('taxdouble')->plainTextToken;

        $without = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/' . $this->store->slug . '/cart-list', ['customer_id' => $this->shopper->id]);
        $this->assertSame(200, $without->status(), 'premise: cart-list answered 200');
        $bare = $without->json('data') ?? [];

        $with = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/' . $this->store->slug . '/cart-list', [
                'customer_id' => $this->shopper->id,
                'countryId' => $this->country, 'stateId' => $this->state, 'cityId' => $this->city,
            ]);
        $this->assertSame(200, $with->status(), 'premise: cart-list answered 200 with a jurisdiction');
        $taxed = $with->json('data') ?? [];

        $this->assertEqualsWithDelta(200.00, (float) ($bare['original_price'] ?? -1), 0.0001,
            'premise: the GOODS are 200.00, which is what the merchant typed. Payload: ' . json_encode($bare));

        $this->assertEqualsWithDelta(220.00, (float) ($bare['total_final_price'] ?? -1), 0.0001,
            'THE CONTROL: with NO jurisdiction posted the subtotal is already 220.00 and tax_price '
            . 'is 0.00, so the 220.00 is the band ProductPrice() embedded and not a tax column '
            . 'added beside it. Payload: ' . json_encode($bare));

        $this->assertEqualsWithDelta(0.00, (float) ($bare['tax_price'] ?? -1), 0.0001,
            'the control must carry no tax figure at all, or it cannot separate the two readings');

        $this->assertEqualsWithDelta(220.00, (float) ($taxed['total_final_price'] ?? -1), 0.0001,
            'the subtotal did not move when the jurisdiction was posted, which is what makes the '
            . 'tax below a SECOND application rather than the first. Payload: ' . json_encode($taxed));

        $this->assertEqualsWithDelta(20.00, (float) ($taxed['tax_price'] ?? -1), 0.0001,
            'THE BAND IS APPLIED ONCE. 10% of the NET 200.00 the merchant typed is 20.00. A 22.00 '
            . 'here is the pre-correction second application — 10% of the tax-INCLUSIVE 220.00 — '
            . 'and means owner ruling 2026-12-03 §1 Q1 has been undone. Payload: ' . json_encode($taxed));

        $this->assertEqualsWithDelta(220.00, (float) ($taxed['total_sub_price'] ?? -1), 0.0001,
            'total_sub_price is the gross merchandise with no carriage posted on this endpoint, '
            . 'and this is the figure every order writer reads. It was 242.00 = 220.00 + 22.00. '
            . 'Payload: ' . json_encode($taxed));

        /* OWNER RULING §1 Q2 — `net_base`, ASSERTED AS AN IDENTITY AT THE PRIMITIVE.
           `net_product_price` is the key the two cart readers now answer, and it is what
           `OrderPriceComponents::productPriceFor()` reproduces from the four figures a writer
           holds. If this identity fails, no order writer downstream can reconcile. */
        $this->assertEqualsWithDelta(200.00, (float) ($taxed['net_product_price'] ?? -1), 0.0001,
            'net_product_price is the 200.00 of goods net of the band: ' . json_encode($taxed));

        $this->assertEqualsWithDelta(
            (float) ($taxed['total_sub_price'] ?? -1),
            (float) ($taxed['net_product_price'] ?? -1) + (float) ($taxed['tax_price'] ?? -1),
            0.0001,
            'THE net_base IDENTITY FAILS IN THE CART PAYLOAD, so nothing downstream can reconcile: '
            . json_encode($taxed)
        );

        /* THE Q3 RULED HALF, MEASURED ON THE CONTROL. With no jurisdiction posted the merchant's
           band is not applicable to this shopper, so the applicable tax is 0.00 and under
           `config('commerce.single_tax_application.non_applicable_band') === 'stays_in_price'`
           the whole 220.00 is merchandise. The pre-correction payload recorded tax 0.00 beside a
           price that CONTAINED the band, which is the VAT-record half of the finding. */
        $this->assertEqualsWithDelta(220.00, (float) ($bare['net_product_price'] ?? -1), 0.0001,
            'with no applicable band the whole displayed amount is merchandise, which is the '
            . 'isolated `stays_in_price` reading: ' . json_encode($bare));
    }

    // =============================================================================================
    //  THE CHARGE, ON TWO INDEPENDENT FIXTURES
    // =============================================================================================

    /**
     * **THE OWNER'S FIRST FIGURE. 245.00, NOT 267.00.** Owner ruling 2026-12-03 §1 Q1 APPROVED:
     * *"The exclusive-tax fixture must charge 245.00, not 267.00."*
     *
     * The register's own fixture, re-driven: 2 x 100.00 of goods, a 10% band, 25.00 of carriage.
     * Before the correction this stored 220.00 / 22.00 / 25.00 / 267.00 and the row RECONCILED
     * while being wrong, which is why no existing "adds up" check in this repository could see the
     * defect. It now stores 200.00 / 20.00 / 25.00 / 245.00 and reconciles because the components
     * are right, not because two wrong figures agree.
     */
    public function test_the_stored_cod_charge_applies_the_band_once(): void
    {
        $this->seedFixture(100.00, 2, 10.0, 25.00);

        $row = $this->checkout();

        $this->assertNotNull($row, 'premise: the cod checkout wrote an orders row');

        $this->assertEqualsWithDelta(245.00, (float) $row->final_price, 0.0001, sprintf(
            'THE CHARGED TOTAL IS NOT THE OWNER-RULED 245.00. Row: %s. A single application of the '
            . 'merchant\'s 10%% band on 200.00 of goods plus 25.00 of carriage is 245.00, and '
            . 'owner ruling 2026-12-03 §1 Q1 approved exactly that figure against the '
            . 'pre-correction 267.00. A 267.00 here means the correction has been undone; any '
            . 'third figure means something else moved and this is the place to find out what.',
            $this->describe($row)
        ));

        /* OWNER RULING §1 Q2 — `net_base`. product_price is the NET merchandise, which is the
           200.00 the merchant typed; tax_price is the applicable tax on that net base. */
        $this->assertEqualsWithDelta(200.00, (float) $row->product_price, 0.0001,
            'orders.product_price is not the NET 200.00 the merchant typed. It was the '
            . 'tax-inclusive 220.00: ' . $this->describe($row));
        $this->assertEqualsWithDelta(20.00, (float) $row->tax_price, 0.0001,
            'orders.tax_price is not the single application on the net base. It was the 22.00 '
            . 'second application: ' . $this->describe($row));
        $this->assertEqualsWithDelta(25.00, (float) $row->delivery_price, 0.0001,
            'orders.delivery_price did not take the selected method\'s cost, so "shipping present" '
            . 'is not true of this row: ' . $this->describe($row));
        $this->assertEqualsWithDelta(0.00, (float) $row->coupon_price, 0.0001,
            'premise: no discount on this basket, so product_price is the net merchandise exactly '
            . 'and not the net-plus-recorded-discount case: ' . $this->describe($row));

        /* SHIPPING MUST NOT BECOME NEWLY TAXABLE — owner ruling §1 Q4, stated as a structural
           relation rather than a second copy of the 20.00 above: the tax is the band on the
           MERCHANDISE component alone. On this fixture the band on merchandise plus carriage would
           be 22.50 and the band on the whole charge 24.50, so either would fail here. */
        $this->assertEqualsWithDelta(
            round((float) $row->product_price * 10.0 / 100.0, 2),
            (float) $row->tax_price,
            0.0001,
            'THE CARRIAGE HAS BECOME TAXABLE. tax_price must be the band on product_price alone: '
            . $this->describe($row)
        );

        $this->assertTrue($this->reconcile($row)['matches'], sprintf(
            'THE ROW DOES NOT RECONCILE. Owner ruling §1 Q2 is explicit that final_price must '
            . 'reconcile against the correctly defined components, and '
            . 'OrderPriceComponents::productPriceFor() makes that an identity rather than a '
            . 'coincidence. Verdict: %s', json_encode($this->reconcile($row))
        ));
    }

    /**
     * A SECOND FIXTURE WITH DIFFERENT VALUES, so the correction cannot be a coincidence of 10% on
     * 200. 3 x 50.00 of goods, a 20% band, 15.00 of carriage.
     *
     * IT ALSO SEPARATES "TWICE" FROM "COMPOUNDED", which the register's fixture does not do as
     * sharply, and that distinction is the reason the correction had to invert the engine's own
     * embedded band rather than subtract a flat second amount: the pre-correction excess here was
     * 36.00, which is 20% of the tax-inclusive 180.00, not the 30.00 that a second application on
     * the 150.00 of goods would have been. Stored before: 180.00 / 36.00 / 15.00 / 231.00.
     */
    public function test_the_band_is_applied_once_on_a_second_independent_fixture(): void
    {
        $this->seedFixture(50.00, 3, 20.0, 15.00);

        $row = $this->checkout();

        $this->assertNotNull($row, 'premise: the cod checkout wrote an orders row');

        $this->assertEqualsWithDelta(150.00, (float) $row->product_price, 0.0001,
            'orders.product_price is the NET 3 x 50.00 the merchant typed. It was the tax-inclusive '
            . '180.00: ' . $this->describe($row));

        $this->assertEqualsWithDelta(30.00, (float) $row->tax_price, 0.0001, sprintf(
            'THE BAND IS APPLIED ONCE, ON THE NET BASE. 20%% of the 150.00 of goods is 30.00. A '
            . '36.00 here is 20%% of the tax-inclusive 180.00 — the compounded second application '
            . 'this correction removes. Row: %s',
            $this->describe($row)
        ));

        $this->assertEqualsWithDelta(195.00, (float) $row->final_price, 0.0001, sprintf(
            'the charge is 150.00 + 30.00 + 15.00 = 195.00. It was 150.00 x 1.20^2 + 15.00 = '
            . '231.00, an excess of 36.00 on a basket of 150.00 of goods. Row: %s',
            $this->describe($row)
        ));

        $this->assertTrue($this->reconcile($row)['matches'],
            'the row reconciles on a second fixture too: ' . json_encode($this->reconcile($row)));
    }

    // =============================================================================================
    //  THE SECOND FINDING — INCLUSIVE PRICING OVERCHARGES BY A DIFFERENT MECHANISM
    // =============================================================================================

    /**
     * A MERCHANT WHO SAID THEIR PRICES ALREADY CONTAIN TAX IS STILL CHARGED TAX ON TOP.
     *
     * This is NOT in the gap register's GAP-143 row, and it is a different mechanism from the
     * exclusive case. With the inclusive PAIR set (`price_type=inclusive` AND
     * `shop_price=including` — ten sites in `app/` test them together, so either alone gives the
     * exclusive behaviour), `ProductPrice()` correctly adds nothing and answers 100.00 per unit.
     * The cart then EXTRACTS the contained share — `200.00 x 10 / 110 = 18.18`, which is the right
     * figure to DISCLOSE — and adds it to the total anyway.
     *
     * Measured before the correction: 200.00 / 18.18 / 25.00 / 243.18, where the merchant's own
     * configuration says the shopper owes 200.00 for the goods and 25.00 for carriage, i.e.
     * 225.00, with 18.18 of that being tax already inside the 200.00.
     *
     * **THE OWNER'S SECOND FIGURE. 225.00, NOT 243.18.** Owner ruling 2026-12-03 §1 Q1 APPROVED:
     * *"the inclusive-tax fixture 225.00, not 243.18."* The ruling also binds the mechanism —
     * *"handle tax-inclusive merchandise by extracting its contained tax correctly without
     * charging it again"* and *"Preserve the customer-facing meaning of inclusive and exclusive
     * prices"* — so the 18.18 is still DISCLOSED in `tax_price`, and the shopper still pays the
     * 200.00 they were shown. Only the addition is gone.
     *
     * AND THE TWO ENDPOINTS STILL DISAGREE ON THE SAME CHECKOUT: `shipping-method` reports the
     * inclusive 18.18 while `get-tax-data` reports an exclusive 20.00 on the same basket, because
     * `Tax::TaxCount()` is reached on a branch that does not test the pair the way the cart does.
     * That is display-only and is tracked separately as `GAP-1393`; the case below it measures it.
     */
    public function test_inclusive_pricing_discloses_the_contained_tax_without_adding_it(): void
    {
        $this->seedFixture(100.00, 2, 10.0, 25.00, [
            'price_type' => 'inclusive',
            'shop_price' => 'including',
        ]);

        $this->assertTrue(SingleTaxApplication::pricingIsInclusive($this->store->id),
            'premise: this store really is on inclusive pricing, by the PAIR and not one half');

        $this->assertEqualsWithDelta(100.00, (float) Product::ProductPrice($this->store->slug, $this->product->id), 0.0001,
            'premise: under inclusive pricing ProductPrice() adds nothing, so the typed 100.00 is '
            . 'the whole of it. If it is 110.00 the pair was not read and this case measures the '
            . 'exclusive path instead.');

        $row = $this->checkout();

        $this->assertNotNull($row, 'premise: the cod checkout wrote an orders row');

        $this->assertEqualsWithDelta(225.00, (float) $row->final_price, 0.01, sprintf(
            'THE INCLUSIVE CHARGE IS NOT THE OWNER-RULED 225.00. 200.00 of tax-containing goods '
            . 'plus 25.00 of carriage is 225.00, and owner ruling 2026-12-03 §1 Q1 approved exactly '
            . 'that figure against the pre-correction 243.18. Row: %s', $this->describe($row)
        ));

        /* THE CUSTOMER-FACING MEANING IS PRESERVED — the ruling's own words. The shopper pays the
           200.00 they were shown for the goods: the contained tax is disclosed INSIDE it, not
           added beside it. This is the assertion a reader needs to see that 225.00 is not a
           discount. */
        $this->assertEqualsWithDelta(
            200.00,
            (float) $row->product_price + (float) $row->tax_price,
            0.01,
            'THE SHOPPER IS NO LONGER CHARGED THE TYPED PRICE FOR THE GOODS. Under inclusive '
            . 'pricing product_price + tax_price must be the 200.00 the merchant typed and the '
            . 'shopper was shown: ' . $this->describe($row)
        );

        $this->assertEqualsWithDelta(18.18, (float) $row->tax_price, 0.01, sprintf(
            'orders.tax_price is the share CONTAINED in the 200.00 — 200 x 10 / 110 = 18.18 — '
            . 'which the ruling keeps as the disclosure and no longer adds. Row: %s',
            $this->describe($row)
        ));

        $this->assertEqualsWithDelta(181.82, (float) $row->product_price, 0.01,
            'orders.product_price is the goods NET of the contained band, which is owner ruling '
            . '§1 Q2 `net_base` under inclusive pricing. It was the typed 200.00: '
            . $this->describe($row));

        $this->assertTrue($this->reconcile($row)['matches'], sprintf(
            'the inclusive row does not reconcile: %s', json_encode($this->reconcile($row))
        ));
    }

    /**
     * THE TWO ENDPOINTS DISAGREE ABOUT THE SAME BASKET'S TAX under inclusive pricing. Asserted so
     * the disagreement is a measured fact rather than a remark in the case above.
     */
    public function test_the_two_tax_endpoints_disagree_under_inclusive_pricing(): void
    {
        $this->seedFixture(100.00, 2, 10.0, 25.00, [
            'price_type' => 'inclusive',
            'shop_price' => 'including',
        ]);

        $method = $this->asAShopper()->post('/' . $this->store->slug . '/shipping-method', [
            'method_id' => $this->method->id, 'billing_address_id' => $this->address->id,
            'countryId' => $this->country, 'stateId' => $this->state, 'cityId' => $this->city,
        ]);
        $this->assertSame(200, $method->status(), 'premise: shipping-method answered 200');
        $fromMethod = json_decode($method->getContent(), true) ?? [];

        $taxData = $this->asAShopper()->post('/' . $this->store->slug . '/get-tax-data', [
            'product_id' => $this->product->id, 'billing_address_id' => $this->address->id,
            'countryId' => $this->country, 'stateId' => $this->state, 'cityId' => $this->city,
            'total_coupon_amount' => '',
            'billing_info' => [
                'delivery_country' => $this->country, 'delivery_state' => $this->state,
                'delivery_city' => $this->city,
            ],
        ]);
        $this->assertSame(200, $taxData->status(), 'premise: get-tax-data answered 200');
        $fromTaxData = json_decode($taxData->getContent(), true) ?? [];

        $this->assertEqualsWithDelta(18.18, (float) ($fromMethod['tax_price'] ?? -1), 0.01,
            'shipping-method reports the inclusive share: ' . json_encode($fromMethod));

        $this->assertEqualsWithDelta(20.00, (float) ($fromTaxData['tax_price'] ?? -1), 0.01, sprintf(
            'get-tax-data reports an EXCLUSIVE 20.00 on the same inclusive basket, so one '
            . 'checkout shows two answers about one store\'s tax. If these now agree the '
            . 'divergence has been fixed and this case should say which change did it. Payload: %s',
            json_encode($fromTaxData)
        ));
    }

    // =============================================================================================
    //  245.00 IS THE PRODUCT'S OWN ANSWER — TWO SHIPPED PATHS PRODUCE IT
    // =============================================================================================

    /**
     * AUTHORITY 1. A SHOPPER OUTSIDE THE BAND'S JURISDICTION IS CHARGED 245.00 BY THE SAME WRITER.
     *
     * `ProductPrice()` walks `Tax::tax_methods()` with NO jurisdiction filter, so the band is
     * embedded in the price for every shopper; `getProductTaxAmount()` filters, so it adds nothing
     * outside the band. One fixture field changed, same code, and the charge is the corrected
     * figure — which is why 245.00 is not an engineering preference.
     *
     * AND THE SAME ROW IS A TAX-RECORD DEFECT IN THE OPPOSITE DIRECTION: `orders.tax_price` is
     * 0.00 while the 20.00 band sits inside `product_price` 220.00, so the merchant's VAT record
     * says nothing was collected on an order whose price contains the band.
     */
    public function test_a_shopper_outside_the_band_is_charged_the_corrected_total(): void
    {
        $this->seedFixture(100.00, 2, 10.0, 25.00);

        $ref = $this->uniqueFixtureRef();
        $far = (int) DB::table('countries')->insertGetId(
            ['name' => 'TD-FAR-' . $ref, 'created_at' => now(), 'updated_at' => now()]);
        $farState = (int) DB::table('states')->insertGetId(
            ['name' => 'TD-FAR-ST-' . $ref, 'country_id' => $far, 'created_at' => now(), 'updated_at' => now()]);
        $farCity = (int) DB::table('cities')->insertGetId(
            ['name' => 'TD-FAR-CT-' . $ref, 'country_id' => $far, 'state_id' => $farState,
                'created_at' => now(), 'updated_at' => now()]);

        /* The ZONE must still match this address or no method is offered and `delivery_price` is 0,
           which would make "the carriage is present" false and the total unreadable. */
        $farZone = ShippingZone::create([
            'zone_name' => 'TD far zone', 'country_id' => $far, 'state_id' => $farState,
            'shipping_method' => '1', 'store_id' => $this->store->id,
        ]);
        $this->method = ShippingMethod::create([
            'method_name' => 'Local pickup', 'zone_id' => $farZone->id, 'cost' => $this->ship,
            'calculation_type' => 'fixed', 'shipping_requires' => '1', 'store_id' => $this->store->id,
        ]);
        (new ShippingZone)->flushCache();
        (new ShippingMethod)->flushCache();

        DeliveryAddress::where('id', $this->address->id)->update([
            'country_id' => $far, 'state_id' => $farState, 'city_id' => $farCity,
        ]);
        (new DeliveryAddress)->flushCache();
        $this->address = DeliveryAddress::find($this->address->id);
        $this->country = $far;
        $this->state = $farState;
        $this->city = $farCity;

        $row = $this->checkout();

        $this->assertNotNull($row, 'premise: the cod checkout wrote an orders row');

        $this->assertEqualsWithDelta(25.00, (float) $row->delivery_price, 0.0001,
            'premise: carriage is still present, or this total is not comparable: ' . $this->describe($row));

        $this->assertEqualsWithDelta(0.00, (float) $row->tax_price, 0.0001, sprintf(
            'THE VAT RECORD SAYS NO TAX WAS COLLECTED while product_price 220.00 contains the '
            . '20.00 band, because ProductPrice() has no jurisdiction filter and the cart\'s '
            . 'filter does. Row: %s', $this->describe($row)
        ));

        $this->assertEqualsWithDelta(245.00, (float) $row->final_price, 0.0001, sprintf(
            'THE SHIPPED PRODUCT ITSELF CHARGES 245.00 on this basket when the jurisdiction does '
            . 'not match — the same writer, the same cart, one address field changed. That is the '
            . 'single-application total, and it is why the corrected figure is the product\'s own '
            . 'answer rather than this test\'s arithmetic. Row: %s', $this->describe($row)
        ));
    }

    /**
     * AUTHORITY 2. `PaymentController::whatsapp()` CHARGES 245.00 ON THE IN-JURISDICTION BASKET,
     * and its stored components do NOT add up.
     *
     * It computes `$final_price = $cartlist['final_price'] - $cartlist['tax_price']` from a cart
     * read taken before any jurisdiction is known, so `tax_price` is 0.00 at that moment and the
     * expression reduces to the tax-inclusive 220.00; `+ delivery_price` gives 245.00. Then it
     * writes `product_price` from `total_sub_price` (242.00) and `tax_price` 22.00, which cannot
     * produce 245.00.
     *
     * BEFORE THE CORRECTION THE TWO SHIPPED CHECKOUTS CHARGED DIFFERENT AMOUNTS FOR THE SAME
     * BASKET IN THE SAME STORE — 267.00 through COD and 245.00 through the relay — and the one
     * whose row did NOT reconcile was the one charging correctly. That is the fact an "adds up"
     * check inverts, and it is why this case asserted `matches:false`.
     *
     * **IT NOW RECONCILES, AND THE TWO CHECKOUTS AGREE.** `J18` (owner ruling §2) requires that
     * *"the same basket must produce the same financial result across every supported checkout and
     * payment path"*, and `orders.product_price` comes from the one definition in
     * `App\Support\Commerce\OrderPriceComponents::productPriceFor()` on every writer.
     *
     * THE PLACEMENT OF THAT CALL IN THIS WRITER IS A MEASURED FINDING OF ITS OWN, recorded here
     * because this case is what caught it. `PaymentController::whatsapp()` dispatches
     * `AddAdditionalFields` AFTER `$order->save()`, where the other twelve writers dispatch it
     * BEFORE. A sweep anchored on that event therefore assigned a `product_price` this writer
     * never persisted, and the stored relay row kept the pre-correction figure while the charge
     * was already correct — i.e. exactly the symptom this case was written to record, arriving
     * from a different cause. It is anchored on `OrderTotalReconciler::warnIfInconsistent()`
     * instead, which is before the save in every writer that has one.
     */
    public function test_the_relay_checkout_charges_the_corrected_total_and_now_reconciles(): void
    {
        $this->seedFixture(100.00, 2, 10.0, 25.00);

        DB::table('settings')->insert([
            'name' => 'is_whatsapp_enabled', 'value' => 'on', 'created_by' => $this->merchant->id,
            'store_id' => $this->store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        (new \App\Models\Setting)->flushCache();
        Cache::flush();

        $response = $this->asAShopper()->post('/' . $this->store->slug . '/whatsapp', [
            'slug' => $this->store->slug, 'store_id' => $this->store->id,
            'customer_id' => $this->shopper->id, 'payment_type' => 'whatsapp',
            'method_id' => $this->method->id, 'billing_address_id' => $this->address->id,
            'billing_info' => $this->billingInfo(),
        ]);

        $this->assertNotSame(404, $response->status(), 'premise: the whatsapp route exists');

        /* `ApiResponser::error()` answers HTTP 200 exactly like success, so the status cannot tell
           a refusal from an order. Key on the REASON. */
        $this->assertStringNotContainsString('not available for this store', (string) $response->getContent(),
            'premise: the relay channel is enabled for this store, or the handler refused before '
            . 'the writer ran and the figures below are from no order at all');

        $row = $this->storedOrder();

        $this->assertNotNull($row, 'premise: the relay checkout wrote an orders row. Body: '
            . substr((string) $response->getContent(), 0, 300));

        $this->assertSame('whatsapp', (string) $row->payment_type,
            'premise: this is the relay writer\'s row and not some other path\'s');

        $this->assertEqualsWithDelta(245.00, (float) $row->final_price, 0.0001, sprintf(
            'THE RELAY CHECKOUT NO LONGER CHARGES 245.00. Row: %s', $this->describe($row)
        ));

        $this->assertTrue($this->reconcile($row)['matches'], sprintf(
            'THE RELAY ROW STILL DOES NOT RECONCILE. It held product_price 242.00 + tax 22.00 + '
            . 'delivery 25.00 = 289.00 against a charged 245.00. Owner ruling §1 Q2 requires '
            . 'final_price to reconcile against the components, and this writer is the one whose '
            . 'AddAdditionalFields event fires after $order->save() — so a product_price assigned '
            . 'at that anchor is never persisted. Verdict: %s',
            json_encode($this->reconcile($row))
        ));

        /* `J18` — SAME BASKET, SAME FINANCIAL RESULT. The COD writer is measured on the identical
           fixture by test_the_stored_cod_charge_applies_the_band_once; the components are
           asserted here so a divergence between the two writers names itself rather than showing
           up as a total that happens to agree. */
        $this->assertEqualsWithDelta(200.00, (float) $row->product_price, 0.0001,
            'the relay writer disagrees with the COD writer on the merchandise: ' . $this->describe($row));
        $this->assertEqualsWithDelta(20.00, (float) $row->tax_price, 0.0001,
            'the relay writer disagrees with the COD writer on the tax: ' . $this->describe($row));
        $this->assertEqualsWithDelta(25.00, (float) $row->delivery_price, 0.0001,
            'the relay writer disagrees with the COD writer on the carriage: ' . $this->describe($row));
    }

    // =============================================================================================
    //  THE API WRITER — IT COULD NOT COMPLETE A SHIPPING-ON ORDER AT ALL (`GAP-1390`)
    // =============================================================================================

    /**
     * `GAP-1390`. `ApiController::place_order()` THREW ON EVERY SHIPPING-ON ORDER, AND THE STOCK WAS
     * TAKEN AND GIVEN BACK. It now completes at the owner-ruled total.
     *
     * CONFIRMED BY EXECUTION BEFORE IT WAS FIXED, which is the only reason it is called a defect
     * here: this case asserted `assertSame(500, ...)` and `assertSame('TypeError',
     * $body['exception'])` and both passed, against the shipping-OFF control in the next case
     * which wrote an order from the same fixture.
     *
     * THE MECHANISM. `docs/development/phase-4/findings/order-write.md` recorded it as an
     * unmeasured lead: `$data['shipping_total_price']` comes from
     * `CartController::get_shipping_method()` through `currency_format_with_sym()`, so it is a
     * FORMATTED STRING — measured, `'$267.00'` — for which `is_numeric` is false and `(float)`
     * is 0.0. On PHP 8.3 the branch
     * `max(0, $data['shipping_total_price'] + $tax_price - $coupon_price)` therefore raised
     * `TypeError: Unsupported operand types: string + string` — HTTP 500, no `orders` row.
     *
     * THE LEAD'S HARMFUL READING WAS REFUTED. It said the throw happens *"after the stock has been
     * taken"*. It did, but `restoreStockDecrements()` fired: `stock_movements` gained an
     * `order_place` row AND an `order_cancel` row, and `products.product_stock` was unchanged. So
     * it was a dead endpoint, not a half-written state — which matters, because `CLAUDE.md` is
     * explicit that a 500 after a commit is not a refusal, and that one was one.
     *
     * THE FIX READS THE SERVER-SIDE FIGURE INSTEAD OF THE FORMATTED ONE. `$final_sub_total_price`
     * is `$cartlist['total_sub_price']`, the merchandise charge the corrected cart built, and
     * `$delivery_price` is the carriage — which is what `shipping_total_price` was a rendering
     * OF. The payload key is deliberately unchanged: the Flutter admin app and the storefront both
     * decode it, so its shape is API compatibility, and
     * `OrderPriceComponents::productPriceFor()` refuses a formatted string rather than reading it
     * as 0.0 so that this class of defect cannot return silently.
     *
     * The shipping-OFF control in the next case is still the liveness proof.
     */
    public function test_the_api_writer_completes_a_shipping_on_order_at_the_corrected_total(): void
    {
        $this->seedFixture(100.00, 2, 10.0, 25.00);

        $method = $this->asAShopper()->post('/' . $this->store->slug . '/shipping-method', [
            'method_id' => $this->method->id, 'billing_address_id' => $this->address->id,
            'countryId' => $this->country, 'stateId' => $this->state, 'cityId' => $this->city,
        ]);
        $payload = json_decode($method->getContent(), true) ?? [];

        /* THE OPERAND IS STILL A FORMATTED STRING, AND THAT IS DELIBERATE. `GAP-1390` was fixed by
           stopping `place_order` from reading this key as a number, NOT by changing what
           `get_shipping_method()` answers — which is a payload the Flutter admin app and the
           storefront both decode, so its shape is API compatibility. The figure inside it moved
           from '$267.00' to '$245.00' with the Q1 correction, which is why this premise asserts
           the PROPERTY (non-numeric) and not the text. */
        $this->assertFalse(is_numeric($payload['shipping_total_price'] ?? null),
            'premise: the operand is still non-numeric, so this case still covers the hazard. If '
            . 'it is numeric now, the payload shape changed and that is an API-compatibility '
            . 'question in its own right. Payload: ' . json_encode($payload));
        $this->assertStringContainsString('245.00', (string) ($payload['shipping_total_price'] ?? ''),
            'the formatted rendering carries the corrected 245.00, not the pre-correction 267.00: '
            . json_encode($payload));

        $stockBefore = (int) DB::table('products')->where('id', $this->product->id)->value('product_stock');
        $movesBefore = (int) DB::table('stock_movements')->count();

        $token = $this->shopper->createToken('taxdouble-api')->plainTextToken;
        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/' . $this->store->slug . '/place-order', [
                'customer_id' => $this->shopper->id, 'payment_type' => 'cod',
                'method_id' => $this->method->id, 'billing_address_id' => $this->address->id,
                'billing_info' => $this->billingInfo(),
            ]);

        $this->assertNotSame(404, $response->status(), 'premise: the place-order route exists');
        $this->assertNotSame(401, $response->status(),
            'premise: the customer token authenticated, or this measures the middleware and not '
            . 'the handler');

        $this->assertSame(200, $response->status(), sprintf(
            'THE API WRITER STILL CANNOT COMPLETE A SHIPPING-ON ORDER. It raised '
            . '"TypeError: Unsupported operand types: string + string" at '
            . 'ApiController::place_order, because `$data[\'shipping_total_price\']` is a '
            . 'currency-formatted string and the arm added it. `GAP-1390`. Body: %s',
            substr((string) $response->getContent(), 0, 300)
        ));

        $row = $this->storedOrder();
        $this->assertNotNull($row, 'THE SHIPPING-ON API ORDER WAS NOT WRITTEN. No shipping-on API '
            . 'order had ever been written before this fix, so there is no historical row of this '
            . 'shape to compare against. Body: ' . substr((string) $response->getContent(), 0, 300));

        $this->assertEqualsWithDelta(245.00, (float) $row->final_price, 0.0001, sprintf(
            'THE API WRITER DOES NOT CHARGE THE SAME AS THE WEB WRITER ON THE SAME BASKET, which '
            . 'is `J18`: *"the same basket must produce the same financial result across every '
            . 'supported checkout and payment path"*. The COD web writer charges the owner-ruled '
            . '245.00. Row: %s', $this->describe($row)
        ));
        $this->assertEqualsWithDelta(200.00, (float) $row->product_price, 0.0001,
            'the API writer disagrees with the web writer on the merchandise: ' . $this->describe($row));
        $this->assertEqualsWithDelta(20.00, (float) $row->tax_price, 0.0001,
            'the API writer disagrees with the web writer on the tax: ' . $this->describe($row));
        $this->assertEqualsWithDelta(25.00, (float) $row->delivery_price, 0.0001,
            'the API writer did not record the carriage: ' . $this->describe($row));
        $this->assertTrue($this->reconcile($row)['matches'],
            'the API writer\'s row does not reconcile: ' . json_encode($this->reconcile($row)));

        /* THE STOCK NOW MOVES ONCE AND IS NOT GIVEN BACK, which is the liveness half: before the
           fix the throw fired `restoreStockDecrements()` and the two compensating movements made
           the net change zero. A net-zero here would mean the order aborted after all. */
        $this->assertSame($stockBefore - $this->qty,
            (int) DB::table('products')->where('id', $this->product->id)->value('product_stock'),
            'the stock did not move, so the writer did not complete: ' . $this->describe($row));

        $this->assertSame($movesBefore + 1, (int) DB::table('stock_movements')->count(),
            'there is more than one stock movement, so the decrement was compensated and the '
            . 'order did not really complete');

        $this->assertSame(
            ['order_place'],
            DB::table('stock_movements')->orderBy('id')->pluck('reason')->all(),
            'the single movement is not the order_place take; an order_cancel beside it is the '
            . 'pre-fix compensation this case used to record'
        );
    }

    /** THE LIVENESS CONTROL for the case above: the same fixture writes an order with shipping off. */
    public function test_premise_the_api_writer_works_with_shipping_off(): void
    {
        $this->seedFixture(100.00, 2, 10.0, 25.00);

        DB::table('plans')->where('id', $this->merchant->plan_id)->update(['shipping_method' => 'off']);
        Cache::forget('admin_details');
        Cache::flush();

        $stockBefore = (int) DB::table('products')->where('id', $this->product->id)->value('product_stock');

        $token = $this->shopper->createToken('taxdouble-api-off')->plainTextToken;
        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/' . $this->store->slug . '/place-order', [
                'customer_id' => $this->shopper->id, 'payment_type' => 'cod',
                'billing_info' => $this->billingInfo(),
            ]);

        $this->assertSame(200, $response->status(),
            'premise: with shipping off the same fixture reaches the writer. Body: '
            . substr((string) $response->getContent(), 0, 300));

        $row = $this->storedOrder();
        $this->assertNotNull($row, 'premise: an order row was written');

        $this->assertSame($stockBefore - $this->qty,
            (int) DB::table('products')->where('id', $this->product->id)->value('product_stock'),
            'premise: the stock path really is reached on this fixture, which is what makes the '
            . 'net-zero in the shipping-on case a compensation');

        $this->assertEqualsWithDelta(200.00, (float) $row->product_price, 0.0001,
            'orders.product_price is the NET 200.00 of goods. It was `total_sub_price` — the '
            . 'double-counted 242.00, which was neither the 200.00 of goods nor the 220.00 '
            . 'charged: ' . $this->describe($row));

        $this->assertEqualsWithDelta(20.00, (float) $row->tax_price, 0.0001,
            'orders.tax_price is the applicable band. It was 0.00 for EVERY API order, because '
            . 'place_order read `tax_info` — a key `cart_list()` never returns — which is the '
            . 'VAT-record half of `GAP-1390` and is now resolved through OrderTaxResolver: '
            . $this->describe($row));

        $this->assertEqualsWithDelta(220.00, (float) $row->final_price, 0.0001, sprintf(
            'with shipping OFF the API charge is the tax-inclusive 220.00, which is the SINGLE '
            . 'application and was therefore already correct for a basket with no carriage. The '
            . 'correction must not have moved it. Row: %s',
            $this->describe($row)
        ));

        $this->assertTrue($this->reconcile($row)['matches'],
            'THE SHIPPING-OFF API ROW STILL DOES NOT ADD UP. It never did — 242.00 + 0.00 + 0.00 '
            . 'against a charged 220.00 — and that is what the existing known-bad pin recorded. '
            . 'Owner ruling §1 Q2 requires it to reconcile now: ' . json_encode($this->reconcile($row)));
    }

    // =============================================================================================
    //  THE PREPARED CORRECTION — ASSERTED AGAINST THE MEASURED CHARGE, AND INERT
    // =============================================================================================

    /**
     * THE LANDED DERIVATION ANSWERS THE CHARGE THE SHIPPED PRODUCT NOW MAKES, on the same seeded
     * store, through the same engine.
     *
     * Driven here rather than in the unit test because the point is that it agrees with a MEASURED
     * charge from this fixture, not that its arithmetic is self-consistent.
     *
     * THE KEY IT COMPARES AGAINST CHANGED WITH THE CORRECTION, AND THE OLD NAME HAD BECOME A
     * CLAIM ABOUT HISTORY. `shipped_charge` meant "what the shipped cart charges", which was the
     * pre-correction figure while the correction was unlanded. Landing Q1 separated the two, and
     * this case then compared 267.00 against a correctly charged 245.00. The keys are now `charge`
     * (what a shopper pays) and `pre_correction_charge` (what a historical row was written with,
     * which `HistoricalTaxOverchargeReport` reads), and both are asserted here so neither can
     * drift unnoticed.
     */
    public function test_the_landed_correction_answers_the_charge_the_product_now_makes(): void
    {
        $this->seedFixture(100.00, 2, 10.0, 25.00);

        $derivation = SingleTaxApplication::forBasket(
            $this->store->slug,
            $this->store->id,
            [[
                'product_id' => $this->product->id,
                'variant_id' => 0,
                'qty' => $this->qty,
                'tax_id' => $this->tax->id,
            ]],
            $this->ship,
            0.0,
            $this->country,
            $this->state,
            $this->city
        );

        $this->assertTrue($derivation['self_check'], 'the derivation could not explain the engine: '
            . json_encode($derivation));

        $this->assertEqualsWithDelta(220.00, $derivation['gross_goods'], 0.0001,
            'it did not read the engine\'s own figure: ' . json_encode($derivation));
        $this->assertEqualsWithDelta(200.00, $derivation['net_goods'], 0.0001,
            'the inversion did not recover the 200.00 the merchant typed: ' . json_encode($derivation));
        $this->assertEqualsWithDelta(20.00, $derivation['contained_tax'], 0.0001,
            'the band contained in 220.00 is 20.00: ' . json_encode($derivation));
        $this->assertEqualsWithDelta(22.00, $derivation['second_application'], 0.0001,
            'it did not reproduce the shipped cart\'s second application: ' . json_encode($derivation));

        $this->assertEqualsWithDelta(245.00, $derivation['charge'], 0.0001,
            'THE CORRECTED CHARGE. It is the figure the relay checkout and the out-of-jurisdiction '
            . 'COD checkout both produce on this basket: ' . json_encode($derivation));

        $this->assertTrue($derivation['charges_agree'],
            'the two readings of the merchant\'s configuration must AGREE for a shopper inside the '
            . 'jurisdiction, which is why the overcharge finding does not depend on the owner\'s '
            . 'answer to the out-of-jurisdiction question: ' . json_encode($derivation));

        $row = $this->checkout();
        $this->assertNotNull($row, 'premise: the cod checkout wrote an orders row');

        $this->assertEqualsWithDelta($derivation['charge'], (float) $row->final_price, 0.0001,
            'THE DERIVATION\'S CHARGE DISAGREES WITH WHAT THE PRODUCT CHARGES. The two cart readers '
            . 'call this derivation line by line, so a disagreement means the derivation and the '
            . 'cart have diverged and nothing below is trustworthy. '
            . 'Derivation: ' . json_encode($derivation) . ' Row: ' . $this->describe($row));

        $this->assertEqualsWithDelta(267.00, $derivation['pre_correction_charge'], 0.0001,
            'THE PRE-CORRECTION MODEL HAS MOVED. It must still answer the 267.00 that was really '
            . 'charged, because the read-only historical assessment states every affected order\'s '
            . 'excess from it and cannot be re-measured against a row that no longer exists: '
            . json_encode($derivation));

        $this->assertEqualsWithDelta(22.00, $derivation['excess'], 0.0001,
            'the overcharge this correction removes on this basket is 22.00: ' . json_encode($derivation));
    }

    /** The inclusive case, against the owner-ruled 225.00 and the 243.18 that was charged before. */
    public function test_the_landed_correction_answers_the_inclusive_charge(): void
    {
        $this->seedFixture(100.00, 2, 10.0, 25.00, [
            'price_type' => 'inclusive',
            'shop_price' => 'including',
        ]);

        $derivation = SingleTaxApplication::forBasket(
            $this->store->slug,
            $this->store->id,
            [[
                'product_id' => $this->product->id,
                'variant_id' => 0,
                'qty' => $this->qty,
                'tax_id' => $this->tax->id,
            ]],
            $this->ship,
            0.0,
            $this->country,
            $this->state,
            $this->city
        );

        $this->assertTrue($derivation['inclusive_pricing'],
            'premise: the derivation read the inclusive PAIR: ' . json_encode($derivation));
        $this->assertTrue($derivation['self_check'], json_encode($derivation));

        $this->assertEqualsWithDelta(200.00, $derivation['gross_goods'], 0.0001,
            'the typed price is the gross under inclusive pricing: ' . json_encode($derivation));
        $this->assertEqualsWithDelta(18.18, $derivation['contained_tax'], 0.01,
            '200 x 10 / 110 is the share contained in the typed price: ' . json_encode($derivation));
        $this->assertEqualsWithDelta(181.82, $derivation['net_goods'], 0.01,
            'the goods net of the contained band: ' . json_encode($derivation));

        $this->assertEqualsWithDelta(225.00, $derivation['charge'], 0.01,
            'THE CORRECTED INCLUSIVE CHARGE: the typed 200.00 plus 25.00 of carriage, with the '
            . '18.18 disclosed rather than added: ' . json_encode($derivation));

        $this->assertEqualsWithDelta(18.18, $derivation['excess'], 0.01,
            'the inclusive overcharge this correction removes is the whole contained share: '
            . json_encode($derivation));

        $this->assertEqualsWithDelta(243.18, $derivation['pre_correction_charge'], 0.01,
            'the pre-correction inclusive model must still answer the 243.18 that was charged, or '
            . 'the historical assessment understates the inclusive population: ' . json_encode($derivation));

        /* THE GUEST READER NEVER OVERCHARGED AN INCLUSIVE BASKET, which is why the historical
           assessment has to tell guest rows from signed-in ones. `Cart::cart_list_cookie()`
           exempted inclusive pricing where `ApiController::cart_list()` did not. */
        $this->assertEqualsWithDelta(225.00, $derivation['pre_correction_charge_guest'], 0.01,
            'the guest reader\'s pre-correction inclusive charge must be the correct 225.00: '
            . json_encode($derivation));
        $this->assertEqualsWithDelta(0.00, $derivation['excess_guest'], 0.01,
            'a guest inclusive basket was never overcharged, so its excess is 0.00: '
            . json_encode($derivation));

        $row = $this->checkout();
        $this->assertNotNull($row, 'premise: the cod checkout wrote an orders row');
        $this->assertEqualsWithDelta($derivation['charge'], (float) $row->final_price, 0.01,
            'the derivation\'s inclusive charge disagrees with what the product charges: '
            . json_encode($derivation) . ' Row: ' . $this->describe($row));
    }

    /**
     * THE OUT-OF-JURISDICTION QUESTION IS THE ONLY PLACE THE TWO READINGS DIVERGE, and this case
     * exists so that fact is measured rather than asserted in prose. It is the owner's question.
     */
    public function test_the_two_readings_diverge_only_outside_the_bands_jurisdiction(): void
    {
        $this->seedFixture(100.00, 2, 10.0, 25.00);

        $ref = $this->uniqueFixtureRef();
        $far = (int) DB::table('countries')->insertGetId(
            ['name' => 'TD-OUT-' . $ref, 'created_at' => now(), 'updated_at' => now()]);

        $line = [[
            'product_id' => $this->product->id, 'variant_id' => 0,
            'qty' => $this->qty, 'tax_id' => $this->tax->id,
        ]];

        $inside = SingleTaxApplication::forBasket(
            $this->store->slug, $this->store->id, $line, $this->ship, 0.0,
            $this->country, $this->state, $this->city
        );
        $outside = SingleTaxApplication::forBasket(
            $this->store->slug, $this->store->id, $line, $this->ship, 0.0, $far, null, null
        );

        $this->assertTrue($inside['charges_agree'],
            'inside the jurisdiction both readings must give 245.00: ' . json_encode($inside));
        $this->assertEqualsWithDelta(245.00, $inside['charge_price_as_typed'], 0.0001, json_encode($inside));
        $this->assertEqualsWithDelta(245.00, $inside['charge_jurisdiction_conditional'], 0.0001, json_encode($inside));

        $this->assertFalse($outside['charges_agree'],
            'OUTSIDE the jurisdiction the two readings must DISAGREE, or this fixture does not '
            . 'reach the owner\'s question at all and the case proves nothing: ' . json_encode($outside));
        $this->assertEqualsWithDelta(245.00, $outside['charge_price_as_typed'], 0.0001,
            'the band stays in the price for everyone under this reading: ' . json_encode($outside));
        $this->assertEqualsWithDelta(225.00, $outside['charge_jurisdiction_conditional'], 0.0001,
            'the band applies only where the merchant restricted it under this reading: '
            . json_encode($outside));
    }
}
