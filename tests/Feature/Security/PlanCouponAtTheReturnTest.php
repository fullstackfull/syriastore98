<?php

namespace Tests\Feature\Security;

use App\Khalti\Khalti;
use App\Models\Plan;
use App\Models\User;
use App\Services\PlanPurchaseIntent;
use App\Xendit\ApiRequestor;
use App\Xendit\HttpClient\ClientInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * A merchant who has paid the discounted price of a plan comes back from the gateway.
 *
 * Until 2026-12-22 three of these doors looked at the coupon again and refused it when somebody else had taken its last
 * use in the meantime: the money was gone and there was no plan. Xendit counted the coupon that its own address named,
 * not the one the price was made with, so any other coupon could be used up from there.
 */
class PlanCouponAtTheReturnTest extends PlanPaymentTestCase
{
    use RefreshDatabase;

    private User $merchant;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedSuperAdminCurrency('USD', ['Xendit_api_key' => 'not-a-key', 'khalti_secret_key' => 'not-a-key']);
        foreach (['coingate', 'paytabs', 'esewa', 'sofort'] as $gateway) {
            $this->enableProvider($gateway);
        }
        [$this->merchant] = $this->makeTenant();
        $this->plan = $this->makePlan('400');
    }

    public static function doors(): array
    {
        return array_combine($doors = ['CoinGate', 'PayTabs', 'Khalti', 'eSewa', 'Sofort', 'Xendit'], array_map(fn ($door) => [$door], $doors));
    }

    #[DataProvider('doors')]
    public function test_a_coupon_used_up_while_the_merchant_was_paying_refuses_nothing(string $door): void
    {
        $coupon = $this->makeCoupon('HALF', 50, 1);
        [$rival] = $this->makeTenant();
        DB::table('plan_user_coupons')->insert(['user_id' => $rival->id, 'coupon_id' => $coupon->id, 'order' => 'RIVAL', 'created_at' => now(), 'updated_at' => now()]);
        $coupon->is_active = 0;
        $coupon->save();

        if ($door === 'Khalti') {
            // It names the coupon on the way back only, so the start has to remember it: `PlanIsTheOneThatWasPaidForTest`.
            $this->withSession(['started_plan_coupon' => [$this->plan->id => 'HALF']]);
        }

        $this->comeBack($door);

        $this->assertPaid($door);
        $this->assertSame(2, DB::table('plan_user_coupons')->where('coupon_id', $coupon->id)->count(), $door . ' did not count the use');
    }

    #[DataProvider('doors')]
    public function test_a_use_is_counted_once_and_names_its_order(string $door): void
    {
        $coupon = $this->makeCoupon('HALF', 50, 1);

        $this->comeBack($door);

        $this->assertPaid($door);
        $use = DB::table('plan_user_coupons')->sole();
        $this->assertEquals([$this->merchant->id, $coupon->id], [$use->user_id, $use->coupon_id]);
        $this->assertSame(DB::table('plan_orders')->value('order_id'), $use->order);
        $this->assertEquals(0, DB::table('plan_coupons')->where('id', $coupon->id)->value('is_active'));
    }

    public function test_xendit_counts_the_coupon_that_was_paid_with_and_not_the_one_in_the_address(): void
    {
        $this->makeCoupon('HALF', 50, 5);
        $other = $this->makeCoupon('OTHER', 90, 1);

        $this->comeBack('Xendit', ['coupon_id' => $other->id, 'coupon' => 'OTHER']);

        $this->assertPaid('Xendit');
        $this->assertSame(0, DB::table('plan_user_coupons')->where('coupon_id', $other->id)->count());
        $this->assertEquals(1, DB::table('plan_coupons')->where('id', $other->id)->value('is_active'));
    }

    private function assertPaid(string $door): void
    {
        $order = DB::table('plan_orders')->where('user_id', $this->merchant->id)->first();

        $this->assertNotNull($order, $door . ' took the money and gave no plan: ' . session('error'));
        $this->assertEqualsWithDelta(200.0, (float) $order->price, 0.005);
        $this->assertSame($this->plan->id, (int) DB::table('users')->where('id', $this->merchant->id)->value('plan_id'));
    }

    private function comeBack(string $door, array $address = []): void
    {
        $id = $this->plan->id;
        $test = $this->actingAs($this->merchant->fresh());

        match ($door) {
            'CoinGate' => $test->get(route('coingate.coingate.callback', ['plan_id' => $id, 'coupon' => 'HALF'])),
            'PayTabs' => $this->paidWithPaytabs($id),
            'Khalti' => $this->paidWithKhalti($id),
            'eSewa' => $test->get(route('plan.esewa.payment.success', ['plan_id' => $id, 'plan' => $id, 'amount' => 200, 'status' => 'success', 'coupon_code' => 'HALF'])),
            'Sofort' => $test->get(route('plan.payment.success', ['plan_id' => Crypt::encrypt(Crypt::encrypt((string) $id)), 'plan' => $id, 'amount' => 200, 'coupon_code' => 'HALF'])),
            'Xendit' => $this->paidWithXendit($id, $address),
        };
    }

    private function paidWithPaytabs(int $id): void
    {
        Http::fake(['*' => Http::response(['payment_result' => ['response_status' => 'A', 'response_message' => 'Authorised']])]);

        $this->get(route('plan.paytabs.callback', ['plan_id' => $id, 'respMessage' => 'Authorised', 'order_id' => 'PT-1', 'coupon' => 'HALF']));
    }

    private function paidWithKhalti(int $id): void
    {
        $this->app->instance(Khalti::class, new class extends Khalti {
            public function verifyPayment($secret, $token, $amount)
            {
                return ['status_code' => 200, 'data' => ['idx' => 'k1', 'amount' => $amount]];
            }
        });

        $this->post(route('plan.get.khalti.status'), ['plan_id' => Crypt::encrypt($id), 'coupon_code' => 'HALF', 'payload' => ['token' => 'k-token']]);
    }

    private function paidWithXendit(int $id, array $address): void
    {
        PlanPurchaseIntent::create([
            'provider' => 'Xendit', 'reference' => 'inv-1', 'user_id' => $this->merchant->id, 'plan_id' => $id,
            'expected_amount' => '200.00', 'currency' => 'USD', 'coupon_code' => 'HALF',
        ]);
        ApiRequestor::setHttpClient(new class implements ClientInterface {
            public function sendRequest($method, string $url, array $defaultHeaders, $params)
            {
                return [json_encode(['id' => 'inv-1', 'status' => 'PAID']), 200, []];
            }
        });

        try {
            $this->withSession(['invoice' => ['id' => 'inv-1']])->get(route('plan.xendit.status', $address + ['plan' => $id, 'orderId' => 'X1']));
        } finally {
            (new \ReflectionProperty(ApiRequestor::class, '_httpClient'))->setValue(null, null);
        }
    }
}
