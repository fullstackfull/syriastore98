<?php

namespace Tests\Feature\Saas;

use App\Models\AuditLog;
use App\Models\Plan;
use App\Models\PlanOrder;
use App\Models\PlanRequest;
use App\Models\PlanUserCoupon;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\PlanPaymentTestCase;

/**
 * A plan request and a bank transfer are decided once, and one payment is one transfer.
 *
 * On MariaDB, 47 of 48 plan requests that were accepted twice at once recorded two paid orders, and a transfer that was
 * approved while it was being rejected read 'Rejected' while the merchant had the plan. Each case lets the other answer
 * land after this one has begun: before its transaction opens, or, for code without one, right after its first read.
 */
class PlanDecidedOnceTest extends PlanPaymentTestCase
{
    use RefreshDatabase;

    private User $operator;
    private User $merchant;
    private Plan $plan;
    private int $landed = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedSuperAdminCurrency('USD');
        $this->satisfyUpdaterGate();
        $this->operator = User::where('type', 'super admin')->sole();
        [$this->merchant] = $this->makeTenant();
        $this->plan = $this->makePlan('30');
        $this->plan->forceFill(['duration' => 'Month'])->save();
        $this->travelTo('2026-12-22 10:00:00');
    }

    public function test_a_plan_request_accepted_twice_gives_one_period_and_one_order(): void
    {
        $request = $this->planRequest();
        $this->meanwhile(fn () => $this->answer("/request-response/{$request->id}/1"), PlanRequest::class);

        $this->answer("/request-response/{$request->id}/1")->assertSessionHas('error');

        $this->assertSame(1, $this->landed, 'premise: the other answer never landed');
        $this->assertSame(1, DB::table('plan_orders')->count());
        $this->assertSame('2027-01-22', $this->expiry());
        $this->assertSame(1, AuditLog::where('action', 'plan_request.accepted')->count());
    }

    public function test_a_plan_request_that_was_accepted_is_not_declined(): void
    {
        $request = $this->planRequest();
        $this->meanwhile(fn () => $this->answer("/request-response/{$request->id}/1?reason=no"), PlanRequest::class);

        $this->answer("/request-response/{$request->id}/0?reason=no")->assertSessionHas('error');

        $this->assertSame(1, $this->landed);
        $this->assertSame(0, AuditLog::where('action', 'plan_request.rejected')->count());
        $this->assertSame(0, DB::table('store_notifications')->where('type', 'plan_request_declined')->count(), 'the merchant was told no, and has the plan');
    }

    public function test_a_transfer_approved_twice_gives_one_period(): void
    {
        $order = $this->transfer();
        $this->meanwhile(fn () => $this->answer("/order_approve/{$order->id}"), PlanOrder::class);

        $this->answer("/order_approve/{$order->id}")->assertSessionHas('error', __('This order has already been approved.'));

        $this->assertSame(1, $this->landed);
        $this->assertSame('2027-01-22', $this->expiry());
        $this->assertSame(1, AuditLog::where('action', 'plan_order_approved')->count());
    }

    public function test_a_transfer_that_was_approved_is_not_rejected(): void
    {
        $order = $this->transfer();
        $this->meanwhile(fn () => $this->answer("/order_approve/{$order->id}"), PlanOrder::class);

        $this->answer("/order_reject/{$order->id}")->assertSessionHas('error');

        $this->assertSame(1, $this->landed);
        $this->assertSame('Approved', DB::table('plan_orders')->value('payment_status'));
        $this->assertSame('2027-01-22', $this->expiry());
    }

    /** Only a transfer that waits is answered: 'succeeded' is what a gateway writes on an order that was paid there. */
    #[\PHPUnit\Framework\Attributes\TestWith(['Rejected'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['succeeded'])]
    public function test_an_order_that_is_not_waiting_is_not_approved(string $status): void
    {
        $order = $this->transfer();
        DB::table('plan_orders')->update(['payment_status' => $status]);
        $before = $this->expiry();

        $this->answer("/order_approve/{$order->id}")->assertSessionHas('error');

        $this->assertSame($status, DB::table('plan_orders')->value('payment_status'));
        $this->assertSame($before, $this->expiry());
        $this->assertSame(0, AuditLog::where('action', 'plan_order_approved')->count());
    }

    public function test_a_transfer_sent_twice_waits_once(): void
    {
        DB::listen(function ($query) {
            if ($this->landed === 0 && str_contains($query->sql, 'plan_orders') && in_array('Pending', $query->bindings, true)) {
                $this->landed = 1;
                $this->send($this->merchant);
            }
        });

        $this->send($this->merchant)->assertSessionHas('error', __('You already send Payment request to this plan.'));

        $this->assertSame(1, $this->landed);
        $this->assertSame(1, DB::table('plan_orders')->count());
    }

    public function test_a_coupon_is_taken_off_and_counted_once(): void
    {
        $this->makeCoupon('HALF', 50, 5);

        $this->send($this->merchant, 'HALF')->assertSessionHas('success');

        $this->assertEqualsWithDelta(15.0, (float) DB::table('plan_orders')->value('price'), 0.005);
        $this->assertSame(1, DB::table('plan_user_coupons')->count());
    }

    public function test_the_last_use_of_a_coupon_is_not_sent_with_two_transfers(): void
    {
        $coupon = $this->makeCoupon('LAST', 50, 1);
        [$rival] = $this->makeTenant();
        $this->meanwhile(fn () => (new PlanUserCoupon)->forceFill(['user_id' => $rival->id, 'coupon_id' => $coupon->id, 'order' => 'RIVAL'])->save());

        $this->send($this->merchant, 'LAST')->assertSessionHas('error', __('This coupon code has expired.'));

        $this->assertSame(1, $this->landed);
        $this->assertSame(0, DB::table('plan_orders')->count());
        $this->assertSame(1, DB::table('plan_user_coupons')->count());
    }

    /** The order number was the time in seconds, and it must be unique: the second merchant got an error page. */
    public function test_two_merchants_send_a_transfer_in_the_same_second(): void
    {
        [$other] = $this->makeTenant();

        $this->send($this->merchant)->assertSessionHas('success');
        $this->send($other)->assertSessionHas('success');

        $this->assertSame(2, DB::table('plan_orders')->where('payment_status', 'Pending')->count());
    }

    public function test_a_coupon_that_does_not_exist_is_refused_on_the_page(): void
    {
        $this->send($this->merchant, 'NOPE')->assertRedirect()->assertSessionHas('error', __('This coupon code is invalid or has expired.'));

        $this->assertSame(0, DB::table('plan_orders')->count());
    }

    private function answer(string $uri)
    {
        return $this->actingAs($this->operator)->get($uri);
    }

    private function send(User $merchant, ?string $coupon = null)
    {
        return $this->actingAs($merchant->fresh())->post('/plan-pay-with-bank', array_filter([
            'plan_id' => Crypt::encrypt($this->plan->id), 'coupon' => $coupon, 'payment_receipt' => UploadedFile::fake()->image('slip.png', 4, 4),
        ]));
    }

    private function meanwhile(callable $theirs, ?string $readsFirst = null): void
    {
        $once = function () use ($theirs) {
            if ($this->landed === 0) {
                $this->landed = 1;
                $theirs();
                session()->forget(['error', 'success']);
            }
        };

        DB::connection()->beforeStartingTransaction($once);

        if ($readsFirst !== null) {
            $readsFirst::retrieved($once);
        }
    }

    private function planRequest(): PlanRequest
    {
        return PlanRequest::create(['user_id' => $this->merchant->id, 'plan_id' => $this->plan->id, 'duration' => 'Month']);
    }

    private function transfer(): PlanOrder
    {
        return PlanOrder::findOrFail(DB::table('plan_orders')->insertGetId([
            'order_id' => 'B1', 'plan_name' => $this->plan->name, 'plan_id' => $this->plan->id, 'price' => 30, 'price_currency' => 'USD', 'txn_id' => '',
            'payment_status' => 'Pending', 'payment_type' => 'Bank Transfer', 'user_id' => $this->merchant->id, 'created_at' => now(), 'updated_at' => now(),
        ]));
    }

    private function expiry(): ?string
    {
        return DB::table('users')->where('id', $this->merchant->id)->value('plan_expire_date');
    }
}
