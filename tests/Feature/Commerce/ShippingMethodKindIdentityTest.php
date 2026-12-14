<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Models\Store;
use App\Models\User;
use App\Support\Shipping\ShippingMethodKind;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `GAP-262` / `P04-P8-02` — THE SHIPPING COST ARM IS CHOSEN BY A STABLE IDENTITY, NOT BY A NAME.
 * =================================================================================================
 *
 * `GAP-262` measured, on ONE row with the name as the only variable, that a shipping method the
 * merchant named themselves ships FREE and the merchant absorbs the carrier's cost:
 *
 *     method_name = 'Local pickup'        ->  shipping_final_price  "$25.00"
 *     method_name = 'استلام من المتجر'     ->  shipping_final_price  "$0.00"
 *
 * The row is tagged `I18N` for the second half: on a bilingual product, naming your own method in
 * your own language IS the trigger, and no English literal can ever match it.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THIS FILE PINS, AND WHAT IT DELIBERATELY DOES NOT.
 * -------------------------------------------------------------------------------------------------
 *
 * THE FIX: `shipping_methods.method_type` — a stable, non-display identity the merchant never types
 * and no translation touches — decides the arm, resolved by
 * {@see \App\Support\Shipping\ShippingMethodKind::of()}. So a method **declared** a local pickup
 * charges its cost under ANY name, in any language. Every case below drives the real HTTP door.
 *
 * NOT THE FIX, and this is the boundary that matters: what an **UNDECLARED, UNRECOGNISED** method
 * costs is unchanged. Starting to charge for a method that ships free today is a live,
 * shopper-visible price change — **owner decision I13**, unanswered — and the brief for this work
 * says in terms to stop and report rather than move a price. So:
 *
 *   * a row with NO `method_type` resolves through the read-time legacy map over the four names the
 *     platform itself has ever written, i.e. exactly the arm it reaches today; and
 *   * `ShippingAndTaxReconciliationTest::test_a_shipping_method_the_merchant_named_themselves_ships_free`
 *     and `::test_the_two_shipping_doors_disagree_about_an_unrecognised_method_name` STAY GREEN and
 *     are not touched. If they ever go red, a price moved.
 *
 * {@see test_an_undeclared_unrecognised_name_is_priced_exactly_as_before} asserts that boundary from
 * this side too, so the two halves cannot drift apart silently.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY EVERY CASE SETS THE NAME TO ARABIC *AND* ASSERTS A CONTROL.
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md §3's trap 9: a case that cannot tell two readings apart proves nothing. With an English
 * name the declared identity and the legacy name map give the SAME answer, so such a case would pass
 * with the fix reverted. The name is therefore always one no literal in this codebase matches, which
 * makes the declared identity the only thing that can produce the figure.
 */
final class ShippingMethodKindIdentityTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The Arabic for "collect from the shop" — what a Syrian merchant would actually type. */
    private const ARABIC_PICKUP = 'استلام من المتجر';

    private const UNIT_PRICE = 100.00;

    private const QTY = 2;

    private const SHIPPING_COST = 25.00;

    /** Grams on the product, so the weight arm's product is not 1:1 with its cost. */
    private const PRODUCT_WEIGHT = 3;

    private User $merchant;

    private Store $store;

    private Customer $shopper;

    private Product $product;

    private ShippingMethod $method;

    private int $country;

    private int $state;

    private int $city;

    protected function setUp(): void
    {
        parent::setUp();

        /* Several handlers memoise the platform admin for an hour, and under CACHE_STORE=array that
           outlives the fixture — so a store created after the first request is invisible. */
        Cache::forget('admin_details');
        Cache::forget('super_admin_details');
        ShippingMethodKind::forget();

        $this->merchant = $this->makeMerchant();
        $this->store = $this->makeStore($this->merchant, ['default_language' => 'en']);

        /* MINTED, NOT INVENTED: `shipping_zones` and the address tables carry foreign keys on the
           jurisdiction triple, so arbitrary integers insert nothing and every figure reads zero. */
        $ref = $this->uniqueFixtureRef();
        $this->country = (int) DB::table('countries')->insertGetId(
            ['name' => 'G262-' . $ref, 'created_at' => now(), 'updated_at' => now()]);
        $this->state = (int) DB::table('states')->insertGetId(
            ['name' => 'G262-ST-' . $ref, 'country_id' => $this->country, 'created_at' => now(), 'updated_at' => now()]);
        $this->city = (int) DB::table('cities')->insertGetId(
            ['name' => 'G262-CT-' . $ref, 'country_id' => $this->country, 'state_id' => $this->state, 'created_at' => now(), 'updated_at' => now()]);

        $this->shopper = Customer::forceCreate([
            'first_name' => 'G262', 'last_name' => 'Shopper',
            'email' => 'g262-' . $ref . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('x'), 'store_id' => $this->store->id,
            'status' => 1, 'register_type' => 'email',
        ]);

        $this->product = Product::forceCreate([
            'name' => 'G262-' . $ref,
            'slug' => 'g262-' . $ref,
            'price' => self::UNIT_PRICE,
            'sale_price' => self::UNIT_PRICE,
            'product_stock' => 50,
            'track_stock' => 1,
            'variant_product' => 0,
            'status' => 1,
            'product_type' => 'physical',
            'product_weight' => self::PRODUCT_WEIGHT,
            'store_id' => $this->store->id,
            'created_by' => $this->store->created_by,
        ]);

        $zone = ShippingZone::create([
            'zone_name' => 'G262 zone',
            'country_id' => $this->country,
            'state_id' => $this->state,
            'shipping_method' => '1',
            'store_id' => $this->store->id,
        ]);

        $this->method = ShippingMethod::create([
            'method_name' => 'Local pickup',
            'zone_id' => $zone->id,
            'cost' => self::SHIPPING_COST,
            'calculation_type' => 'fixed',
            'shipping_requires' => '1',
            'store_id' => $this->store->id,
        ]);
        (new ShippingMethod)->flushCache();

        Cart::forceCreate([
            'customer_id' => $this->shopper->id,
            'product_id' => $this->product->id,
            'variant_id' => 0,
            'qty' => self::QTY,
            'price' => self::UNIT_PRICE,
            'store_id' => $this->store->id,
        ]);
        (new Cart)->flushCache();
    }

    /**
     * THE MEMOISED SCHEMA ANSWER MUST NOT LEAVE THIS FILE.
     *
     * `ShippingMethodKind::available()` caches `Schema::hasColumn()` for the process, and
     * {@see test_everything_still_works_with_the_identity_column_absent} DROPS the column. PHPUnit
     * runs every file in one process, so a cached `false` would travel into the next file — where
     * `RefreshDatabase` has rebuilt the column — and make its writers silently store no identity.
     * Nothing today caches a false (that case never calls `available()`), which is exactly the kind
     * of accident this clears rather than relies on.
     */
    protected function tearDown(): void
    {
        ShippingMethodKind::forget();

        parent::tearDown();
    }

    /**
     * THE PREMISE THE WHOLE FILE RESTS ON. Without it every case below could pass because the
     * column is absent and something else is answering.
     */
    public function test_the_identity_column_exists_and_the_fixture_row_declares_nothing(): void
    {
        $this->assertTrue(
            Schema::hasColumn('shipping_methods', ShippingMethodKind::COLUMN),
            'premise: the identity column is built by the migration this slice adds. Without it '
            . 'ShippingMethodKind::of() can only ever read the legacy name map and no case here '
            . 'measures the fix.'
        );

        $this->assertNull(
            DB::table('shipping_methods')->where('id', $this->method->id)->value(ShippingMethodKind::COLUMN),
            'premise: the fixture row declares NO identity, so it stands for every row that '
            . 'already exists in production. A fixture that declared one would make the '
            . 'price-neutrality cases vacuous.'
        );
    }

    /**
     * THE DEFECT, FIXED. Measured before the handler change: 0.0.
     */
    public function test_a_method_declared_local_pickup_charges_its_cost_under_an_arabic_name(): void
    {
        $this->declare(ShippingMethodKind::LOCAL_PICKUP, self::ARABIC_PICKUP);

        $this->assertSame(
            self::SHIPPING_COST,
            $this->webShippingCost(),
            'GAP-262: a shipping method DECLARED a local pickup must charge its configured cost '
            . 'whatever it is called. A 0.0 here means the arm is still being chosen by the words '
            . 'in method_name, so an Arabic-named method ships free and the merchant pays the '
            . 'carrier.'
        );
    }

    /**
     * The same, on the weight arm — a different arm, and the one whose figure cannot be confused
     * with the flat cost (weight 3 x qty 2 x cost 25 = 150, not 25).
     */
    public function test_a_method_declared_delivery_syria_is_weighed_under_an_arabic_name(): void
    {
        $this->declare(ShippingMethodKind::DELIVERY_SYRIA, 'التوصيل داخل سوريا');

        $this->assertSame(
            self::PRODUCT_WEIGHT * self::QTY * self::SHIPPING_COST,
            $this->webShippingCost(),
            'GAP-262: a method DECLARED the weight-based carrier must be weighed whatever it is '
            . 'called. 25.0 would mean the flat arm answered; 0.0 that the name still decides.'
        );
    }

    /**
     * And the flat-rate arm, which is the one that reads `calculation_type` — the structured column
     * `GAP-262` records as never getting a say for any name but `Flat Rate`.
     */
    public function test_a_method_declared_flat_rate_is_calculated_under_an_arabic_name(): void
    {
        $this->declare(ShippingMethodKind::FLAT_RATE, 'سعر موحد');

        $this->assertSame(
            self::SHIPPING_COST,
            $this->webShippingCost(),
            'GAP-262: a method DECLARED flat rate must reach the flat-rate calculator whatever it '
            . 'is called. 0.0 means the name still decides and `calculation_type` never got a say.'
        );
    }

    /**
     * A DECLARED FREE SHIPPING STILL SHIPS FREE — the arm whose zero is CORRECT.
     *
     * This is the case that separates "the fix routes by identity" from "the fix charges for
     * everything": `Free shipping` is one of the platform's own four options and legitimately costs
     * nothing. Without it, a mutant that simply charged `cost` for every kind would pass every case
     * above.
     */
    public function test_a_method_declared_free_shipping_still_ships_free_under_an_arabic_name(): void
    {
        $this->declare(ShippingMethodKind::FREE_SHIPPING, 'شحن مجاني');

        $this->assertSame(
            0.0,
            $this->webShippingCost(),
            'a method DECLARED free shipping must still cost nothing. A charge here means the fix '
            . 'routed the free arm into a paying one.'
        );
    }

    /**
     * THE PRICE-NEUTRALITY HALF, FROM THIS SIDE.
     *
     * An UNDECLARED row named something the platform never wrote is priced exactly as it is priced
     * today: free on the web door. That is owner decision **I13** and this slice does not take it.
     * If this case ever goes red, a price moved and the GAP-262 row has to be re-measured.
     */
    public function test_an_undeclared_unrecognised_name_is_priced_exactly_as_before(): void
    {
        $this->method->method_name = self::ARABIC_PICKUP;
        $this->method->save();
        (new ShippingMethod)->flushCache();

        $this->assertNull(
            DB::table('shipping_methods')->where('id', $this->method->id)->value(ShippingMethodKind::COLUMN),
            'premise: no identity was declared, which is what makes this the legacy shape'
        );

        $this->assertSame(
            0.0,
            $this->webShippingCost(),
            'owner decision I13 is UNANSWERED and this slice must not pre-empt it: an undeclared '
            . 'method with a name the platform never wrote is still quoted free. A charge here is '
            . 'a live price change made without authorisation.'
        );
    }

    /**
     * AND THE LEGACY ENGLISH NAMES STILL RESOLVE WITH NO IDENTITY DECLARED — every one of them.
     *
     * This is the assertion that says the read-time map really is doing the work for rows that
     * exist, rather than the suite having silently moved onto declared rows.
     */
    public function test_every_legacy_name_still_reaches_its_own_arm_with_no_identity_declared(): void
    {
        $expected = [
            'Local pickup' => self::SHIPPING_COST,
            'Flat Rate' => self::SHIPPING_COST,
            'Delivery Syria' => self::PRODUCT_WEIGHT * self::QTY * self::SHIPPING_COST,
            'Free shipping' => 0.0,
        ];

        foreach ($expected as $name => $cost) {
            DB::table('shipping_methods')->where('id', $this->method->id)->update([
                'method_name' => $name,
                ShippingMethodKind::COLUMN => null,
            ]);
            (new ShippingMethod)->flushCache();

            $this->assertSame($cost, $this->webShippingCost(), sprintf(
                'the legacy name %s no longer reaches its own arm with no identity declared. '
                . 'Every row in production is in exactly this shape, so this is a price change.',
                var_export($name, true)
            ));
        }
    }

    /**
     * THE API DOOR, which `GAP-262` widened to: the same row, the other handler.
     *
     * **DECLARED FLAT RATE, NOT LOCAL PICKUP, AND THE CHOICE IS THE WHOLE CASE.** This door's
     * default arm already charges the method's own `cost`, so a declared `local_pickup` — which
     * also charges `cost` — cannot tell the two readings apart and would pass with the fix
     * reverted (CLAUDE.md §3 trap 9). `flat_rate` is the one kind whose arm here computes something
     * else: `calculateFlaterate()` returns `cost + product_no_cost`, so with `product_cost`
     * carrying 7 the default arm answers 25.00 and the flat-rate arm answers 32.00.
     *
     * Driven with a real Sanctum token, because `custom.auth` refuses a missing bearer before the
     * handler runs — a storefront route without a `-guest` suffix is not public.
     */
    public function test_the_api_door_routes_a_declared_flat_rate_under_an_arabic_name(): void
    {
        DB::table('shipping_methods')->where('id', $this->method->id)->update([
            /* No shipping class on the product, so `product_no_cost` is the bucket that applies.
               `product_cost` stays an EMPTY map: the API calculator iterates it, and the web one
               calls max() on it, so a non-empty map here would change the web expectation too. */
            'product_cost' => json_encode(['product_cost' => [], 'product_no_cost' => '7']),
        ]);

        $this->declare(ShippingMethodKind::FLAT_RATE, 'سعر موحد');

        $response = $this->withHeader(
            'Authorization',
            'Bearer ' . $this->shopper->createToken('g262-api')->plainTextToken
        )->postJson('/api/' . $this->store->slug . '/delivery-charge', [
            'method_id' => $this->method->id,
            'country_id' => $this->country,
            'state_id' => $this->state,
        ]);

        $this->assertSame(200, $response->status(),
            'premise: the API delivery-charge door answered. On a 401 or a 500 the figure below is '
            . 'an error envelope.');

        $body = $response->json();
        $charge = $this->figureIn(is_array($body) ? $body : [], [
            'charge_price', 'shipping_price', 'total_shipping_price', 'shipping_final_price',
        ]);

        $this->assertNotNull($charge,
            'the API payload no longer carries a shipping figure under any key this case knows, so '
            . 'it is measuring nothing. Re-read delivery_charge() rather than relaxing this.');

        $this->assertSame(self::SHIPPING_COST + 7.0, $charge,
            'GAP-262 on the API door: a method DECLARED flat rate must reach calculateFlaterate() '
            . 'whatever it is called. 25.00 means the default arm answered, i.e. the name still '
            . 'decides which arm this door takes.');
    }

    /**
     * A STORED IDENTITY THE APPLICATION DOES NOT RECOGNISE IS NOT A LICENCE TO READ THE NAME.
     *
     * `ShippingMethodKind::of()` treats an unknown `method_type` as UNKNOWN rather than falling back
     * to free text — otherwise a typo in the identity column would silently reinstate the defect for
     * precisely the rows that tried to avoid it. Driven through the door so this is the handler's
     * behaviour and not only the unit's.
     */
    public function test_an_unrecognised_declared_identity_does_not_fall_back_to_the_name(): void
    {
        DB::table('shipping_methods')->where('id', $this->method->id)->update([
            'method_name' => 'Local pickup',
            ShippingMethodKind::COLUMN => 'courier-of-some-kind',
        ]);
        (new ShippingMethod)->flushCache();

        $this->assertSame(
            0.0,
            $this->webShippingCost(),
            'a row whose declared identity names no known kind must reach the default arm. Reading '
            . 'its name instead would mean a typo in the identity column re-opens GAP-262.'
        );
    }

    /**
     * EVERYTHING STILL WORKS WITH THE COLUMN ABSENT — the production-before-promotion shape.
     *
     * The migration is development-and-test only, so the live schema may not carry the column at
     * all. With it dropped, every read falls to the legacy map and the quote is today's quote.
     */
    public function test_everything_still_works_with_the_identity_column_absent(): void
    {
        Schema::table('shipping_methods', function ($table) {
            $table->dropColumn(ShippingMethodKind::COLUMN);
        });
        ShippingMethodKind::forget();

        $this->assertFalse(Schema::hasColumn('shipping_methods', ShippingMethodKind::COLUMN),
            'premise: the column really was dropped');

        (new ShippingMethod)->flushCache();

        $this->assertSame(self::SHIPPING_COST, $this->webShippingCost(),
            'with the identity column absent the legacy name map must still price a `Local pickup` '
            . 'at its cost — otherwise promoting this migration becomes a release gate.');
    }

    /**
     * Declare the kind and rename the row in one step, through RAW SQL and then flush.
     *
     * Raw on purpose: `method_type` is deliberately NOT in `ShippingMethod::$fillable` reach for a
     * posted key, and the point of each case is what the HANDLER reads from the table. The flush is
     * mandatory — `ShippingMethod` is `Cachable` and under `CACHE_STORE=array` a raw write leaves
     * every Eloquent read serving the pre-write row for the rest of the test (CLAUDE.md §1).
     */
    private function declare(string $kind, string $name): void
    {
        DB::table('shipping_methods')->where('id', $this->method->id)->update([
            'method_name' => $name,
            ShippingMethodKind::COLUMN => $kind,
        ]);
        (new ShippingMethod)->flushCache();

        $this->assertSame($kind,
            DB::table('shipping_methods')->where('id', $this->method->id)->value(ShippingMethodKind::COLUMN),
            'premise: the identity really was stored');
    }

    /** The web checkout's quote for the fixture's method, driven as the checkout page drives it. */
    private function webShippingCost(): ?float
    {
        $response = $this->withSession([])->actingAs($this->shopper, 'customers')->post(
            '/' . $this->store->slug . '/shipping-method',
            [
                'method_id' => $this->method->id,
                'countryId' => $this->country,
                'stateId' => $this->state,
                'cityId' => $this->city,
            ]
        );

        $this->assertSame(200, $response->status(),
            'premise: the shipping-method endpoint answered. Every figure below is vacuous on a '
            . 'redirect or a 500.');

        $decoded = json_decode($response->getContent(), true);

        return $this->figureIn(is_array($decoded) ? $decoded : [], ['shipping_final_price']);
    }

    /**
     * The first of `$keys` the payload carries, as a float.
     *
     * Named keys rather than "any numeric field": these payloads also carry the goods' own price,
     * and a search for "a number equal to 25" would be satisfied by the basket.
     */
    private function figureIn(array $payload, array $keys): ?float
    {
        $pools = [$payload];

        if (isset($payload['data']) && is_array($payload['data'])) {
            $pools[] = $payload['data'];
        }

        foreach ($pools as $pool) {
            foreach ($keys as $key) {
                if (! array_key_exists($key, $pool) || $pool[$key] === null) {
                    continue;
                }

                $raw = preg_replace('/[^0-9.\-]/', '', (string) $pool[$key]);

                if ($raw !== '' && is_numeric($raw)) {
                    return (float) $raw;
                }
            }
        }

        return null;
    }
}
