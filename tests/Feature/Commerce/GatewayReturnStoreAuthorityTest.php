<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\PowertranzPaymentController;
use App\Http\Controllers\SenangPayController;
use App\Models\Senangpay;
use App\Models\Setting;
use App\Support\Commerce\ProviderCaptureReference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Session;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Commerce\SignsSenangpayReturns;
use Tests\Support\StripsSourceComments;

/**
 * TWO PAYMENT RETURNS THAT TOOK THE CALLER'S WORD FOR SOMETHING ONLY THE SERVER CAN KNOW.
 * =================================================================================================
 *
 * `P04-PAY-02` — WHOSE MERCHANT ACCOUNT. `PowertranzPaymentController::storeGetPowertranzStatus()`
 * read `powertranz_mode`, `powertranz_pay_merchant_id`, `powertranz_pay_processing_password` and
 * `powertranz_pay_production_url` keyed on `$request->store_id`, a QUERY PARAMETER. Two of those
 * four are credentials, so the caller chose which merchant's gateway account this server acts for.
 * CLAUDE.md names the shape and records four separate defects from it. The store now comes from the
 * route slug, which is the documented storefront rule and the identifier every other line of the
 * flow already uses.
 *
 * `P04-PAY-03` — WHETHER THE PAYMENT HAPPENED. `SenangPayController::paymentCallback()`'s storefront
 * branch gated on `$request->status_id == 1` alone, which the caller supplies, while the PLAN branch
 * directly above it has verified SenangPay's return hash and `abort(403)`-ed on a mismatch since
 * that guard landed. So anyone who could start a storefront checkout could abandon the payment and
 * POST the callback to have an order written. The same extracted computation now runs on both
 * branches.
 *
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 * OPPOSITE OUTCOMES, NOT TWO SUCCESSES
 * ─────────────────────────────────────────────────────────────────────────────────────────────────
 *
 * The weak version of a cross-tenant test drives two stores and asserts both work. It passes
 * against the defect. Every case here is a PAIR in which the two stores are configured to produce
 * DIFFERENT, mutually exclusive outcomes — one store's endpoint and provably not the other's, or a
 * refusal for one where the other would have proceeded — so a handler reading the wrong store fails
 * rather than succeeding twice.
 *
 * NO OUTBOUND CALL IS MADE. This container HAS egress (`https_proxy` is set), and CLAUDE.md records
 * a lane sending a fabricated bearer token to a live provider on a document's false claim that it
 * does not. So: every refusal case is keyed on an input refused ABOVE the `try` that holds the
 * call, with `Http::assertNothingSent()`; the two cases that do reach the call run under
 * `Http::fake()`, which answers inside the client, and the endpoints they are configured with are
 * `*.example.test` hosts this test invents — no provider's host appears in this file at all, which
 * is also what makes "which store's endpoint was used" observable.
 *
 * AND EVERY REFUSAL IS KEYED ON ITS OWN SENTENCE. The powertranz handler has three distinct
 * refusals and all three answer HTTP 302, as do success and as does the route's own middleware
 * stack. A status assertion cannot tell them apart; the flashed reason can.
 */
class GatewayReturnStoreAuthorityTest extends SecurityTestCase
{
    /* The SHARED stripper. A second copy of a tokenizer walk is the same hazard as a second copy
       of a figure, and this project has a measured case where the second copy was wrong AND
       passing. */
    use StripsSourceComments;

    /* The settings fixture and the one call to the production hash formula; two suites need both. */
    use SignsSenangpayReturns;

    use RefreshDatabase;

    private const ALPHA_ENDPOINT = 'https://alpha-gw.example.test';
    private const BRAVO_ENDPOINT = 'https://bravo-gw.example.test';

    /*
    |--------------------------------------------------------------------------
    | P04-PAY-02 — the powertranz status call acts for the store in the ROUTE
    |--------------------------------------------------------------------------
    */

    /**
     * THE PAIR. Each store is configured with its OWN production endpoint, and each case names the
     * other store's id in the query string — the exact forgery the old code honoured.
     *
     * `assertNotSent` on the other store's host is the half that makes this a pair rather than two
     * successes: before the fix each case called the endpoint named by `store_id`, so BOTH
     * assertions were inverted at once.
     *
     * @dataProvider crossStoreQueries
     */
    public function test_the_powertranz_status_call_uses_the_route_store_not_the_posted_one(
        bool $driveAlpha
    ): void {
        [$alphaOwner, $alpha] = $this->makeTenant();
        [$bravoOwner, $bravo] = $this->makeTenant();

        $this->configurePowertranz($alpha, $alphaOwner, 'production', self::ALPHA_ENDPOINT);
        $this->configurePowertranz($bravo, $bravoOwner, 'production', self::BRAVO_ENDPOINT);

        $routeStore = $driveAlpha ? $alpha : $bravo;
        $postedStore = $driveAlpha ? $bravo : $alpha;
        $expected = ($driveAlpha ? self::ALPHA_ENDPOINT : self::BRAVO_ENDPOINT) . '/api/spi/Payment';
        $forged = ($driveAlpha ? self::BRAVO_ENDPOINT : self::ALPHA_ENDPOINT) . '/api/spi/Payment';

        Http::fake(['*' => Http::response(['Approved' => true, 'IsoResponseCode' => '00'], 200)]);

        $this->drivePowertranz($routeStore->slug, ['store_id' => $postedStore->id]);

        Http::assertSent(fn ($request) => $request->url() === $expected);
        Http::assertNotSent(fn ($request) => $request->url() === $forged);
    }

    /** @return array<string, array{0: bool}> */
    public static function crossStoreQueries(): array
    {
        return [
            'route names alpha, query names bravo' => [true],
            'route names bravo, query names alpha' => [false],
        ];
    }

    /**
     * THE *MODE* IS READ FOR THE ROUTE'S STORE TOO, NOT ONLY THE ENDPOINT — and this case exists
     * because the pair above could not see it.
     *
     * Both stores there are in `production`, so reverting the `powertranz_mode` read alone to
     * `$request->store_id` changed nothing observable and only the source census objected. Here the
     * two stores are in DIFFERENT modes: the route's store is `production` with its own endpoint,
     * the posted store is `sandbox`. A handler taking the mode from the query calls the provider's
     * shared staging endpoint instead of this merchant's own — so the negative assertion names that
     * host, under `Http::fake()`, as the thing that must NOT be reached.
     */
    public function test_the_powertranz_mode_is_also_read_for_the_route_store(): void
    {
        [$alphaOwner, $alpha] = $this->makeTenant();
        [$bravoOwner, $bravo] = $this->makeTenant();

        $this->configurePowertranz($alpha, $alphaOwner, 'production', self::ALPHA_ENDPOINT);
        $this->configurePowertranz($bravo, $bravoOwner, 'sandbox', null);

        Http::fake(['*' => Http::response(['Approved' => true, 'IsoResponseCode' => '00'], 200)]);

        $this->drivePowertranz($alpha->slug, ['store_id' => $bravo->id]);

        Http::assertSent(fn ($request) => $request->url() === self::ALPHA_ENDPOINT . '/api/spi/Payment');
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'ptranz'),
            'the posted store\'s mode must not choose the endpoint: that is the provider\'s shared '
            . 'staging host, not this merchant\'s own');
    }

    /**
     * AND THE MIRROR CASE, WHICH IS WHERE THE CREDENTIALS SHOW: one store is not set up for
     * Powertranz at all and the other is. Driving the unconfigured store's slug with the configured
     * store's id is refused, and NOTHING IS SENT — where the old code would have made the call
     * against the other merchant's configuration.
     *
     * This is also the case that satisfies the no-egress rule by construction rather than by a
     * fake: the refusal is above the `try` that holds the call.
     */
    public function test_a_store_with_no_powertranz_setup_is_refused_even_when_another_store_id_is_posted(): void
    {
        [, $alpha] = $this->makeTenant();
        [$bravoOwner, $bravo] = $this->makeTenant();

        $this->configurePowertranz($bravo, $bravoOwner, 'production', self::BRAVO_ENDPOINT);

        Http::fake();

        $this->drivePowertranz($alpha->slug, ['store_id' => $bravo->id]);

        $this->assertSame(
            'This store has not finished setting up card payments.',
            Session::get('error'),
            'keyed on the reason: this handler has three refusals and all three are 302s'
        );
        Http::assertNothingSent();
    }

    /**
     * THE SAME UNCONFIGURED STORE IS THE CONTROL FOR THE CASE ABOVE: with its OWN id posted the
     * outcome is identical, which is what says the refusal is about the store's configuration and
     * not about the ids disagreeing.
     */
    public function test_the_setup_refusal_is_about_the_store_and_not_about_a_mismatch(): void
    {
        [, $alpha] = $this->makeTenant();

        Http::fake();

        $this->drivePowertranz($alpha->slug, ['store_id' => $alpha->id]);

        $this->assertSame(
            'This store has not finished setting up card payments.',
            Session::get('error')
        );
        Http::assertNothingSent();
    }

    public function test_a_slug_that_names_no_store_is_refused_with_its_own_reason(): void
    {
        [$owner, $store] = $this->makeTenant();

        $this->configurePowertranz($store, $owner, 'production', self::BRAVO_ENDPOINT);

        Http::fake();

        $this->drivePowertranz('no-such-store-' . uniqid(), ['store_id' => $store->id]);

        $this->assertSame(
            'This payment return does not name a store.',
            Session::get('error'),
            'a different refusal from the setup one, because it is a different fact: before the fix '
            . 'this ran every settings read with the caller\'s store_id and carried on'
        );
        Http::assertNothingSent();
    }

    /**
     * A STORED CHECKOUT STATE NAMING ANOTHER STORE IS A PROVABLE MISMATCH, AND IS REFUSED.
     */
    public function test_a_stored_checkout_for_another_store_is_refused(): void
    {
        [$alphaOwner, $alpha] = $this->makeTenant();
        [, $bravo] = $this->makeTenant();

        $this->configurePowertranz($alpha, $alphaOwner, 'production', self::ALPHA_ENDPOINT);

        Http::fake();

        Session::put('request_data', ['slug' => $bravo->slug, 'store_id' => $bravo->id]);

        $this->drivePowertranz($alpha->slug, ['store_id' => $alpha->id]);

        $this->assertSame(
            'This payment return does not belong to this checkout.',
            Session::get('error')
        );
        Http::assertNothingSent();
    }

    /**
     * BUT AN ABSENT STATE IS NOT A MISMATCH, AND THIS IS THE CASE THAT KEEPS THE FIX FROM BREAKING
     * REAL PAYMENTS.
     *
     * This URL is the `MerchantResponseUrl`, so the request is a CROSS-SITE POST from the 3-D Secure
     * challenge — which is why `bootstrap/app.php` exempts `store-get-Powertranz-status*` from CSRF.
     * A cross-site POST carries no `SameSite=Lax` session cookie, so no stored checkout state is the
     * NORMAL case here, and a fix that demanded one would refuse genuine returns in any browser
     * applying the modern default. Absence proceeds; only a disagreement refuses.
     */
    public function test_a_return_with_no_session_state_is_not_refused(): void
    {
        [$owner, $store] = $this->makeTenant();

        $this->configurePowertranz($store, $owner, 'production', self::ALPHA_ENDPOINT);

        Http::fake(['*' => Http::response(['Approved' => true, 'IsoResponseCode' => '00'], 200)]);

        Session::forget('request_data');

        $response = $this->drivePowertranz($store->slug, ['store_id' => $store->id]);

        Http::assertSent(fn ($request) => $request->url() === self::ALPHA_ENDPOINT . '/api/spi/Payment');
        $this->assertSame(route('store.payment.status', $store->slug), $response->getTargetUrl(),
            'the approved branch ran: no state is not a refusal');
        $this->assertNull(Session::get('error'));
    }

    /**
     * THE QUERY PARAMETER IS GONE FROM THE HANDLER, not merely outranked.
     *
     * A fix that still read `$request->store_id` as a fallback would pass every case above and fail
     * the one shape nobody writes a case for. The census is over comment-stripped source because
     * this handler's own docblock now explains the hazard by naming it.
     */
    public function test_the_handler_no_longer_reads_a_store_id_from_the_request(): void
    {
        $body = $this->powertranzStatusBody();

        $this->assertNotSame('', $body, 'PREMISE: the method was found, or this census is vacuous');
        $this->assertStringNotContainsString('$request->store_id', $body);
        $this->assertStringNotContainsString("input('store_id')", $body);
        $this->assertStringContainsString('getStore($slug)', $body,
            'the store comes from the route, which is this project\'s documented storefront rule');
    }

    /*
    |--------------------------------------------------------------------------
    | P04-PAY-03 — the senangpay storefront return is authenticated
    |--------------------------------------------------------------------------
    */

    /**
     * PREMISE, AND IT IS THE WHOLE JUSTIFICATION FOR THE `null` SETTINGS OWNER.
     *
     * `PaymentService::processSenagePay()` signs with `payment_setting(null)` — it calls
     * `setSendPaymentDetails()` with no `$user_id`. That method branches on `\Auth::check()`, so the
     * verifying secret would be worthless if the two arms resolved different values: a browser that
     * happened to hold a `web` session would fail verification on a payment that really happened.
     * Both arms read `senang_pay_secret_key` from `getSuperAdminAllSetting()`, and this asserts it
     * rather than trusting the reading.
     */
    public function test_premise_the_senangpay_secret_does_not_depend_on_a_web_session(): void
    {
        $secret = $this->configurePlatformSenangpay();

        $signedOut = new Senangpay();
        $signedOut->payment_setting(null);

        $this->assertSame($secret, $signedOut->secretKey,
            'PREMISE: with nobody signed in, `payment_setting(null)` resolves the platform secret');

        $this->actingAs($this->makePlatformAdmin(), 'web');

        $signedIn = new Senangpay();
        $signedIn->payment_setting(null);

        $this->assertSame($secret, $signedIn->secretKey,
            'and with a `web` session it resolves the SAME secret, so the verifier below cannot '
            . 'refuse a genuine return merely because the returning browser holds a panel login');
    }

    /**
     * A CORRECT HASH IS ACCEPTED AND A WRONG ONE IS REFUSED — opposite outcomes on one input.
     *
     * The expected hash is produced by the PRODUCTION formula itself, through
     * `Senangpay::generateReturnHash()`, rather than restated here. That is deliberate: this case
     * asserts the WIRING — is the check applied to this branch at all — and must not become a second
     * copy of a constant whose own docblock records that it has never been confirmed against the
     * real provider.
     *
     * @dataProvider senangpayHashes
     */
    public function test_the_senangpay_storefront_return_requires_a_valid_return_hash(
        string $shape,
        bool $accepted
    ): void {
        $this->configurePlatformSenangpay();

        [, $store] = $this->makeTenant();

        $request = Request::create('/senang-pay/call_back', 'GET', [
            'status_id' => 1,
            'order_id' => 'SP-ORDER-1',
            'transaction_id' => 'sp-txn-authenticated',
            'message' => 'Payment+was+successful',
        ]);
        $request->setLaravelSession(Session::driver());

        if ($shape !== 'absent') {
            $request->merge([
                'hash' => $shape === 'correct'
                    ? $this->senangpayReturnHash($request)
                    : 'deadbeefdeadbeefdeadbeefdeadbeef',
            ]);
        }

        Session::put('senangPaySession', ['slug' => $store->slug, 'order_id' => 'SP-ORDER-1']);
        Session::put('request_data', ['slug' => $store->slug, 'store_id' => $store->id]);

        $refused = false;
        $target = null;

        try {
            $response = app(SenangPayController::class)->paymentCallback($request);
            $target = method_exists($response, 'getTargetUrl') ? $response->getTargetUrl() : null;
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $refused = true;

            $this->assertSame(403, $e->getStatusCode(),
                'the plan branch\'s own shape. NOT a 401: the shipped Flutter app force-logs-out on '
                . 'any 401 and a new one is a user-visible regression by standing decision');
            $this->assertSame('The payment confirmation could not be verified.', $e->getMessage());
        }

        $carried = ProviderCaptureReference::fromCheckoutState(Session::get('request_data'));

        if ($accepted) {
            $this->assertFalse($refused, 'a return signed with the merchant secret is accepted');
            $this->assertSame(route('store.payment.status', $store->slug), $target,
                'and reaches the writer, which is the branch that was unauthenticated');
            $this->assertSame('sp-txn-authenticated', $carried,
                'the provider reference is still carried on the accepted path');
        } else {
            $this->assertTrue($refused, 'an unsigned or wrongly signed return must not reach the writer');
            $this->assertNull($carried,
                'and nothing of a refused return is carried forward: a reference recorded here '
                . 'would key a claim against money nobody can show moved');
        }
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function senangpayHashes(): array
    {
        return [
            'signed with the merchant secret' => ['correct', true],
            'signed with something else' => ['wrong', false],
            'no hash at all' => ['absent', false],
        ];
    }

    /**
     * THE PLAN BRANCH STILL REFUSES A WRONG HASH after the computation was extracted.
     *
     * The extraction is the risk in this change: a shared helper that silently answered `true` would
     * remove the plan branch's existing guard while adding the storefront one, and every case above
     * would still pass.
     */
    public function test_the_plan_branch_still_refuses_a_wrong_hash_after_the_extraction(): void
    {
        $this->configurePlatformSenangpay();

        $merchant = $this->makeMerchant();
        $this->actingAs($merchant, 'web');

        $planId = DB::table('plans')->insertGetId([
            'name' => 'sp-plan-' . uniqid(), 'price' => 10, 'themes' => '[]',
            'storage_limit' => '100', 'shipping_method' => 'off',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $request = Request::create('/senang-pay/call_back', 'GET', [
            'status_id' => 1,
            'order_id' => 'SP-PLAN-1',
            'transaction_id' => 'sp-plan-txn',
            'message' => 'ok',
            'hash' => 'deadbeefdeadbeefdeadbeefdeadbeef',
        ]);
        $request->setLaravelSession(Session::driver());

        Session::put('senangPaySession', [
            'plan_id' => $planId, 'order_id' => 'SP-PLAN-1', 'price' => 10, 'coupon' => '',
        ]);

        try {
            app(SenangPayController::class)->paymentCallback($request);
            $this->fail('the plan branch must still refuse a return it cannot verify');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }

        $this->assertSame(0, DB::table('plan_orders')->where('order_id', 'SP-PLAN-1')->count(),
            'and writes no plan order');
    }

    /**
     * ONE COMPUTATION, TWO CALLERS — asserted structurally, because the behavioural cases above
     * cannot see a second verifier that happens to agree today.
     */
    public function test_both_senangpay_branches_use_the_same_extracted_verifier(): void
    {
        $source = $this->sourceWithoutComments('app/Http/Controllers/SenangPayController.php');

        $this->assertSame(1, substr_count($source, 'checkIfReturnHashCorrect'),
            'the provider\'s verifier is called from exactly one place in this controller; two '
            . 'call sites could drift and nobody could say which was right');
        $this->assertSame(2, substr_count($source, '$this->returnHashVerified('),
            'and both branches go through it');
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

    private function drivePowertranz(string $slug, array $query)
    {
        $request = Request::create('/store-get-Powertranz-status/' . $slug, 'POST', array_merge([
            'SpiToken' => 'ptz-spi-token',
        ], $query));
        $request->setLaravelSession(Session::driver());

        return app(PowertranzPaymentController::class)->storeGetPowertranzStatus($request, $slug);
    }

    private function configurePowertranz($store, $owner, string $mode, ?string $productionUrl): void
    {
        Setting::putForStore('powertranz_mode', $mode, $store->id, $owner->id);
        Setting::putForStore('powertranz_pay_merchant_id', 'merchant-' . $store->id, $store->id, $owner->id);
        Setting::putForStore('powertranz_pay_processing_password', 'password-' . $store->id, $store->id, $owner->id);

        if ($productionUrl !== null) {
            Setting::putForStore('powertranz_pay_production_url', $productionUrl, $store->id, $owner->id);
        }
    }



    /** The body of `storeGetPowertranzStatus()`, comments removed. */
    private function powertranzStatusBody(): string
    {
        $source = $this->sourceWithoutComments('app/Http/Controllers/PowertranzPaymentController.php');
        $at = strpos($source, 'function storeGetPowertranzStatus');

        return $at === false ? '' : substr($source, $at);
    }
}
