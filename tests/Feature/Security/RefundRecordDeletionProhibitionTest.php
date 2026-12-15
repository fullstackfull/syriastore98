<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\BulkDeleteTenantGuard;
use App\Models\AddOnManager;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderRefund;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `J334` — A REFUND RECORD MAY NOT BE DELETED BY ANYONE. Owner ruling, 2026-12-03.
 * =================================================================================================
 *
 * THE RULING, in the owner's own terms: *ordinary deletion of financial refund records is
 * prohibited for merchants, staff **and** platform operators* — all three principals, with no
 * operator exemption — the original financial record and settlement history are preserved, and
 * correction happens through *explicit compensating events rather than deleting evidence*
 * (`App\Services\RefundRecordCorrection`, asserted by
 * `Tests\Feature\Commerce\RefundRecordCorrectionTest`). The retention PERIOD remains an open owner
 * question and nothing here depends on it: the ruling asks for the prohibition to be completed
 * without waiting for it.
 *
 * WHAT THE PROHIBITION PROTECTS, which is why this is a money control and not record hygiene. The
 * platform's no-double-payment argument rests on `order_refunds` holding at most one row per order,
 * enforced by a raw `exists()` on `order_id` in
 * `AccountProfileController::order_refund_request()`. Remove the row and that check answers false,
 * so a second request can be created, approved and paid — while
 * `store_order_financials.paid_amount` is preserved by design (`P4-F124`), so the entitlement
 * ceiling has not shrunk to stop it. `test_the_duplicate_refund_check_still_refuses_a_second_request_after_a_refused_deletion`
 * is that property, driven rather than argued.
 *
 * ── HOW EACH CASE IS DRIVEN, AND WHY IT IS DRIVEN THAT WAY ────────────────────────────────────────
 *
 * TWO LEVELS, deliberately, because neither alone is sufficient and this repository has been
 * bitten by each gap:
 *
 *  1. THE MIDDLEWARE DIRECTLY, for all four principals. `BulkDeleteTenantGuard` is where the
 *     prohibition lives, and the module's own route group adds `PlanModuleCheck:BulkDelete` BEHIND
 *     it. So over HTTP a principal with no module entitlement is refused by the plan gate whether
 *     or not the prohibition exists — the row survives for the wrong reason, and the revert step
 *     would read as CAUGHT having measured nothing. The platform operator is exactly that
 *     principal. Driving the guard isolates what the fix changed.
 *
 *  2. THE FULL HTTP STACK, for a merchant, WITH A POSITIVE CONTROL. "The row survived" is also
 *     what a 404, an absent module, a refused permission or a broken fixture produces. So the same
 *     principal, in the same session, through the same door, with the same request shape, deletes a
 *     `testimonial` — which proves the door is live and that the only difference is the TYPE.
 *
 * EVERY ROW ASSERTION GOES THROUGH `DB::table()` AND THROUGH `withoutGlobalScopes()`. `OrderRefund`
 * IS in `config/tenancy.php`'s `scoped_models` and really filters, so a plain `OrderRefund::find()`
 * in a test answers against whichever tenant happens to be resolved rather than against the table —
 * CLAUDE.md records a cart test that reported a store-B row deleted while the raw table still held
 * it. And `OrderRefund` is `Cachable` under `CACHE_STORE=array`, where an Eloquent read can outlive
 * the write that should have invalidated it.
 *
 * THE REFUSAL IS ASSERTED ON ITS REASON, never on a status alone. The guard answers 403 for a
 * platform-global type, for an unknown type, for a missing permission and for an unresolvable
 * tenant; a 403 from any of those and a 403 from the prohibition are the same status and different
 * facts.
 *
 * @see \App\Http\Middleware\BulkDeleteTenantGuard::FINANCIAL_RECORDS
 * @see \Tests\Feature\Commerce\RefundRecordCorrectionTest
 */
class RefundRecordDeletionProhibitionTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/bulk-delete';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertTrue(
            Schema::hasTable('order_refunds'),
            '`order_refunds` is absent from a database built by this repository\'s migrations, so '
            . 'every assertion in this file would be vacuous.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Fixture
    |--------------------------------------------------------------------------
    */

    /**
     * The module, through the production loader, and activated for the owner who will drive it.
     *
     * Three mechanisms and the first two are not enough — the shape
     * `BulkDeleteTestimonialTenancyTest::enableModule()` measured: the `add_on_managers` row makes
     * the module LOADABLE (`loadDynamicAddons()` has no `is_enable` predicate), and a
     * `userActiveModule` row for the OWNER makes it REACHABLE for that principal, because
     * `PlanModuleCheck` requires both `module_is_active()` and `ActivatedModule()`.
     *
     * AND THE ROW MUST EXIST BEFORE THE FIRST REQUEST: `activated_modules_for_owner()` memoises
     * through `app()->scoped()`, which lives for the whole test.
     */
    private function enableModule(?User $owner = null): void
    {
        if ($owner !== null) {
            \App\Models\userActiveModule::create([
                'user_id' => (int) $owner->id,
                'module' => 'BulkDelete',
            ]);
        }

        AddOnManager::create([
            'module' => 'BulkDelete',
            'name' => 'Bulk Delete',
            'monthly_price' => 0,
            'yearly_price' => 0,
            'is_enable' => 1,
            'package_name' => 'bulk-delete',
        ]);

        Cache::flush();

        $provider = new \App\Providers\PackageServiceProvider($this->app);
        $loadAddons = new \ReflectionMethod($provider, 'loadAddons');
        $loadAddons->setAccessible(true);
        $loadAddons->invoke($provider, ['BulkDelete']);
    }

    /** @return array{0: User, 1: Store} */
    private function tenant(): array
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);
        $merchant->current_store = $store->id;
        $merchant->save();

        return [User::find($merchant->id), $store];
    }

    private function shopper(Store $store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Shop',
            'last_name' => 'Per',
            'email' => 'shopper' . uniqid() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id,
            'status' => 1,
            'billable_id' => $store->created_by,
            'billable_type' => User::class,
        ]);
    }

    /**
     * A delivered, paid order whose lines can be returned.
     *
     * `delivered_status => 1` because the storefront refuses a refund request on an undelivered
     * order (the D3 eligibility rule), and `payment_status => 'Paid'` because the owner's `J39`-b
     * ruling made `store_order_financials.paid_amount` the bound on a refund: an order with
     * nothing collected has nothing refundable.
     */
    private function order(Store $store, Customer $owner): Order
    {
        return $this->makeOrder($store, [
            'product_order_id' => 'ORD-' . strtoupper(uniqid()),
            'customer_id' => $owner->id,
            'is_guest' => 0,
            'delivered_status' => 1,
            'payment_type' => 'cod',
            'payment_status' => 'Paid',
            'product_price' => 500,
            'delivery_price' => 20,
            'tax_price' => 20,
            'coupon_price' => 0,
            'final_price' => 540,
            'product_json' => json_encode([
                ['product_id' => 501, 'name' => 'Alpha', 'variant_id' => 0, 'qty' => 3, 'final_price' => 300],
                ['product_id' => 502, 'name' => 'Beta', 'variant_id' => 0, 'qty' => 2, 'final_price' => 200],
            ]),
        ]);
    }

    /** A settled refund row, written directly: this file is about DELETION, not about creation. */
    private function settledRefund(Store $store, Order $order): int
    {
        return (int) DB::table('order_refunds')->insertGetId([
            'order_id' => $order->id,
            'refund_status' => 'Refunded',
            'refund_reason' => 'Other',
            'custom_refund_reason' => 'goods returned',
            'product_refund_id' => json_encode([
                ['product_refund_id' => 501, 'return_price' => '100', 'quantity' => 1],
            ]),
            'product_refund_price' => '100',
            'refund_amount' => 100.00,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function testimonialFor(Store $store, string $label): int
    {
        return (int) DB::table('testimonials')->insertGetId([
            'category_id' => null,
            'product_id' => null,
            'title' => 'review-' . $label,
            'username' => 'reviewer-' . $label,
            'description' => 'a review belonging to ' . $label,
            'rating_no' => 5,
            'status' => 1,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * A request the guard will actually inspect.
     *
     * `handle()` opens with `if (! $this->isBulkDeleteRoute($request))`, and that reads
     * `$request->route()` — a bare `Request::create()` has no matched route, so the guard would
     * pass everything straight through and every case would prove nothing. And the actor must be
     * authenticated THROUGH THE GUARD (`auth()->user()`), not through `setUserResolver()`, because
     * `handle()` defers on a null user by design so a reordered stack still yields a sign-in
     * redirect.
     */
    private function bulkDeleteRequest(array $payload, User $actor): \Illuminate\Http\Request
    {
        $this->actingAs(User::find($actor->id));

        $request = \Illuminate\Http\Request::create(self::URI, 'POST', $payload);

        $route = new \Illuminate\Routing\Route(['POST'], self::URI, ['uses' => fn () => null]);
        $route->name(BulkDeleteTenantGuard::ROUTE_NAME);
        $route->bind($request);
        $request->setRouteResolver(fn () => $route);

        return $request;
    }

    /**
     * Run the guard and report whether the controller was reached, plus the guard's own answer.
     *
     * @return array{0: bool, 1: string}
     */
    private function throughTheGuard(array $payload, User $actor): array
    {
        $reached = false;

        $response = (new BulkDeleteTenantGuard())->handle(
            $this->bulkDeleteRequest($payload, $actor),
            function () use (&$reached) {
                $reached = true;

                return response('reached the controller', 200);
            }
        );

        return [$reached, (string) $response->getContent()];
    }

    /** The row, read two ways that cannot both be fooled by the same thing. */
    private function assertRefundRecordSurvives(int $refundId, string $because): void
    {
        $this->assertSame(
            1,
            DB::table('order_refunds')->where('id', $refundId)->count(),
            $because
        );

        $this->assertSame(
            1,
            OrderRefund::withoutGlobalScopes()->where('id', $refundId)->count(),
            $because . ' (read through withoutGlobalScopes(), because OrderRefund really filters '
            . 'and a scoped read answers against whichever tenant happens to be resolved)'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | THE PROHIBITION — all four principals, at the guard
    |--------------------------------------------------------------------------
    */

    /** THE HEADLINE: a merchant may not delete its own refund record. */
    public function test_a_merchant_cannot_delete_its_own_refund_record(): void
    {
        [$merchant, $store] = $this->tenant();
        $refundId = $this->settledRefund($store, $this->order($store, $this->shopper($store)));

        [$reached, $answer] = $this->throughTheGuard(
            ['type' => 'order-refunds', 'ids' => [$refundId]],
            $merchant
        );

        $this->assertFalse(
            $reached,
            'the guard passed an order-refunds bulk delete through to the vendored controller, '
            . 'whose body is `$model::whereIn(\'id\', $request->ids)->delete()`. The owner ruled on '
            . '2026-12-03 that ordinary deletion of a financial refund record is prohibited for '
            . 'merchants, staff AND platform operators. Answer was: ' . $answer
        );

        $this->assertRefundRecordSurvives(
            $refundId,
            'a merchant deleted its own settled refund record, which removes the one-row-per-order '
            . 'premise the whole no-double-payment argument rests on'
        );
    }

    /**
     * A staff member HOLDING the refund permission is refused too.
     *
     * This is the case that separates the ruling from the smaller alternative the owner was offered
     * (`J334` option B, a named permission on the door). A permission gate narrows staff and leaves
     * the record deletable; the ruling does not.
     */
    public function test_a_staff_member_holding_the_refund_permission_cannot_delete_a_refund_record(): void
    {
        [$owner, $store] = $this->tenant();
        $refundId = $this->settledRefund($store, $this->order($store, $this->shopper($store)));

        $staff = $this->makeStaff($owner, ['current_store' => $store->id]);
        $this->grantPermission(User::find($staff->id), 'Manage Order Refund Request');

        [$reached, $answer] = $this->throughTheGuard(
            ['type' => 'order-refunds', 'ids' => [$refundId]],
            User::find($staff->id)
        );

        $this->assertFalse(
            $reached,
            'a staff member holding `Manage Order Refund Request` reached the delete. The ruling is '
            . 'a prohibition, not a permission: holding the refund permission is what lets a staff '
            . 'member ACCEPT, CANCEL and PAY a refund, and the record is the evidence of those '
            . 'actions. Answer was: ' . $answer
        );

        $this->assertRefundRecordSurvives(
            $refundId,
            'a staff member holding the refund permission deleted the record of a refund they are '
            . 'the party accountable for'
        );
    }

    /** And a staff member holding nothing relevant, which is the shape the door shipped with. */
    public function test_a_staff_member_with_no_relevant_permission_cannot_delete_a_refund_record(): void
    {
        [$owner, $store] = $this->tenant();
        $refundId = $this->settledRefund($store, $this->order($store, $this->shopper($store)));

        $staff = $this->makeStaff($owner, ['current_store' => $store->id]);

        [$reached, $answer] = $this->throughTheGuard(
            ['type' => 'order-refunds', 'ids' => [$refundId]],
            User::find($staff->id)
        );

        $this->assertFalse($reached, 'answer was: ' . $answer);

        $this->assertRefundRecordSurvives(
            $refundId,
            'a staff member holding neither `Manage Order Refund Request` nor any `Delete *` name '
            . 'deleted a settled refund record'
        );
    }

    /**
     * THE PLATFORM OPERATOR, which is the half of the ruling that is not ordinary tightening.
     *
     * `FINANCIAL_RECORDS` is checked AHEAD of the operator bypass, deliberately and by the owner's
     * instruction: *there is no operator exemption here*. This case is driven at the guard rather
     * than over HTTP because the module's plan gate sits BEHIND the guard — an operator with no
     * `userActiveModule` row is refused by that gate whether or not the prohibition exists, so an
     * HTTP case would photograph the plan gate and call it the prohibition.
     */
    public function test_the_platform_operator_cannot_delete_a_refund_record_either(): void
    {
        [, $store] = $this->tenant();
        $refundId = $this->settledRefund($store, $this->order($store, $this->shopper($store)));

        $operator = $this->makePlatformAdmin(['current_store' => $store->id]);

        [$reached, $answer] = $this->throughTheGuard(
            ['type' => 'order-refunds', 'ids' => [$refundId]],
            $operator
        );

        $this->assertFalse(
            $reached,
            'THE PLATFORM OPERATOR reached the delete. The owner\'s 2026-12-03 ruling names all '
            . 'three principals and states there is no operator exemption, which is why the '
            . 'financial-record list is checked ahead of the operator bypass. Answer was: ' . $answer
        );

        $this->assertRefundRecordSurvives(
            $refundId,
            'the platform operator deleted a merchant\'s settled refund record'
        );
    }

    /**
     * THE REFUSAL NAMES THE PROHIBITION.
     *
     * Four other branches of this guard also answer 403 — platform-global, unknown type, missing
     * permission, unresolvable tenant. A reader who meets a generic "Permission denied." cannot
     * tell which fired, and a merchant who meets it cannot tell that the record is protected
     * rather than that they are under-permissioned.
     */
    public function test_the_refusal_names_the_prohibition_rather_than_a_generic_permission_error(): void
    {
        [$merchant, $store] = $this->tenant();
        $refundId = $this->settledRefund($store, $this->order($store, $this->shopper($store)));

        [, $answer] = $this->throughTheGuard(
            ['type' => 'order-refunds', 'ids' => [$refundId]],
            $merchant
        );

        $this->assertStringContainsString(
            'not permitted',
            $answer,
            'the refusal should name the prohibition. A bare `Permission denied.` is what four '
            . 'other branches of this guard answer, so it cannot be told apart from them.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | CONTROLS — so the prohibition cannot be "passed" by a door that refuses everybody
    |--------------------------------------------------------------------------
    */

    /**
     * THE CONTROL FOR EVERY CASE ABOVE: the same principal, the same door, the same request shape,
     * a type that is not a financial record — and it reaches the controller.
     *
     * Without this, a guard that returned 403 unconditionally would pass all four cases above.
     */
    public function test_the_same_merchant_still_reaches_the_controller_for_a_non_financial_type(): void
    {
        [$merchant, $store] = $this->tenant();
        $this->grantPermission($merchant, 'Delete Testimonial');

        $testimonialId = $this->testimonialFor($store, 'control');

        [$reached, $answer] = $this->throughTheGuard(
            ['type' => 'testimonial', 'ids' => [$testimonialId]],
            User::find($merchant->id)
        );

        $this->assertTrue(
            $reached,
            'the guard refused a NON-financial type for a merchant holding the matching permission '
            . 'over their own row. The prohibition must cover the financial records and nothing '
            . 'else; refusing generally would be a behaviour change nobody asked for and would '
            . 'make every refusal above vacuous. Answer was: ' . $answer
        );
    }

    /**
     * And the operator still reaches the platform-administration types an earlier owner decision
     * deliberately left them. The financial-record list is checked ahead of the operator bypass, so
     * a mistake there refuses the operator everything.
     */
    public function test_the_operator_still_reaches_platform_administration_types(): void
    {
        [, $store] = $this->tenant();
        $operator = $this->makePlatformAdmin(['current_store' => $store->id]);

        foreach (['country', 'state', 'city', 'newsletter'] as $type) {
            [$reached, $answer] = $this->throughTheGuard(['type' => $type, 'ids' => [1]], $operator);

            $this->assertTrue(
                $reached,
                "the operator was refused bulk type '{$type}'. The financial-record check ahead of "
                . 'the operator bypass must cover ONLY the types in FINANCIAL_RECORDS. Answer was: '
                . $answer
            );
        }
    }

    /**
     * The sibling financial record is still refused. `plan-order` went into this list on the
     * owner's 2026-11-11 instruction and a change to the list must not displace it.
     */
    public function test_the_subscription_payment_record_is_still_refused_as_well(): void
    {
        [$merchant] = $this->tenant();

        [$reached, $answer] = $this->throughTheGuard(
            ['type' => 'plan-order', 'ids' => [1]],
            $merchant
        );

        $this->assertFalse($reached, 'answer was: ' . $answer);
        $this->assertStringContainsString('not permitted', $answer);
    }

    /*
    |--------------------------------------------------------------------------
    | THE FULL HTTP STACK, with its own positive control
    |--------------------------------------------------------------------------
    */

    /**
     * END TO END: the real route, the real module, the real guard on the resolved stack — and the
     * same session deletes a testimonial, which is what makes "the refund row survived" a
     * measurement rather than a 404.
     */
    public function test_over_http_the_refund_record_survives_while_the_same_session_deletes_a_testimonial(): void
    {
        [$merchant, $store] = $this->tenant();
        $this->grantPermission($merchant, 'Delete Testimonial');
        $merchant = User::find($merchant->id);

        $refundId = $this->settledRefund($store, $this->order($store, $this->shopper($store)));
        $testimonialId = $this->testimonialFor($store, 'http-control');

        $this->enableModule($merchant);

        /* PREMISE: the route resolves to the vendored controller WITH the guard on the stack. */
        $route = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())->first(
            fn ($r) => $r->uri() === 'bulk-delete' && in_array('POST', $r->methods(), true)
        );
        $this->assertNotNull($route, 'the module did not register POST bulk-delete');
        $this->assertStringContainsString('BulkDeleteController', (string) $route->getActionName());
        $this->assertContains(
            BulkDeleteTenantGuard::class,
            \Illuminate\Support\Facades\Route::gatherRouteMiddleware($route),
            'the guard is not on the resolved stack, so the refusal below would be something else'
        );

        $this->actingAs($merchant)->post(self::URI, [
            'type' => 'order-refunds',
            'ids' => [$refundId],
        ]);

        $this->assertRefundRecordSurvives(
            $refundId,
            'end to end, through the real route and the real vendored controller, a merchant '
            . 'deleted its own settled refund record'
        );

        /* THE CONTROL, in the same session: the door is live and the only difference is the type. */
        $this->actingAs($merchant)->post(self::URI, [
            'type' => 'testimonial',
            'ids' => [$testimonialId],
        ]);

        $this->assertSame(
            0,
            DB::table('testimonials')->where('id', $testimonialId)->count(),
            'THE CONTROL FAILED, so the case above measured nothing: this session could not delete '
            . 'anything through this door, and "the refund row survived" is what a 404, an absent '
            . 'module or a refused plan gate also produces.'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | WHAT THE PROHIBITION IS FOR — the duplicate-payment property, driven
    |--------------------------------------------------------------------------
    */

    /**
     * THE REASON THE PROHIBITION IS A MONEY CONTROL.
     *
     * The storefront's creation guard is a raw `exists()` on `order_id`. If a refund record can be
     * removed, that check answers false and a second request can be created, approved and paid out
     * — with the entitlement ceiling intact, because `OrderEntitlementReversal` preserves
     * `paid_amount` by design.
     *
     * So: create the record, attempt the deletion, and then ask the storefront for a second refund
     * on the same order AS THE SHOPPER WHO OWNS IT. The refusal must name its reason — a 302 from a
     * missing row, a 302 from an ownership failure and a 302 from the duplicate check are the same
     * status and three different facts.
     */
    public function test_the_duplicate_refund_check_still_refuses_a_second_request_after_a_refused_deletion(): void
    {
        [$merchant, $store] = $this->tenant();
        $shopper = $this->shopper($store);
        $order = $this->order($store, $shopper);
        $refundId = $this->settledRefund($store, $order);

        /* The attempted deletion, at the guard. */
        [$reached] = $this->throughTheGuard(
            ['type' => 'order-refunds', 'ids' => [$refundId]],
            $merchant
        );
        $this->assertFalse($reached, 'premise: the deletion must have been refused');

        $this->assertRefundRecordSurvives($refundId, 'premise: the record must still be there');

        /* And the duplicate check, driven at the storefront door that enforces it. */
        $response = $this->actingAs($shopper, 'customers')
            ->post('/' . $store->slug . '/order-refund-request/' . $order->id, [
                'order_id' => $order->id,
                'product_refund_id' => [501],
                'quantity' => [1, 0],
                'return_price' => ['P', 'P'],
                'product_sub_total' => 100,
                'refund_reason' => 'Other',
                'custom_refund_reason' => 'second attempt',
            ]);

        $response->assertStatus(302);
        $response->assertSessionHas(
            'error',
            __('A refund has already been requested for this order.'),
            );

        $this->assertSame(
            1,
            DB::table('order_refunds')->where('order_id', $order->id)->count(),
            'a SECOND refund row exists for this order. That is the double-payment channel: a new '
            . 'Processing row can be approved and paid while store_order_financials.paid_amount is '
            . 'preserved by design, so the entitlement ceiling has not shrunk to stop it.'
        );
    }
}
