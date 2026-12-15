<?php

namespace Tests\Feature\Saas;

use App\Http\Middleware\LapsedSubscriptionMerchantSellingGuard;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * SAAS-004 — THE MERCHANT-SIDE SELLING RESTRICTION ACTUALLY REFUSES, AND REFUSES THE RIGHT PEOPLE.
 * =================================================================================================
 *
 * `LapsedSubscriptionSellingGuardTest::test_the_merchant_side_selling_gate_is_wired_and_inert_by_default()`
 * asserts that the three new-sale doors CARRY the guard. That is a census and it is not enough:
 * `PHASE-06-SAAS-004-SELLING-POLICY-QUESTION.md` §2 records the storefront half learning exactly
 * this lesson the hard way — *"a census of which routes carry the guard and a drive proving one of
 * them refuses were both correct while the guard was walkable"*. So this file drives the guard
 * itself, in both directions, across the four states a subscription can be in.
 *
 * THE GUARD IS CALLED DIRECTLY, and that is deliberate rather than convenient. CLAUDE.md §1: a
 * handler-level check behind an `abort()`ing middleware is invisible to an HTTP test, and the
 * converse holds here — `POST order` and `POST pos` sit behind `auth`, `verified`, `XSS` and the
 * module gates, so an HTTP probe that never reaches this middleware would answer 302 for half a
 * dozen reasons and a status assertion would photograph any of them as the refusal. Calling
 * `handle()` with a signed-in principal measures THIS guard and nothing else; the census case in
 * the sibling file proves it is on the route.
 *
 * THE REFUSAL IS KEYED ON ITS REASON. Both the pass and the refusal are 302s on a browser door, so
 * the flash text is the discriminator — the rule CLAUDE.md states for `GAP-307`.
 */
final class MerchantSideSellingRestrictionTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        config(['saas.grace_period_days' => 14]);
        // SAAS-004 enforcement is gated behind an owner activation flag that DEFAULTS TO FALSE
        // (inert in production — config/saas.php). This class proves the guard refuses the right
        // people *when activated*, so it turns the flag on here; the inert-by-default behaviour is
        // proven separately by test_with_the_activation_flag_off_a_lapsed_merchant_still_sells().
        config(['saas.merchant_selling_gate_active' => true]);
        Cache::forget('super_admin_details');
        Cache::forget('admin_details');
    }

    private function monthlyPlan(): Plan
    {
        return Plan::create([
            'name' => 'Monthly ' . $this->uniqueFixtureRef(),
            'price' => 25,
            'duration' => 'Month',
            'max_stores' => 2,
            'max_products' => 20,
            'max_users' => 2,
            'storage_limit' => 100,
            'themes' => 'stylique',
            'trial' => 0,
            'trial_days' => 0,
        ]);
    }

    /** A merchant whose plan expired `$daysAgo` days ago. */
    private function merchantExpiredDaysAgo(int $daysAgo): User
    {
        $plan = $this->monthlyPlan();

        [$merchant] = $this->makeTenant();
        $merchant->plan_id = $plan->id;
        $merchant->plan_expire_date = now()->subDays($daysAgo)->format('Y-m-d');
        $merchant->save();

        return $merchant->fresh();
    }

    /** The guard's verdict for the signed-in principal, as `[status, flash]`. */
    private function verdict(User $actor, bool $api = false): array
    {
        $this->actingAs($actor);

        $request = Request::create($api ? '/api/admin/createOrderViaApi' : '/order', 'POST');
        $request->setLaravelSession($this->app['session']->driver());

        $response = (new LapsedSubscriptionMerchantSellingGuard())->handle(
            $request,
            static fn () => response('the order was written', 200)
        );

        $flash = $this->app['session']->driver()->get('error');

        return [$response->getStatusCode(), (string) ($flash ?? $response->getContent())];
    }

    // --------------------------------------------------------------- it refuses past the grace

    #[Test]
    public function test_a_merchant_past_the_grace_period_cannot_create_an_order(): void
    {
        [$status, $flash] = $this->verdict($this->merchantExpiredDaysAgo(20));

        $this->assertSame(302, $status, 'a browser door is redirected, never aborted');
        $this->assertStringContainsString('grace period has passed', $flash,
            'the refusal must be the subscription one and not any other 302 this door can emit');
    }

    /**
     * AND THE MERCHANT IS TOLD WHY, which the shopper deliberately is not. Requirement 2 of the
     * owner document's "what a decision needs to say".
     */
    #[Test]
    public function test_the_merchant_refusal_names_the_subscription_and_the_shopper_one_does_not(): void
    {
        [, $flash] = $this->verdict($this->merchantExpiredDaysAgo(20));

        $this->assertStringContainsString('subscription', $flash,
            'the merchant is the party who can fix this, so the cause is named');
        $this->assertStringContainsString('Renew', $flash,
            'and the refusal says what to do about it');

        /* The shopper-facing message, for contrast: it names no billing state. */
        $this->assertStringNotContainsString(
            'subscription',
            __('This store is not accepting new orders at the moment.'),
            'premise: the storefront refusal still withholds the billing state'
        );
    }

    #[Test]
    public function test_the_api_door_is_refused_in_json_at_403_and_never_401(): void
    {
        $this->actingAs($this->merchantExpiredDaysAgo(20));

        $request = Request::create('/api/admin/createOrderViaApi', 'POST');

        $response = (new LapsedSubscriptionMerchantSellingGuard())->handle(
            $request,
            static fn () => response()->json(['status' => true], 200)
        );

        $this->assertSame(403, $response->getStatusCode(),
            'a subscription refusal is 403: the shipped Flutter client force-clears its session on '
            . 'any 401, so a billing refusal must never be one');
        $this->assertNotSame(401, $response->getStatusCode());

        $body = json_decode((string) $response->getContent(), true);

        $this->assertIsArray($body);
        $this->assertFalse($body['status'],
            'the envelope is byte-identical to LapsedSubscriptionSellingGuard`s, so the owner`s §4a '
            . 'envelope decision moves both doors at once rather than becoming two questions');
        $this->assertStringContainsString('grace period has passed', (string) $body['message']);
    }

    // --------------------------------------------------------------- and it refuses nobody else

    #[Test]
    public function test_a_merchant_inside_the_grace_period_still_sells(): void
    {
        [$status, $body] = $this->verdict($this->merchantExpiredDaysAgo(3));

        $this->assertSame(200, $status, 'day 3 of a 14-day grace period is inside it');
        $this->assertSame('the order was written', $body);
    }

    #[Test]
    public function test_a_paid_up_merchant_sells_exactly_as_before(): void
    {
        $plan = $this->monthlyPlan();

        [$merchant] = $this->makeTenant();
        $merchant->plan_id = $plan->id;
        $merchant->plan_expire_date = now()->addMonth()->format('Y-m-d');
        $merchant->save();

        [$status, $body] = $this->verdict($merchant->fresh());

        $this->assertSame(200, $status);
        $this->assertSame('the order was written', $body);
    }

    /**
     * THE EXPIRY DATE ITSELF IS A DAY THE MERCHANT PAID FOR. `GAP-353` closed exactly this
     * off-by-one at six other surfaces, and a new selling door is the cheapest place to reintroduce
     * it.
     */
    #[Test]
    public function test_the_expiry_date_itself_still_sells(): void
    {
        $plan = $this->monthlyPlan();

        [$merchant] = $this->makeTenant();
        $merchant->plan_id = $plan->id;
        $merchant->plan_expire_date = now()->format('Y-m-d');
        $merchant->save();

        [$status] = $this->verdict($merchant->fresh());

        $this->assertSame(200, $status, 'a merchant is never cut off on a day they paid for');
    }

    #[Test]
    public function test_with_no_grace_period_configured_a_lapsed_merchant_still_sells(): void
    {
        config(['saas.grace_period_days' => null]);

        [$status] = $this->verdict($this->merchantExpiredDaysAgo(400));

        $this->assertSame(200, $status,
            'with no period configured nothing knows when a restriction would begin, so nothing is '
            . 'restricted — the same reading `LapsedSubscriptionSellingGuardTest` pins for the '
            . 'storefront, and not to be "fixed" with a default here');
    }

    /**
     * THE PRODUCTION-INERT PROOF. SAAS-004 activation is the owner's; the guard is wired to the
     * doors but enforces ONLY when `saas.merchant_selling_gate_active` is set, which DEFAULTS TO
     * FALSE. So with the flag off — the shipped production state — even a merchant long past the
     * grace period still sells. This is what "complete the implementation without activating it in
     * production" means in code: the mechanism is present and proven, and off by default.
     */
    #[Test]
    public function test_with_the_activation_flag_off_a_lapsed_merchant_still_sells(): void
    {
        config(['saas.merchant_selling_gate_active' => false]);

        [$status, $body] = $this->verdict($this->merchantExpiredDaysAgo(400));

        $this->assertSame(200, $status,
            'SAAS-004 is INERT by default: with the owner activation flag off (the shipped '
            . 'production state) the guard must not refuse any sale, however far past grace.');
        $this->assertSame('the order was written', $body,
            'the guard returned the next response untouched — it did not refuse.');
    }

    /**
     * A STAFF MEMBER IS GOVERNED BY THEIR MERCHANT'S SUBSCRIPTION, NOT BY THEIR OWN BLANK ROW.
     *
     * A staff row has no `plan_expire_date` of its own, so a guard reading the acting principal
     * directly would let every staff member of a lapsed merchant keep selling — which is the whole
     * restriction walked past by delegating.
     */
    #[Test]
    public function test_a_staff_member_of_a_lapsed_merchant_is_refused(): void
    {
        $merchant = $this->merchantExpiredDaysAgo(30);
        $staff = $this->makeStaff($merchant, ['plan_id' => null, 'plan_expire_date' => null]);

        [$status, $flash] = $this->verdict($staff->fresh());

        $this->assertSame(302, $status);
        $this->assertStringContainsString('grace period has passed', $flash,
            'the subscription that governs a staff member is their merchant`s');
    }

    #[Test]
    public function test_a_staff_member_of_a_paid_up_merchant_sells(): void
    {
        $plan = $this->monthlyPlan();

        [$merchant] = $this->makeTenant();
        $merchant->plan_id = $plan->id;
        $merchant->plan_expire_date = now()->addMonth()->format('Y-m-d');
        $merchant->save();

        $staff = $this->makeStaff($merchant->fresh(), ['plan_id' => null, 'plan_expire_date' => null]);

        [$status] = $this->verdict($staff->fresh());

        $this->assertSame(200, $status, 'the control: delegating must not refuse everybody');
    }

    /**
     * THE PLATFORM OPERATOR IS NOT A MERCHANT TENANT AND IS NEVER REFUSED HERE.
     *
     * `helper.php` grants a `super admin` every module regardless of any plan row, so there is no
     * operator subscription for this guard to be about — and an operator refused from writing an
     * order would be a new restriction nobody decided.
     */
    #[Test]
    public function test_the_platform_operator_is_not_refused(): void
    {
        $operator = $this->makePlatformAdmin();
        $operator->plan_expire_date = now()->subYear()->format('Y-m-d');
        $operator->save();

        [$status] = $this->verdict($operator->fresh());

        $this->assertSame(200, $status);
    }

    #[Test]
    public function test_no_principal_is_not_refused(): void
    {
        $request = Request::create('/order', 'POST');

        $response = (new LapsedSubscriptionMerchantSellingGuard())->handle(
            $request,
            static fn () => response('the order was written', 200)
        );

        $this->assertSame(200, $response->getStatusCode(),
            'an unreadable case admits the sale: a wrongly-permitted sale is recoverable where a '
            . 'wrongly-refused one is lost');
    }

    /**
     * NOTHING THE CALLER SUPPLIES MOVES THE VERDICT.
     *
     * `Api\DashboardController::createOrderViaApi()` takes `store_id` from the query string and
     * validates only that the row exists. CLAUDE.md records four separate defects from a tenant
     * predicate built out of caller-supplied input, so this asserts that naming a paid-up store
     * does not buy a lapsed merchant a sale.
     */
    #[Test]
    public function test_a_caller_supplied_store_id_cannot_buy_a_sale(): void
    {
        $paidPlan = $this->monthlyPlan();
        [$other] = $this->makeTenant();
        $other->plan_id = $paidPlan->id;
        $other->plan_expire_date = now()->addYear()->format('Y-m-d');
        $other->save();
        $paidUpStore = $this->makeStore($other->fresh());

        $this->actingAs($this->merchantExpiredDaysAgo(30));

        $request = Request::create(
            '/api/admin/createOrderViaApi?store_id=' . $paidUpStore->id,
            'POST',
            ['store_id' => $paidUpStore->id, 'slug' => $paidUpStore->slug]
        );

        $response = (new LapsedSubscriptionMerchantSellingGuard())->handle(
            $request,
            static fn () => response()->json(['status' => true], 200)
        );

        $this->assertSame(403, $response->getStatusCode(),
            'the subscription is read from the authenticated principal, never from the request');
    }
}
