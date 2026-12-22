<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\Concerns\GuardsPlanActivation;
use App\Models\PlanUserCoupon;
use App\Payments\RetiredGateways;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\Support\ScansPhpMethods;

/**
 * No merchant may be sent to pay for a plan that the platform will then not give.
 *
 * `payments.plan_activation` switches off the way back from 26 gateways, because a forged return could give a plan
 * for nothing. Until 2026-12-22 the way there stayed open: an operator who turned such a gateway on had it offered on
 * the plan page, the merchant paid, and the return answered 403.
 *
 * The starts are read, not driven: without the refusal each of them would call its gateway.
 */
class PlanPaymentThatGivesNoPlanTest extends PlanPaymentTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;

    public function test_every_switched_off_gateway_refuses_at_the_start_and_on_the_way_back(): void
    {
        $refusing = [];

        foreach ($this->methodsNaming(['assertPlanActivationEnabled(']) as $method => $body) {
            preg_match_all("/assertPlanActivationEnabled\(\s*'(\w+)'/", $body, $providers);
            foreach (array_unique($providers[1]) as $provider) {
                $refusing[$provider][$method] = $body;
            }
        }

        foreach (array_keys((array) config('payments.plan_activation')) as $provider) {
            // Retired before the switch is looked at, and its package is not installed.
            if ($provider === 'payhere') {
                $this->assertTrue(RetiredGateways::isRetired($provider));

                continue;
            }

            // PaymentWall charges the card in the same request that gives the plan.
            $this->assertCount($provider === 'paymentwall' ? 1 : 2, $refusing[$provider] ?? [], "{$provider}: the start and the way back.");
        }
    }

    public function test_the_refusal_stands_before_everything_that_reaches_a_gateway(): void
    {
        $outbound = '/curl_(init|exec)\(|Http::|new (\\\\?\w+\\\\)*(Client|SkrillRequest|SkrillClient|paypage|Easebuzz|SslCommerzNotification)\(|'
            . 'CoinGate::|CheckoutFormInitialize::create\(|Snap::|MercadoPago\\\\|new Preference\(/';
        $starts = 0;

        foreach ($this->methodsNaming(['assertPlanActivationEnabled(']) as $method => $body) {
            if (! preg_match($outbound, $body, $call, PREG_OFFSET_CAPTURE)) {
                continue;
            }

            $starts++;
            $this->assertLessThan($call[0][1], strpos($body, 'assertPlanActivationEnabled('), "{$method} calls {$call[0][0]} first.");
        }

        $this->assertGreaterThan(15, $starts, 'Too few starts were recognised for this to mean anything.');
    }

    public function test_the_plan_page_offers_only_gateways_that_give_the_plan(): void
    {
        $providers = array_diff(array_keys((array) config('payments.plan_activation')), RetiredGateways::all());
        $settings = ['is_stripe_enabled' => 'on', 'is_bank_transfer_enabled' => 'on'];
        foreach ($providers as $provider) {
            $settings['is_' . ($provider === 'senangpay' ? 'Senangpay' : $provider) . '_enabled'] = 'on';
        }

        $door = new class {
            use GuardsPlanActivation { withoutSwitchedOffPlanGateways as public; }
        };
        $offered = fn (): array => array_keys(array_filter($door->withoutSwitchedOffPlanGateways($settings), fn ($is) => $is === 'on'));

        $this->assertSame(['is_stripe_enabled', 'is_bank_transfer_enabled'], $offered());

        $this->enableProvider('senangpay');
        $this->assertSame(['is_stripe_enabled', 'is_bank_transfer_enabled', 'is_Senangpay_enabled'], $offered());
    }

    public function test_a_plan_page_with_no_other_gateway_says_so(): void
    {
        $this->seedSuperAdminCurrency('USD', ['is_razorpay_enabled' => 'on', 'razorpay_public_key' => 'x', 'razorpay_secret_key' => 'x']);
        [$merchant] = $this->makeTenant();
        $plan = $this->makePlan('30');
        $plan->duration = 'Month';
        $plan->save();
        $page = route('stripe', Crypt::encrypt($plan->id));

        $this->actingAs($merchant->fresh())->get($page)
            ->assertRedirect(route('plan.index'))
            ->assertSessionHas('error', 'The admin has not set the payment method. ');

        $this->enableProvider('razorpay');
        $this->get($page)->assertOk()->assertSee('razorpay_payment');
    }

    /** The code of a used-up coupon comes back from a hidden field of the card form. */
    public function test_the_card_form_takes_no_used_up_coupon(): void
    {
        $this->seedSuperAdminCurrency('USD');
        $plan = $this->makePlan('30');
        $coupon = $this->makeCoupon('NINETY', 90, 1);
        [$merchant] = $this->makeTenant();
        $pay = function (?string $code) use ($merchant, $plan): string {
            // Without a login for the gateway the handler stops before it calls anybody.
            $this->actingAs($merchant->fresh())->post(route('plan.get.authorizenet.status'), [
                'data' => json_encode(['id' => $plan->id, 'coupon_code' => $code]), 'cardNumber' => '', 'year' => '', 'month' => '', 'cvv' => '',
            ]);

            return (string) session('error');
        };

        $this->assertSame('something Went wrong!', $pay('NINETY'), 'A coupon with a use left goes on to the payment.');
        (new PlanUserCoupon)->forceFill(['user_id' => $merchant->id, 'coupon_id' => $coupon->id, 'order' => 'A'])->save();
        $this->assertSame('This coupon code has expired.', $pay('NINETY'));
        $coupon->is_active = 0;
        $coupon->save();
        $this->assertSame('This coupon code is invalid or has expired.', $pay('NINETY'));
        $this->assertSame('something Went wrong!', $pay(null));

        $this->assertStringContainsString('planCouponRefusal(', $this->methodsNaming(['serverOwnedPlanPrice('])['CyberSourceController::planPayWithCyberSourceData']);
    }

    /**
     * A used-up coupon is refused, never ignored. Only a way back may go on: there the money has been paid already.
     */
    public function test_no_start_charges_the_full_price_for_a_used_up_coupon(): void
    {
        $silent = array_keys($this->methodsNaming(["\$res_data['error'] = __('This coupon code has expired.')"]));
        $this->assertSame([], $silent);

        $equal = [];
        foreach ($this->methodsNaming(['$coupons->limit == ']) as $method => $body) {
            $equal[] = $method;
        }
        sort($equal);
        // Flutterwave refuses every paid plan before it comes to its coupon (D-33).
        $this->assertSame(['FlutterwaveController::getPaymentStatus'], $equal, 'A limit that has been passed is not equal to the number of uses.');

        // 7 - 7 / 100 * 100 is -0.0000000000000009, which is no discount above 100 %.
        foreach ($this->methodsNaming(['$price = $plan->price;']) as $method => $body) {
            if (preg_match('/if \(\$price < 0\)/', $body)) {
                $this->assertContains($method, ['KhaltiPaymnetController::planPayWithKhalti', 'KhaltiPaymnetController::planGetKhaltiStatus']);
            }
        }
    }
}
