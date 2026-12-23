<?php

namespace Tests\Feature\Security;

use App\Khalti\Khalti;
use App\Models\Plan;
use App\Models\User;
use App\Services\CinetPayTransactionVerifier;
use App\Services\PlanPurchaseIntent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use MyFatoorah\Library\API\Payment\MyFatoorahPayment;
use MyFatoorah\Library\API\Payment\MyFatoorahPaymentStatus;
use Paynow\Core\InitResponse;
use Paynow\Core\StatusResponse;
use Paynow\Payments\Paynow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Srmklive\PayPal\Services\PayPal;
use Tests\Support\Payments\RecordingStripeHttpClient;
use Tests\Support\ScansPhpMethods;

/**
 * A merchant pays for the cheap plan, and comes back with the address of the dear one.
 *
 * Every provider here answers "this was paid", which is true, and never "for that plan". Five rails took the plan and
 * the coupon from the address. No provider is contacted: each client is replaced by a stand-in.
 */
class PlanIsTheOneThatWasPaidForTest extends PlanPaymentTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;

    private const RAILS = ['PayPal' => 'PAYPAL', 'Paynow' => 'Paynow', 'PowerTranz' => 'PowerTranz', 'CinetPay' => 'CinetPay', 'MyFatoorah' => 'MyFatoorah'];

    private User $merchant;

    private Plan $cheap;

    private Plan $dear;

    private int $captures = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();

        [$this->merchant] = $this->makeTenant();
        $this->cheap = $this->makePlan('10');
        $this->dear = $this->makePlan('400');
    }

    protected function tearDown(): void
    {
        RecordingStripeHttpClient::restore();

        parent::tearDown();
    }

    public static function rails(): array
    {
        return array_map(fn ($type) => [$type], self::RAILS);
    }

    #[DataProvider('rails')]
    public function test_the_price_of_the_cheap_plan_does_not_buy_the_dear_one(string $rail): void
    {
        $this->settings($rail);
        $this->makeCoupon('OTHER', 90, 5);

        $paid = $this->start($rail, $this->cheap);
        $this->comeBack($rail, $paid, $this->dear, 'OTHER');

        $order = DB::table('plan_orders')->sole();
        $this->assertSame($this->cheap->id, (int) $order->plan_id, 'the dear plan was given for the price of the cheap one');
        $this->assertSame($this->cheap->id, $this->planOf($this->merchant));
        $this->assertEqualsWithDelta(10.0, (float) $order->price, 0.005);
        $this->assertSame(0, DB::table('plan_user_coupons')->count(), 'a coupon from the address was counted');
    }

    #[DataProvider('rails')]
    public function test_an_honest_purchase_gives_its_plan_once_and_counts_its_coupon_once(string $rail): void
    {
        $this->settings($rail);
        $coupon = $this->makeCoupon('HALF', 50, 1);

        $paid = $this->start($rail, $this->dear, 'HALF');
        $this->comeBack($rail, $paid, $this->dear, 'HALF')->assertSessionHas('success');
        $this->comeBack($rail, $paid, $this->dear, 'HALF');

        $order = DB::table('plan_orders')->sole();
        $this->assertSame($this->dear->id, $this->planOf($this->merchant));
        $this->assertEqualsWithDelta(200.0, (float) $order->price, 0.005);
        $this->assertNotSame('', (string) $order->txn_id);

        $use = DB::table('plan_user_coupons')->sole();
        $this->assertSame([$coupon->id, $order->order_id], [(int) $use->coupon_id, $use->order]);

        $intent = DB::table('plan_purchase_intents')->sole();
        $this->assertSame(PlanPurchaseIntent::CONSUMED, $intent->status);
        $this->assertSame($order->id, (int) $intent->plan_order_id, 'a finished purchase is reported as money without a plan');
    }

    #[DataProvider('rails')]
    public function test_the_payment_of_somebody_else_gives_nothing(string $rail): void
    {
        $this->settings($rail);
        [$other] = $this->makeTenant();
        $before = $this->planOf($other);

        $paid = $this->start($rail, $this->dear);
        $this->comeBack($rail, $paid, $this->dear, null, $other);

        $this->assertSame($before, $this->planOf($other));
        $this->assertSame(0, DB::table('plan_orders')->count());
        $this->assertSame(PlanPurchaseIntent::PENDING, DB::table('plan_purchase_intents')->value('status'), 'a stranger spent the purchase of the buyer');
        $this->assertSame(0, $this->captures, 'PayPal took money for a purchase that gives nothing');
    }

    #[DataProvider('rails')]
    public function test_a_payment_nobody_started_here_gives_nothing(string $rail): void
    {
        $this->settings($rail);
        $before = $this->planOf($this->merchant);

        $this->comeBack($rail, 'NOT-FROM-HERE', $this->dear)->assertSessionHas('error');
        $this->assertSame(0, $this->captures, 'PayPal took money for a purchase that gives nothing');

        $this->assertSame($before, $this->planOf($this->merchant));
        $this->assertSame(0, DB::table('plan_orders')->count());
    }

    /** Two pages are open in one browser, and the older one was paid. The session knows the newer one only. */
    public function test_a_paid_myfatoorah_invoice_gives_its_own_plan_whichever_page_is_open(): void
    {
        $this->settings('MyFatoorah');

        $paid = $this->start('MyFatoorah', $this->cheap);
        $this->start('MyFatoorah', $this->dear);
        $this->assertSame($this->dear->id, session('MyFatoorahSession')['plan_id'], 'premise: the open purchase is not the dear one');

        $this->answerOfMyFatoorah($paid);
        $this->get(route('myfatoorah.call_back', ['paymentId' => 'PAY-' . $paid]))->assertSessionHas('success');

        $this->assertSame($this->cheap->id, $this->planOf($this->merchant));
        $this->assertEqualsWithDelta(10.0, (float) DB::table('plan_orders')->sole()->price, 0.005);
    }

    public function test_a_sale_for_less_than_the_plan_costs_gives_nothing(): void
    {
        $this->settings('PowerTranz');
        $before = $this->planOf($this->merchant);
        $paid = $this->start('PowerTranz', $this->dear);
        Http::fake(['staging.ptranz.com/*' => Http::response(['Approved' => true, 'IsoResponseCode' => '00', 'OrderIdentifier' => $paid, 'TotalAmount' => 1])]);

        $this->actingAs($this->merchant->fresh())->post(route('plan.get.Powertranz.status', $this->dear->id), ['SpiToken' => 'spi'])->assertSessionHas('error');

        $this->assertSame($before, $this->planOf($this->merchant));
        $this->assertSame(PlanPurchaseIntent::REFUSED, DB::table('plan_purchase_intents')->value('status'), 'nobody is told that money may have come in');
    }

    /** The money may have been taken, so what it can be found by is kept. */
    public function test_a_return_that_cannot_be_read_leaves_a_trace(): void
    {
        $this->settings('MyFatoorah');
        $this->start('MyFatoorah', $this->dear);
        $this->app->bind(MyFatoorahPaymentStatus::class, fn () => throw new \Exception('no answer'));
        Log::spy();

        $this->get(route('myfatoorah.call_back', ['paymentId' => 'PAY-77']))->assertSessionHas('error');

        Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => $message === 'Plan payment return could not be finished.' && $context['reference'] === 'PAY-77');
        $this->assertSame(0, DB::table('plan_orders')->count());
    }

    /** The same on the side of the shops, where the order is written by the page this one leads to. */
    public function test_a_myfatoorah_payment_of_another_shop_invoice_does_not_reach_the_order(): void
    {
        $this->settings('MyFatoorah');
        $session = ['slug' => 'a-shop', 'store_id' => $this->merchant->current_store];

        $this->answerOfMyFatoorah('CHEAP');
        $this->withSession(['MyFatoorahSession' => $session + ['order_id' => 'DEAR']])
            ->get(route('store.myfatoorah.call_back', ['paymentId' => 'P1']))->assertSessionHas('error');
        $this->withSession(['MyFatoorahSession' => $session])
            ->get(route('store.myfatoorah.call_back', ['paymentId' => 'P1']))->assertSessionHas('error');

        $this->withSession(['MyFatoorahSession' => $session + ['order_id' => 'CHEAP']])
            ->get(route('store.myfatoorah.call_back', ['paymentId' => 'P1']))->assertRedirect(route('store.payment.status', 'a-shop'));
    }

    #[TestWith(['PAYPAL'])]
    #[TestWith(['Paynow'])]
    #[TestWith(['MyFatoorah'])]
    public function test_a_purchase_that_cannot_be_written_down_does_not_start(string $rail): void
    {
        $this->settings($rail);
        Schema::drop('plan_purchase_intents');
        $this->standIns('X-1');

        $answer = $this->actingAs($this->merchant->fresh())->post(...$this->startOf($rail, $this->dear, null));

        $answer->assertRedirect(route('plan.index'))->assertSessionHas('error', __('Transaction Unsuccesfull'));
    }

    /** These two open the payment through a raw handle nothing can stand in for, so the order is read and not driven. */
    #[TestWith(['PowertranzPaymentController', 'planPayWithPowertranz'])]
    #[TestWith(['CinetPayController', 'planPayWithCinetpay'])]
    public function test_the_purchase_is_written_down_before_the_provider_is_called(string $controller, string $method): void
    {
        $start = implode(array_column(array_filter($this->methodsIn('app/Http/Controllers/' . $controller . '.php'), fn ($one) => $one['name'] === $method), 'body'));
        $written = strpos($start, '! $this->planPurchaseIsWrittenDown(');
        $called = strpos($start, 'curl_exec(');

        $this->assertNotFalse($written);
        $this->assertNotFalse($called, 'premise: the provider is called some other way now');
        $this->assertLessThan($called, $written);
    }

    public static function deferred(): array
    {
        return ['Benefit' => ['Benefit'], 'Flutterwave' => ['Flutterwave']];
    }

    #[DataProvider('deferred')]
    public function test_the_name_of_a_free_coupon_does_not_open_a_switched_off_gateway(string $gateway): void
    {
        $this->seedSuperAdminCurrency('USD', ['benefit_secret_key' => 'not-a-key', 'flutterwave_secret_key' => 'not-a-key']);
        $this->makeCoupon('ALLOFF', 100, 5);
        $before = $this->planOf($this->merchant);

        $this->actingAs($this->merchant->fresh())->get($gateway === 'Benefit'
            ? route('benefit.call_back', ['plan_id' => $this->dear->id, 'tap_id' => 'chg_1', 'coupon' => 'ALLOFF'])
            : route('plan.flaterwave', ['txref' => 'F-1', 'plan_id' => Crypt::encrypt($this->dear->id), 'coupon' => 'ALLOFF']))
            ->assertSessionHas('error', __('This payment method is not available for paid plans. Please choose another method.'));

        $this->assertSame($before, $this->planOf($this->merchant));
        $this->assertSame(0, DB::table('plan_orders')->count());
    }

    public function test_a_used_up_coupon_gives_no_discount_to_whoever_still_knows_its_name(): void
    {
        $this->seedSuperAdminCurrency('USD', ['khalti_secret_key' => 'not-a-key']);
        $asked = [];
        $this->app->instance(Khalti::class, new class($asked) extends Khalti {
            public function __construct(private array &$asked) {}

            public function verifyPayment($secret, $token, $amount)
            {
                $this->asked[] = $amount;

                return ['status_code' => 200, 'data' => ['idx' => 'k', 'amount' => 20000]];
            }
        });

        $coupon = $this->makeCoupon('HALF', 50, 1);
        $back = ['plan_id' => Crypt::encrypt($this->dear->id), 'coupon_code' => 'HALF', 'payload' => ['token' => 'k-1']];
        $this->actingAs($this->merchant->fresh());

        // Never started with the coupon, and it is used up: the full price is asked for.
        $coupon->is_active = 0;
        $coupon->save();
        $this->post(route('plan.get.khalti.status'), $back);
        $this->assertSame([40000], $asked);
        $this->assertSame(0, DB::table('plan_orders')->count());

        // Started while it was good, used up while paying: honoured, as before.
        $coupon->is_active = 1;
        $coupon->save();
        $this->post(route('pay.khalti.payment'), ['plan_id' => Crypt::encrypt($this->dear->id), 'coupon_code' => 'HALF']);
        $coupon->is_active = 0;
        $coupon->save();
        $this->post(route('plan.get.khalti.status'), $back);
        $this->assertSame([40000, 20000], $asked);
        $this->assertEqualsWithDelta(200.0, (float) DB::table('plan_orders')->sole()->price, 0.005);

        // That discount is spent: another payment in the same session costs the full price.
        $this->post(route('plan.get.khalti.status'), ['payload' => ['token' => 'k-2']] + $back);
        $this->assertSame([40000, 20000, 40000], $asked);
        $this->assertSame(1, DB::table('plan_orders')->count());
    }

    public static function currencies(): array
    {
        return ['cents are rounded, not cut' => ['USD', '19.99', 1999], 'no smaller unit' => ['XOF', '5000', 5000], 'a thousand fils' => ['KWD', '12.5', 12500]];
    }

    #[DataProvider('currencies')]
    public function test_stripe_is_asked_for_the_price_of_the_plan(string $currency, string $price, int $units): void
    {
        $this->seedSuperAdminCurrency($currency, ['stripe_secret_key' => 'not-a-key']);
        $stripe = RecordingStripeHttpClient::install(fn () => [json_encode([
            'id' => 'ch_1', 'object' => 'charge', 'amount_refunded' => 0, 'failure_code' => null, 'paid' => true,
            'captured' => true, 'status' => 'succeeded', 'balance_transaction' => 'txn_1',
        ]), 200, []]);
        $plan = $this->makePlan($price);

        $this->actingAs($this->merchant->fresh())
            ->post(route('stripe.payment'), ['plan_id' => Crypt::encrypt($plan->id), 'stripeToken' => 'tok', 'name' => 'A']);

        $this->assertCount(1, $stripe->requests);
        $this->assertSame($units, $stripe->requests[0]['params']['amount']);
        $this->assertSame($plan->id, $this->planOf($this->merchant));
    }

    private function settings(string $rail): void
    {
        $this->seedSuperAdminCurrency($rail === 'CinetPay' ? 'XOF' : 'USD', [
            'paypal_mode' => 'sandbox', 'paypal_client_id' => 'x', 'paypal_secret_key' => 'x',
            'paynow_mode' => 'production', 'paynow_pay_integration_id' => 'x', 'paynow_pay_integration_key' => 'x',
            'powertranz_mode' => 'sandbox', 'powertranz_pay_merchant_id' => 'x', 'powertranz_pay_processing_password' => 'x',
            'cinet_pay_site_id' => 'x', 'cinet_pay_api_key' => 'x', 'myfatoorah_pay_api_key' => 'x',
        ]);
    }

    /** Starts a purchase, and answers with the name the provider knows it by. */
    private function start(string $rail, Plan $plan, ?string $coupon = null): string
    {
        // These two send the start through a raw handle of their own, so what it writes down is written here.
        if (in_array($rail, ['PowerTranz', 'CinetPay'], true)) {
            $coupon = $coupon ? DB::table('plan_coupons')->where('code', $coupon)->first() : null;

            return (string) PlanPurchaseIntent::create([
                'provider' => $rail, 'reference' => 'REF' . $plan->id, 'user_id' => $this->merchant->id, 'plan_id' => $plan->id,
                'coupon_id' => $coupon?->id, 'coupon_code' => $coupon?->code,
                'expected_amount' => (string) $plan->price, 'currency' => $rail === 'CinetPay' ? 'XOF' : 'USD',
            ]);
        }

        $this->standIns('PP-' . $plan->id);
        $answer = $this->actingAs($this->merchant->fresh())->post(...$this->startOf($rail, $plan, $coupon));
        $this->assertSame('https://pay.invalid/here', $answer->headers->get('Location'), 'premise: the payment page was not opened: ' . session('error'));

        return DB::table('plan_purchase_intents')->where('provider', $rail)->where('plan_id', $plan->id)->sole()->reference;
    }

    private function startOf(string $rail, Plan $plan, ?string $coupon): array
    {
        $form = ['plan_id' => Crypt::encrypt($plan->id), 'coupon' => $coupon];

        return match ($rail) {
            'PAYPAL' => [route('paypal.payment'), $form],
            'Paynow' => [route('plan.pay.with.Paynow'), $form],
            'MyFatoorah' => [route('plan.pay.with.myfatoorah'), $form],
        };
    }

    /** The clients of the providers. Each of them says that `$paid` was paid, whoever asks. */
    private function standIns(string $paid): void
    {
        $this->app->bind(PayPal::class, fn () => new class($paid, $this->captures) {
            public function __construct(private string $paid, private int &$captures) {}

            public function setApiCredentials($credentials) {}

            public function getAccessToken() {}

            public function createOrder($order)
            {
                return ['id' => $this->paid, 'links' => [['rel' => 'approve', 'href' => 'https://pay.invalid/here']]];
            }

            public function capturePaymentOrder($order)
            {
                $this->captures++;

                return ['id' => $order, 'status' => 'COMPLETED'];
            }
        });

        $this->app->bind(Paynow::class, fn () => new class($paid) extends Paynow {
            public function __construct(private string $paid) {}

            public function createPayment($ref, $authEmail)
            {
                return new class {
                    public function add($item, $amount) {}
                };
            }

            public function send($payment)
            {
                return new InitResponse(['status' => 'Ok', 'browserurl' => 'https://pay.invalid/here', 'pollurl' => 'poll']);
            }

            public function pollTransaction($url)
            {
                return new StatusResponse(['reference' => $this->paid, 'status' => 'Paid']);
            }
        });

        $this->app->bind(MyFatoorahPayment::class, fn () => new class {
            public function getInvoiceURL(...$arguments)
            {
                return ['invoiceURL' => 'https://pay.invalid/here'];
            }
        });

        $this->app->instance(CinetPayTransactionVerifier::class, new class extends CinetPayTransactionVerifier {
            public function check(array $payload)
            {
                return json_encode(['code' => '00']);
            }
        });

        $this->answerOfMyFatoorah($paid);
    }

    /** The library's own comparison runs; only the call to MyFatoorah is replaced. */
    private function answerOfMyFatoorah(string $order): void
    {
        $this->app->bind(MyFatoorahPaymentStatus::class, fn () => new class($order) extends MyFatoorahPaymentStatus {
            public function __construct(private string $order) {}

            public function callAPI($url, $postFields = null, $orderId = null, $function = null)
            {
                return json_decode(json_encode(['Data' => [
                    'CustomerReference' => $this->order, 'InvoiceStatus' => 'Paid', 'InvoiceDisplayValue' => '10.000 USD',
                    'InvoiceTransactions' => [['TransactionStatus' => 'Succss']],
                ]]));
            }

            public static function log($message) {}
        });
    }

    private function comeBack(string $rail, string $paid, Plan $named, ?string $coupon = null, ?User $who = null)
    {
        $this->standIns($paid);
        $code = $coupon ? ['coupon_code' => $coupon, 'coupon' => $coupon, 'coupon_id' => DB::table('plan_coupons')->where('code', $coupon)->value('id')] : [];
        $test = $this->actingAs(($who ?? $this->merchant)->fresh());

        if ($rail === 'PowerTranz') {
            Http::fake(['staging.ptranz.com/*' => Http::response(['Approved' => true, 'IsoResponseCode' => '00', 'OrderIdentifier' => $paid])]);
        }

        return match ($rail) {
            'PAYPAL' => $test->get(route('plan.get.payment.status', [$named->id, 400, 'token' => $paid] + $code)),
            'Paynow' => $test->withSession(['pollUrl' => 'poll'])->get(route('plan.get.Paynow.status', [$named->id, 'order_id' => 'CHOSEN'] + $code)),
            'PowerTranz' => $test->post(route('plan.get.Powertranz.status', [$named->id] + $code), ['SpiToken' => 'spi']),
            'CinetPay' => $test->get(route('plan.cinetpay.return', ['transaction_id' => $paid, 'plan_id' => $named->id] + $code)),
            'MyFatoorah' => $test->withSession(['MyFatoorahSession' => ['order_id' => $paid, 'plan_id' => $named->id, 'price' => 400, 'coupon' => $coupon]])
                ->get(route('myfatoorah.call_back', ['paymentId' => 'PAY-' . $paid])),
        };
    }

    private function planOf(User $user): ?int
    {
        $plan = DB::table('users')->where('id', $user->id)->value('plan_id');

        return $plan === null ? null : (int) $plan;
    }
}
