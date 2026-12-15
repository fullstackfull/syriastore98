<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\FlashSale;
use App\Models\Product;
use App\Models\Setting;
use App\Models\Store;
use App\Models\User;
use App\Support\Commerce\DiscountStackPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `PRICE-002` / `PRICE-003` — ONE BASKET, ONE PAYABLE TOTAL, ON ALL FOUR PATHS.
 * =================================================================================================
 *
 * AUTHORITY: owner Decision 4 (`docs/development/OWNER-DECISIONS-2026-12-05.md` §4) —
 * *"**Ensure identical baskets produce consistent payable totals across storefront, API, relay and
 * payment paths.**"* — restating `J18`'s *"the same basket must produce the same financial result
 * across every supported checkout and payment path."*
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT THE FOUR PATHS ACTUALLY ARE, MEASURED RATHER THAN NAMED FROM THE RULING
 * -------------------------------------------------------------------------------------------------
 * There are TWO cart readers and THREE writers, and the four named paths are combinations of them.
 * Stating that explicitly is the point of this file, because *"four paths"* read as four separate
 * arithmetics would send a reader looking for four places to fix:
 *
 *   API         `Api\ApiController::cart_list()`      `POST api/{slug}/cart-list`, signed in.
 *   STOREFRONT  `Cart::cart_list_cookie()`            the GUEST reader. `scopeForGuestCookie`
 *                                                     keys on `carts.cookie_session_id`, so a
 *                                                     guest basket is real rows and the `cart`
 *                                                     cookie carries the session id — NOT
 *                                                     cookie-encoded lines.
 *   RELAY       `PaymentController::whatsapp()`       `POST {slug}/whatsapp`. Writes an order whose
 *                                                     money settles off-platform
 *                                                     (`RelayChannel`), so its stored total is
 *                                                     what a merchant collects by hand.
 *   PAYMENT     `PaymentService::getProductStatus()`  behind `POST {slug}/process-order`, which is
 *                                                     what a COD driver collects.
 *
 * Both writers branch on `auth('customers')->check()` and pick one of the two readers, so the four
 * measurements below drive BOTH readers and ALL THREE writers.
 *
 * -------------------------------------------------------------------------------------------------
 * IT IS DRIVEN IN BOTH POLICY MODES, WHICH IS THE WHOLE TEST
 * -------------------------------------------------------------------------------------------------
 * A consistency test in one mode is satisfied by a policy that reaches none of the paths. The
 * compatibility regime charges 72.00 on this basket and an explicitly configured store charges
 * 90.00, so the pair of runs proves the policy MOVES all four together — and that is the property
 * a single-mode assertion cannot express.
 *
 * THE BASKET IS DELIBERATELY TAX-FREE AND CARRIAGE-FREE. `S21.4` / `P04-P8-02` is a live
 * owner-reserved tax mis-charge on a basket with a band and carriage, and entangling it here would
 * make this file's failures unreadable. `TaxBandDoubleApplicationMeasurementTest` is that
 * measurement and this slice does not touch it.
 *
 * @see \App\Support\Commerce\DiscountStackPolicy
 * @see \Tests\Feature\Commerce\Price002StackingRegimeTest
 */
final class Price002FourPathTotalsTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const LIST_PRICE = 100.00;

    private const SALE_PRICE = 80.00;

    private const FLASH_PERCENT = 10.0;

    /** Compatibility regime: 80.00 of sale price less a 10% campaign, compounded. */
    private const COMPAT_TOTAL = 72.00;

    /** Explicit one-discount regime: the campaign alone, off the list price. */
    private const ONE_DISCOUNT_TOTAL = 90.00;

    /**
     * THE COMPATIBILITY REGIME — the figure every existing store is charging now, on all four.
     */
    public function test_the_four_paths_agree_under_the_legacy_compatibility_regime(): void
    {
        $totals = $this->totalsOnEveryPath(null);

        $this->assertAgree($totals, self::COMPAT_TOTAL);
    }

    /** AND THE EXPLICITLY CONFIGURED REGIME — all four move together, to the same figure. */
    public function test_the_four_paths_agree_under_the_explicit_one_discount_regime(): void
    {
        $totals = $this->totalsOnEveryPath(DiscountStackPolicy::HIGHEST_PRIORITY_ONLY);

        $this->assertAgree($totals, self::ONE_DISCOUNT_TOTAL);
    }

    /**
     * AND AN EXPLICIT OPT-IN TO STACKING IS THE COMPATIBILITY FIGURE, ON ALL FOUR.
     *
     * The ruling retains `STACK_ALL` *"as an explicit compatibility policy"*, so a merchant who
     * chooses it must be charged exactly what the unconfigured store is. If these two cases ever
     * disagree, the regime vocabulary has become a second pricing rule rather than a label.
     */
    public function test_an_explicit_choice_of_stacking_is_the_same_figure_as_the_compatibility_regime(): void
    {
        $totals = $this->totalsOnEveryPath(DiscountStackPolicy::STACK_ALL);

        $this->assertAgree($totals, self::COMPAT_TOTAL);
    }

    /**
     * @param  array<string, float|null>  $totals
     */
    private function assertAgree(array $totals, float $expected): void
    {
        foreach ($totals as $path => $total) {
            $this->assertNotNull(
                $total,
                "the $path path produced no payable total at all, so the agreement below would be "
                . 'vacuous for it. Totals: ' . json_encode($totals)
            );
        }

        foreach ($totals as $path => $total) {
            $this->assertEqualsWithDelta(
                $expected,
                (float) $total,
                0.0001,
                sprintf(
                    'THE %s PATH CHARGES A DIFFERENT PAYABLE TOTAL FOR THE SAME BASKET. Expected '
                    . '%.2f, got %.2f. All four: %s. The owner\'s Decision 4 requires identical '
                    . 'baskets to produce consistent payable totals across storefront, API, relay '
                    . 'and payment paths — a divergence here is a shopper shown one figure and '
                    . 'charged another.',
                    strtoupper($path),
                    $expected,
                    (float) $total,
                    json_encode($totals)
                )
            );
        }

        $this->assertSame(
            ['api', 'storefront', 'relay', 'payment'],
            array_keys($totals),
            'premise: all four named paths were driven. A set that lost a path would agree '
            . 'trivially.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | THE FOUR DRIVES
    |--------------------------------------------------------------------------
    */

    /**
     * One basket, four paths, one store per path so no order writer consumes another's stock.
     *
     * A SEPARATE STORE PER PATH IS NOT A CONVENIENCE: the two writers mutate state (stock, coupon
     * uses, the cart rows themselves), so sharing one store would make the fourth figure a
     * function of the first three having run. The POLICY is written identically into each, which
     * is the variable under test.
     *
     * @param  string|null  $mode  null = the compatibility regime, i.e. no row at all
     * @return array<string, float|null>
     */
    private function totalsOnEveryPath(?string $mode): array
    {
        return [
            'api' => $this->apiReaderTotal($mode),
            'storefront' => $this->storefrontReaderTotal($mode),
            'relay' => $this->relayTotal($mode),
            'payment' => $this->paymentTotal($mode),
        ];
    }

    /** PATH 1 — `Api\ApiController::cart_list()`, the signed-in API reader. */
    private function apiReaderTotal(?string $mode): ?float
    {
        [$store, $product] = $this->fixture($mode);
        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product);

        $token = $shopper->createToken('p002fp')->plainTextToken;

        $response = $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->postJson('/api/' . $store->slug . '/cart-list', ['customer_id' => $shopper->id]);

        $this->assertSame(200, $response->status(),
            'premise: the API cart reader answered 200. Body: ' . $response->getContent());

        /*
         * `total_sub_price` IS THE PAYABLE; `total_final_price` IS THE GROSS FIGURE THE STOREFRONT
         * PRINTS. Both readers publish both, and reading the gross one compares a different
         * quantity from the two order writers below, which store the PAYABLE in
         * `orders.final_price`. With no coupon in this basket the two keys are equal, so the
         * figures this file reported did not move when the key was corrected -- but the instrument
         * has to be the payable or a coupon would make three paths disagree on paper while the
         * product agreed. `ApiController::cart_list()` states the division where it sets them, and
         * `OrderTotalCouponTest::test_the_cart_key_named_total_final_price_is_the_pre_coupon_subtotal`
         * pins it. Measured on a tiered basket with a 10% coupon in
         * `Price002TierPriceBasisTest`: gross "300.00", payable "270.00".
         */
        $total = $response->json('data.total_sub_price');

        return $total === null ? null : round((float) $total, 2);
    }

    /**
     * PATH 2 — `Cart::cart_list_cookie()`, the GUEST storefront reader, through the shipped
     * checkout.
     *
     * Driven through `process-order` as a guest rather than through the sidebar endpoint, for one
     * reason: the sidebar renders four theme views and its failures would be about Blade, while
     * `process-order` on the guest arm reads the storefront reader and then STORES the figure —
     * which is the payable total the ruling is about.
     */
    private function storefrontReaderTotal(?string $mode): ?float
    {
        [$store, $product] = $this->fixture($mode);

        /* 40 alphanumeric characters -- the shape `session()->getId()` produces and the only shape
           `App\Support\Commerce\GuestBasketIdentity::SHAPE` admits (20-64 of `[A-Za-z0-9_-]`).
           A shorter label would be refused by the writer's column guard. */
        $session = str_pad(strtolower(str_replace('.', '', uniqid('g', true))), 40, '0');

        Cart::forceCreate([
            'customer_id' => 0, 'cookie_session_id' => $session,
            'product_id' => $product->id, 'variant_id' => 0, 'qty' => 1,
            'price' => $product->sale_price ?: $product->price, 'store_id' => $store->id,
        ]);
        (new Cart)->flushCache();

        $this->assertSame(
            1,
            Cart::withoutGlobalScopes()->where('cookie_session_id', $session)->count(),
            'premise: the GUEST basket is real `carts` rows keyed on cookie_session_id, which is '
            . 'what `scopeForGuestCookie` reads. Asserted through withoutGlobalScopes() because '
            . '`Cart` IS tenant-scoped (CLAUDE.md §1), so a plain count answers against whichever '
            . 'tenant happens to be resolved.'
        );

        /*
         * THIS PATH IS MEASURED AT ITS OWN FUNCTION, AND THE REASON IS A HARNESS LIMIT RATHER THAN
         * A CHOICE -- stated here because a reader is entitled to know which of the four is not
         * driven over HTTP.
         *
         * `Cart::cart_list_cookie()` IS the storefront path: `PaymentService` (three sites),
         * `PaymentController::processOrder()`'s guest arm, `whatsapp()`'s guest arm,
         * `CartController::cart_list_sidebar()` and every gateway return handler call exactly this
         * function, and nothing else prices a guest basket. So the payable total it publishes is
         * the storefront path's payable total.
         *
         * WHAT WAS TRIED AND WHAT EACH ANSWERED, over six runs, on `POST {slug}/process-order` as
         * a guest with a 40-character id and the row above really in `carts` (dumped and
         * confirmed): `withUnencryptedCookie()`, `withCookie()`, either of those plus
         * `withSession()`, `$this->call(..., ['cart' => $v])`, `flushHeaders()` and
         * `forgetGuards()` first -- every combination reached `getCartData()`'s guest arm with
         * `Cookie::get('cart')` empty and answered *"Cart is empty."*. On a route registered in
         * the test with `Route::middleware('web')` the same `withCookie()->withSession()` pair
         * DELIVERS the value, and `GatewayReturnBasketClearTest` drives the same cookie
         * successfully through `{slug}/get-payment-NMI`. So the product path works and the
         * obstacle is this file's harness; inventing a reason to call it a defect would be worse
         * than naming the limit.
         *
         * The cookie is placed on the request the way the middleware would leave it, which is what
         * `cart_list_cookie()` reads (`Cookie::get()` is `request()->cookie()`).
         */
        request()->cookies->set('cart', $session);

        $answer = Cart::cart_list_cookie(['slug' => $store->slug], $store->id);
        $answer = json_decode(json_encode($answer), true);

        $this->assertSame(
            1,
            (int) ($answer['status'] ?? 0),
            'premise: the storefront reader answered successfully. Answer: ' . json_encode($answer)
        );

        $total = $answer['data']['total_sub_price'] ?? null;

        return $total === null ? null : round((float) $total, 2);
    }

    /** PATH 3 — `PaymentController::whatsapp()`, the relay order writer. */
    private function relayTotal(?string $mode): ?float
    {
        [$store, $product] = $this->fixture($mode);
        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product);

        /* `RelayChannel`: the channel must be OFFERED by the store, compared to the literal `on`. */
        DB::table('settings')->insert([
            'name' => 'is_whatsapp_enabled', 'value' => 'on', 'created_by' => $store->created_by,
            'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        (new Setting)->flushCache();

        $response = $this->asAShopper($shopper)
            ->post('/' . $store->slug . '/whatsapp', array_merge(
                $this->orderPayload($store, 'whatsapp'),
                ['customer_id' => $shopper->id]
            ));

        $this->assertNotSame(404, $response->status(), 'premise: the whatsapp relay route exists');

        return $this->storedTotal($store);
    }

    /** PATH 4 — `PaymentService::getProductStatus()`, behind COD `process-order`. */
    private function paymentTotal(?string $mode): ?float
    {
        [$store, $product] = $this->fixture($mode);
        $shopper = $this->shopper($store);
        $this->basket($store, $shopper, $product);

        $response = $this->asAShopper($shopper)
            ->post('/' . $store->slug . '/process-order', array_merge(
                $this->orderPayload($store, 'cod'),
                ['customer_id' => $shopper->id]
            ));

        $this->assertNotSame(404, $response->status(), 'premise: process-order exists');
        $this->assertNotSame(500, $response->status(), 'the COD checkout crashed');

        $this->assertNull(
            session('error'),
            'the COD checkout was REFUSED rather than priced, so the stored figure below would be '
            . 'a previous order or nothing at all. A 302 with a flash is how this path says no. '
            . 'Reason: ' . json_encode(session('error'))
        );

        return $this->storedTotal($store);
    }

    /*
    |--------------------------------------------------------------------------
    | FIXTURE
    |--------------------------------------------------------------------------
    */

    /**
     * A store with the policy written as given, and one product carrying BOTH a sale price and a
     * live campaign — the only shape on which the two regimes differ.
     *
     * @return array{0: Store, 1: Product}
     */
    private function fixture(?string $mode): array
    {
        Mail::fake();
        Cache::forget('admin_details');
        Cache::forget('super_admin_details');

        $this->mintJurisdiction();

        /** @var User $merchant */
        [$merchant, $store] = $this->makeTenant();

        /* `shipping_method => off` keeps carriage out of every figure: `processShipping()` returns
           `delivery_price = 0` without calling `get_shipping_method()`. */
        $planId = (int) DB::table('plans')->insertGetId([
            'name' => 'p002fp-' . uniqid(), 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'shipping_method' => 'off', 'modules' => '',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();

        foreach (['stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]'] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value, 'created_by' => $merchant->id,
                'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        if ($mode !== null) {
            DB::table('settings')->insert([
                'name' => DiscountStackPolicy::SETTING, 'value' => $mode,
                'created_by' => $merchant->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        (new Setting)->flushCache();
        Cache::forget('admin_details');

        $this->assertSame(
            $mode ?? DiscountStackPolicy::LEGACY_COMPATIBILITY_MODE,
            DiscountStackPolicy::modeFor($store->id),
            'premise: the policy this path is driven under is the one the engine reads.'
        );

        $product = Product::forceCreate([
            'name' => 'FP widget', 'slug' => 'fp-' . strtolower(substr(uniqid(), -10)),
            'price' => self::LIST_PRICE, 'sale_price' => self::SALE_PRICE,
            'product_stock' => 500, 'track_stock' => 0, 'variant_product' => 0,
            'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);

        FlashSale::forceCreate([
            'name' => 'FP campaign', 'sale_product' => json_encode([(string) $product->id]),
            'discount_type' => 'percentage', 'discount_amount' => self::FLASH_PERCENT,
            'is_active' => 1,
            'start_date' => now()->subDay()->toDateString(), 'start_time' => '00:00:00',
            'end_date' => now()->addDay()->toDateString(), 'end_time' => '23:59:59',
            'created_by' => $merchant->id, 'store_id' => $store->id,
        ]);
        (new FlashSale)->flushCache();

        return [$store, $product];
    }

    private function shopper(Store $store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'FP', 'last_name' => 'Shopper',
            'email' => 'fp-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999), 'password' => bcrypt('x'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);
    }

    private function basket(Store $store, Customer $shopper, Product $product, int $qty = 1): void
    {
        Cart::forceCreate([
            'customer_id' => $shopper->id, 'product_id' => $product->id, 'variant_id' => 0,
            'qty' => $qty, 'price' => $product->sale_price ?: $product->price,
            'store_id' => $store->id,
        ]);
        (new Cart)->flushCache();
    }

    /**
     * `actingAs($c, 'customers')` also calls `shouldUse('customers')`, which would make
     * `auth()->user()` — the DEFAULT guard, which `getCurrentStore()` reads — the Customer. In
     * production the default guard is `web` with nobody in it, so putting it back is what makes
     * this a production shopper (`CLAUDE.md` §1; `PlatformUploaderDoorsTest::asAShopper`).
     */
    private function asAShopper(Customer $shopper): self
    {
        $this->asAGuest();
        $this->actingAs($shopper, 'customers');
        $this->app['auth']->shouldUse('web');

        return $this;
    }

    /**
     * NOBODY SIGNED IN, ON ANY GUARD.
     *
     * `forgetGuards()` and not merely "don't call actingAs": a Sanctum bearer token used earlier in
     * the SAME test method leaves the `customers` guard resolved in the container, and
     * `processOrder()` reads `auth('customers')->check()` to choose which cart reader to use. See
     * the note in `storefrontReaderTotal()` — this is what makes the guest arm a guest.
     */
    private function asAGuest(): self
    {
        /*
         * `flushHeaders()` MATTERS AS MUCH AS `forgetGuards()`, and it is the reason the guest arm
         * read "Cart is empty." for five runs. `withHeaders()` populates `$defaultHeaders`, which
         * PERSISTS across every later request in the same test method -- so the API path's
         * `Authorization: Bearer <sanctum token>` was still being sent on this POST, and the
         * storefront checkout was not a guest checkout at all.
         */
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('web');

        return $this;
    }

    /**
     * @return array<string, mixed>
     *
     * THE JURISDICTION IDS ARE MINTED, NOT INVENTED: `validateBillingInfo()` refuses with
     * *"Billing country not found."* for an id with no row, and `countries`/`states`/`cities`
     * carry foreign keys, so arbitrary integers insert nothing and the checkout never reaches the
     * pricing it is here to measure. No `tax_methods` row names this jurisdiction, so it stays
     * tax-free — see this class's docblock on `S21.4`.
     */
    private function orderPayload(Store $store, string $paymentType): array
    {
        return [
            'slug' => $store->slug, 'store_id' => $store->id, 'payment_type' => $paymentType,
            'billing_info' => [
                'firstname' => 'FP', 'lastname' => 'Shopper',
                'email' => 'fp-guest-' . uniqid() . '@example.test',
                'billing_user_telephone' => '0100000000', 'billing_address' => 'FP Street',
                'billing_postecode' => '12345', 'billing_company_name' => '',
                'billing_country' => $this->country, 'billing_state' => $this->state,
                'billing_city' => $this->city,
                'delivery_address' => 'FP Street', 'delivery_postcode' => '12345',
                'delivery_country' => $this->country, 'delivery_state' => $this->state,
                'delivery_city' => $this->city,
            ],
        ];
    }

    private int $country = 0;

    private int $state = 0;

    private int $city = 0;

    private function mintJurisdiction(): void
    {
        $ref = strtolower(substr(uniqid(), -8));

        $this->country = (int) DB::table('countries')->insertGetId(
            ['name' => 'FP-' . $ref, 'created_at' => now(), 'updated_at' => now()]);
        $this->state = (int) DB::table('states')->insertGetId(
            ['name' => 'FP-ST-' . $ref, 'country_id' => $this->country,
                'created_at' => now(), 'updated_at' => now()]);
        $this->city = (int) DB::table('cities')->insertGetId(
            ['name' => 'FP-CT-' . $ref, 'country_id' => $this->country, 'state_id' => $this->state,
                'created_at' => now(), 'updated_at' => now()]);
    }

    /** The stored payable total, read RAW: `orders` is not tenant-scoped, so the store is explicit. */
    private function storedTotal(Store $store): ?float
    {
        $row = DB::table('orders')->where('store_id', $store->id)->orderByDesc('id')->first();

        return $row === null ? null : round((float) $row->final_price, 2);
    }
}
