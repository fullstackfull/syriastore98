<?php

namespace Tests\Feature\Security;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use App\Services\Payments\Refunds\RefundDriverRegistry;
use App\Support\Commerce\OfferedPaymentRail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Support\StripsSourceComments;

/**
 * GAP-1116 — THE SHOPPER CHOSE WHICH PROVIDER'S API A REFUND WOULD BE SENT TO.
 * =================================================================================================
 *
 * `RefundDriverRegistry::for()` keys on `orders.payment_type`, and both storefront API order
 * writers assigned that column straight from the request body:
 *
 *     Api\ApiController::place_order()   $order->payment_type = $request->payment_type;
 *     Api\ApiController::ordersave()     $order->payment_type = $request->payment_type;
 *
 * So the string that selects which provider's SDK a refund is constructed against, and which
 * gateway label `GatewayRefundExecutor` then looks a capture reference up under, was chosen by
 * whoever placed the order. CLAUDE.md §1 states the shape: *"always derive the target from the
 * authenticated principal; never from request input."*
 *
 * ------------------------------------------------------------------------------------------------
 * THE BEFORE MEASUREMENT, taken on this tree at `4b448d561` and reproduced by the cases below.
 * ------------------------------------------------------------------------------------------------
 *   POST api/{slug}/place-order   payment_type=stripe   -> stored 'stripe', status Unpaid
 *                                                          registry->for() = StripeRefundDriver
 *   POST api/{slug}/order-save    payment_type=stripe   -> stored 'stripe', status Pending
 *                                                          registry->for() = StripeRefundDriver
 *   POST api/{slug}/place-order   payment_type=MoLLiE   -> stored 'MoLLiE', status Unpaid
 *                                                          registry->for() = MollieRefundDriver
 *
 * **THE THIRD LINE IS THE ONE THAT DECIDES HOW THE GUARD IS WRITTEN.** The registry lower-cases and
 * trims before looking a driver up, so a guard that compared raw strings would be walked past by a
 * capital letter. Every case here therefore asks the registry the SAME question the attack asks.
 *
 * **AND `payment_status` IS NOT THE SAME ON BOTH DOORS, which the `GAP-1116` row records as if it
 * were.** That row says *"both writers set `payment_status = 'Unpaid'`"*. `place_order()` does;
 * `ordersave()` DERIVES it through `PaymentVerificationService::resolveOrderPaymentStatus()` and
 * lands `Pending` on the API path, because the evidence that resolver reads is a session record no
 * token-authenticated request has. Both are "not paid", so the row's conclusion survives — but the
 * premise is half wrong and is asserted here rather than repeated.
 *
 * ------------------------------------------------------------------------------------------------
 * WHY THE FIX CONSTRAINS RATHER THAN DERIVES — and why a blanket refusal would break a real journey
 * ------------------------------------------------------------------------------------------------
 * `Api\ApiController::payment_sheet()` creates a real Stripe PaymentIntent for the storefront API
 * and its own comment says *"the order is written later, by `place_order`"*. So `stripe` IS a
 * legitimate `payment_type` at that door, and `payment_list()` advertises the whole gateway
 * catalogue to the client store by store. Refusing every rail-bearing value would refuse that
 * journey. What the server CAN say is whether the store offers the provider at all, which is the
 * question {@see OfferedPaymentRail} asks, through the platform's own gateway catalogue.
 *
 * `test_premise_the_payment_sheet_leg_writes_its_order_through_place_order` and
 * `test_a_store_that_offers_the_rail_still_takes_the_order_on_both_doors` hold that half, so a
 * later reader cannot tighten this into a blanket refusal without a red run saying what it breaks.
 *
 * ------------------------------------------------------------------------------------------------
 * WHAT IS ASSERTED, AND WHY IT IS NEVER A STATUS CODE
 * ------------------------------------------------------------------------------------------------
 * `ApiResponser::error()` answers HTTP **200** with `{status: 0}`, and both writers' SUCCESS is
 * HTTP 200 as well — and each holds a dozen other HTTP-200 refusals (`Store not found.`,
 * `Cart is empty.`, the duplicate-intake message, every billing field) that a bare "was it refused"
 * case would be satisfied by. So each refusal is keyed on `OfferedPaymentRail::NOT_OFFERED_REFUSAL`,
 * a constant precisely so a reworded sentence cannot make the assertion vacuous, and every case
 * also reads the ORDER TABLE and the STOCK COLUMN.
 *
 * EVERY ROW IS READ RAW. `Order`, `Product` and `Cart` are `Cachable` and the suite runs under
 * `CACHE_STORE=array`, so an Eloquent read can serve a pre-write instance. `Order`, `Store` and
 * `Product` carry no global scope at all, so a bare `find()` would reach every tenant — every query
 * here names the store.
 *
 * @see \App\Support\Commerce\OfferedPaymentRail
 * @see \App\Rules\StoreOffersRefundRail
 * @see \App\Services\Payments\Refunds\RefundDriverRegistry
 */
class StorefrontOrderPaymentRailNotCallerChosenTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const OPENING_STOCK = 50;

    // =============================================================================================
    //  PREMISES — each one a fact a case below depends on, asserted rather than assumed.
    // =============================================================================================

    /**
     * THE TWO WRITERS STILL ASSIGN THE COLUMN FROM REQUEST INPUT, so the cases below are about the
     * live shape rather than a historical one. Comment-stripped, because this very file's prose
     * quotes the assignment and a naive `str_contains` over the source would be satisfied by the
     * docblock that describes it.
     */
    public function test_premise_both_api_writers_assign_payment_type_from_request_input(): void
    {
        $source = $this->sourceWithoutComments(
            base_path('app/Http/Controllers/Api/ApiController.php')
        );

        $this->assertSame(
            2,
            substr_count($source, '$order->payment_type = $request->payment_type;'),
            'GAP-1116 is about exactly two writers in this controller. A third would be an '
            . 'unguarded door this file says nothing about.'
        );
    }

    /**
     * THE REGISTRY LOWER-CASES ITS KEY, which is why every guard here asks the registry instead of
     * comparing strings. Driven through the registry rather than read from its source.
     */
    public function test_premise_the_registry_resolves_a_rail_whatever_its_capitalisation(): void
    {
        $registry = app(RefundDriverRegistry::class);
        $rails = $registry->paymentTypes();

        $this->assertNotEmpty($rails, 'With no rail registered this whole file is vacuous.');

        foreach ($rails as $rail) {
            $this->assertTrue(
                $registry->supports(strtoupper($rail)),
                "The registry must resolve {$rail} from an upper-case spelling, or a guard that "
                . 'compares raw strings would be walked past by a capital.'
            );
            $this->assertTrue(
                $registry->supports('  ' . $rail . '  '),
                "The registry must resolve {$rail} with surrounding whitespace."
            );
        }
    }

    /**
     * THE SAFE SET CAN BE READ FOR EVERY RAIL. {@see OfferedPaymentRail} fails CLOSED for a rail the
     * platform's gateway catalogue does not name, so this is the premise that keeps that branch
     * unreachable for a real shopper. `Tests\Unit\Commerce\RefundRailIsOfferableTest` is the
     * cheap ratchet; this is the same statement inside the suite that drives the doors.
     */
    public function test_premise_every_registered_rail_has_an_enable_flag_in_the_platform_catalogue(): void
    {
        foreach (app(RefundDriverRegistry::class)->paymentTypes() as $rail) {
            $this->assertNotNull(
                OfferedPaymentRail::enableFlagFor($rail),
                "The gateway catalogue names no enable flag for the registered rail {$rail}, so "
                . 'every order naming it would be refused. Add the gateway to '
                . 'PaymentSettingController::getPaymentGateways() in the change that registers '
                . 'the driver.'
            );
        }
    }

    /**
     * A FRESH STORE OFFERS NO RAIL, so a refusal below is the gate and not a fixture accident.
     */
    public function test_premise_a_fresh_store_offers_none_of_the_rails(): void
    {
        [, $store] = $this->railTenant();

        foreach (app(RefundDriverRegistry::class)->paymentTypes() as $rail) {
            $this->assertFalse(
                OfferedPaymentRail::isOfferedBy($rail, $store->id),
                "A store with no settings rows must not be treated as offering {$rail}."
            );
        }
    }

    /**
     * THE STRIPE PAYMENT SHEET IS THIS API'S ONE REAL GATEWAY LEG AND ITS ORDER IS WRITTEN BY
     * `place_order()` — the fact that forbids a blanket refusal of rail names at that door.
     *
     * Read from the handler's own source, comment-stripped for the method's PHP, because the claim
     * is that the leg exists and creates an intent rather than that a particular line says so.
     */
    public function test_premise_the_payment_sheet_leg_writes_its_order_through_place_order(): void
    {
        $source = $this->sourceWithoutComments(
            base_path('app/Http/Controllers/Api/ApiController.php')
        );

        $this->assertStringContainsString(
            '\Stripe\PaymentIntent::create(',
            $source,
            'payment_sheet() is the storefront API\'s Stripe initiation leg. If it is gone, the '
            . 'reason this gate judges the store rather than refusing every rail has changed.'
        );

        $this->assertTrue(
            collect(\Illuminate\Support\Facades\Route::getRoutes())
                ->contains(fn ($route) => $route->uri() === 'api/{slug}/payment-sheet'),
            'The payment sheet route is the journey this gate must not refuse.'
        );
    }

    // =============================================================================================
    //  THE DEFECT — a shopper naming a rail their store does not offer.
    // =============================================================================================

    public function test_place_order_refuses_a_rail_the_store_does_not_offer(): void
    {
        [$store, $customer, $product, $shippingId] = $this->apiCheckout();

        $response = $this->postPlaceOrder($store, $customer, $shippingId, 'stripe');

        $this->assertRailRefusal($response, 'place-order / stripe');
        $this->assertNoOrderAndNoStockMovement($store, $product);
    }

    public function test_place_order_guest_uri_refuses_it_as_well(): void
    {
        [$store, $customer, $product, $shippingId] = $this->apiCheckout();

        $response = $this->postPlaceOrder(
            $store, $customer, $shippingId, 'stripe', 'place-order-guest'
        );

        $this->assertRailRefusal($response, 'place-order-guest / stripe');
        $this->assertNoOrderAndNoStockMovement($store, $product);
    }

    public function test_order_save_refuses_a_rail_the_store_does_not_offer(): void
    {
        [$store, $customer, $product, $shippingId] = $this->apiCheckout();

        $response = $this->postOrderSave($store, $customer, $shippingId, 'stripe');

        $this->assertRailRefusal($response, 'order-save / stripe');
        $this->assertNoOrderAndNoStockMovement($store, $product);
    }

    /**
     * CAPITALISATION AND WHITESPACE CANNOT WALK PAST IT, and the case proves the evasion was real by
     * asserting the registry WOULD have served that exact spelling.
     */
    public function test_a_capitalised_rail_name_cannot_evade_the_gate(): void
    {
        $this->assertTrue(
            app(RefundDriverRegistry::class)->supports(' MoLLiE '),
            'Premise: the registry serves this spelling, so refusing it is the point.'
        );

        [$store, $customer, $product, $shippingId] = $this->apiCheckout();

        $response = $this->postPlaceOrder($store, $customer, $shippingId, ' MoLLiE ');

        $this->assertRailRefusal($response, 'place-order / " MoLLiE "');
        $this->assertNoOrderAndNoStockMovement($store, $product);
    }

    /**
     * EVERY RAIL, NOT THE ONE THAT WAS CONVENIENT — so the eighth driver is covered the day it is
     * registered, with no edit to this file.
     */
    public function test_no_registered_rail_can_be_named_by_a_store_that_offers_none(): void
    {
        foreach (app(RefundDriverRegistry::class)->paymentTypes() as $rail) {
            [$store, $customer, $product, $shippingId] = $this->apiCheckout();

            $response = $this->postPlaceOrder($store, $customer, $shippingId, $rail);

            $this->assertRailRefusal($response, 'place-order / ' . $rail);
            $this->assertNoOrderAndNoStockMovement($store, $product);
        }
    }

    /**
     * A FLAG THAT IS NOT THE LITERAL `on` IS NOT AN OFFER — and `'off'` is the value that makes this
     * worth its own case rather than folklore.
     *
     * MEASURED AS A SURVIVING MUTANT FIRST: with the predicate written `! empty(...)` instead of
     * `=== 'on'`, every other case in this file and its Unit sibling stayed GREEN, because a fresh
     * store has no row at all and an absent setting is empty either way. A merchant who switched
     * Stripe OFF has a row reading `'off'`, which is a non-empty string — so the loose spelling
     * would have treated "switched off" as "offered". `RelayChannel::isEnabledFor()` records the
     * same hazard on the neighbouring gate, and this is the case that keeps the strict spelling
     * from being "simplified" back.
     */
    public function test_a_rail_flag_that_is_not_the_literal_on_is_not_an_offer(): void
    {
        foreach (['off', '0', 'false', 'ON', 'on '] as $value) {
            [$store, $customer, $product, $shippingId] = $this->apiCheckout();
            $this->offerRail($store, 'stripe', $value);

            $this->assertFalse(
                OfferedPaymentRail::isOfferedBy('stripe', $store->id),
                'A flag reading ' . var_export($value, true) . ' is not an offer.'
            );

            $response = $this->postPlaceOrder($store, $customer, $shippingId, 'stripe');

            $this->assertRailRefusal($response, 'place-order / stripe / flag=' . $value);
            $this->assertNoOrderAndNoStockMovement($store, $product);
        }
    }

    /**
     * AND THE PREDICATE ITSELF JUDGES EVERY RAIL, WHATEVER THE SPELLING — asserted against a real
     * store rather than only through the two doors, because the doors each exercise one spelling
     * and the registry normalises before it looks a driver up.
     *
     * IT LIVES IN THE FEATURE SUITE AND NOT BESIDE ITS SIBLING RATCHET IN `tests/Unit/Commerce`
     * FOR A MEASURED REASON: `Utility::GetValueByName()` reads the `settings` TABLE, so the same
     * case in the Unit suite died with a `no such table: settings` QueryException rather than
     * asserting anything. The halves of this property that need no database are over there.
     */
    public function test_the_predicate_refuses_every_rail_for_a_store_that_offers_nothing(): void
    {
        [, $store] = $this->railTenant();

        foreach (app(RefundDriverRegistry::class)->paymentTypes() as $rail) {
            foreach ([$rail, strtoupper($rail), ucfirst($rail), '  ' . $rail . '  '] as $spelling) {
                $this->assertSame(
                    OfferedPaymentRail::NOT_OFFERED_REFUSAL,
                    OfferedPaymentRail::refusalFor($spelling, $store->id),
                    'A rail must be refused for a store that offers nothing, spelled '
                    . var_export($spelling, true)
                );
            }
        }
    }

    /**
     * ONE STORE'S ENABLED RAIL DOES NOT OPEN ANOTHER'S. The predicate is the ROUTE's store, and a
     * tenant predicate built from the caller's own two values is not a tenant check.
     */
    public function test_one_stores_enabled_rail_does_not_open_anothers(): void
    {
        [, $otherStore] = $this->railTenant();
        $this->offerRail($otherStore, 'stripe');

        [$store, $customer, $product, $shippingId] = $this->apiCheckout();

        $response = $this->postPlaceOrder(
            $store, $customer, $shippingId, 'stripe', 'place-order', ['store_id' => $otherStore->id]
        );

        $this->assertRailRefusal($response, 'place-order / another store\'s stripe');
        $this->assertNoOrderAndNoStockMovement($store, $product);
    }

    /**
     * A MERCHANT'S OR A DRIVER'S TOKEN IS REFUSED BY THIS GATE TOO, AND ON `place-order` IT IS
     * REFUSED BY **THIS** GATE RATHER THAN BY THE PRINCIPAL CHECK — which is the only reason the
     * case is here. CLAUDE.md: *"A customer-token probe cannot test the trap"*; `CustomAuth` admits
     * a merchant's or a driver's token with `auth('customers')` still null, so a file that drove
     * only a shopper would be speaking for one principal.
     *
     * THE TWO DOORS DIFFER IN LIMB ORDER AND THE DIFFERENCE IS ASSERTED RATHER THAN SMOOTHED OVER:
     * in `place_order()` the validator runs ABOVE `resolveStoreCustomer()`, so every principal that
     * clears `custom.auth` meets this gate and gets the HTTP 200 refusal; in `ordersave()`
     * `resolveStoreCustomer()` runs FIRST, so a non-customer principal still gets that handler's
     * pre-existing 401 and this change neither adds nor removes one there.
     */
    public function test_a_merchant_or_driver_token_is_refused_by_this_gate_on_place_order(): void
    {
        [$store, , $product, $shippingId] = $this->apiCheckout();
        $merchant = \App\Models\User::find($store->created_by);
        $this->assertNotNull($merchant, 'Premise: the fixture store has an owner.');

        $response = $this->withHeaders([
            'Authorization' => 'Bearer ' . $merchant->createToken('gap1116-merchant')->plainTextToken,
        ])->postJson('/api/' . $store->slug . '/place-order', [
            'customer_id' => 1,
            'billing_info' => $this->apiBilling(),
            'payment_type' => 'stripe',
            'method_id' => $shippingId,
        ]);

        $this->assertRailRefusal($response, 'place-order / merchant token / stripe');
        $this->assertNoOrderAndNoStockMovement($store, $product);
    }

    /**
     * THE REFUSAL IS NOT A 401 ON EITHER DOOR. The shipped admin Flutter app force-logs-out on any
     * 401, so this is a product property rather than a detail.
     */
    public function test_the_refusal_is_never_a_401_on_either_door(): void
    {
        [$store, $customer, , $shippingId] = $this->apiCheckout();
        $this->assertSame(200, $this->postPlaceOrder($store, $customer, $shippingId, 'stripe')->getStatusCode());

        [$store2, $customer2, , $shippingId2] = $this->apiCheckout();
        $this->assertSame(200, $this->postOrderSave($store2, $customer2, $shippingId2, 'stripe')->getStatusCode());
    }

    // =============================================================================================
    //  NARROWNESS — what this gate must NOT touch. Green before the fix and after it.
    // =============================================================================================

    public function test_an_ordinary_cod_checkout_still_completes_on_place_order(): void
    {
        [$store, $customer, $product, $shippingId] = $this->apiCheckout();

        $response = $this->postPlaceOrder($store, $customer, $shippingId, 'cod');

        $this->assertOrderWasWritten($response, $store, $product, 'cod');
    }

    public function test_an_ordinary_cod_checkout_still_completes_on_order_save(): void
    {
        [$store, $customer, $product, $shippingId] = $this->apiCheckout();

        $response = $this->postOrderSave($store, $customer, $shippingId, 'cod');

        $this->assertOrderWasWritten($response, $store, $product, 'cod');
    }

    /**
     * A GATEWAY WITH NO REFUND RAIL IS UNTOUCHED, on a store that offers nothing at all. This is the
     * boundary of what was authorised: widening the gate into a general payment-method allowlist
     * would refuse live payment methods on stores that have them switched on.
     */
    public function test_a_gateway_with_no_refund_rail_is_accepted_exactly_as_before(): void
    {
        $this->assertFalse(
            app(RefundDriverRegistry::class)->supports('paystack'),
            'Premise: paystack has no refund driver, so this gate must not judge it.'
        );

        [$store, $customer, $product, $shippingId] = $this->apiCheckout();

        $response = $this->postPlaceOrder($store, $customer, $shippingId, 'paystack');

        $this->assertOrderWasWritten($response, $store, $product, 'paystack');
    }

    /**
     * THE SHIPPED STRIPE JOURNEY SURVIVES. A store that offers the provider still takes the order on
     * both doors, with the same figures.
     */
    public function test_a_store_that_offers_the_rail_still_takes_the_order_on_both_doors(): void
    {
        [$store, $customer, $product, $shippingId] = $this->apiCheckout();
        $this->offerRail($store, 'stripe');

        $response = $this->postPlaceOrder($store, $customer, $shippingId, 'stripe');
        $this->assertOrderWasWritten($response, $store, $product, 'stripe');

        [$store2, $customer2, $product2, $shippingId2] = $this->apiCheckout();
        $this->offerRail($store2, 'stripe');

        $response2 = $this->postOrderSave($store2, $customer2, $shippingId2, 'stripe');
        $this->assertOrderWasWritten($response2, $store2, $product2, 'stripe');
    }

    // =============================================================================================
    //  THE PROPERTY, STATED ONCE: no order either writer can now write names an unoffered rail.
    // =============================================================================================

    public function test_the_stored_payment_type_never_names_a_rail_the_store_does_not_offer(): void
    {
        $registry = app(RefundDriverRegistry::class);
        $disposition = [];

        foreach (['stripe', 'MoLLiE', 'cod', 'paystack', 'bank_transfer'] as $posted) {
            [$store, $customer, , $shippingId] = $this->apiCheckout();

            $this->postPlaceOrder($store, $customer, $shippingId, $posted);

            $row = DB::table('orders')->where('store_id', $store->id)->first();

            if ($row === null) {
                $disposition[$posted] = 'refused';

                continue;
            }

            $driver = $registry->for($row->payment_type);

            $disposition[$posted] = $driver === null
                ? 'written, no driver'
                : 'written, ' . get_class($driver);

            if ($driver === null) {
                continue;
            }

            $this->assertTrue(
                OfferedPaymentRail::isOfferedBy($driver->paymentType(), $store->id),
                'An order whose payment_type resolves to ' . get_class($driver)
                . ' was written for a store that does not offer that provider; posted '
                . var_export($posted, true) . ', stored ' . var_export($row->payment_type, true)
            );
        }

        /*
         * THE DISPOSITION IS THE ASSERTION, NOT A BYPRODUCT. Every arm of the loop above `continue`s
         * when the property is trivially satisfied, so without this the case can PASS WITH NO
         * ASSERTION AT ALL -- which PHPUnit reports as risky and a reader reports as green. Stating
         * the whole expected set is also what makes the case fail if the gate ever starts refusing
         * `cod`, `paystack` or `bank_transfer`, none of which it is allowed to judge.
         */
        $this->assertSame([
            'stripe' => 'refused',
            'MoLLiE' => 'refused',
            'cod' => 'written, no driver',
            'paystack' => 'written, no driver',
            'bank_transfer' => 'written, no driver',
        ], $disposition);
    }

    // =============================================================================================
    //  ASSERTIONS AND FIXTURE
    // =============================================================================================

    private function assertRailRefusal($response, string $context): void
    {
        $body = (string) $response->getContent();

        $this->assertSame(200, $response->getStatusCode(), "[{$context}] never a 401: " . $body);
        $this->assertStringContainsString(
            OfferedPaymentRail::NOT_OFFERED_REFUSAL,
            $body,
            "[{$context}] the refusal must name THIS gate's reason. Body: " . $body
        );
    }

    private function assertNoOrderAndNoStockMovement($store, Product $product): void
    {
        $this->assertSame(
            0,
            DB::table('orders')->where('store_id', $store->id)->count(),
            'A refused checkout must write no order row.'
        );
        $this->assertSame(
            self::OPENING_STOCK,
            (int) DB::table('products')->where('id', $product->id)->value('product_stock'),
            'A refused checkout must take no stock.'
        );
    }

    private function assertOrderWasWritten($response, $store, Product $product, string $expectedType): void
    {
        $body = (string) $response->getContent();

        $this->assertStringNotContainsString(
            OfferedPaymentRail::NOT_OFFERED_REFUSAL,
            $body,
            'This checkout must not be refused by the rail gate. Body: ' . $body
        );

        $row = DB::table('orders')->where('store_id', $store->id)->first();

        $this->assertNotNull($row, 'The order must still be written. Body: ' . $body);
        $this->assertSame($expectedType, (string) $row->payment_type);
    }

    private function offerRail($store, string $rail, string $value = 'on'): void
    {
        $flag = OfferedPaymentRail::enableFlagFor($rail);

        $this->assertNotNull($flag, "No enable flag for {$rail}; the fixture cannot offer it.");

        DB::table('settings')->insert([
            'name' => $flag, 'value' => $value,
            'created_by' => $store->created_by, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new \App\Models\Setting)->flushCache();
        Cache::flush();
    }

    /** @return array{0: \App\Models\User, 1: \App\Models\Store} */
    private function railTenant(): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'gap1116-plan-' . uniqid(), 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'shipping_method' => 'off',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();
        Cache::forget('admin_details');

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value,
                'created_by' => $merchant->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('countries')->insertOrIgnore(['id' => 101, 'name' => 'Syria', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('states')->insertOrIgnore(['id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('cities')->insertOrIgnore(['id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'state_id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return [$merchant, $store];
    }

    /** @return array{0: \App\Models\Store, 1: Customer, 2: Product, 3: int} */
    private function apiCheckout(): array
    {
        [, $store] = $this->railTenant();

        $shippingId = (int) DB::table('shippings')->insertGetId([
            'name' => 'standard', 'slug' => 'standard-' . uniqid(),
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $customer = Customer::forceCreate([
            'first_name' => 'GAP1116', 'last_name' => 'Shopper',
            'email' => 'gap1116-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        $product = Product::forceCreate([
            'name' => 'gap1116-' . uniqid(), 'slug' => 'gap1116-' . uniqid(),
            'product_stock' => self::OPENING_STOCK, 'track_stock' => 1, 'variant_product' => 0,
            'price' => 50.00, 'sale_price' => 50.00,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        Cart::forceCreate([
            'customer_id' => $customer->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => 2, 'price' => 100.00, 'store_id' => $store->id,
        ]);
        (new Cart)->flushCache();

        return [$store, $customer, $product, $shippingId];
    }

    private function postPlaceOrder(
        $store,
        Customer $customer,
        int $shippingId,
        $paymentType,
        string $uri = 'place-order',
        array $extra = []
    ) {
        return $this->withHeaders([
            'Authorization' => 'Bearer ' . $customer->createToken('gap1116')->plainTextToken,
        ])->postJson('/api/' . $store->slug . '/' . $uri, array_merge([
            'customer_id' => $customer->id,
            'billing_info' => $this->apiBilling(),
            'payment_type' => $paymentType,
            'method_id' => $shippingId,
        ], $extra));
    }

    private function postOrderSave($store, Customer $customer, int $shippingId, $paymentType)
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer ' . $customer->createToken('gap1116')->plainTextToken,
        ])->postJson('/api/' . $store->slug . '/order-save', [
            'customer_id' => $customer->id,
            'billing_info' => $this->apiBilling(),
            'payment_type' => $paymentType,
            'delivery_id' => $shippingId,
            'method_id' => $shippingId,
        ]);
    }

    /**
     * IDS, NOT NAMES — `order_billing_details`'s six geography columns are strings joined to
     * `countries.id` / `states.id` / `cities.id` (P1-ORD-15), and `railTenant()` seeds exactly
     * these three rows.
     */
    private function apiBilling(): array
    {
        return [
            'firstname' => 'A', 'lastname' => 'B', 'email' => 'gap1116@example.test',
            'billing_user_telephone' => '555111222',
            'billing_address' => 'Street', 'billing_postecode' => '11111',
            'billing_country' => '101', 'billing_state' => '1', 'billing_city' => '1',
            'billing_company_name' => '',
            'delivery_address' => 'Street', 'delivery_postcode' => '11111',
            'delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1',
        ];
    }
}
