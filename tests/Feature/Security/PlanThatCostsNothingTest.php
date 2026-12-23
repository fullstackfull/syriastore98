<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\Concerns\GuardsPlanActivation;
use App\Models\Plan;
use App\Models\PlanCoupon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Midtrans\MT_Tests;
use Mollie\Api\MollieApiClient;
use Mollie\Api\Resources\Payment;
use Tests\Support\ScansPhpMethods;

require_once __DIR__ . '/../../Support/Midtrans/MT_Tests.php';

/**
 * A plan that costs nothing, because a coupon takes all of its price off, is given without a gateway.
 *
 * Before 2026-12-22 four of these doors gave the plan without counting the coupon, so a coupon meant for one merchant
 * served any number of them; twelve others wrote a column that does not exist and always failed; and Midtrans gave the
 * plan as soon as its payment page was opened.
 */
class PlanThatCostsNothingTest extends PlanPaymentTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;

    /** Settings that a door reads before it looks at the price. The gateways themselves are never called. */
    private const SETTINGS = [
        'midtrans_secret_key' => 'x', 'benefit_secret_key' => 'x',
        'aamarpay_store_id' => 'x', 'aamarpay_signature_key' => 'x', 'aamarpay_description' => 'x',
        'paytr_merchant_id' => 'x', 'paytr_merchant_key' => 'x', 'paytr_salt_key' => 'x',
    ];

    /** Route => [field the coupon is sent in, what the order says about the gateway]. */
    private const DOORS = [
        'stripe.payment' => ['coupon', 'STRIPE'],
        'plan.pay.with.paytm' => ['coupon', 'Paytm'],
        'pay.khalti.payment' => ['coupon_code', 'Khalti'],
        'pay.midtrans.payment' => ['coupon', 'Midtrans'],
        'plan.pay.with.mercado' => ['coupon', 'Mercado'],
        'plan.pay.with.skrill' => ['coupon', 'Skrill'],
        'plan.pay.with.paystack' => ['coupon', 'Paystack'],
        'plan.pay.with.razorpay' => ['coupon', 'Razorpay'],
        'plan.pay.with.paymentwall' => ['coupon', 'Manually'],
        'plan.pay.with.mollie' => ['coupon', 'Mollie'],
        'coingate.prepare.plan' => ['coupon', 'coingate'],
        'benefit.initiate' => ['coupon', 'Benefit'],
        'cashfree.payment' => ['coupon', 'Cashfree'],
        'pay.aamarpay.payment' => ['coupon', 'Aamarpay'],
        'pay.yookassa.payment' => ['coupon', 'Cashfree'],
        'plan.pay.with.paytr' => ['coupon', 'Paytr'],
        'flutterwave.payment' => ['coupon', 'Flutterwave'],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->seedSuperAdminCurrency('USD', self::SETTINGS);
        $this->enableProvider('paymentwall');
        $this->enableProvider('yookassa');
    }

    protected function tearDown(): void
    {
        MT_Tests::reset();

        parent::tearDown();
    }

    public static function doors(): array
    {
        return array_combine(array_keys(self::DOORS), array_map(fn ($route) => [$route], array_keys(self::DOORS)));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('doors')]
    public function test_the_plan_the_order_and_the_use_are_written_together(string $route): void
    {
        // 29, because 29 - 29 / 100 * 100 is not 0 but 0.000000000000004.
        $plan = $this->makePlan('29');
        $coupon = $this->makeCoupon('ALLOFF', 100, 1);
        [$first] = $this->makeTenant();
        [$second] = $this->makeTenant();

        $this->buy($route, $first, $plan, 'ALLOFF');

        $this->assertSame($plan->id, $this->planOf($first), 'The plan was not given.');
        $orders = DB::table('plan_orders')->where('user_id', $first->id)->get();
        $uses = DB::table('plan_user_coupons')->where('coupon_id', $coupon->id)->get();
        $this->assertCount(1, $orders);
        $this->assertCount(1, $uses);
        $this->assertSame($orders[0]->order_id, $uses[0]->order, 'The use does not name the order it belongs to.');
        $this->assertSame(self::DOORS[$route][1], $orders[0]->payment_type);
        $this->assertEquals(0, $orders[0]->price);
        $this->assertEquals(0, DB::table('plan_coupons')->where('id', $coupon->id)->value('is_active'));

        $before = $this->planOf($second);
        $said = $this->buy($route, $second, $plan, 'ALLOFF');

        $this->assertStringContainsString('invalid or has expired', $said);
        $this->assertSame($before, $this->planOf($second), 'A second merchant used a coupon meant for one.');
        $this->assertSame(1, DB::table('plan_orders')->count());
        $this->assertSame(1, DB::table('plan_user_coupons')->count());
    }

    /** The coupon has a use left when this merchant asks, and none when the plan is written. */
    #[\PHPUnit\Framework\Attributes\DataProvider('doors')]
    public function test_a_coupon_used_up_by_somebody_else_meanwhile_gives_nothing(string $route): void
    {
        $plan = $this->makePlan('30');
        $coupon = $this->makeCoupon('ALLOFF', 100, 1);
        [$merchant] = $this->makeTenant();
        [$rival] = $this->makeTenant();
        $before = $this->planOf($merchant);

        $done = false;
        DB::connection()->beforeStartingTransaction(function () use (&$done, $coupon, $rival): void {
            if (! $done) {
                $done = true;
                DB::table('plan_user_coupons')->insert(['user_id' => $rival->id, 'coupon_id' => $coupon->id, 'order' => 'RIVAL', 'created_at' => now(), 'updated_at' => now()]);
            }
        });

        $said = $this->buy($route, $merchant, $plan, 'ALLOFF');

        $this->assertTrue($done, 'Nobody came in between: the door wrote without a transaction.');
        $this->assertStringContainsString('This coupon code has expired.', $said);
        $this->assertSame($before, $this->planOf($merchant));
        $this->assertSame(0, DB::table('plan_orders')->count());
        $this->assertSame(1, DB::table('plan_user_coupons')->count());
    }

    /** One use more than allowed is on record already, from the time when nothing counted. */
    #[\PHPUnit\Framework\Attributes\DataProvider('doors')]
    public function test_a_coupon_over_its_limit_is_refused_like_one_at_its_limit(string $route): void
    {
        $plan = $this->makePlan('30');
        $coupon = $this->makeCoupon('ALLOFF', 100, 1);
        [$merchant] = $this->makeTenant();
        $before = $this->planOf($merchant);
        foreach (['A', 'B'] as $order) {
            DB::table('plan_user_coupons')->insert(['user_id' => $merchant->id, 'coupon_id' => $coupon->id, 'order' => $order, 'created_at' => now(), 'updated_at' => now()]);
        }

        $this->assertStringContainsString('This coupon code has expired.', $this->buy($route, $merchant, $plan, 'ALLOFF'));
        $this->assertSame($before, $this->planOf($merchant));
        $this->assertSame(0, DB::table('plan_orders')->count());
    }

    public function test_opening_the_midtrans_page_gives_no_plan_and_uses_no_coupon(): void
    {
        $this->enableProvider('midtrans');
        MT_Tests::$stubHttp = true;
        MT_Tests::$stubHttpResponse = json_encode(['token' => 'snap']);
        MT_Tests::$stubHttpStatus = ['http_code' => 201];
        $plan = $this->makePlan('30');
        $coupon = $this->makeCoupon('HALF', 50, 1);
        [$merchant] = $this->makeTenant();
        $before = $this->planOf($merchant);

        $this->buy('pay.midtrans.payment', $merchant, $plan, 'HALF');

        $this->assertSame('pending', DB::table('plan_orders')->where('user_id', $merchant->id)->value('payment_status'), 'The payment page was not opened.');
        $this->assertSame($before, $this->planOf($merchant), 'The plan was given before anything was paid.');
        $this->assertSame(0, DB::table('plan_user_coupons')->where('coupon_id', $coupon->id)->count());
    }

    /** Its way back is switched off as shipped, so a payment could not be matched to a plan. */
    public function test_midtrans_takes_no_money_that_it_could_not_give_a_plan_for(): void
    {
        [$merchant] = $this->makeTenant();
        $before = $this->planOf($merchant);

        $this->actingAs($merchant->fresh())
            ->post(route('pay.midtrans.payment'), ['plan_id' => Crypt::encrypt($this->makePlan('30')->id)])
            ->assertForbidden();

        $this->assertSame($before, $this->planOf($merchant));
        $this->assertSame(0, DB::table('plan_orders')->count());
    }

    /** The coupon was used up while this merchant was paying. The money is there, so the plan is given. */
    public function test_a_paid_mollie_purchase_gets_its_plan_and_counts_its_coupon_once(): void
    {
        $payment = null;
        $payments = new class($payment) {
            public function __construct(public ?Payment &$payment) {}

            public function create(array $asked): Payment
            {
                $this->payment = new Payment(app(MollieApiClient::class));
                $this->payment->id = 'tr_test';
                $this->payment->status = 'open';
                $this->payment->amount = (object) $asked['amount'];
                $this->payment->_links = (object) ['checkout' => (object) ['href' => 'https://example.test/pay']];

                return $this->payment;
            }

            public function get(): Payment
            {
                $this->payment->status = 'paid';
                $this->payment->paidAt = now()->toIso8601String();

                return $this->payment;
            }
        };
        $client = $this->createStub(MollieApiClient::class);
        $client->payments = $payments;
        $this->app->instance(MollieApiClient::class, $client);
        DB::table('settings')->insert(['name' => 'mollie_api_key', 'value' => 'x', 'created_by' => User::where('type', 'super admin')->value('id'), 'store_id' => DB::table('settings')->where('name', 'CURRENCY_NAME')->value('store_id')]);

        $plan = $this->makePlan('30');
        $coupon = $this->makeCoupon('HALF', 50, 1);
        [$merchant] = $this->makeTenant();
        [$rival] = $this->makeTenant();

        $started = $this->actingAs($merchant->fresh())->post(route('plan.pay.with.mollie'), ['plan_id' => Crypt::encrypt($plan->id), 'coupon' => 'HALF']);
        $started->assertRedirect('https://example.test/pay');
        $this->assertSame(0, DB::table('plan_user_coupons')->count(), 'The coupon was counted before anything was paid.');

        DB::table('plan_user_coupons')->insert(['user_id' => $rival->id, 'coupon_id' => $coupon->id, 'order' => 'RIVAL', 'created_at' => now(), 'updated_at' => now()]);
        $coupon->is_active = 0;
        $coupon->save();

        $this->get(route('plan.mollie', [Crypt::encrypt($plan->id), 'coupon_id' => 'HALF']))->assertSessionHas('success');

        $this->assertSame($plan->id, $this->planOf($merchant), 'The merchant paid and got nothing.');
        $order = DB::table('plan_orders')->where('user_id', $merchant->id)->sole();
        $this->assertSame([$order->order_id], DB::table('plan_user_coupons')->where('user_id', $merchant->id)->pluck('order')->all());
    }

    /**
     * Every method that gives a plan where no money came in does it through the shared step. The others give it for
     * a payment that was confirmed, or give the plan that everybody has.
     */
    public function test_every_free_plan_goes_through_the_shared_step(): void
    {
        $found = [];

        foreach ($this->methodsNaming(['->assignPlan(']) as $method => $body) {
            if (preg_match('/if\s*\(\$(price|get_amount)\s*<=\s*0\)/', $body)) {
                $found[$method] = str_contains($body, 'activatePlanWithoutPayment(');
            }
            $this->assertDoesNotMatchRegularExpression('/->plan\s*=(?!=)/', $body, $method . ' writes users.plan, which does not exist.');
        }

        // Paytabs has no coupon to count: it empties the coupon field first.
        $this->assertFalse($found['PaytabsController::PaytabsPaymentPrepare'] ?? null);
        unset($found['PaytabsController::PaytabsPaymentPrepare']);
        $this->assertCount(count(self::DOORS), $found);
        $this->assertSame([], array_keys(array_filter($found, fn (bool $shared) => ! $shared)));
    }

    /** Opening a payment page is no purchase: only assignPlan() writes which plan somebody has. */
    public function test_no_payment_page_writes_the_plan_of_its_visitor(): void
    {
        $writers = [];

        foreach ($this->methodsNaming(['plan_id = ']) as $method => $body) {
            if (preg_match('/\$(user|authuser|objUser)->plan_id\s*=(?!=)/', $body)) {
                $writers[] = $method;
            }
        }

        $this->assertSame(['UserController::store'], $writers, 'Only a new staff account is written there.');
    }

    public function test_a_coupon_that_takes_all_of_the_price_off_leaves_exactly_nothing(): void
    {
        $door = new class {
            use GuardsPlanActivation { planPriceAfterCoupon as public; }
        };
        $left = function (float|string $price, float $discount) use ($door): float {
            return $door->planPriceAfterCoupon((new Plan)->forceFill(['price' => $price]), (new PlanCoupon)->forceFill(['discount' => $discount]));
        };

        foreach (range(1, 1000) as $price) {
            $this->assertSame(0.0, $left((string) $price, 100), "A plan of {$price}");
        }

        $this->assertSame(0.01, round($left('1', 99), 2));
        $this->assertSame(99.99 - 99.99 / 100 * 25, $left('99.99', 25), 'An amount that has to be paid changed.');
    }

    private function buy(string $route, User $merchant, Plan $plan, string $code): string
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        [$field] = self::DOORS[$route];
        $id = Crypt::encrypt($plan->id);
        $url = $route === 'plan.pay.with.paymentwall' ? route($route, $id) : route($route);
        $response = $this->actingAs($merchant->fresh())->post($url, ['plan_id' => $id, 'total_price' => '0', $field => $code]);
        $this->assertLessThan(500, $response->status(), $route . ' failed: ' . mb_substr($response->getContent(), 0, 300));

        return $this->whatItSaid($response);
    }

    private function whatItSaid(TestResponse $response): string
    {
        return implode(' ', array_filter([session('success'), session('error'), $response->isRedirect() ? '' : (string) $response->getContent()]));
    }

    private function planOf(User $user): int
    {
        return (int) DB::table('users')->where('id', $user->id)->value('plan_id');
    }
}
