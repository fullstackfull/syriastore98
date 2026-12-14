<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\PaymentController;
use App\Models\Customer;
use App\Models\Product;
use App\Services\PaymentVerificationService;
use App\Support\Payments\PayPalOrderCapture;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\ScansPhpMethods;
use Tests\Support\StripsSourceComments;

/**
 * THE STOREFRONT PAYPAL LEG CAPTURES — IN SANDBOX, AND NOWHERE ELSE — `GAP-483`.
 * =================================================================================================
 *
 * ## THE DEFECT, AS IT WAS MEASURED AND FILED
 *
 * `PaymentService::processPayPal()` created a PayPal order with `intent: CAPTURE` and handed the
 * shopper the provider's `approve` link. **Nothing on the storefront ever captured it.** Orders v2
 * `intent: CAPTURE` states what an order is FOR; `POST /v2/checkout/orders/{id}/capture` is the only
 * call that moves the money, and it occurred **once in the whole of `app/`** — on the SaaS *plan*
 * path. So the shopper completed a checkout, PayPal held an approved order that expired, and
 * **nobody was charged**. A revenue-loss defect, filed with `RefundDriverRegistry`'s seventh cause
 * `NO_CAPTURE_IS_TAKEN`.
 *
 * It had been invisible because every control was working as designed: no `paypal` arm in
 * `PaymentVerificationService` meant the order fell to the owner's no-unverified-`Paid` default, so
 * nothing false was recorded and no test failed. `GatewayRefundRailTest` PINNED the absence
 * deliberately, so that *"the day it lands is a deliberate one"*. This is that day; that case is
 * rewritten in the same change to assert the gate instead of the absence.
 *
 * ## THE OWNER'S RULING, AND THEREFORE WHAT THIS FILE ASSERTS
 *
 *   > *"Complete PayPal capture safely in sandbox; keep unverified production payment functionality
 *   > disabled."*
 *
 * **BOTH DIRECTIONS, because a gate asserted in one direction is half-unasserted.** A sandbox store
 * reaches the capture and its order is written; a live store reaches NOTHING — the seam is not
 * called at all — and is refused naming
 * {@see PayPalOrderCapture::CAPTURE_DISABLED_OUTSIDE_SANDBOX}.
 *
 * ## NO CASE HERE REACHES A LIVE PAYMENT HOST, AND HERE IS WHY — NOT A SENTENCE, A MECHANISM
 *
 * `CLAUDE.md` §3 records a lane sending a fabricated bearer token to `api.paystack.co` from this
 * container on the strength of a document claiming no outbound call was possible. **A sentence is
 * not a control.** Three mechanisms, each asserted rather than asserted ABOUT:
 *
 *   1. **The transport is doubled.** Every case binds a `PaymentController` subclass whose
 *      `capturePaypalOrder()` answers from memory, so the body that constructs
 *      `Srmklive\PayPal\Services\PayPal` never executes. `test_premise_the_double_is_what_answers`
 *      proves the override took effect rather than assuming it, and every behavioural case reads
 *      the recorder.
 *   2. **The shim cannot help here and this file does not pretend it can.**
 *      `srmklive/paypal` talks through **Guzzle**, which calls `\curl_exec($easy->handle)` FULLY
 *      QUALIFIED, so `tests/Support/Security/outbound-curl-shims.php` cannot shadow it —
 *      `NoTestReachesALivePaymentHostTest`'s own docblock names that as *"the single biggest gap
 *      here"*. That is precisely why the seam exists. This class declares **no** outbound host, so
 *      it must stay out of that file's `TESTS_THAT_DECLARE_AN_OUTBOUND_HOST`.
 *   3. **The seam itself cannot address the live host at all**, and that is a property of its
 *      source rather than of its caller, so it is asserted over source
 *      ({@see test_the_capture_seam_can_only_ever_address_the_sandbox_host()}) — the one statement
 *      a test double necessarily hides.
 *
 * **NO CREDENTIAL-SHAPED PLACEHOLDER IS PUT ANYWHERE A CLIENT COULD SEND IT.** The fixture's
 * `paypal_client_id` / `paypal_secret_key` rows exist so that a refusal can never be *"no key
 * configured"*, they are obvious non-secrets, and nothing in these cases ever hands them to a
 * network call.
 */
final class PaypalStorefrontCaptureTest extends SecurityTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;
    use StripsSourceComments;

    private const SERVER_TOTAL = 100.00;

    private const PAYPAL_ORDER_ID = 'PAYPAL-ORDER-FIXTURE-1';

    /** @var array<string, mixed> */
    private array $state = [];

    private ?object $recorder = null;

    /** @var list<string> every `reason` the paypal arm recorded during this test. */
    private array $refusalReasons = [];

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        /*
         * THE ARM'S OWN REASONS ARE COLLECTED FOR EVERY CASE. `CLAUDE.md` §1: key a refusal
         * assertion on the REASON, never on the status — this handler answers 302 for the cancel
         * marker, the replay claim, the relay flag, the Tap arm, the benefit arm and now this one,
         * and only the reason says which refused. A mutation that deletes the mode gate is
         * invisible to an order count; it is not invisible to this.
         */
        \Illuminate\Support\Facades\Log::listen(function ($message) {
            if (str_contains((string) $message->message, 'PayPal storefront return refused')) {
                $this->refusalReasons[] = (string) ($message->context['reason'] ?? '');
            }
        });
    }

    /**
     * Bind a `PaymentController` whose PayPal capture is answered from memory.
     *
     * THE ANSWER IS MUTATED, NOT REBOUND. `Illuminate\Routing\Route::getController()` memoises its
     * controller on the Route object and the Router survives from one request to the next inside a
     * test, so a second `bind()` is ignored and the second request keeps the first request's double.
     * `TapStorefrontCaptureVerificationTest` and `BenefitCaptureVerificationTest` both record false
     * readings from exactly that; this helper is the same shape for the same reason.
     *
     * @param  mixed  $answer  the decoded answer to hand back, or a `\Throwable` to raise
     * @return object the recorder, whose `->calls` is a list of [paypalOrderId, storeId]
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

                protected function capturePaypalOrder(string $paypalOrderId, $storeId)
                {
                    $this->recorder->calls[] = [$paypalOrderId, $storeId];

                    if ($this->recorder->answer instanceof \Throwable) {
                        throw $this->recorder->answer;
                    }

                    return $this->recorder->answer;
                }
            };
        });

        return $recorder;
    }

    /**
     * A capture answer as Orders v2 returns one.
     *
     * @return array<string, mixed>
     */
    private function captureAnswer(
        string $orderStatus = 'COMPLETED',
        string $captureStatus = 'COMPLETED',
        string $value = '100.00'
    ): array {
        return [
            'id' => self::PAYPAL_ORDER_ID,
            'status' => $orderStatus,
            'purchase_units' => [[
                'payments' => [
                    'captures' => [[
                        'id' => 'PAYPAL-CAPTURE-FIXTURE-1',
                        'status' => $captureStatus,
                        'amount' => ['currency_code' => 'USD', 'value' => $value],
                    ]],
                ],
            ]],
        ];
    }

    /**
     * @param  array<string, string>  $settingOverrides
     * @return array{0: \App\Models\User, 1: \App\Models\Store, 2: Customer, 3: Product}
     */
    private function checkout(array $settingOverrides = [], array $stateOverrides = []): array
    {
        /* The cache is flushed per fixture for the reason the Tap harness records: the single-use
           claims are `Cache::add()` and `CACHE_STORE=array` lives for the whole PHPUnit process,
           while `RefreshDatabase` on sqlite `:memory:` restarts ids at 1 for every case. */
        Cache::flush();

        [$merchant, $store] = $this->makeTenant();

        $planId = DB::table('plans')->insertGetId([
            'name' => 'ppsf-plan-' . $this->uniqueFixtureRef(), 'price' => 0, 'themes' => '[]',
            'storage_limit' => '100', 'shipping_method' => 'off',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $merchant->plan_id = $planId;
        $merchant->save();
        Cache::forget('admin_details');

        foreach (array_merge([
            'stock_management' => 'on',
            'out_of_stock_threshold' => '0',
            'notification' => '[]',
            /* THE MODE UNDER TEST. A real `settings` row for the ROUTE's store, which is the only
               place the arm reads it from -- nothing in the request can reach it. */
            'paypal_mode' => 'sandbox',
            /* Present so that a refusal can never be "no key configured". Obvious non-secrets, and
               nothing in this file ever hands them to a network call. */
            'paypal_client_id' => 'not-a-real-client-id',
            'paypal_secret_key' => 'not-a-real-secret',
            'CURRENCY_NAME' => 'USD',
        ], $settingOverrides) as $name => $value) {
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
            'first_name' => 'PayPal', 'last_name' => 'Buyer',
            'email' => 'ppsf-' . $this->uniqueFixtureRef() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999),
            'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email',
        ]);

        $product = Product::forceCreate([
            'name' => 'ppsf-' . $this->uniqueFixtureRef(), 'slug' => 'ppsf-' . $this->uniqueFixtureRef(),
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
            'customer_id' => $customer->id, 'payment_type' => 'paypal',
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

    /** Drive the real route the way PayPal's `return_url` does: `?token=<order id>`. */
    private function returnFromPaypal($store, Customer $customer, array $query = ['token' => self::PAYPAL_ORDER_ID])
    {
        return $this->actingAs($customer, 'customers')
            ->withSession(['request_data' => $this->state])
            ->post('/' . $store->slug . '/get-payment-status?' . http_build_query($query), $this->state);
    }

    private function ordersIn($store): int
    {
        return (int) DB::table('orders')->where('store_id', $store->id)->count();
    }

    // =============================================================================================
    //  THE GATE — SANDBOX CAPTURES, EVERYTHING ELSE REFUSES AND ASKS PAYPAL NOTHING
    // =============================================================================================

    /**
     * THE FIX, DRIVEN: a sandbox store's return takes the capture and the order is written.
     *
     * Measured on the shipped leg before this change: the capture was never attempted, the order was
     * written `Pending`, and the shopper was never charged.
     */
    public function test_a_sandbox_store_captures_the_paypal_order_and_writes_the_order(): void
    {
        [, $store, $customer] = $this->checkout();
        $spy = $this->bindRecordingController($this->captureAnswer());

        $response = $this->returnFromPaypal($store, $customer);

        $this->assertSame(
            [[self::PAYPAL_ORDER_ID, $store->id]],
            $spy->calls,
            'the capture was not taken for the PayPal order the return named, against the ROUTE\'s '
            . 'store. Without it the shopper is never charged, which is the whole of GAP-483; and '
            . 'the store id must be the route\'s, because `processPayPal()` created the order with '
            . 'that store\'s credentials and another account would be told the id does not exist '
            . '(`GAP-443`).'
        );

        $this->assertSame([], $this->refusalReasons,
            'the arm refused a capture it had just verified: ' . implode(', ', $this->refusalReasons));

        $this->assertSame(1, $this->ordersIn($store),
            'a verified capture must still write the order. A refusal here would mean the shopper '
            . 'was charged and got nothing, which is strictly worse than the defect.');

        $response->assertStatus(302);
        $response->assertSessionMissing('error');
    }

    /**
     * AND THE ORDER IS RECORDED `Paid`, BOUND TO THE AMOUNT.
     *
     * The capture is what makes `Paid` true, and `'paypal'` is enrolled in
     * `ENFORCED_PAYMENT_TYPES` in the same change so that it is true of THIS order's total rather
     * than of any capture at all — the step the `benefit` arm's docblock demands of anyone adding a
     * `recordVerification()` call.
     */
    public function test_a_captured_order_is_recorded_paid(): void
    {
        [, $store, $customer] = $this->checkout();
        $this->bindRecordingController($this->captureAnswer());

        $this->returnFromPaypal($store, $customer);

        $this->assertSame(
            PaymentVerificationService::STATUS_PAID,
            (string) DB::table('orders')->where('store_id', $store->id)->value('payment_status'),
            'the capture completed for the order total and the order is still not Paid, so the '
            . 'money moved and the records say it did not.'
        );
    }

    /**
     * THE OTHER DIRECTION, AND IT IS THE ONE THE OWNER RESERVED: a LIVE store captures NOTHING.
     *
     * The assertion that matters is `$spy->calls === []` — not the refusal. A gate that refuses
     * the shopper *after* taking the capture would have charged them, which is the failure the
     * owner's ruling exists to prevent.
     */
    public function test_a_live_store_never_reaches_the_capture_and_says_why(): void
    {
        [, $store, $customer] = $this->checkout(['paypal_mode' => 'live']);
        $spy = $this->bindRecordingController($this->captureAnswer());

        $response = $this->returnFromPaypal($store, $customer);

        $this->assertSame([], $spy->calls,
            'a store configured for LIVE reached the capture call. That charges a real shopper real '
            . 'money, which CLAUDE.md §2 reserves to the owner and the ruling for this work '
            . 'explicitly withholds.');

        $this->assertSame(
            [PayPalOrderCapture::CAPTURE_DISABLED_OUTSIDE_SANDBOX],
            $this->refusalReasons,
            'the refusal must NAME this cause. A silent 302 is indistinguishable from the five '
            . 'other 302s this handler produces, and the owner asked for production to be disabled '
            . 'visibly rather than quietly.'
        );

        $this->assertSame(0, $this->ordersIn($store),
            'a live-mode return wrote an order for a payment this platform refused to take.');

        $response->assertStatus(302);
        $response->assertSessionHas('error');
    }

    /**
     * EVERY NON-SANDBOX SPELLING REFUSES, INCLUDING THE ABSENT ONE.
     *
     * The absent case is the one that would bite: `processPayPal()`'s branch is
     * `if ($paypal_mode == 'live') { live } else { sandbox }`, so an unset mode initiates against
     * the sandbox credentials while declaring nothing — **and the installed SDK resolves an empty
     * mode to `live`** (`PayPalRequest::setApiEnvironment()`), i.e. `api-m.paypal.com`. Admitting it
     * on the strength of `processPayPal()`'s `else` would have captured against the live host.
     */
    #[DataProvider('nonSandboxModes')]
    public function test_no_other_configured_mode_reaches_the_capture(array $settings): void
    {
        [, $store, $customer] = $this->checkout($settings);
        $spy = $this->bindRecordingController($this->captureAnswer());

        $this->returnFromPaypal($store, $customer);

        $this->assertSame([], $spy->calls,
            'this configuration reached the capture call. Only `sandbox` may.');
        $this->assertSame([PayPalOrderCapture::CAPTURE_DISABLED_OUTSIDE_SANDBOX], $this->refusalReasons);
        $this->assertSame(0, $this->ordersIn($store));
    }

    /** @return array<string, array{0: array<string, string>}> */
    public static function nonSandboxModes(): array
    {
        return [
            'live' => [['paypal_mode' => 'live']],
            'upper-case live' => [['paypal_mode' => 'LIVE']],
            'the word a reader reaches for instead' => [['paypal_mode' => 'production']],
            'an empty setting' => [['paypal_mode' => '']],
        ];
    }

    /**
     * A RETURN CARRYING NO PAYPAL ORDER ID ASKS PAYPAL NOTHING AND WRITES NOTHING.
     *
     * `processPayPal()` sets the `return_url` to `route('store.payment.status', $slug)`, which
     * carries no `token` of its own — PayPal is the only thing that can add one, so a return
     * without one did not come from PayPal. Before this arm such a return wrote the order anyway.
     */
    public function test_a_return_with_no_paypal_order_id_captures_nothing(): void
    {
        [, $store, $customer] = $this->checkout();
        $spy = $this->bindRecordingController($this->captureAnswer());

        $this->returnFromPaypal($store, $customer, []);

        $this->assertSame([], $spy->calls);
        $this->assertSame([PayPalOrderCapture::NO_ORDER_TO_CAPTURE], $this->refusalReasons);
        $this->assertSame(0, $this->ordersIn($store));
    }

    /**
     * `?token[]=x` REFUSES RATHER THAN RAISING. `isset()` is satisfied by an array and an array
     * reaching a `string` parameter is a TypeError — a 500 on a money path instead of a refusal.
     * The two arms above record the identical correction.
     */
    public function test_an_array_token_refuses_rather_than_raising(): void
    {
        [, $store, $customer] = $this->checkout();
        $spy = $this->bindRecordingController($this->captureAnswer());

        $response = $this->returnFromPaypal($store, $customer, ['token' => ['x']]);

        $response->assertStatus(302);
        $this->assertSame([], $spy->calls);
        $this->assertSame([PayPalOrderCapture::NO_ORDER_TO_CAPTURE], $this->refusalReasons);
        $this->assertSame(0, $this->ordersIn($store));
    }

    // =============================================================================================
    //  WHAT PAYPAL ANSWERED — SUCCESS, FAILURE AND ALREADY-CAPTURED, WITH NO PAYPAL
    // =============================================================================================

    /**
     * EVERY REFUSING ANSWER WRITES NO ORDER AND NAMES ITS OWN CAUSE.
     *
     * The causes are kept apart because they tell an operator different things to do:
     * `paypal_order_was_already_captured` means the shopper HAS paid and the first order must be
     * found, while `paypal_refused_the_capture` means nothing is known. Collapsing them would send
     * an operator the wrong way on the only case where money is at stake.
     *
     * @param  mixed  $answer
     */
    #[DataProvider('refusingAnswers')]
    public function test_a_refusing_answer_writes_no_order(string $expectedReason, $answer): void
    {
        [, $store, $customer] = $this->checkout();
        $spy = $this->bindRecordingController($answer);

        $response = $this->returnFromPaypal($store, $customer);

        $this->assertSame([[self::PAYPAL_ORDER_ID, $store->id]], $spy->calls,
            'premise: the capture WAS attempted, so what follows measures the reading of the '
            . 'answer rather than the gate above it.');
        $this->assertSame([$expectedReason], $this->refusalReasons);
        $this->assertSame(0, $this->ordersIn($store),
            'an unverified PayPal capture still wrote the order.');

        $response->assertStatus(302);
        $response->assertSessionHas('error');
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function refusingAnswers(): array
    {
        return [
            'already captured by an earlier return' => [
                PayPalOrderCapture::ORDER_ALREADY_CAPTURED,
                ['error' => [
                    'name' => 'UNPROCESSABLE_ENTITY',
                    'details' => [['issue' => 'ORDER_ALREADY_CAPTURED']],
                ]],
            ],
            'any other non-2xx envelope' => [
                PayPalOrderCapture::PROVIDER_REFUSED_THE_CAPTURE,
                ['error' => ['name' => 'INTERNAL_SERVER_ERROR']],
            ],
            'an order that is not completed' => [
                PayPalOrderCapture::ORDER_IS_NOT_COMPLETED,
                ['id' => 'x', 'status' => 'VOIDED'],
            ],
            'a completed order whose capture is pending review' => [
                PayPalOrderCapture::CAPTURE_IS_NOT_COMPLETED,
                [
                    'id' => 'x',
                    'status' => 'COMPLETED',
                    'purchase_units' => [[
                        'payments' => ['captures' => [[
                            'id' => 'CAP', 'status' => 'PENDING',
                            'amount' => ['currency_code' => 'USD', 'value' => '100.00'],
                        ]]],
                    ]],
                ],
            ],
            'a capture for the wrong amount' => [
                PayPalOrderCapture::CAPTURED_AMOUNT_DOES_NOT_MATCH,
                [
                    'id' => 'x',
                    'status' => 'COMPLETED',
                    'purchase_units' => [[
                        'payments' => ['captures' => [[
                            'id' => 'CAP', 'status' => 'COMPLETED',
                            'amount' => ['currency_code' => 'USD', 'value' => '1.00'],
                        ]]],
                    ]],
                ],
            ],
            'an answer that is not readable at all' => [
                PayPalOrderCapture::RESPONSE_IS_NOT_READABLE,
                'Error : something went wrong',
            ],
        ];
    }

    /**
     * A RAISING TRANSPORT REFUSES, AND THE LOG CARRIES THE EXCEPTION CLASS AND NOT PAYPAL'S BODY.
     *
     * `J63`, `GAP-1191`: `srmklive`'s `PayPalApiException` is constructed with PayPal's whole error
     * body, which on this rail can carry the payer's name and e-mail, and these lines render on a
     * cross-tenant operator screen.
     */
    public function test_a_raising_capture_refuses_without_logging_the_providers_body(): void
    {
        [, $store, $customer] = $this->checkout();
        $this->bindRecordingController(new \RuntimeException(
            'Error : {"payer":{"email_address":"shopper@example.test","name":"A Shopper"}}'
        ));

        $this->returnFromPaypal($store, $customer);

        $this->assertSame(0, $this->ordersIn($store),
            'default-deny: a capture call that raised must not be read as a capture.');

        $this->assertCount(1, $this->refusalReasons);
        $this->assertStringContainsString('RuntimeException', $this->refusalReasons[0],
            'the reason must name the exception CLASS, which is what separates a transport failure '
            . 'from a refusal for an operator.');
        $this->assertStringNotContainsString('shopper@example.test', $this->refusalReasons[0],
            'the provider\'s payload reached the log. `PlatformIntegrationFailureLog` settles the '
            . 'shape for this repository: the gateway and the exception class, never the message.');
    }

    // =============================================================================================
    //  SCOPE — THE ARM IS THIS GATEWAY'S AND NOBODY ELSE'S
    // =============================================================================================

    /**
     * A RETURN FOR ANOTHER PAYMENT TYPE DOES NOT ENTER THIS ARM.
     *
     * This handler is the generic return for some twenty payment methods, so an arm keyed too
     * loosely would start capturing — or refusing — payments this change never examined.
     * `stripe` is used because it reaches no provider seam in this handler at all, so the case
     * cannot itself open a socket.
     */
    public function test_a_non_paypal_return_does_not_enter_the_paypal_arm(): void
    {
        [, $store, $customer] = $this->checkout([], ['payment_type' => 'stripe']);
        $spy = $this->bindRecordingController($this->captureAnswer());

        $this->returnFromPaypal($store, $customer);

        $this->assertSame([], $spy->calls,
            'a `stripe` return reached the PayPal capture. The arm must be keyed on the stored '
            . 'checkout state\'s own payment type.');
        $this->assertSame([], $this->refusalReasons);
    }

    // =============================================================================================
    //  THE PREMISES — IS THE DOUBLE REAL, AND CAN THE SEAM REACH A LIVE HOST?
    // =============================================================================================

    /**
     * THE DOUBLE IS WHAT ANSWERS, AND NOT THE REAL CLIENT.
     *
     * Without this the whole file could be measuring a real `Srmklive\PayPal\Services\PayPal` whose
     * Guzzle transport the outbound shim cannot shadow. Two statements: the subclass is what the
     * container resolves, and `capturePaypalOrder()` on it is the recorder.
     */
    public function test_premise_the_double_is_what_answers(): void
    {
        $spy = $this->bindRecordingController($this->captureAnswer());

        $resolved = $this->app->make(PaymentController::class);

        $this->assertNotSame(PaymentController::class, $resolved::class,
            'the container handed back the REAL controller, so every case in this file would open '
            . 'a connection to PayPal.');
        $this->assertInstanceOf(PaymentController::class, $resolved);

        $reflected = new \ReflectionMethod($resolved, 'capturePaypalOrder');
        $reflected->setAccessible(true);
        $reflected->invoke($resolved, 'PROBE-ORDER', 4242);

        $this->assertSame([['PROBE-ORDER', 4242]], $spy->calls,
            'the override did not take effect, so the real seam ran and really called PayPal.');
    }

    /**
     * THE SEAM CANNOT ADDRESS THE LIVE PAYPAL HOST — ASSERTED OVER SOURCE, BECAUSE THE DOUBLE HIDES
     * IT FROM EVERY BEHAVIOURAL CASE ABOVE.
     *
     * **MEASURED IN THE INSTALLED SDK, which is what makes this the decisive statement rather than
     * a stylistic one.** `Srmklive\PayPal\Services\PayPal::setOptions()` is
     * `$this->config['api_url'] = $this->mode === 'sandbox' ? 'https://api-m.sandbox.paypal.com' :
     * 'https://api-m.paypal.com'`, and `PayPalRequest::setValidApiEnvironment()` is
     * `$this->mode = ! in_array($mode, ['sandbox', 'live']) ? 'live' : $mode` with
     * `setApiEnvironment()` defaulting to `'live'` when the mode is EMPTY. **So anything other than
     * the exact literal `sandbox` resolves to the LIVE host** — passing the store's raw
     * `paypal_mode` through would reach `api-m.paypal.com` for an unset or misspelt setting, which
     * is the owner's ruling inverted by doing nothing wrong.
     *
     * A duplicate of the arm's mode gate written inside the seam would be a guard no test could
     * reach — `GuardsGatewayReturn::recordProviderCaptureReference()` records this project's ruling
     * that *"two guards that make each other untestable are not twice as safe"*. Pinning the
     * literal is structural instead of defensive, and this is how it stays pinned.
     *
     * Keyed on the METHOD, not on a line (`CLAUDE.md` §3), and read comment-stripped, because the
     * docblock beside it names `paypal.live` while explaining its absence.
     */
    public function test_the_capture_seam_can_only_ever_address_the_sandbox_host(): void
    {
        $body = null;

        foreach ($this->methodsIn('app/Http/Controllers/PaymentController.php') as $method) {
            if ($method['name'] === 'capturePaypalOrder') {
                $body = $this->sourceWithoutCommentsIn($method['body']);
                break;
            }
        }

        $this->assertNotNull($body,
            'PaymentController::capturePaypalOrder() is gone. Either the storefront PayPal capture '
            . 'was removed — in which case GAP-483 is back and the shopper is charged nothing — or '
            . 'the transport moved somewhere this assertion no longer covers.');

        $this->assertStringContainsString('PayPalOrderCapture::SANDBOX', $body,
            'the seam no longer pins `paypal.mode` to the sandbox literal. The installed SDK '
            . 'resolves ANY other value — an empty setting included — to `api-m.paypal.com`, so '
            . 'this is the one line that keeps the transport off the live host.');

        $this->assertStringNotContainsString('paypal.live', $body,
            'the seam names a LIVE credential key. It must have no live branch at all: the owner '
            . 'reserved production PayPal to themselves.');

        $this->assertStringNotContainsString('paypal_mode', $body,
            'the seam reads the store\'s own mode setting and would therefore pass it to the SDK, '
            . 'which resolves anything but `sandbox` to the live host. The mode decides whether the '
            . 'seam is CALLED, in the arm, where a test can reach the decision.');
    }

    /**
     * AND THE CAPTURE CALL ITSELF LIVES IN EXACTLY ONE PLACE IN THIS CONTROLLER.
     *
     * A second `capturePaymentOrder(` anywhere else in this file would be a capture outside the
     * mode gate — the defect's mirror image, and the one a reviewer would most easily add while
     * "tidying". Comment-stripped: this file's own prose names the method several times.
     */
    public function test_the_capture_call_occurs_once_in_this_controller_and_inside_the_seam(): void
    {
        $source = $this->sourceWithoutComments('app/Http/Controllers/PaymentController.php');

        $this->assertSame(1, substr_count($source, 'capturePaymentOrder('),
            'the PayPal capture call appears more than once in PaymentController, so at least one '
            . 'of them is outside `capturePaypalOrder()` and therefore outside the sandbox gate.');

        $seam = null;

        foreach ($this->methodsIn('app/Http/Controllers/PaymentController.php') as $method) {
            if ($method['name'] === 'capturePaypalOrder') {
                $seam = $this->sourceWithoutCommentsIn($method['body']);
                break;
            }
        }

        $this->assertStringContainsString('capturePaymentOrder(', (string) $seam,
            'the one capture call is not in the seam, so the method a test double replaces is not '
            . 'the method that talks to PayPal and every case in this file is vacuous.');
    }

    /** Strip comments from a fragment of PHP rather than from a whole file. */
    private function sourceWithoutCommentsIn(string $php): string
    {
        $out = '';

        foreach (token_get_all('<?php ' . $php) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    }
}
