<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\ShippingMethod;
use App\Models\ShippingZone;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * P4-F078 — THE API OFFERS METHODS FROM A ZONE THAT DOES NOT COVER THE SHOPPER, AND THE WEB DOES
 * NOT. PINNED, NOT FIXED: THE REMEDY IS A CONTRACT ADDITION AND IS THE OWNER'S.
 * =================================================================================================
 *
 * The last of the four shipping/tax rows `GAP-144` left open, and the only one of them whose fix is
 * not engineering's to take alone. No test named `P4-F078` existed anywhere under `tests/` before
 * this file.
 *
 * WHAT THE TWO DOORS DO, read in each handler rather than inferred:
 *
 *   - `Api\ApiController::delivery_list` (`POST api/{slug}/delivery-list`, and the second
 *     registration `POST api/{slug}/shipping`):
 *         ShippingZone::with('shipping_methods')->where('store_id', $store->id)->first()
 *     One predicate, the store. **No country, no state, and no `orderBy`** — so a merchant with
 *     more than one zone has one of them picked arbitrarily, and the shopper is offered its
 *     methods whether or not that zone covers where they live. The handler reads **nothing** from
 *     the request body but the slug.
 *
 *   - `CartController::get_shipping_data` (the web storefront's own offer) resolves the zone from
 *     the shopper's jurisdiction, with two documented fallbacks: country + state, then country
 *     with a null state, then a zone whose country and state are both empty.
 *
 * So the same shopper of the same store can be offered DIFFERENT methods depending on which door
 * their client uses, and `delivery_charge` then quotes the cost of whichever method they picked.
 *
 * WHY THIS IS PINNED AND NOT FIXED, stated rather than left as silence. `delivery_list` reads no
 * jurisdiction from the request, so making it jurisdiction-aware means either taking new request
 * parameters — **a public API contract addition**, which the standing rules reserve — or deriving
 * the jurisdiction from the principal's `DeliveryAddress`, which changes **which methods are
 * offered and therefore what a shopper is charged**. `CLAUDE.md` §2 reserves material changes to
 * prices to the owner, and `GAP-262` is the same decision one column over (I13), already waiting.
 * Nothing here changes a price.
 *
 * WHAT IS CHECKED, so that the decision shows up as a failing test rather than as silence:
 *
 *   1. the API answers a zone that does not cover the shopper **at all**, with the covering zone
 *      present in the same store and seeded second — so the answer is not an artefact of row order
 *      alone;
 *   2. the web door, given the same shopper, answers the covering zone's method;
 *   3. the two answers are `assertNotSame`, so an accidental convergence in EITHER door announces
 *      itself instead of passing quietly.
 *
 * INVERT THESE CASES WHEN THE DECISION IS TAKEN. Do not relax them.
 *
 * NOTE ON REACHABILITY, because a `-guest`-style assumption is how this family goes wrong:
 * `delivery-list` carries `custom.auth`, which refuses a missing bearer token before the handler
 * runs, so these cases drive a real Sanctum token. `custom.auth` logs a token's owner into the
 * guard matching its tokenable class, and this handler consults no principal at all — so a
 * MERCHANT's token reaches it exactly as a customer's does, which is asserted as its own case
 * because it is the shape 31 findings in this codebase share.
 */
class DeliveryListIgnoresJurisdictionTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const NEIGHBOUR_METHOD = 'Neighbour courier';

    private Store $store;

    /** The shopper's own country and state. */
    private int $homeCountry;

    private int $homeState;

    /** A jurisdiction the shopper is not in. */
    private int $otherCountry;

    private int $otherState;

    private string $customerToken;

    private string $merchantToken;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->homeCountry, $this->homeState] = $this->aJurisdiction('Home');
        [$this->otherCountry, $this->otherState] = $this->aJurisdiction('Elsewhere');

        /*
         * A NEIGHBOUR TENANT, SEEDED FIRST, AND IT IS LOAD-BEARING. A fixture holding one store
         * cannot tell "the store predicate works" from "there was nothing else to find": a mutant
         * deleting `where('store_id', ...)` from this handler SURVIVED the first version of this
         * file, and the remedy was the fixture, never the mutation. The neighbour's zone is
         * inserted before either of this store's, so with the predicate gone the unordered
         * `->first()` answers the NEIGHBOUR's method.
         */
        $neighbourMerchant = $this->makeMerchant();
        $neighbourStore = $this->makeStore($neighbourMerchant, [
            'slug' => 'f078-neighbour',
            'default_language' => 'en',
        ]);
        $this->seedZone($neighbourStore, 'Neighbour zone', $this->homeCountry, $this->homeState,
            self::NEIGHBOUR_METHOD, '1234');

        $merchant = $this->makeMerchant();
        $this->store = $this->makeStore($merchant, [
            'slug' => 'f078-store',
            'default_language' => 'en',
        ]);
        $merchant->current_store = $this->store->id;

        /*
         * `plans.shipping_method = 'on'` IS THE GATE ON THE WEB DOOR, and a NULL plan is a 500
         * there -- `get_shipping_data()` reads `$plan->shipping_method` with the `if ($user)` guard
         * one line above and none on `$plan`. That crash is NOT repaired here: `CLAUDE.md` records
         * it as a fix the owner deliberately suspended (D-13/D-18), and a neighbouring test pins
         * it by name. So the fixture seeds the plan the product expects, exactly as
         * `Gap143ShippingTaxOrderTotalsTest` does, and the premise assertions below would catch a
         * silent 500 if it ever stopped being seeded.
         */
        $planId = (int) DB::table('plans')->insertGetId([
            'name' => 'f078-' . uniqid(),
            'price' => 0,
            'themes' => '[]',
            'storage_limit' => '100',
            'shipping_method' => 'on',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();
        \Illuminate\Support\Facades\Cache::forget('admin_details');

        $customer = Customer::forceCreate([
            'first_name' => 'Shopper',
            'last_name' => 'F078',
            'email' => 'f078-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $this->store->id,
            'status' => 1,
            'register_type' => 'email',
        ]);

        $this->customerToken = $customer->createToken('t')->plainTextToken;
        $this->merchantToken = $merchant->createToken('t')->plainTextToken;

        /*
         * THE ZONE THAT DOES NOT COVER THE SHOPPER IS SEEDED FIRST, AND THE COVERING ONE SECOND.
         * The handler's `->first()` carries no `orderBy`, so insertion order is what decides, and
         * a fixture seeded the other way round would pass whether or not a jurisdiction predicate
         * existed -- the shape `Gap143ShippingTaxOrderTotalsTest` records having to correct.
         */
        $this->aZone('Elsewhere zone', $this->otherCountry, $this->otherState, 'Local pickup', '99');
        $this->aZone('Home zone', $this->homeCountry, $this->homeState, 'Delivery Syria', '7');
    }

    /** @return array{0: int, 1: int} */
    private function aJurisdiction(string $label): array
    {
        $country = (int) DB::table('countries')->insertGetId(['name' => $label . ' ' . uniqid()]);
        $state = (int) DB::table('states')->insertGetId([
            'name' => $label . ' state ' . uniqid(),
            'country_id' => $country,
        ]);

        return [$country, $state];
    }

    private function aZone(string $name, int $country, int $state, string $method, string $cost): ShippingMethod
    {
        return $this->seedZone($this->store, $name, $country, $state, $method, $cost);
    }

    private function seedZone(Store $store, string $name, int $country, int $state, string $method, string $cost): ShippingMethod
    {
        $zone = ShippingZone::create([
            'zone_name' => $name,
            'country_id' => $country,
            'state_id' => $state,
            'shipping_method' => $method,
            'store_id' => $store->id,
        ]);

        $row = ShippingMethod::create([
            'method_name' => $method,
            'zone_id' => $zone->id,
            'cost' => $cost,
            'calculation_type' => 'fixed',
            'shipping_requires' => '1',
            'store_id' => $store->id,
        ]);
        (new ShippingMethod)->flushCache();

        return $row;
    }

    /** @return array<int, string> the method names the API offers */
    private function apiOffers(string $token): array
    {
        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson('/api/' . $this->store->slug . '/delivery-list', []);

        $this->assertNotSame(404, $response->getStatusCode(),
            'premise: the delivery-list route still exists');
        $this->assertNotSame(500, $response->getStatusCode(),
            'premise: delivery-list answered a 500, so nothing below measures its predicate');

        $body = $response->json();

        $this->assertIsArray($body);
        $this->assertSame(1, (int) ($body['status'] ?? 0),
            'premise: delivery-list refused the request, so no offer was measured. Note that '
            . 'ApiResponser::error() answers HTTP 200 with {status: 0}, so the status code alone '
            . 'cannot see this. Body: ' . json_encode($body));

        $offered = collect($body['data'] ?? [])->pluck('method_name')->map(fn ($n) => (string) $n)->all();

        $this->assertNotContains(self::NEIGHBOUR_METHOD, $offered,
            'delivery-list offered ANOTHER TENANT\'s shipping method. `ShippingZone` is not in '
            . 'config/tenancy.php\'s scoped_models for this purpose and the handler\'s own '
            . '`where(\'store_id\', $store->id)` is the whole tenant boundary on this door.');

        return $offered;
    }

    #[Test]
    public function test_the_api_offers_a_zone_that_does_not_cover_the_shopper(): void
    {
        $offered = $this->apiOffers($this->customerToken);

        $this->assertSame(['Local pickup'], $offered,
            'PINNED, NOT ENDORSED: delivery-list resolves the store\'s zone with no country or '
            . 'state predicate and no orderBy, so it offered the zone seeded first — which does '
            . 'not cover the shopper — and withheld the one that does. If this now answers '
            . '["Delivery Syria"] the jurisdiction decision has been taken: INVERT this case '
            . 'rather than deleting it, and check GAP-144 / the owner package.');
    }

    /**
     * THE SAME REQUEST WITH A MERCHANT'S TOKEN. `custom.auth` logs a token's owner into the guard
     * matching its tokenable class, and this handler consults no principal, so a merchant's token
     * is admitted exactly as a shopper's is. Recorded because a customer-token probe alone cannot
     * see that, and because it bounds what the row is: a jurisdiction defect on a route whose
     * payload is the store's OWN methods, not a cross-tenant disclosure.
     */
    #[Test]
    public function test_a_merchant_token_reaches_the_same_offer_and_sees_nothing_of_another_tenant(): void
    {
        $this->assertSame(
            $this->apiOffers($this->customerToken),
            $this->apiOffers($this->merchantToken),
            'the two token classes are answered differently by a handler that consults no '
            . 'principal, which would mean something else resolved a tenant'
        );
    }

    /**
     * THE WEB DOOR, GIVEN THE SAME SHOPPER'S JURISDICTION, resolves the covering zone. This is the
     * control that makes the disagreement a finding rather than an observation about one handler.
     */
    #[Test]
    public function test_the_web_door_offers_the_zone_that_does_cover_the_shopper(): void
    {
        $response = $this->post('/' . $this->store->slug . '/get-shipping-data', [
            'countryId' => $this->homeCountry,
            'stateId' => $this->homeState,
            'coupon_code' => '',
            'total_coupon_amount' => 0,
        ]);

        $this->assertNotSame(404, $response->getStatusCode(),
            'premise: the web shipping-data route still exists');
        $this->assertNotSame(500, $response->getStatusCode(),
            'premise: the web door answered 500, so this control measures nothing');

        $this->assertStringContainsString('Delivery Syria', (string) $response->getContent(),
            'the web door did not offer the covering zone\'s method, so the disagreement this '
            . 'file is about cannot be demonstrated from this fixture');
    }

    #[Test]
    public function test_the_two_doors_disagree_about_the_same_shoppers_methods(): void
    {
        $api = $this->apiOffers($this->customerToken);

        $web = $this->post('/' . $this->store->slug . '/get-shipping-data', [
            'countryId' => $this->homeCountry,
            'stateId' => $this->homeState,
            'coupon_code' => '',
            'total_coupon_amount' => 0,
        ])->getContent();

        $this->assertNotSame(
            in_array('Delivery Syria', $api, true),
            str_contains((string) $web, 'Delivery Syria'),
            'the API and the web storefront now agree about which methods this shopper may '
            . 'choose. That is the OUTCOME P4-F078 asks for, so this is good news and a failing '
            . 'test on purpose: record the decision and invert this case.'
        );
    }
}
