<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\MoneyLinkGuard;
use App\Models\PlanOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;

/** P1-SEC-104. A page elsewhere, or a picture in a text, does not approve a transfer in the name of the operator. */
class MoneyLinkGuardTest extends PlanPaymentTestCase
{
    use RefreshDatabase;

    private User $merchant;

    private PlanOrder $transfer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedSuperAdminCurrency('USD');
        $this->satisfyUpdaterGate();
        [$this->merchant] = $this->makeTenant();
        $plan = $this->makePlan('400');
        $plan->forceFill(['duration' => 'Month'])->save();
        $this->transfer = $this->order($plan->id);
        $this->actingAs(User::where('type', 'super admin')->sole());
    }

    public static function elsewhere(): array
    {
        return [
            'a page of another site' => [['Sec-Fetch-Site' => 'cross-site', 'Sec-Fetch-Dest' => 'document']],
            'a page of another subdomain' => [['Sec-Fetch-Site' => 'same-site', 'Sec-Fetch-Dest' => 'document']],
            'a picture in the panel' => [['Sec-Fetch-Site' => 'same-origin', 'Sec-Fetch-Dest' => 'image']],
            'a frame in the panel' => [['Sec-Fetch-Site' => 'same-origin', 'Sec-Fetch-Dest' => 'iframe']],
            'an old browser' => [['Referer' => 'https://elsewhere.invalid/page']],
        ];
    }

    #[DataProvider('elsewhere')]
    public function test_a_transfer_is_not_decided_from_elsewhere(array $headers): void
    {
        $before = DB::table('users')->where('id', $this->merchant->id)->value('plan_id');

        foreach (['order.approve', 'order.reject'] as $link) {
            $this->withHeaders($headers)->get(route($link, $this->transfer->id))->assertForbidden();
        }

        $this->assertSame('Pending', DB::table('plan_orders')->value('payment_status'));
        $this->assertSame($before, DB::table('users')->where('id', $this->merchant->id)->value('plan_id'));
    }

    public static function thePanel(): array
    {
        return [
            'its own button' => [['Sec-Fetch-Site' => 'same-origin', 'Sec-Fetch-Dest' => 'document']],
            'its own script' => [['Sec-Fetch-Site' => 'same-origin', 'Sec-Fetch-Dest' => 'empty']],
            'a typed address' => [['Sec-Fetch-Site' => 'none', 'Sec-Fetch-Dest' => 'document']],
            'an old browser' => [['Referer' => 'http://localhost/plan-order']],
            'a browser that says nothing' => [[]],
        ];
    }

    #[DataProvider('thePanel')]
    public function test_the_button_of_the_panel_still_works(array $headers): void
    {
        $this->withHeaders($headers)->get(route('order.approve', $this->transfer->id))->assertSessionHas('success');

        $this->assertSame('Approved', DB::table('plan_orders')->value('payment_status'));
    }

    public function test_every_link_it_names_exists_and_is_guarded(): void
    {
        foreach (MoneyLinkGuard::ROUTES as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name);
            $this->assertContains('web', $route->gatherMiddleware(), $name);

            $address = route($name, array_fill(0, count($route->parameterNames()), 1));
            $this->withHeaders(['Sec-Fetch-Site' => 'cross-site'])->get($address)->assertForbidden();
        }

        $page = $this->withHeaders(['Sec-Fetch-Site' => 'cross-site', 'Sec-Fetch-Dest' => 'document'])->get(route('plan.index'));
        $this->assertNotSame(403, $page->status(), 'a page that decides nothing is refused too');
    }

    #[DataProvider('settled')]
    public function test_only_a_waiting_order_is_rejected(string $status): void
    {
        DB::table('plan_orders')->update(['payment_status' => $status, 'payment_type' => 'STRIPE']);

        $this->get(route('order.reject', $this->transfer->id))->assertSessionHas('error');

        $this->assertSame($status, DB::table('plan_orders')->value('payment_status'));
    }

    public static function settled(): array
    {
        return [['succeeded'], ['Succeeded'], ['success']];
    }

    /** Opened by a page elsewhere while the operator is signed out, it was followed from our own page after the login. */
    public function test_such_a_link_is_not_followed_after_the_login(): void
    {
        auth()->logout();
        $elsewhere = ['Sec-Fetch-Site' => 'cross-site', 'Sec-Fetch-Dest' => 'document'];

        $this->withHeaders($elsewhere)->get(route('order.approve', $this->transfer->id))->assertRedirect();
        $this->assertSame(route('order.approve', $this->transfer->id), session('url.intended'), 'premise: the link was not kept');
        $this->withHeaders($elsewhere)->get(route('login'));
        $this->assertNull(session('url.intended'));

        $this->get(route('plan.index'))->assertRedirect();
        $this->get(route('login'));
        $this->assertSame(route('plan.index'), session('url.intended'), 'a page that decides nothing is forgotten too');
    }

    public function test_a_plan_asked_for_twice_at_once_waits_once(): void
    {
        $merchant = $this->merchant->fresh();
        $address = route('send.request', Crypt::encrypt($this->transfer->plan_id));
        $landed = false;
        DB::connection()->beforeStartingTransaction(function () use (&$landed, $merchant): void {
            if (! $landed) {
                $landed = true;
                DB::table('plan_requests')->insert(['user_id' => $merchant->id, 'plan_id' => $this->transfer->plan_id, 'duration' => 'Month']);
                DB::table('users')->where('id', $merchant->id)->update(['requested_plan' => $this->transfer->plan_id]);
            }
        });

        $this->actingAs($merchant)->get($address)->assertSessionHas('error', __('You already send request to another plan.'));

        $this->assertTrue($landed, 'the request was written without a transaction');
        $this->assertSame(1, DB::table('plan_requests')->count());
    }

    private function order(int $plan): PlanOrder
    {
        $order = new PlanOrder;
        $order->forceFill([
            'order_id' => 'T-1', 'plan_id' => $plan, 'plan_name' => 'P', 'price' => 400, 'price_currency' => 'USD', 'txn_id' => '',
            'payment_type' => 'Bank Transfer', 'payment_status' => 'Pending', 'receipt' => 'r.png', 'user_id' => $this->merchant->id,
        ])->save();

        return $order;
    }
}
