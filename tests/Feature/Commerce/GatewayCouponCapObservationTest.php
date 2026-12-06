<?php

namespace Tests\Feature\Commerce;

use App\Models\Store;
use App\Services\CouponRedemptionGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\ScansPhpMethods;

/**
 * `P04-P2-02`, SECOND SLICE — THE TEN HAND-ROLLED COUPON CAPS OUTSIDE THE STOREFRONT API.
 * =================================================================================================
 *
 * The first slice put {@see CouponRedemptionGuard} inside the two storefront writers' transactions.
 * Ten further sites compare `coupon_limit_user` by hand and this file is their half of the work.
 * They are **not one population**, and treating them as one is how a mechanical sweep would have
 * made things worse:
 *
 *   - **TWO ARE PRE-CAPTURE** — `PaymentService::getProductStatus()`, the web checkout submit, and
 *     `PaymentController::whatsapp()`, which places an order to be sent over WhatsApp or Telegram.
 *     No provider has been called when the comparison runs, so a refusal costs the shopper nothing
 *     and these get {@see CouponRedemptionGuard::claim()} with a refusal.
 *   - **EIGHT ARE POST-CAPTURE** — the gateway returns. The shopper reaches seven of them by coming
 *     back from the provider's own page, and the eighth, `NMIPayController::getNMIProductStatus()`,
 *     charges the card ITSELF roughly 140 lines above its cap comparison. A refusal there is the
 *     worst available outcome: card charged, no order, shopper paid for nothing. They get
 *     {@see CouponRedemptionGuard::observe()}, which never refuses and records the overrun.
 *
 * ── HOW THESE ARE DRIVEN, AND THE CONSTRAINT THAT DECIDED IT ────────────────────────────────────
 *
 * **THIS CONTAINER HAS OUTBOUND EGRESS.** `https_proxy` is set and provider hosts are not in
 * `no_proxy`, so a `curl_exec()` reached from a test really reaches the provider — a lane has
 * already sent a fabricated bearer token to a live payment provider by driving a gateway route with
 * a valid plan id. So **no case here supplies a credential-shaped value or a resolvable provider
 * state.** Every route case drives its handler at an input refused ABOVE the outbound call: no
 * stored checkout state at all, which six of the eight answer from
 * `GuardsGatewayReturn::gatewayReturnRefusal()` before they look at a gateway.
 *
 * Reachability is keyed on **the refusal's own flash message**, not on a status code: the route's
 * middleware stack answers a bare 302 for half a dozen unrelated reasons, and a 302 from a missing
 * store and a 302 from a guard are the same status and opposite facts.
 *
 * **AND TWO OF THE TEN CANNOT BE DRIVEN AT ALL, WHICH IS STATED RATHER THAN PAPERED OVER.**
 * `PayUPaymentController::getProductStatus()` is UNROUTED — measured against the booted router, not
 * inferred — and `PaiementProPaymentController::getProductStatus()` takes no stored-state branch,
 * so there is no input that refuses above its own body. For those two the guard call is asserted
 * structurally and at the unit level, and nothing here claims otherwise.
 */
final class GatewayCouponCapObservationTest extends SecurityTestCase
{
    use RefreshDatabase;
    use ScansPhpMethods;

    /**
     * The ten sites, each as `file => [method => expected guard mode]`.
     *
     * KEYED BY METHOD AND NOT BY LINE. Every one of these files is four figures of lines and this
     * project has measured a line-keyed citation going stale four times inside a single task; a
     * method name cannot drift and a grep finds it.
     */
    private const SITES = [
        'app/Services/PaymentService.php' => ['getProductStatus' => 'claim'],
        'app/Http/Controllers/PaymentController.php' => [
            'getProductStatus' => 'observe',
            'whatsapp' => 'claim',
        ],
        'app/Http/Controllers/PayUPaymentController.php' => ['getProductStatus' => 'observe'],
        'app/Http/Controllers/NMIPayController.php' => ['getNMIProductStatus' => 'observe'],
        'app/Http/Controllers/KhaltiPaymnetController.php' => ['getOrderPaymentStatus' => 'observe'],
        'app/Http/Controllers/EasebuzzController.php' => ['getProductStatus' => 'observe'],
        'app/Http/Controllers/CinetPayController.php' => ['getProductStatus' => 'observe'],
        'app/Http/Controllers/PaiementProPaymentController.php' => ['getProductStatus' => 'observe'],
        'app/Http/Controllers/AuthorizeNetPaymnetController.php' => ['getOrderPaymentStatus' => 'observe'],
    ];

    /** The six gateway returns that refuse with no stored state, before any provider call. */
    public static function preCurlRefusals(): array
    {
        return [
            'payment status (stripe, sofort, paymera)' => ['get-payment-status'],
            'nmi' => ['get-payment-NMI'],
            'khalti' => ['order-khalti'],
            'easebuzz' => ['get-payment-easebuzz'],
            'cinetpay' => ['get-payment-cinetPay'],
            'authorizenet' => ['authorizenet-status'],
        ];
    }

    /** Comments stripped, so prose ABOUT a call is never counted as one. */
    private function codeOnly(string $body): string
    {
        $out = '';

        foreach (token_get_all('<?php ' . $body) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            $out .= is_array($token) ? $token[1] : $token;
        }

        return $out;
    }

    private function bodies(string $file): array
    {
        $bodies = [];

        foreach ($this->methodsIn($file) as $method) {
            $bodies[$method['name']] = $this->codeOnly($method['body']);
        }

        return $bodies;
    }

    public function test_every_one_of_the_ten_sites_consults_the_guard(): void
    {
        foreach (self::SITES as $file => $perMethod) {
            $bodies = $this->bodies($file);

            foreach ($perMethod as $name => $mode) {
                $this->assertArrayHasKey($name, $bodies,
                    "{$file} no longer declares {$name}(), so this ratchet is measuring nothing");

                $this->assertStringContainsString('CouponRedemptionGuard', $bodies[$name],
                    "{$file}::{$name}() compares a coupon cap by hand and no longer consults the guard");

                $this->assertStringContainsString('->' . $mode . '(', $bodies[$name],
                    "{$file}::{$name}() is a {$mode} site by this slice's own classification — "
                    . 'pre-capture sites refuse and post-capture sites observe, and swapping them '
                    . 'either strands a payment or leaves a cap unchecked');
            }
        }
    }

    /**
     * THE CLASSIFICATION IS ASSERTED IN BOTH DIRECTIONS, because its whole value is the distinction.
     *
     * A post-capture site must not refuse. If somebody later "hardens" one of the eight by swapping
     * `observe()` for `claim()` and a refusal, the card is charged and no order is written — so the
     * absence of a refusal beside an `observe()` call is asserted, not assumed.
     */
    public function test_no_post_capture_site_refuses_on_the_guards_verdict(): void
    {
        $checked = 0;

        foreach (self::SITES as $file => $perMethod) {
            $bodies = $this->bodies($file);

            foreach ($perMethod as $name => $mode) {
                if ($mode !== 'observe') {
                    continue;
                }

                $checked++;

                $this->assertStringNotContainsString('CouponRedemptionGuard::TOTAL_SPENT', $bodies[$name],
                    "{$file}::{$name}() runs after the shopper has paid and must not refuse on a cap verdict");
                $this->assertStringNotContainsString('CouponRedemptionGuard::USER_SPENT', $bodies[$name],
                    "{$file}::{$name}() runs after the shopper has paid and must not refuse on a cap verdict");
            }
        }

        $this->assertSame(8, $checked,
            'the post-capture population is no longer eight, so this slice\'s classification needs re-measuring');
    }

    public function test_observe_never_refuses_and_records_the_overrun(): void
    {
        [, $store] = $this->makeTenant();

        $code = 'OBS-' . strtoupper(substr(uniqid(), -6));
        $couponId = DB::table('coupons')->insertGetId([
            'coupon_name' => 'OBS', 'coupon_code' => $code,
            'coupon_type' => 'percentage', 'discount_amount' => 10,
            'coupon_limit' => 1, 'coupon_limit_user' => 0,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'free_shipping_coupon' => 0, 'status' => 1, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        /* One redemption already written, so the total cap of 1 is spent. */
        DB::table('user_coupons')->insert([
            'user_id' => null, 'coupon_id' => $couponId, 'amount' => 10, 'order_id' => 7001,
            'date_used' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        Log::spy();

        $guard = new CouponRedemptionGuard();
        $verdict = $guard->observe(Store::find($store->id), $code, null, 'shopper@example.test', null, 'TestSite::handler');

        $this->assertSame(CouponRedemptionGuard::TOTAL_SPENT, $verdict,
            'observe() did not answer the verdict claim() would have answered');

        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($message, $context = []) => str_contains((string) $message, 'coupon redemption cap overrun')
                && ($context['site'] ?? null) === 'TestSite::handler'
                && ($context['verdict'] ?? null) === CouponRedemptionGuard::TOTAL_SPENT
                && ($context['store_id'] ?? null) === $store->id)
            ->once();
    }

    public function test_observe_is_silent_when_the_cap_is_not_spent_and_when_there_is_no_coupon(): void
    {
        [, $store] = $this->makeTenant();

        $code = 'OBS-' . strtoupper(substr(uniqid(), -6));
        DB::table('coupons')->insertGetId([
            'coupon_name' => 'OBS', 'coupon_code' => $code,
            'coupon_type' => 'percentage', 'discount_amount' => 10,
            'coupon_limit' => 5, 'coupon_limit_user' => 5,
            'coupon_expiry_date' => now()->addYear()->toDateString(),
            'free_shipping_coupon' => 0, 'status' => 1, 'store_id' => $store->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        Log::spy();

        $guard = new CouponRedemptionGuard();
        $model = Store::find($store->id);

        $this->assertSame(CouponRedemptionGuard::OK, $guard->observe($model, $code, null, 'a@example.test', null, 'site'));
        $this->assertSame(CouponRedemptionGuard::NO_COUPON, $guard->observe($model, 'NOT-A-CODE', null, 'a@example.test', null, 'site'));

        Log::shouldNotHaveReceived('warning');
    }

    /**
     * @dataProvider preCurlRefusals
     */
    public function test_premise_the_route_reaches_its_handler_and_refuses_above_the_provider_call(string $path): void
    {
        [, $store] = $this->makeTenant();

        /*
         * NO STORED CHECKOUT STATE, NO PROVIDER REFERENCE AND NO CREDENTIAL. This is the input the
         * handler answers from `gatewayReturnRefusal()` before it looks at a gateway, which is the
         * only shape that proves the route resolves without crossing an outbound call.
         */
        $response = $this->withSession([])->post('/' . $store->slug . '/' . $path, []);

        $response->assertStatus(302);
        $response->assertSessionHas('error');

        $this->assertStringContainsString(
            'Your payment has not been applied to an order',
            (string) session('error'),
            "`{$path}` answered a 302 that is not the gateway-return refusal, so this case proves "
            . 'the route is reachable and nothing more — a bare 302 is also what the middleware '
            . 'stack gives for an unknown store, a lapsed subscription and a missing theme'
        );
    }

    /**
     * THE TWO THAT CANNOT BE DRIVEN, ASSERTED AS SUCH SO THE EXEMPTION CANNOT ROT.
     *
     * `PayUPaymentController::getProductStatus()` has no route on the booted table. If one is ever
     * added this case fails and names it, which is the same discipline the PayU replay claim
     * already carries.
     */
    public function test_premise_the_payu_cap_site_is_still_unrouted(): void
    {
        $hits = [];

        foreach (app('router')->getRoutes() as $route) {
            if (str_ends_with((string) $route->getActionName(), 'PayUPaymentController@getProductStatus')) {
                $hits[] = implode('|', $route->methods()) . ' ' . $route->uri();
            }
        }

        $this->assertSame([], $hits,
            'PayUPaymentController::getProductStatus() is now routed, so its coupon cap is reachable '
            . 'and needs a driven case rather than a structural one: ' . implode(', ', $hits));
    }
}
