<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\PaymentController;
use App\Models\Customer;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Security\SecurityTestCase;

/**
 * THE FOURTH TAP-BACKED RAIL — `GAP-1182`, `J4`.
 * =================================================================================================
 *
 * **`TapChargeCapture` CALLS ITSELF *"THE ONE CAPTURE PREDICATE FOR EVERY TAP-BACKED RAIL"* AND ITS
 * DOCBLOCK SAID *"Three rails in this application ask Tap whether a charge settled"*. THERE ARE
 * FOUR.** The storefront **Tap** arm of `PaymentController::getProductStatus()` reads the same
 * `GET api.tap.company/v2/charges/{id}` endpoint as the three in that table and was not in it —
 * a completeness claim short by one, in a repository whose own instructions record that failure
 * mode eight times over. Found by independent review, not by any census: every instrument looking
 * at this file was looking at the `benefit` arm beside it.
 *
 * **AND THE MISSED ARM CARRIED THE `GAP-440` SHAPE, which is why it is converted rather than
 * excluded.** What stood there:
 *
 *     if ($requests_data['payment_type'] == 'Tap') {
 *         try {
 *             if (isset($request->tap_id)) {                     // absent id = no verification
 *                 …
 *                 if ($tapPayStatus->status != "CAPTURED") {      // loose !=, property on a possible false
 *
 * `'Tap'` is in `getValidPaymentTypes()` and `PaymentService::processTap()` routes its redirect to
 * `route('store.payment.status', $slug)`, so this is live code on a URL the shopper holds. The
 * `benefit` arm's own docblock — written beside this one — already said of it: *"`Tap`'s reads
 * `if (isset($request->tap_id))`: no id, no lookup, order written. Copying that would leave a
 * verification any shopper defeats by deleting one query parameter from their own return URL —
 * which is not a weaker control, it is none."* It then recorded that Tap's arm was *"deliberately
 * NOT changed here"* because that task was a storefront one. **Nobody applied it.**
 *
 * **WHAT THE CHANGE DOES TO AN ABSENT `tap_id`, stated plainly because it is a behaviour change on
 * a money path.** Before: no lookup, and execution fell through to `claimGatewayReturn()` and the
 * order write — an unverified `orders` row, the single-use checkout claim consumed and stock
 * decremented, with the payment left `Pending` only because nothing in `app/` calls
 * `recordVerification('Tap', …)`. After: a 302 back to checkout with the same already-translated
 * sentence the arm has always used on a refusal, **the stored checkout state left intact** (the
 * refusal runs above the claim, which is where the `benefit` arm sits for the same reason) and a
 * sanitized operator log line. **Nothing legitimate is refused:** the return URL is built by
 * `processTap()` and carries no `tap_id` of its own, so Tap is the only thing that can add one and
 * a return without one did not come from Tap. The arm could only ever refuse before and can only
 * ever refuse now; it enables no payment method, writes no amount and touches no total.
 *
 * **THE SEAM IS WHY ANY OF THIS IS DRIVABLE.** The lookup was `new \App\Package\Payment(...)` built
 * inside the handler around a raw `curl_init()`, which `Http::fake()` cannot see — so every status
 * case would have measured the network failure instead of the predicate (`GAP-138` added
 * `benefitChargeStatus()` for exactly this reason and `PlanActivationReplayGuardTest` records
 * twelve of its own cases once passing that way). `tapChargeStatus()` is the same seam, with the
 * same rule: **no property, no setter and no production container binding**, so the only way to
 * replace it is to subclass, which is what a test double does and what nothing in production does.
 *
 * **EVERY STATUS CASE ASSERTS THE SEAM'S CALL LIST, not only the refusal.** A refusal on its own is
 * also what an unreachable network, a missing fixture or a 500 produces — and before the seam
 * existed, each of these cases passed by throwing. The call list is the one assertion that cannot
 * be satisfied that way, and it is what failed first.
 */
final class TapStorefrontCaptureVerificationTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const SERVER_TOTAL = 100.00;

    /** @var array<string, mixed> */
    private array $state = [];

    private ?object $recorder = null;

    /** @var list<string> every `reason` the Tap arm recorded during this test. */
    private array $refusalReasons = [];

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        /*
         * THE ARM'S OWN REASONS ARE COLLECTED FOR EVERY CASE, because a 302 with no order is what
         * four different rules in this handler produce and only the reason says which. A mutation
         * that deletes the charge claim is invisible to an order count; it is not invisible to this.
         */
        \Illuminate\Support\Facades\Log::listen(function ($message) {
            if (str_contains((string) $message->message, 'Tap storefront return refused')) {
                $this->refusalReasons[] = (string) ($message->context['reason'] ?? '');
            }
        });
    }

    /**
     * Bind a `PaymentController` whose Tap charge lookup is answered from memory.
     *
     * THE ANSWER IS MUTATED, NOT REBOUND. `Illuminate\Routing\Route::getController()` memoises its
     * controller instance on the Route object and the Router survives from one request to the next
     * inside a test, so a second `bind()` is ignored and the second request keeps the first
     * request's double. `BenefitCaptureVerificationTest` records two false readings from exactly
     * that, and this helper is the same shape for the same reason.
     *
     * @param  mixed  $answer  an object to hand back, `false` (what `getCharge()` answers for a
     *                         null id), or a `\Throwable` to raise (a curl error, or a 200 carrying
     *                         an `errors[]` body — both raise from `App\Package\Payment::getCharge()`)
     * @return object the recorder, whose `->calls` is a list of [chargeId, storeId]
     */
    private function bindRecordingController($answer): object
    {
        if ($this->recorder !== null) {
            $this->recorder->answer = $answer;

            return $this->recorder;
        }

        $this->recorder = new class {
            /** @var list<array{0: mixed, 1: mixed}> */
            public array $calls = [];

            /**
             * THE OTHER ARM'S LOOKUP, RECORDED RATHER THAN LEFT TO THE NETWORK.
             *
             * `PaymentController` owns TWO charge-lookup seams -- `tapChargeStatus()` and
             * `benefitChargeStatus()` -- each constructing its own `App\Package\Payment` with its
             * own store credential. This spy used to override only the one this class is about, so
             * the CROSS-ARM case below, which drives a return of the OTHER type, reached the other
             * method for real: measured 2026-12-05 in the required Feature gate,
             * `TapStorefrontCaptureVerificationTest::test_a_benefit_return_does_not_enter_the_tap_arm`
             * opened a live handle on `https://api.tap.company/v2/charges/chg_captured` from
             * `App\Package\Payment::getCharge()`. No packet left -- `StrayOutboundCall` refuses
             * every raw transfer -- but the ATTEMPT is the defect, because on a payment rail the
             * request carries a credential and the answer is what this application believes about
             * whether money moved.
             *
             * ITS MIRROR WAS SILENT FOR A REASON THAT IS LUCK, NOT DESIGN: the Benefit class's
             * cross-arm case drives a return with no charge id at all, so the Tap arm refuses
             * above its lookup and no handle is opened. The hole was in both classes; only one
             * fixture happened to walk into it.
             *
             * Recorded separately rather than into `$calls`, because `$calls` IS the subject of
             * every other case here and must keep meaning "this arm's lookup".
             *
             * @var list<array{0: mixed, 1: mixed}>
             */
            public array $otherArmCalls = [];

            public mixed $answer = null;
        };
        $this->recorder->answer = $answer;
        $recorder = $this->recorder;

        $this->app->bind(PaymentController::class, function ($app) use ($recorder) {
            return new class($app->make(\App\Services\PaymentService::class), $recorder) extends PaymentController {
                public function __construct(
                    \App\Services\PaymentService $paymentService,
                    private object $recorder
                ) {
                    parent::__construct($paymentService);
                }

                protected function tapChargeStatus($chargeId, $storeId)
                {
                    $this->recorder->calls[] = [$chargeId, $storeId];

                    if ($this->recorder->answer instanceof \Throwable) {
                        throw $this->recorder->answer;
                    }

                    return $this->recorder->answer;
                }

                /*
                 * THE OTHER ARM'S SEAM, DOUBLED SO THE CROSS-ARM CASE BELOW ASKS NO NETWORK.
                 * See `$otherArmCalls` for what it was doing before. It returns null rather than
                 * `$this->recorder->answer`: a benefit return that reaches the tap lookup is a
                 * failure of this class's cross-arm claim, so the double exists to record the
                 * call and keep the packet in, not to make that path succeed.
                 */
                protected function benefitChargeStatus($chargeId, $storeId)
                {
                    $this->recorder->otherArmCalls[] = [$chargeId, $storeId];

                    return null;
                }
            };
        });

        return $recorder;
    }

    /** A Tap charge body, as `getCharge()` hands it back: the decoded JSON object. */
    private function charge(string $status): object
    {
        return json_decode((string) json_encode([
            'id' => 'chg_tap_fixture',
            'object' => 'charge',
            'status' => $status,
        ]));
    }

    /** @return array{0: \App\Models\User, 1: \App\Models\Store, 2: Customer, 3: Product} */
    private function checkout(array $stateOverrides = []): array
    {
        /*
         * THE CACHE IS FLUSHED PER FIXTURE, AND THIS IS NOT HYGIENE — IT IS THE SINGLE-USE CLAIM.
         *
         * `claimTapCharge()` is `Cache::add()`, and the suite runs on `CACHE_STORE=array`, which
         * lives for the whole PHPUnit PROCESS. `RefreshDatabase` on sqlite `:memory:` restarts ids
         * at 1 for every case, so two cases can legitimately build store id 1 — and a claim one
         * case placed on `chg_captured` would then refuse the NEXT case's identical charge id, in a
         * store that has nothing to do with it. That failure reads exactly like the control it
         * would break (`test_a_captured_tap_charge_still_writes_the_order` returning 0 orders), and
         * it would be blamed on the handler.
         */
        \Illuminate\Support\Facades\Cache::flush();

        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'tapsf-plan-' . $this->uniqueFixtureRef(), 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'shipping_method' => 'off',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();
        Cache::forget('admin_details');

        foreach ([
            'stock_management' => 'on',
            'out_of_stock_threshold' => '0',
            'notification' => '[]',
            /* Present so that a refusal can never be "no key configured". */
            'tap_secret_key' => 'sk_test_not_a_real_key',
        ] as $name => $value) {
            DB::table('settings')->insert([
                'name' => $name, 'value' => $value,
                'created_by' => $merchant->id, 'store_id' => $store->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        foreach ([
            ['countries', ['id' => 101, 'name' => 'Syria']],
            ['states', ['id' => 1, 'name' => 'Damascus', 'country_id' => 101]],
            ['cities', ['id' => 1, 'name' => 'Damascus', 'country_id' => 101, 'state_id' => 1]],
        ] as [$table, $row]) {
            DB::table($table)->insertOrIgnore($row + ['created_at' => now(), 'updated_at' => now()]);
        }

        $customer = Customer::forceCreate([
            'first_name' => 'Tap', 'last_name' => 'Buyer',
            'email' => 'tapsf-' . $this->uniqueFixtureRef() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        $product = Product::forceCreate([
            'name' => 'tapsf-' . $this->uniqueFixtureRef(), 'slug' => 'tapsf-' . $this->uniqueFixtureRef(),
            'product_stock' => 50, 'track_stock' => 1, 'variant_product' => 0,
            'price' => self::SERVER_TOTAL, 'sale_price' => self::SERVER_TOTAL,
            'store_id' => $store->id, 'created_by' => $store->created_by,
        ]);

        DB::table('carts')->insert([
            'product_id' => $product->id, 'variant_id' => 0, 'qty' => 1,
            'customer_id' => $customer->id, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->state = array_merge([
            'slug' => $store->slug, 'store_id' => $store->id,
            'customer_id' => $customer->id, 'payment_type' => 'Tap',
            'shipping_final_price' => 0, 'tax_price' => 0,
            'cartlist_final_price' => self::SERVER_TOTAL, 'coupon_info' => null,
            'billing_info' => [
                'firstname' => 'A', 'lastname' => 'B', 'email' => 'a@b.test',
                'billing_user_telephone' => '123', 'billing_address' => 'x',
                'billing_postecode' => '1', 'billing_country' => '101',
                'billing_state' => '1', 'billing_city' => '1', 'billing_company_name' => '',
                'delivery_address' => 'x', 'delivery_postcode' => '1',
                'delivery_country' => '101', 'delivery_state' => '1', 'delivery_city' => '1',
            ],
        ], $stateOverrides);

        return [$merchant, $store, $customer, $product];
    }

    /** Drive the real route the way Tap's redirect does. */
    private function returnFromTap($store, Customer $customer, array $query = [])
    {
        return $this->actingAs($customer, 'customers')
            ->withSession(['request_data' => $this->state])
            ->post('/' . $store->slug . '/get-payment-status?' . http_build_query($query), $this->state);
    }

    private function ordersIn($store): int
    {
        return (int) DB::table('orders')->where('store_id', $store->id)->count();
    }

    /**
     * THE DEFECT, DRIVEN: a return carrying no charge id writes no order and asks no gateway.
     *
     * This is the leg `isset()` waved through, and the only one whose BEFORE and AFTER differ in
     * what is written. Measured on the shipped arm: 1 order, stock decremented, stored claim spent.
     */
    public function test_a_tap_return_with_no_charge_id_writes_no_order_and_asks_no_gateway(): void
    {
        [, $store, $customer, $product] = $this->checkout();
        $spy = $this->bindRecordingController($this->charge('CAPTURED'));

        $response = $this->returnFromTap($store, $customer);

        $response->assertStatus(302);
        $response->assertSessionHas('error');

        $this->assertSame(
            0,
            $this->ordersIn($store),
            'A Tap return carrying NO charge id still produced an order. The verification is '
            . 'defeated by deleting one query parameter from a URL the shopper holds.'
        );

        $this->assertSame(
            [],
            $spy->calls,
            'The handler asked the gateway about a charge the return did not name.'
        );

        /*
         * AND THE STOCK IS STILL THERE. The order write path decrements through
         * `AppliesCartStockChanges`, so "1 order was written" and "stock moved for an unverified
         * payment" are the same event — but only one of them is money. Read raw, because `Product`
         * is `Cachable` and an Eloquent read can serve the instance the request mutated.
         */
        $this->assertSame(
            50,
            (int) DB::table('products')->where('id', $product->id)->value('product_stock'),
            'STOCK MOVED FOR A RETURN THAT PROVED NO PAYMENT. The shipped arm wrote the order and '
            . 'took the stock with it.'
        );
    }

    /**
     * AND THE STORED CHECKOUT STATE SURVIVES THE REFUSAL, so a shopper who really paid can come
     * back. The `benefit` arm's own placement note is the reason: the finality checks run above
     * `claimGatewayReturn()`, so a refusal does not spend the single-use claim.
     */
    public function test_a_refused_tap_return_does_not_spend_the_checkout_claim(): void
    {
        [, $store, $customer] = $this->checkout();
        $this->bindRecordingController($this->charge('DECLINED'));

        $this->returnFromTap($store, $customer, ['tap_id' => 'chg_declined']);

        $this->assertSame(0, $this->ordersIn($store), 'premise broken: the refusal did not hold');

        /* The same checkout, now captured. It must still be able to complete. */
        $this->bindRecordingController($this->charge('CAPTURED'));

        $this->returnFromTap($store, $customer, ['tap_id' => 'chg_captured']);

        $this->assertSame(
            1,
            $this->ordersIn($store),
            'A shopper refused once could not then complete the SAME checkout with a captured '
            . 'charge, so the refusal burned their basket. Error: ' . json_encode(session('error'))
        );
    }

    /** A charge Tap did not capture writes no order — and the gateway WAS asked. */
    public function test_a_tap_charge_that_is_not_captured_writes_no_order(): void
    {
        [, $store, $customer] = $this->checkout();
        $spy = $this->bindRecordingController($this->charge('DECLINED'));

        $response = $this->returnFromTap($store, $customer, ['tap_id' => 'chg_declined']);

        $response->assertStatus(302);
        $response->assertSessionHas('error');

        $this->assertSame(0, $this->ordersIn($store), 'a DECLINED charge produced an order');

        $this->assertSame(
            [['chg_declined', $store->id]],
            $spy->calls,
            'The arm must ask about the charge id the return carried, for the order\'s own store — '
            . 'and an empty list here means the refusal came from the unreachable network rather '
            . 'than from the predicate.'
        );
    }

    /**
     * THE STORE WHOSE SECRET KEY VERIFIES THE CHARGE IS THE ROUTE'S — `GAP-443`.
     *
     * ---------------------------------------------------------------------------------------------
     * THE CASE ABOVE ALREADY ASSERTED `$store->id` AND COULD NOT SEE THIS, WHICH IS THE POINT.
     * ---------------------------------------------------------------------------------------------
     *
     * `tapChargeStatus($chargeId, $storeId)` IS the credential selection — its whole body is
     * `GetValueByName('tap_secret_key', $storeId)` — and `PaymentService::processTap()` CREATES the
     * charge with the key of `getStore($request->slug)->id`. The arm verified it with
     * `$requests_data['store_id']`, the posted body out of the stored checkout state. In every
     * fixture this file has, and in the normal flow, those two are **the same number**, so
     * `test_a_tap_charge_that_is_not_captured_writes_no_order` asserted the right contract and would
     * have passed against either reading. `CLAUDE.md`: *"the test cannot tell the two readings
     * apart… the cases that bite are the ones where the readings DIFFER."*
     *
     * So this case makes them differ. A checkout whose stored state names ANOTHER store, returning
     * on its own slug: the key must come from the slug's store, because that is the key the charge
     * was created with. Reading the other one makes `GetValueByName` answer a different store's key
     * (or none), the lookup fails, and a payment that really settled is refused — fail-closed, so a
     * LOST SALE rather than an admission, which is why this is a correctness item.
     *
     * WHAT IS ASSERTED IS THE ID HANDED TO THE SELECTOR, not an order, and that is deliberate: the
     * recorder stands in for the outbound call and answers CAPTURED whatever key it was given, so an
     * order would be written either way. The id is the observable. The `benefit` arm's identical
     * source moved in the same change (`claimBenefitCharge()` included, so the claim and the
     * verification cannot come to rest on two different stores).
     */
    public function test_the_tap_key_comes_from_the_routes_store_not_the_posted_one(): void
    {
        [, $store, $customer] = $this->checkout();

        /* A second tenant, so the two readings are different numbers. */
        [, $foreign] = $this->makeTenant();

        $this->assertNotSame(
            (int) $store->id,
            (int) $foreign->id,
            'premise broken: one store, so the posted store_id and the route\'s are the same value '
            . 'and this case cannot tell the two readings apart'
        );

        $this->state['store_id'] = $foreign->id;

        $spy = $this->bindRecordingController($this->charge('CAPTURED'));

        $this->returnFromTap($store, $customer, ['tap_id' => 'chg_cred_select']);

        $this->assertSame(
            [['chg_cred_select', $store->id]],
            $spy->calls,
            'THE CAPTURE WAS VERIFIED WITH ANOTHER STORE\'S TAP KEY. PaymentService::processTap() '
            . 'creates the charge with the key of getStore($request->slug), so verifying it with the '
            . 'posted store_id reads a different secret, the charge lookup fails, and a genuine '
            . 'capture is refused. An EMPTY list here means the arm was never reached and the '
            . 'assertion is measuring the fixture.'
        );
    }

    /**
     * THE THREE SHAPES THAT USED TO READ A PROPERTY OFF SOMETHING THAT IS NOT AN OBJECT.
     *
     * `$tapPayStatus->status` was read with no `is_object`: `getCharge()` answers `false` for a null
     * id and raises for a curl error or an `errors[]` body. Each must REFUSE rather than raise, and
     * each must have asked the gateway — otherwise the case is measuring the absent network.
     *
     * @dataProvider unusableAnswers
     */
    public function test_an_unusable_provider_answer_refuses_rather_than_raising(string $label, $answer): void
    {
        [, $store, $customer] = $this->checkout();
        $spy = $this->bindRecordingController($answer);

        $response = $this->returnFromTap($store, $customer, ['tap_id' => 'chg_unusable']);

        $this->assertSame(302, $response->getStatusCode(), $label . ': the handler did not refuse with a redirect');
        $this->assertSame(0, $this->ordersIn($store), $label . ': an order was written');
        $this->assertSame([['chg_unusable', $store->id]], $spy->calls, $label . ': the gateway was not asked');
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function unusableAnswers(): array
    {
        return [
            'getCharge() answered false' => ['false', false],
            'the body carries no status' => ['no status', (object) ['id' => 'chg_unusable']],
            'the lookup raised' => ['raised', new \RuntimeException('cURL error 6: could not resolve host')],
        ];
    }

    /**
     * THE POSITIVE CONTROL, and without it every case above is satisfied by an arm that refuses
     * everything — which would be a commercial regression dressed as a security fix.
     */
    public function test_a_captured_tap_charge_still_writes_the_order(): void
    {
        [, $store, $customer, $product] = $this->checkout();
        $spy = $this->bindRecordingController($this->charge('CAPTURED'));

        $response = $this->returnFromTap($store, $customer, ['tap_id' => 'chg_captured']);

        $this->assertSame(
            1,
            $this->ordersIn($store),
            'A CAPTURED Tap charge must still produce its order; this arm is a verification, not a '
            . 'block. Status ' . $response->getStatusCode() . ' error ' . json_encode(session('error'))
        );

        $this->assertSame([['chg_captured', $store->id]], $spy->calls);

        /* THE CONTROL FOR THE STOCK ASSERTION IN THE REFUSAL CASE: a verified payment DOES move
           the stock, so "50 after a refusal" is a measurement and not a fixture that never moves. */
        $this->assertSame(
            49,
            (int) DB::table('products')->where('id', $product->id)->value('product_stock'),
            'a CAPTURED charge did not decrement the stock, so the refusal cases\' stock assertion '
            . 'cannot fail and proves nothing'
        );
    }

    /**
     * A LOWER-CASE OR PADDED STATUS IS A DIFFERENT STRING AND REFUSES — the half the loose `!=`
     * made unprovable, and the reason `TapChargeCapture` exists rather than a fourth spelling.
     *
     * @dataProvider nearMisses
     */
    public function test_a_status_that_is_not_exactly_captured_refuses(string $status): void
    {
        [, $store, $customer] = $this->checkout();
        $spy = $this->bindRecordingController($this->charge($status));

        $this->returnFromTap($store, $customer, ['tap_id' => 'chg_near']);

        $this->assertSame(0, $this->ordersIn($store), var_export($status, true) . ' was accepted as a capture');
        $this->assertSame([['chg_near', $store->id]], $spy->calls);
    }

    /** @return array<string, array{0: string}> */
    public static function nearMisses(): array
    {
        return [
            'lower case' => ['captured'],
            'padded' => [' CAPTURED '],
            'authorised but not captured' => ['AUTHORIZED'],
        ];
    }

    /**
     * ONE CAPTURED CHARGE PAYS FOR ONE ORDER — AND ON THIS RAIL AN EXISTING CONTROL ALREADY DOES IT.
     * =============================================================================================
     *
     * **THIS CASE EXISTS BECAUSE THIS LANE WAS ABOUT TO ADD A SECOND ONE.** Reviewing the converted
     * `Tap` arm against `.claude/agents/tenant-authz-reviewer.md` shape 6 raised the obvious
     * question — `isCaptured()` answers *was this charge captured* and nothing about WHICH checkout
     * it paid for, and `processTap()` sends no basket-specific reference — so a `claimTapCharge()`
     * was written to mirror `claimBenefitCharge()` beside it. **MUTATION REFUTED IT: deleting that
     * claim changed nothing.** The second order is refused by `claimGatewayReturn()`, whose
     * `gatewayTransactionIdentity()` reads `$request->input('tap_id')` for the shared
     * `storefront-return` rail (`GAP-285`, `BenefitChargeClaimTest`) — so the replay was already
     * closed, the new claim could never disagree with the one before it, and `CLAUDE.md` names
     * exactly that as *"a trap, not depth: it cannot fail a test."* The claim was removed and
     * `claimBenefitCharge()` restored byte-for-byte; this case stays, pinning the control that
     * really does the work from this arm's point of view, so the next person converting a rail does
     * not re-add it.
     *
     * DRIVEN AS THE ATTACK, not as a unit call: one store, two separate checkouts, the SECOND one
     * expensive, replaying the SAME charge id. The first must succeed, or this case would pass with
     * the door bricked shut.
     *
     * AND THE REFUSAL IS KEYED ON ITS REASON, which is the whole reason the mutation was visible at
     * all: a 302 with no new order is what four different rules in this handler produce, and only
     * the log line says which.
     */
    public function test_one_captured_tap_charge_cannot_pay_for_a_second_order(): void
    {
        [, $store, $customer, $product] = $this->checkout();
        $this->bindRecordingController($this->charge('CAPTURED'));

        $first = $this->returnFromTap($store, $customer, ['tap_id' => 'chg_reused']);

        $this->assertSame(
            1,
            $this->ordersIn($store),
            'premise broken: the first, legitimate payment did not produce its order, so the '
            . 'refusal below would prove nothing. Status ' . $first->getStatusCode()
            . ' error ' . json_encode(session('error'))
        );

        /*
         * A SECOND, SEPARATE CHECKOUT IN THE SAME STORE — and the store matters, which the first
         * form of this case got wrong: every claim on this rail is keyed per store, because two
         * stores hold two different Tap accounts and the same charge id string in another store is a
         * genuinely different charge. Replaying into a SECOND store measured that correct behaviour
         * as a failure.
         *
         * A new basket, so the cart the first order emptied is refilled and the request reaches the
         * payment path rather than dying on an empty basket. This is the attacker's second order,
         * and it is the expensive one.
         */
        DB::table('carts')->insert([
            'product_id' => $product->id, 'variant_id' => 0, 'qty' => 1,
            'customer_id' => $customer->id, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->state['cartlist_final_price'] = 9999.00;

        $second = $this->returnFromTap($store, $customer, ['tap_id' => 'chg_reused']);

        $this->assertSame(302, $second->getStatusCode(), 'the replayed charge was not refused');

        $this->assertSame(
            1,
            $this->ordersIn($store),
            'A SECOND order was written from ONE captured Tap charge. The capture test asks whether '
            . 'a charge settled and nothing asks WHICH checkout it settled, so without the shared '
            . 'gateway-return claim one real payment authorises unlimited further Tap orders of any '
            . 'size.'
        );

        /*
         * AND THE REFUSAL MUST BE THE SHARED RETURN CLAIM'S, not a side effect. The Tap arm itself
         * records NOTHING here — it saw a captured charge and passed the return on — which is the
         * measurement that refuted the extra claim: the refusal happens further down, in
         * `claimGatewayReturn()`.
         */
        $this->assertSame(
            [],
            $this->refusalReasons,
            'the Tap arm refused the replay itself. That is not what closes it on this rail — '
            . '`claimGatewayReturn()` does, via the `tap_id` identity (GAP-285) — so either a second '
            . 'claim has been re-added to the arm or the shared one has stopped running. Reasons: '
            . json_encode($this->refusalReasons)
        );

        $this->assertStringContainsString(
            'already been recorded against an order',
            (string) session('error'),
            'the second order was refused by something other than the shared gateway-return claim, '
            . 'so this case cannot tell what is protecting the rail. Flash: '
            . json_encode(session('error'))
        );
    }

    /**
     * AND A REFUSAL DOES NOT BURN THE CHARGE'S OWN ID — `claimBenefitCharge()`'s documented rule,
     * which this arm satisfies by REFUSING ABOVE every claim rather than by taking one: a charge
     * that is not CAPTURED never reaches `claimGatewayReturn()`, so a shopper who completes the
     * payment on a second attempt is not refused for a charge that never paid for anything. That
     * ordering is the thing this case pins, and it is what a refusal placed below the claim would
     * break.
     */
    public function test_an_uncaptured_charge_does_not_burn_its_own_id(): void
    {
        [, $store, $customer] = $this->checkout();

        $this->bindRecordingController($this->charge('DECLINED'));
        $this->returnFromTap($store, $customer, ['tap_id' => 'chg_second_attempt']);
        $this->assertSame(0, $this->ordersIn($store), 'premise broken: the declined charge was not refused');

        /* The shopper pays, and the SAME charge id now captures. */
        $this->bindRecordingController($this->charge('CAPTURED'));
        $this->returnFromTap($store, $customer, ['tap_id' => 'chg_second_attempt']);

        $this->assertSame(
            1,
            $this->ordersIn($store),
            'a charge that had NOT captured burned its own id, so the shopper who then completed '
            . 'the payment was refused for it. Error: ' . json_encode(session('error'))
        );
    }

    /**
     * AND THE OPERATOR LOG CARRIES THE EXCEPTION'S CLASS, NOT THE PROVIDER'S BODY — `J63`,
     * `GAP-1191`.
     *
     * `App\Package\Payment::getCharge()`'s last throw is `new \Exception("Error : ".$response." ")`
     * — the whole raw Tap response body, which carries the shopper's name, e-mail, phone and the
     * charge's card metadata. *"Never expose credentials, sensitive provider payloads or customer
     * payment data."*
     */
    public function test_the_refusal_log_does_not_carry_the_providers_body(): void
    {
        [, $store, $customer] = $this->checkout();

        $body = '{"name":"A Shopper","email":"shopper@example.test","card":{"last_four":"4242"}}';

        $this->bindRecordingController(new \Exception('Error : ' . $body . ' '));

        $reasons = [];
        \Illuminate\Support\Facades\Log::listen(function ($message) use (&$reasons) {
            if (str_contains((string) $message->message, 'Tap storefront return refused')) {
                $reasons[] = (string) ($message->context['reason'] ?? '');
            }
        });

        $this->returnFromTap($store, $customer, ['tap_id' => 'chg_body']);

        $this->assertNotEmpty($reasons, 'premise broken: the refusal logged nothing to inspect');

        foreach ($reasons as $reason) {
            $this->assertStringNotContainsString(
                'shopper@example.test',
                $reason,
                'the provider\'s raw response body reached the operator log, carrying the shopper\'s '
                . 'own details: ' . $reason
            );
            $this->assertStringNotContainsString('4242', $reason, $reason);
            $this->assertStringContainsString(
                'lookup failed',
                $reason,
                'the refusal no longer says WHY, so the redaction has taken the diagnostic with it'
            );
        }
    }

    /**
     * AND A `benefit` RETURN DOES NOT ENTER THE TAP ARM. The mirror of
     * `BenefitCaptureVerificationTest::test_a_tap_return_does_not_enter_the_benefit_branch`, so
     * that the two arms cannot be collapsed into one by a later tidy-up without something saying
     * so from both sides.
     */
    public function test_a_benefit_return_does_not_enter_the_tap_arm(): void
    {
        [, $store, $customer] = $this->checkout(['payment_type' => 'benefit']);
        $spy = $this->bindRecordingController($this->charge('CAPTURED'));

        $this->returnFromTap($store, $customer, ['tap_id' => 'chg_captured']);

        $this->assertSame(
            [],
            $spy->calls,
            'A benefit return reached the Tap charge lookup, so the two arms are not separate.'
        );

        /*
         * AND IT WENT SOMEWHERE, which is what makes the assertion above a SEPARATION and not
         * merely "the handler did nothing". Measured: this return reaches
         * `benefitChargeStatus()` -- that call is what opened a live handle on
         * `api.tap.company` before the other arm was doubled -- so the two-sided claim is that
         * the benefit return was verified by the BENEFIT lookup and by that one only.
         *
         * Without this half, deleting the whole Tap arm, or breaking the return before either
         * lookup, would satisfy the case.
         */
        $this->assertNotSame(
            [],
            $spy->otherArmCalls,
            'the benefit return reached NEITHER lookup, so this case no longer separates the two '
            . 'arms -- it is satisfied by a return that is refused before both'
        );
    }
}
