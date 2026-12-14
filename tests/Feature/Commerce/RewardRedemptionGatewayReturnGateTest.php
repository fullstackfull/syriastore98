<?php

namespace Tests\Feature\Commerce;

use App\Models\Cart;
use App\Models\Customer;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;
use Tests\Support\Security\EnablesWorkdoModules;

/**
 * `GAP-214` / `GAP-203` RESIDUAL -- A REWARD DISCOUNT PRICED FROM ONE CUSTOMER AND DEBITED FROM ANOTHER.
 * =================================================================================================
 *
 * THE DEFECT, measured end to end by this file. `GuardsGatewayReturn::adoptStoredCheckoutState()`
 * pins `customer_id` to the value stored at initiation, and the gateway-return handlers price the
 * reward discount from `Customer::find($requests_data['customer_id'])` -- the STORED customer. They
 * write the order for `auth('customers')->id()` when somebody is signed in at the return, and the
 * vendored `AddRewardClubPointLis` debits `Customer::find($order['customer_id'])` -- the ORDER's
 * customer. So a shopper who starts a checkout as customer **A** (eligible balance, flag stored
 * `'on'`) and completes the return signed in as customer **B** receives a discount priced from A's
 * balance while B is debited: **A's points are never spent and can be redeemed again.**
 *
 * THE OWNER'S CHOICE IS OPTION (a) of `PHASE-05-D6-WIRING-MEASUREMENT.md` §6 -- *"At each return,
 * refuse a redemption unless the signed-in customer IS the stored customer"* -- taken because it is
 * the only one of the three that does not alter an amount on the path that works. Refusing means
 * the flag is WITHDRAWN from the state the handler reads and the event is built from, so the
 * vendored listener takes its ACCRUAL branch instead of replacing a balance for nothing. That is
 * the same shape D6 stage 1 already uses at the quote and at the WhatsApp writer.
 *
 * WHY THE REFUSAL HAS TO REACH THE EVENT AND NOT ONLY THE TOTAL. `AddRewardClubPointLis:38` reads
 * `$requests_data['club_point_is_active'] ?? '' == 'on'`, which `??`'s precedence turns into
 * `$flag ?? false` -- truthy for `'off'` as well as `'on'`. Skipping the discount while leaving the
 * flag standing would therefore REPLACE the order customer's whole balance with this order's
 * accrual and give nothing for it. Every refusal case below asserts BOTH balances, not just a total.
 *
 * THE FIXTURE, in numbers (reward_points 10, reward_point_price 1: ten points buy one unit):
 *   checkout_points 100, checkout_price 50; order_points 1, order_point_price 10.
 *   A holds 500 points, worth 50.00 against the 100.00 basket. B holds 0 and is not eligible.
 *
 * HOW THESE ARE DRIVEN, AND WHY NOT ALL EIGHT. **This container has outbound egress** and a lane has
 * already sent a fabricated credential to a live payment provider by driving a gateway route. Every
 * case here drives a return whose own method makes NO provider call -- measured per method, comments
 * stripped: `PaiementProPaymentController::getProductStatus` (its docblock says so in terms),
 * `CinetPayController::getProductStatus`, `EasebuzzController::getProductStatus` and the generic
 * `PaymentController::getProductStatus` with a `payment_type` that matches none of its four
 * provider-polling branches (`PhonePe`, `toyyibpay`, `Tap`, `benefit`). The remaining four are
 * covered structurally and by calling the guard directly, with the reason stated per handler in
 * {@see self::UNDRIVEN}.
 *
 * AND THE GUARD IS CALLED DIRECTLY AS WELL AS THROUGH HTTP, because a handler-level check behind an
 * `abort()`ing middleware is invisible to an HTTP test -- the route answers the same status whether
 * or not the handler checked anything.
 */
class RewardRedemptionGatewayReturnGateTest extends SecurityTestCase
{
    use EnablesWorkdoModules;
    use RefreshDatabase;
    use ScansPhpMethods;
    use StripsSourceComments;

    private const BASKET = 100.00;

    /**
     * The gateway returns this file drives through HTTP:
     * label => [route path, stored payment_type, SESSION KEY].
     *
     * Each one's own method makes no provider call. See the class docblock.
     *
     * THE SESSION KEY IS PART OF THE DATA AND IS NOT DECORATION. Easebuzz stores its checkout
     * state under `easebuzz_request_data`, not `request_data` -- `storedCheckoutState()` takes the
     * key as a third argument for exactly that one gateway -- and a case that seeds the wrong key
     * reaches `gatewayReturnRefusal()` and writes no order at all. Measured: with `request_data`
     * the easebuzz premise failed with `order: NONE WRITTEN` while the other three passed, which
     * is what a refusal and a pass look like when you assert on a status code instead.
     */
    public static function drivenReturns(): array
    {
        return [
            'paiementpro' => ['get-payment-paiementpro', 'Paiementpro', 'request_data'],
            'cinetpay' => ['get-payment-cinetPay', 'cinetpay', 'request_data'],
            'easebuzz' => ['get-payment-easebuzz', 'easebuzz', 'easebuzz_request_data'],
            'storefront-return (generic)' => ['get-payment-status', 'sofort', 'request_data'],
        ];
    }

    /** The returns that are NOT driven here, each with the measured reason. */
    private const UNDRIVEN = [
        'app/Http/Controllers/AuthorizeNetPaymnetController.php::getOrderPaymentStatus'
            => 'the Authorize.Net SDK setup throws into an empty catch and the next statement raises '
             . '"Undefined variable $requestNet", so this handler never reaches its order writer here '
             . '(GatewayReturnTrustBoundaryTest::reachableStockLoopRoutes records the same measurement)',
        'app/Http/Controllers/KhaltiPaymnetController.php::getOrderPaymentStatus'
            => 'its return calls Khalti::verifyPayment() before the writer; it also dispatches no '
             . 'AddRewardClubPoint at all, so nothing is ever debited on this rail (D4 leak)',
        'app/Http/Controllers/NMIPayController.php::getNMIProductStatus'
            => 'the card is charged by this controller itself, so a case that reached the writer would '
             . 'post card fields at a real provider',
        'app/Http/Controllers/PayUPaymentController.php::getProductStatus'
            => 'unrouted -- no route on the booted table resolves to it, and its $requests_data falls '
             . 'back to $request->all(), so the guard is inert there by construction',
    ];

    /**
     * Every gateway-return writer that reads the redemption flag, keyed by METHOD.
     *
     * A LINE KEY ROTS; A METHOD NAME DOES NOT. Enumerated by the safe-set census below rather than
     * copied from a list: the census reads every live `club_point_is_active` site in `app/` and
     * requires each one to be either a D6 stage-1 decision point, the first-party flag listener, or
     * a gateway return that withdraws the redemption.
     */
    private const RETURN_WRITERS = [
        'app/Http/Controllers/PaymentController.php' => 'getProductStatus',
        'app/Http/Controllers/AuthorizeNetPaymnetController.php' => 'getOrderPaymentStatus',
        'app/Http/Controllers/CinetPayController.php' => 'getProductStatus',
        'app/Http/Controllers/EasebuzzController.php' => 'getProductStatus',
        'app/Http/Controllers/KhaltiPaymnetController.php' => 'getOrderPaymentStatus',
        'app/Http/Controllers/NMIPayController.php' => 'getNMIProductStatus',
        'app/Http/Controllers/PaiementProPaymentController.php' => 'getProductStatus',
        'app/Http/Controllers/PayUPaymentController.php' => 'getProductStatus',
    ];

    /** Which declared return writer each HTTP-driven case actually exercises. */
    private const DRIVEN_SITES = [
        'app/Http/Controllers/PaiementProPaymentController.php::getProductStatus' => 'paiementpro',
        'app/Http/Controllers/CinetPayController.php::getProductStatus' => 'cinetpay',
        'app/Http/Controllers/EasebuzzController.php::getProductStatus' => 'easebuzz',
        'app/Http/Controllers/PaymentController.php::getProductStatus' => 'storefront-return (generic)',
    ];

    /** The sites that read the flag and are NOT gateway returns, with what each one is. */
    private const NON_RETURN_FLAG_SITES = [
        'app/Http/Controllers/PaymentController.php::getCartData' => 'D6 stage 1: the guest override',
        'app/Http/Controllers/PaymentController.php::processRewardPoints' => 'D6 stage 1: the quote decides',
        'app/Http/Controllers/PaymentController.php::prepareFinalRequestData' => 'D6 stage 1: the PartialPayments withdrawal',
        'app/Http/Controllers/PaymentController.php::whatsapp' => 'D6 stage 1: the relay order writer',
        'app/Services/PaymentService.php::getProductStatus' => 'the COD / bank writer, which consumes the quote\'s decision',
        'app/Listeners/NormaliseRewardRedemptionFlag.php::handle' => 'the first-party flag normaliser',
        'app/Listeners/RecordLoyaltyPointAttribution.php::handle' => 'records the claim; writes nothing to the balance',
        'app/Http/Controllers/Concerns/GuardsGatewayReturn.php::<file scope>'
            => 'the shared REDEMPTION_FLAG_KEY constant the returns\' withdrawal is written against',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    // =============================================================================================
    //  FIXTURE
    // =============================================================================================

    /** @return array{0: \App\Models\User, 1: \App\Models\Store} */
    private function tenant(array $rewardSettings = []): array
    {
        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'rwdret-' . $this->uniqueFixtureRef(), 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'shipping_method' => 'off', 'modules' => 'RewardClubPoint',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();
        Cache::forget('admin_details');

        $failed = $this->enableWorkdoModules(['RewardClubPoint']);
        $this->assertSame([], $failed, 'a RewardClubPoint migration threw, so the fixture is not the module it claims to be');

        $settings = array_merge([
            'stock_management' => 'on', 'out_of_stock_threshold' => '0', 'notification' => '[]',
            'club_point_enabled' => 'on',
            'order_point_price' => '10', 'order_points' => '1',
            'reward_points' => '10', 'reward_point_price' => '1',
            'checkout_points' => '100', 'checkout_price' => '50',
        ], $rewardSettings);

        foreach ($settings as $name => $value) {
            if ($value === null) {
                continue;
            }
            DB::table('settings')->insert(['name' => $name, 'value' => $value, 'created_by' => $merchant->id,
                'store_id' => $store->id, 'created_at' => now(), 'updated_at' => now()]);
        }
        (new \App\Models\Setting)->flushCache();

        DB::table('countries')->insertOrIgnore(['id' => 101, 'name' => 'S', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('states')->insertOrIgnore(['id' => 1, 'name' => 'D', 'country_id' => 101, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('cities')->insertOrIgnore(['id' => 1, 'name' => 'D', 'country_id' => 101, 'state_id' => 1, 'created_at' => now(), 'updated_at' => now()]);

        return [$merchant, $store];
    }

    private function shopper($store, float $points): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'A', 'last_name' => 'B', 'email' => 'rwdret-' . $this->uniqueFixtureRef() . '@e.test',
            'mobile' => '555' . random_int(100000, 999999), 'password' => bcrypt('x'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
            'total_club_point' => $points,
        ]);
    }

    private function basketFor($store, Customer $customer): void
    {
        $product = Product::forceCreate([
            'name' => 'p', 'slug' => 'p-' . $this->uniqueFixtureRef(), 'product_stock' => 50, 'track_stock' => 0,
            'variant_product' => 0, 'price' => self::BASKET, 'sale_price' => self::BASKET,
            'status' => 1, 'stock_status' => 'in_stock',
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);
        Cart::forceCreate(['customer_id' => $customer->id, 'product_id' => $product->id,
            'variant_id' => 0, 'qty' => 1, 'price' => self::BASKET, 'store_id' => $store->id]);
    }

    /** The checkout state the storefront stores at initiation, for the customer who initiated. */
    private function storedState($store, $customerId, ?string $flag, string $paymentType): array
    {
        $state = [
            'slug' => $store->slug, 'store_id' => $store->id, 'customer_id' => $customerId,
            'payment_type' => $paymentType, 'shipping_final_price' => 0, 'tax_price' => 0,
            'cartlist_final_price' => self::BASKET, 'coupon_info' => null,
            'billing_info' => [
                'firstname' => 'A', 'lastname' => 'B', 'email' => 'a@b.test',
                'billing_user_telephone' => '123', 'billing_address' => 'x',
                'billing_postecode' => '1', 'billing_country' => '101', 'billing_state' => '1',
                'billing_city' => '1', 'billing_company_name' => '', 'delivery_address' => 'x',
                'delivery_postcode' => '1', 'delivery_country' => '101', 'delivery_state' => '1',
                'delivery_city' => '1',
            ],
        ];

        if ($flag !== null) {
            $state['club_point_is_active'] = $flag;
        }

        return $state;
    }

    /**
     * A signed-in SHOPPER as production has one: the `customers` guard holds the customer and the
     * DEFAULT guard stays `web`, with nobody in it. `actingAs($c, 'customers')` also makes
     * `customers` the default guard, which hides every defect that reads `auth()->user()`.
     */
    private function asAShopper(Customer $customer): self
    {
        $this->actingAs($customer, 'customers');
        $this->app['auth']->shouldUse('web');

        return $this;
    }

    /**
     * Drive a real gateway return and hand back the order row that was written, if any.
     *
     * `$signedIn` is who holds the `customers` session at the RETURN; the stored state names who
     * initiated. They are the same on the control path and different on the defect path.
     */
    private function driveReturn($store, array $state, ?Customer $signedIn, string $path, string $sessionKey = 'request_data', array $post = []): ?object
    {
        $before = (int) DB::table('orders')->max('id');

        $driver = $signedIn === null ? $this : $this->asAShopper($signedIn);

        $driver->withSession([$sessionKey => $state])
            ->post('/' . $store->slug . '/' . $path, array_merge([
                'txnid' => 'rr-' . $this->uniqueFixtureRef(),
                'responsecode' => '0',
            ], $post));

        return DB::table('orders')->where('id', '>', $before)->orderBy('id')->first();
    }

    private function balanceOf(Customer $customer): float
    {
        return (float) DB::table('customers')->where('id', $customer->id)->value('total_club_point');
    }

    /** @return list<object> the vendored ledger rows for a customer, newest last */
    private function ledgerRowsOf(Customer $customer): array
    {
        return DB::table('reward_club_points')->where('customer_id', $customer->id)->orderBy('id')->get()->all();
    }

    /** Everything a reader needs to see what the run really did, printed into a failure message. */
    private function evidence(?object $order, Customer $a, Customer $b): string
    {
        return "\n  order: " . ($order === null ? 'NONE WRITTEN' : json_encode([
            'id' => $order->id, 'customer_id' => $order->customer_id, 'is_guest' => $order->is_guest,
            'final_price' => $order->final_price, 'product_price' => $order->product_price,
            'coupon_price' => $order->coupon_price, 'delivery_price' => $order->delivery_price,
            'tax_price' => $order->tax_price,
        ]))
        . "\n  A(" . $a->id . ') balance: ' . $this->balanceOf($a) . ' ledger: ' . json_encode($this->ledgerRowsOf($a))
        . "\n  B(" . $b->id . ') balance: ' . $this->balanceOf($b) . ' ledger: ' . json_encode($this->ledgerRowsOf($b));
    }

    // =============================================================================================
    //  PREMISES -- without these every refusal below could be green for the wrong reason
    // =============================================================================================

    #[DataProvider('drivenReturns')]
    public function test_premise_a_matching_customer_redeems_at_the_gateway_return(string $path, string $paymentType, string $sessionKey): void
    {
        [, $store] = $this->tenant();
        $a = $this->shopper($store, 500);
        $b = $this->shopper($store, 0);
        $this->basketFor($store, $a);

        $order = $this->driveReturn($store, $this->storedState($store, $a->id, 'on', $paymentType), $a, $path, $sessionKey);

        $this->assertNotNull($order, 'Premise: this fixture must reach the order writer.' . $this->evidence($order, $a, $b));
        $this->assertSame('50.00', number_format((float) $order->final_price, 2, '.', ''),
            'Premise: an eligible matching customer takes 50.00 off a 100.00 basket.' . $this->evidence($order, $a, $b));
        $this->assertSame((string) $a->id, (string) $order->customer_id,
            'Premise: the order is written for A.' . $this->evidence($order, $a, $b));
        $this->assertNotSame(500.0, $this->balanceOf($a),
            'Premise: the vendored listener REPLACED A\'s balance, i.e. the redemption branch ran.' . $this->evidence($order, $a, $b));
        $this->assertCount(1, $this->ledgerRowsOf($a),
            'Premise: the vendored ledger row was written for A.' . $this->evidence($order, $a, $b));
    }

    #[DataProvider('drivenReturns')]
    public function test_premise_a_return_with_no_stored_flag_takes_no_discount(string $path, string $paymentType, string $sessionKey): void
    {
        [, $store] = $this->tenant();
        $a = $this->shopper($store, 500);
        $b = $this->shopper($store, 0);
        $this->basketFor($store, $a);

        $order = $this->driveReturn($store, $this->storedState($store, $a->id, null, $paymentType), $a, $path, $sessionKey);

        $this->assertNotNull($order, $this->evidence($order, $a, $b));
        $this->assertSame('100.00', number_format((float) $order->final_price, 2, '.', ''),
            'Premise: with no flag the basket is charged in full.' . $this->evidence($order, $a, $b));
    }

    // =============================================================================================
    //  THE DEFECT
    // =============================================================================================

    /**
     * A, who is eligible, initiates; B completes the return. A's balance must not price B's order.
     *
     */
    #[DataProvider('drivenReturns')]
    public function test_a_shopper_who_returns_as_someone_else_cannot_redeem_the_stored_customers_balance(string $path, string $paymentType, string $sessionKey): void
    {
        [, $store] = $this->tenant();
        $a = $this->shopper($store, 500);
        $b = $this->shopper($store, 0);
        $this->basketFor($store, $b);           // the return reads the SIGNED-IN customer's basket

        $this->assertSame(500.0, $this->balanceOf($a), 'Premise: A starts with an eligible balance');
        $this->assertSame(0.0, $this->balanceOf($b), 'Premise: B starts with nothing to redeem');

        $order = $this->driveReturn($store, $this->storedState($store, $a->id, 'on', $paymentType), $b, $path, $sessionKey);

        $this->assertNotNull($order, $this->evidence($order, $a, $b));
        $this->assertSame((string) $b->id, (string) $order->customer_id,
            'Premise: the order is written for B, which is who the vendored listener debits.' . $this->evidence($order, $a, $b));

        $this->assertSame('100.00', number_format((float) $order->final_price, 2, '.', ''),
            'B must be charged the full basket: a discount priced from A\'s balance and debited from B is '
            . 'exactly GAP-214.' . $this->evidence($order, $a, $b));

        $this->assertSame(500.0, $this->balanceOf($a),
            'A\'s balance must be untouched -- and it was never spent in the first place, which is why the '
            . 'discount could be taken again.' . $this->evidence($order, $a, $b));
        $this->assertSame([], $this->ledgerRowsOf($a),
            'No ledger row may be written against A for an order that is not A\'s.' . $this->evidence($order, $a, $b));
    }

    /**
     * The refusal must reach the EVENT, not only the total: B must earn its accrual rather than
     * have a balance replaced for nothing.
     *
     */
    #[DataProvider('drivenReturns')]
    public function test_a_refused_redemption_leaves_the_order_customer_on_the_accrual_branch(string $path, string $paymentType, string $sessionKey): void
    {
        [, $store] = $this->tenant();
        $a = $this->shopper($store, 500);
        $b = $this->shopper($store, 40);        // B has points, but not enough to redeem
        $this->basketFor($store, $b);

        $order = $this->driveReturn($store, $this->storedState($store, $a->id, 'on', $paymentType), $b, $path, $sessionKey);

        $this->assertNotNull($order, $this->evidence($order, $a, $b));

        $accrual = (float) $order->product_price / 10.0;      // order_points 1 / order_point_price 10

        $this->assertSame(40.0 + $accrual, $this->balanceOf($b),
            'B must be on the ACCRUAL branch: its prior balance plus this order\'s accrual. A replaced balance '
            . 'means the flag still reached the vendored listener.' . $this->evidence($order, $a, $b));

        $rows = $this->ledgerRowsOf($b);
        $this->assertCount(1, $rows, $this->evidence($order, $a, $b));
        $this->assertSame(0.0, (float) $rows[0]->used_points,
            'an accrual row records no spent points' . $this->evidence($order, $a, $b));
        $this->assertSame(0.0, (float) $rows[0]->reward_price,
            'an accrual row records no reward price' . $this->evidence($order, $a, $b));
    }

    // =============================================================================================
    //  THE AMOUNTS ON THE PATH THAT WORKS DO NOT MOVE
    // =============================================================================================

    /**
     * EVERY MONEY FIGURE OF A MATCHING-CUSTOMER REDEMPTION, PINNED.
     *
     * Option (a) was chosen over (b) *because it changes no amount*, and that promise is only worth
     * something if something measures it. These literals were MEASURED on the parent commit
     * `4ac151b9b`, before the guard existed, and they must read the same after it. A test that only
     * says "the discount still applied" would pass with the figures moved by a cent.
     */
    #[DataProvider('drivenReturns')]
    public function test_a_matching_customers_amounts_are_byte_for_byte_what_they_were(string $path, string $paymentType, string $sessionKey): void
    {
        [, $store] = $this->tenant();
        $a = $this->shopper($store, 500);
        $b = $this->shopper($store, 0);
        $this->basketFor($store, $a);

        $order = $this->driveReturn($store, $this->storedState($store, $a->id, 'on', $paymentType), $a, $path, $sessionKey);

        $this->assertNotNull($order, $this->evidence($order, $a, $b));

        $this->assertSame([
            'customer_id' => (string) $a->id,
            'is_guest' => '0',
            'final_price' => '50.00',
            'product_price' => '100.00',
            'coupon_price' => '0.00',
            'delivery_price' => '0.00',
            'tax_price' => '0.00',
        ], [
            'customer_id' => (string) $order->customer_id,
            'is_guest' => (string) $order->is_guest,
            'final_price' => number_format((float) $order->final_price, 2, '.', ''),
            'product_price' => number_format((float) $order->product_price, 2, '.', ''),
            'coupon_price' => number_format((float) $order->coupon_price, 2, '.', ''),
            'delivery_price' => number_format((float) $order->delivery_price, 2, '.', ''),
            'tax_price' => number_format((float) $order->tax_price, 2, '.', ''),
        ], 'a matching-customer redemption moved an amount' . $this->evidence($order, $a, $b));

        $rows = $this->ledgerRowsOf($a);
        $this->assertCount(1, $rows, $this->evidence($order, $a, $b));
        $this->assertSame(['points' => '10.00', 'used_points' => '500.00', 'reward_price' => '50.00'], [
            'points' => number_format((float) $rows[0]->points, 2, '.', ''),
            'used_points' => number_format((float) $rows[0]->used_points, 2, '.', ''),
            'reward_price' => number_format((float) $rows[0]->reward_price, 2, '.', ''),
        ], 'the vendored ledger row moved' . $this->evidence($order, $a, $b));

        $this->assertSame(10.0, $this->balanceOf($a),
            'A\'s balance is still REPLACED by this order\'s accrual, exactly as the vendored listener always did'
            . $this->evidence($order, $a, $b));
        $this->assertSame(0.0, $this->balanceOf($b), $this->evidence($order, $a, $b));
    }

    // =============================================================================================
    //  THE MULTIPART FILE PART -- the guard must judge the expression the WRITE reads
    // =============================================================================================

    /**
     * `Request::all()` is `input()` merged with `allFiles()`, so a multipart FILE part can stand in
     * for a field the intake merged. On Laravel 12 `mergeFilesWithInput()` only lets a file win when
     * the input value is BLANK, so a pinned non-empty `customer_id` hides it from `all()` -- and the
     * file bag still holds it. The guard therefore reads the FILE BAG, which `Request::merge()` never
     * touches, exactly as `PaymentController::customerIdTheIntakeCannotTrust()` does: a legitimate
     * gateway return has no reason to upload a part called `customer_id`, and a request that does
     * cannot be shown to name the customer it will be written for.
     */
    #[DataProvider('drivenReturns')]
    public function test_a_file_part_named_customer_id_cannot_carry_a_redemption_through_a_return(string $path, string $paymentType, string $sessionKey): void
    {
        [, $store] = $this->tenant();
        $a = $this->shopper($store, 500);
        $b = $this->shopper($store, 0);
        $this->basketFor($store, $a);

        $order = $this->driveReturn($store, $this->storedState($store, $a->id, 'on', $paymentType), $a, $path, $sessionKey, [
            'customer_id' => UploadedFile::fake()->create('c.txt', 1),
        ]);

        $this->assertNotNull($order, 'the return still writes its order -- this refuses the DISCOUNT, not the ORDER'
            . $this->evidence($order, $a, $b));
        $this->assertSame('100.00', number_format((float) $order->final_price, 2, '.', ''),
            'a request carrying a file part named customer_id was still given a reward discount' . $this->evidence($order, $a, $b));
        $this->assertSame(500.0 + ((float) $order->product_price / 10.0), $this->balanceOf($a),
            'A must be on the accrual branch, not have had its balance replaced' . $this->evidence($order, $a, $b));
    }

    /**
     * `customer_id[]` makes the bag value an ARRAY, and `(string) []` is an "Array to string
     * conversion" that this application's error handler THROWS. The first version of stage 1's
     * intake guard cast, and answered HTTP 500 from the guard itself.
     */
    #[DataProvider('drivenReturns')]
    public function test_a_file_array_named_customer_id_does_not_make_the_guard_itself_throw(string $path, string $paymentType, string $sessionKey): void
    {
        [, $store] = $this->tenant();
        $a = $this->shopper($store, 500);
        $b = $this->shopper($store, 0);
        $this->basketFor($store, $a);

        $order = $this->driveReturn($store, $this->storedState($store, $a->id, 'on', $paymentType), $a, $path, $sessionKey, [
            'customer_id' => [UploadedFile::fake()->create('c.txt', 1)],
        ]);

        $this->assertNotNull($order, $this->evidence($order, $a, $b));
        $this->assertSame('100.00', number_format((float) $order->final_price, 2, '.', ''),
            $this->evidence($order, $a, $b));
    }

    // =============================================================================================
    //  THE GUARD CALLED DIRECTLY -- a handler check behind an abort()ing middleware is invisible
    // =============================================================================================

    /** A bare consumer of the trait, so the decision can be asked without a route or a middleware stack. */
    private function guardHarness(): object
    {
        return new class
        {
            use \App\Http\Controllers\Concerns\GuardsGatewayReturn;

            /** Adopt the stored state exactly as a return does, then ask the question. */
            public function decide(\Illuminate\Http\Request $request, string $gateway, array $state): array
            {
                $this->adoptStoredCheckoutState($request, $state);

                return $this->withdrawRedemptionFromASwitchedPrincipal($request, $gateway, $state);
            }
        };
    }

    /** A request shaped like a gateway return, with an optional file bag. */
    private function returnRequest(array $post = [], array $files = []): \Illuminate\Http\Request
    {
        return \Illuminate\Http\Request::create('/s/get-payment-status', 'POST', $post, [], $files);
    }

    public function test_directly_the_signed_in_customer_being_the_stored_one_withdraws_nothing(): void
    {
        [, $store] = $this->tenant();
        $a = $this->shopper($store, 500);

        $this->asAShopper($a);

        $state = $this->storedState($store, $a->id, 'on', 'sofort');
        $decided = $this->guardHarness()->decide($this->returnRequest(), 'storefront-return', $state);

        $this->assertSame($state, $decided, 'the state of a matching return must come back untouched');
    }

    public function test_directly_a_different_signed_in_customer_has_the_redemption_withdrawn(): void
    {
        [, $store] = $this->tenant();
        $a = $this->shopper($store, 500);
        $b = $this->shopper($store, 0);

        $this->asAShopper($b);

        $state = $this->storedState($store, $a->id, 'on', 'sofort');
        $decided = $this->guardHarness()->decide($this->returnRequest(), 'storefront-return', $state);

        $this->assertArrayNotHasKey('club_point_is_active', $decided,
            'the flag must be GONE from the array the vendored listener is built from, not merely set to off: '
            . 'AddRewardClubPointLis:38 reads `$flag ?? false`, so `off` is truthy there');
    }

    /**
     * NOBODY SIGNED IN, AND THE STORED CUSTOMER IS WHO THE ORDER IS WRITTEN FOR.
     *
     * This is the case the decision's two sentences pull apart, and it is resolved in favour of the
     * second: *"it must not change any amount for a checkout whose return customer matches the
     * stored one."* These writers take `! empty($request->customer_id) ? $request->customer_id : 0`
     * when nobody holds a `customers` session, and `adoptStoredCheckoutState()` has pinned that to
     * the stored id -- so the order, the pricing and the vendored debit are all the SAME customer
     * and the redemption is consistent. Refusing here would move an amount on a path that is not
     * the defect.
     */
    public function test_directly_a_return_with_nobody_signed_in_still_prices_the_stored_customer(): void
    {
        [, $store] = $this->tenant();
        $a = $this->shopper($store, 500);

        $state = $this->storedState($store, $a->id, 'on', 'sofort');
        $decided = $this->guardHarness()->decide($this->returnRequest(), 'storefront-return', $state);

        $this->assertSame($state, $decided);
    }

    public function test_directly_a_guest_state_with_no_customer_cannot_redeem(): void
    {
        [, $store] = $this->tenant();

        $state = $this->storedState($store, '', 'on', 'sofort');
        $decided = $this->guardHarness()->decide($this->returnRequest(), 'storefront-return', $state);

        // GREEN FOR TWO REASONS AND THIS SAYS SO: the positive-id test refuses `''`, and so does the
        // identity comparison, because `$writes` falls back to the literal `0`. Mutation measured
        // exactly that (the empty half of the old `'' || '0'` test was removable invisibly), so this
        // case is a behavioural PIN and the zero case below is what pins the positive-id test itself.
        $this->assertArrayNotHasKey('club_point_is_active', $decided,
            'there is no customer to debit, so there is nobody to price a redemption from');
    }

    public function test_directly_a_stored_customer_of_zero_cannot_redeem(): void
    {
        [, $store] = $this->tenant();

        // `Customer::find(0)` is null and the vendored listener dereferences it, so "0 equals 0" is
        // not an agreement about a customer -- it is two ways of saying "a guest".
        $state = $this->storedState($store, 0, 'on', 'sofort');
        $decided = $this->guardHarness()->decide($this->returnRequest(), 'storefront-return', $state);

        $this->assertArrayNotHasKey('club_point_is_active', $decided);
    }

    public function test_directly_a_state_whose_customer_id_is_an_array_is_refused_and_does_not_throw(): void
    {
        [, $store] = $this->tenant();

        $state = $this->storedState($store, ['1'], 'on', 'sofort');
        $decided = $this->guardHarness()->decide($this->returnRequest(), 'storefront-return', $state);

        $this->assertArrayNotHasKey('club_point_is_active', $decided);
    }

    public function test_directly_a_state_that_claims_no_redemption_is_never_touched(): void
    {
        [, $store] = $this->tenant();
        $a = $this->shopper($store, 500);
        $b = $this->shopper($store, 0);

        $this->asAShopper($b);

        // A principal switch with no redemption claimed is not this guard's business: nothing may be
        // withdrawn and nothing may be logged, or every ordinary return writes a warning.
        \Illuminate\Support\Facades\Log::spy();

        $state = $this->storedState($store, $a->id, null, 'sofort');
        $decided = $this->guardHarness()->decide($this->returnRequest(), 'storefront-return', $state);

        $this->assertSame($state, $decided);
        \Illuminate\Support\Facades\Log::shouldNotHaveReceived('warning');
    }

    /**
     * A MERCHANT'S OR A DRIVER'S SESSION IS NOT A SHOPPER'S, and `auth('customers')` is not the
     * default guard. `getCurrentStore()` and `auth()->user()` read `web`, so a visitor who also holds
     * a panel login answers for THAT MERCHANT; the decision must be taken from `auth('customers')`
     * alone. With a merchant in `web` and nobody in `customers`, this is the nobody-signed-in case.
     */
    public function test_directly_a_merchant_session_is_not_a_shopper_and_decides_nothing(): void
    {
        [$merchant, $store] = $this->tenant();

        /*
         * THE FILLERS ARE THE WHOLE CASE AND THE FIRST VERSION DID NOT HAVE THEM. `users` and
         * `customers` are separate tables with their own sequences, so the fixture's first shopper
         * and its merchant BOTH had id 1 -- and the mutation that makes this guard read the DEFAULT
         * guard then SURVIVED, because the merchant's id and the stored customer's id agreed by
         * accident and nothing was withdrawn. This is `GAP-335`'s own lesson ("the case posted ids
         * that coerce to 1, the platform operator") arriving on a different table pair. The premise
         * below is asserted rather than assumed.
         */
        $this->shopper($store, 0);
        $this->shopper($store, 0);
        $a = $this->shopper($store, 500);

        $this->assertNotSame((string) $merchant->id, (string) $a->id,
            'Premise: the merchant and the stored customer must have DIFFERENT ids, or a guard that reads the '
            . 'wrong guard agrees by accident');

        $this->actingAs($merchant, 'web');

        $state = $this->storedState($store, $a->id, 'on', 'sofort');
        $decided = $this->guardHarness()->decide($this->returnRequest(), 'storefront-return', $state);

        $this->assertSame($state, $decided,
            'a merchant signed into the panel must not turn a legitimate stored redemption into a refusal');
    }

    /**
     * AND THE DRIVER HALF OF THAT CLAIM, WHICH THE CASE ABOVE MADE IN ITS DOCBLOCK AND NOT IN CODE.
     *
     * `deliveryboy` is the third session guard, and a driver holding one is no more a shopper than a
     * merchant is: the written principal must come from `auth('customers')` and from nothing else.
     * With a driver signed in and the stored customer already adopted onto the request, this is the
     * nobody-signed-in case and a legitimate redemption stands.
     *
     * IT IS THE BOUND ON A MUTATION NO OTHER CASE CAN SEE: reading the DRIVER guard here makes
     * `auth('customers')->id()` the written principal while a driver is signed in, which is `null`,
     * and a matching return is then refused for a shopper who did nothing wrong. The merchant case
     * cannot catch that one -- a merchant does not satisfy `auth('deliveryboy')->check()`.
     */
    public function test_directly_a_driver_session_is_not_a_shopper_and_decides_nothing(): void
    {
        [$merchant, $store] = $this->tenant();

        $this->shopper($store, 0);
        $this->shopper($store, 0);
        $a = $this->shopper($store, 500);

        $driver = \App\Models\DeliveryBoy::create([
            'name' => 'Driver ' . uniqid(),
            'email' => 'driver-' . uniqid() . '@example.test',
            'contact' => '0100000000',
            'password' => bcrypt('secret'),
            'created_by' => $merchant->id,
            'store_id' => $store->id,
        ]);

        // `delivery_boys` and `customers` are separate tables with their own sequences, which is how
        // the merchant case's first version agreed by accident. Asserted, not assumed.
        $this->assertNotSame((string) $driver->id, (string) $a->id,
            'Premise: the driver and the stored customer must have DIFFERENT ids, or a guard that reads the '
            . 'wrong guard agrees by accident');

        $this->actingAs($driver, 'deliveryboy');

        $state = $this->storedState($store, $a->id, 'on', 'sofort');
        $decided = $this->guardHarness()->decide($this->returnRequest(), 'storefront-return', $state);

        $this->assertSame($state, $decided,
            'a driver signed into the courier app must not turn a legitimate stored redemption into a refusal');
    }

    /**
     * A STORED ID THAT MERELY LEADS WITH A REAL ONE IS NOT THAT CUSTOMER.
     *
     * `(int) '5abc'` is 5, so a cast-based guard would read `'5abc'` as customer 5 and let the
     * redemption stand while `Customer::find('5abc')` resolves 5 too -- the same measurement
     * `GAP-335` took on `testimonials.user_id`, and the reason both sides go through
     * `filter_var(..., FILTER_VALIDATE_INT)` here.
     */
    public function test_directly_a_stored_id_that_only_coerces_to_a_customer_cannot_redeem(): void
    {
        [, $store] = $this->tenant();
        $a = $this->shopper($store, 500);

        $this->asAShopper($a);

        $state = $this->storedState($store, (string) $a->id . 'abc', 'on', 'sofort');
        $decided = $this->guardHarness()->decide($this->returnRequest(), 'storefront-return', $state);

        $this->assertArrayNotHasKey('club_point_is_active', $decided);
    }

    public function test_directly_a_file_part_named_customer_id_is_refused_even_when_the_ids_agree(): void
    {
        [, $store] = $this->tenant();
        $a = $this->shopper($store, 500);

        $this->asAShopper($a);

        $state = $this->storedState($store, $a->id, 'on', 'sofort');
        $decided = $this->guardHarness()->decide(
            $this->returnRequest([], ['customer_id' => UploadedFile::fake()->create('c.txt', 1)]),
            'storefront-return',
            $state
        );

        $this->assertArrayNotHasKey('club_point_is_active', $decided);
    }

    /**
     * THE REFUSAL HAS TO REACH THE REQUEST BAG TOO, AND A REMOVAL IS NOT ENOUGH THERE.
     *
     * `Request::input()` is body + query, so a `?club_point_is_active=on` copy survives a removal
     * from the body -- which is the measured reason D6 stage 1's quote MERGES `'off'` rather than
     * unsetting. The state array has no such second copy, so it is removed outright; the bag is
     * merged, for anything downstream that reads it (`event(new AddAdditionalFields($order,
     * $request->all(), $store))` does).
     */
    public function test_directly_the_withdrawal_overrides_a_query_string_copy_of_the_flag(): void
    {
        [, $store] = $this->tenant();
        $a = $this->shopper($store, 500);
        $b = $this->shopper($store, 0);

        $this->asAShopper($b);

        $request = \Illuminate\Http\Request::create('/s/get-payment-status?club_point_is_active=on', 'POST');
        $state = $this->storedState($store, $a->id, 'on', 'sofort');

        $decided = $this->guardHarness()->decide($request, 'storefront-return', $state);

        $this->assertArrayNotHasKey('club_point_is_active', $decided);
        $this->assertSame('off', $request->input('club_point_is_active'),
            'a query-string copy of the flag survived the withdrawal');
    }

    /**
     * `final_amount_point` GOES WITH THE FLAG, for the same reason `NormaliseRewardRedemptionFlag`
     * takes it: the vendored listener's `$requests_data['final_amount_point'] == $order['final_price']`
     * comparison is dead only because of `??`'s precedence, and a future upstream fix must not find a
     * stale posted total sitting beside a withdrawn redemption.
     */
    public function test_directly_the_posted_redemption_total_is_withdrawn_with_the_flag(): void
    {
        [, $store] = $this->tenant();
        $a = $this->shopper($store, 500);
        $b = $this->shopper($store, 0);

        $this->asAShopper($b);

        $state = $this->storedState($store, $a->id, 'on', 'sofort');
        $state['final_amount_point'] = '50.00';

        $decided = $this->guardHarness()->decide($this->returnRequest(), 'storefront-return', $state);

        $this->assertArrayNotHasKey('club_point_is_active', $decided);
        $this->assertArrayNotHasKey('final_amount_point', $decided);
    }

    /**
     * A WITHDRAWAL IS LOGGED, because a real shopper can reach it by signing into a second account
     * mid-checkout and the merchant then has an order that under-collects by the discount. The log
     * is the reconciliation trail; the flag's own value is never logged, and the two customer ids
     * are, because they are what a human needs.
     */
    public function test_directly_a_withdrawal_is_logged_with_both_customers(): void
    {
        [, $store] = $this->tenant();
        $a = $this->shopper($store, 500);
        $b = $this->shopper($store, 0);

        $this->asAShopper($b);

        \Illuminate\Support\Facades\Log::spy();

        $this->guardHarness()->decide($this->returnRequest(), 'storefront-return',
            $this->storedState($store, $a->id, 'on', 'sofort'));

        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->withArgs(
            fn ($message, $context = []) => is_string($message)
                && str_contains($message, 'Gateway return: the reward redemption was withdrawn')
                && ($context['stored_customer'] ?? null) === (string) $a->id
                && ($context['authenticated_customer'] ?? null) === $b->id
        )->once();
    }

    // =============================================================================================
    //  THE CENSUS -- a safe set, so a spelling nobody thought of is caught by default
    // =============================================================================================

    /** Every `.php` under `app/`, with comments stripped, keyed by relative path. */
    private function applicationCode(): array
    {
        $code = [];

        foreach ($this->applicationFiles() as $relative) {
            $code[$relative] = $this->sourceWithoutComments($relative);
        }

        return $code;
    }

    /**
     * EVERY LIVE SITE THAT READS THE REDEMPTION FLAG IS ACCOUNTED FOR.
     *
     * A census that hunts for something dangerous is always short by the spelling nobody thought of,
     * so this enumerates the SAFE set instead: a site is safe only if its enclosing method is a
     * declared D6 stage-1 decision point, the first-party flag listener, or a gateway-return writer
     * named in {@see self::RETURN_WRITERS}. Anything else -- a ninth return, a new module arm, a
     * helper that reads the flag -- is dangerous BY DEFAULT and fails here.
     */
    public function test_every_live_redemption_flag_site_in_the_application_is_accounted_for(): void
    {
        $unaccounted = [];
        $seenReturnWriters = [];
        $seenNonReturnSites = [];

        foreach ($this->applicationCode() as $relative => $code) {
            foreach (explode("\n", $code) as $index => $line) {
                if (! str_contains($line, 'club_point_is_active')) {
                    continue;
                }

                $method = $this->enclosingMethodAt($relative, $index + 1);
                $site = $relative . '::' . ($method ?? '<file scope>');

                if (array_key_exists($site, self::NON_RETURN_FLAG_SITES)) {
                    $seenNonReturnSites[$site] = true;

                    continue;
                }

                /*
                 * `$method !== null` IS LOAD-BEARING AND WAS MISSING. `(self::RETURN_WRITERS[$file]
                 * ?? null) === $method` is `null === null` for a site at FILE SCOPE in a file this
                 * census does not track -- so the trait's own constant was credited as a return
                 * writer and the declared set still "matched" with nine entries. A safe-set census
                 * whose membership test can be satisfied by two absences is not a safe set.
                 */
                if ($method !== null && (self::RETURN_WRITERS[$relative] ?? null) === $method) {
                    $seenReturnWriters[$site] = true;

                    continue;
                }

                $unaccounted[$site] = trim($line);
            }
        }

        $this->assertSame([], $unaccounted,
            "A site reads the reward-redemption flag and is in neither declared set. If it is a new gateway "
            . "return, add it to RETURN_WRITERS and give it the withdrawal; if it decides a redemption some "
            . "other way, say which in NON_RETURN_FLAG_SITES:\n" . json_encode($unaccounted, JSON_PRETTY_PRINT));

        $declared = [];

        foreach (self::RETURN_WRITERS as $relative => $method) {
            $declared[] = $relative . '::' . $method;
        }

        sort($declared);
        $seen = array_keys($seenReturnWriters);
        sort($seen);

        $this->assertSame($declared, $seen,
            'a declared gateway-return writer no longer reads the flag at all, so this census is measuring less than it says');

        /*
         * BOTH DIRECTIONS. A safe-set census that only reports UNACCOUNTED sites passes when a
         * declared exemption stops existing -- measured here, by reverting this slice: the trait's
         * own REDEMPTION_FLAG_KEY entry went away and the census still read green, so an exemption
         * could be left behind for a site nobody can find. A declared exemption is a claim about
         * the code and has to be checkable in the direction that says it is stale.
         */
        $declaredExemptions = array_keys(self::NON_RETURN_FLAG_SITES);
        sort($declaredExemptions);
        $seenExemptions = array_keys($seenNonReturnSites);
        sort($seenExemptions);

        $this->assertSame($declaredExemptions, $seenExemptions,
            'a site declared in NON_RETURN_FLAG_SITES no longer reads the flag; delete the entry rather than keeping it');
    }

    /**
     * AND EVERY ONE OF THEM WITHDRAWS THE REDEMPTION WHEN THE PRINCIPAL HAS CHANGED.
     *
     * Keyed by METHOD. Four of the eight cannot be driven through HTTP here and the reason for each
     * is recorded in {@see self::UNDRIVEN}; this is what covers those four.
     */
    public function test_every_gateway_return_writer_withdraws_a_switched_principals_redemption(): void
    {
        foreach (self::RETURN_WRITERS as $relative => $method) {
            $bodies = [];

            foreach ($this->methodsIn($relative) as $found) {
                $bodies[$found['name']] = $found['body'];
            }

            $this->assertArrayHasKey($method, $bodies,
                $relative . " no longer declares {$method}(), so this ratchet is measuring nothing");

            $code = '';

            foreach (token_get_all('<?php ' . $bodies[$method]) as $token) {
                if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }

                $code .= is_array($token) ? $token[1] : $token;
            }

            $this->assertStringContainsString('withdrawRedemptionFromASwitchedPrincipal', $code,
                $relative . '::' . $method . '() prices a reward discount from the stored customer and does not '
                . 'withdraw it when the order will be written for somebody else (GAP-214)');
        }
    }

    /** The reasons the four undriven handlers are undriven are stated, not implied. */
    public function test_the_handlers_that_cannot_be_driven_here_say_why(): void
    {
        foreach (self::UNDRIVEN as $site => $reason) {
            [$relative, $method] = explode('::', $site);

            $this->assertArrayHasKey($relative, self::RETURN_WRITERS, $site . ' is not a declared return writer');
            $this->assertSame(self::RETURN_WRITERS[$relative], $method, $site . ' names a method this file does not track');
            $this->assertNotSame('', trim($reason));
        }

        // The two sets PARTITION the eight writers: no writer is both driven and excused, and none
        // is neither. A count alone would pass for four driven sites that are all the same handler.
        $declared = [];

        foreach (self::RETURN_WRITERS as $relative => $method) {
            $declared[] = $relative . '::' . $method;
        }

        sort($declared);
        $covered = array_merge(array_keys(self::DRIVEN_SITES), array_keys(self::UNDRIVEN));
        sort($covered);

        $this->assertSame($declared, $covered,
            'every declared return writer is either driven through HTTP here or carries a reason for not being');

        $this->assertSame(
            array_values(self::DRIVEN_SITES),
            array_keys(self::drivenReturns()),
            'DRIVEN_SITES and the data provider have drifted apart');
    }
}
