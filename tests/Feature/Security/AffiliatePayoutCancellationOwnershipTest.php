<?php

namespace Tests\Feature\Security;

use App\Models\Customer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\Security\EnablesWorkdoModules;

/**
 * `GAP-1143` -- THE AFFILIATE PAYOUT CANCELLATION, DRIVEN THROUGH THE REAL VENDORED ROUTE.
 * ========================================================================================
 *
 * `packages/workdo/ProductAffiliate/src/routes/web.php` declares `GET request-amount-cancel/{id}`
 * in a `['web']`-only group: no `auth`, no `PlanModuleCheck`, no permission.
 * `ProductAffiliateController::requestCancel()` requires a `customers` session and takes the STORE
 * from that principal -- and then uses the ROUTE's `{id}` as `req_user_id`:
 *
 *     TransactionOrder::where('req_user_id', $id)->where('store_id', $store->id)
 *         ->orderBy('id', 'desc')->first()->delete();
 *
 * Two defects, both measured here before the guard existed:
 *
 *   (a) IDENTITY. `{id}` is never compared with the signed-in shopper, so any shopper of the store
 *       destroys any other shopper's newest payout row. The module's own view only ever builds the
 *       link with `auth()->guard('customers')->user()->id` (`pages/tabs_view.blade.php:144`), so
 *       nothing about the feature needs a foreign id.
 *   (b) STATUS. There is no status predicate at all, and `tabs_view.blade.php:9` only offers the
 *       button while a PENDING row exists (`where('status', 1)`). So the newest row the handler
 *       deletes can be a rejection (`0`) or an APPROVED PAYOUT (`2`) -- the merchant's own record
 *       of money that has left -- and a shopper reaches that with no attack at all, by re-visiting
 *       the cancel link after their request was approved.
 *
 * WHY (b) IS A MONEY QUESTION AND NOT TIDY-UP. Three first-party and vendored readers compute a
 * referrer's real entitlement as `commission_amount - SUM(req_amount WHERE status = 2)`:
 * {@see \App\Support\Referrals\ReferralRewards::paidOutTo()} (the reversal clamp),
 * `ProductAffiliateController::requestedAmount()` (the merchant's accept gate, `req_amount >
 * netAmount`) and `requestedAmountSent()` (the shopper's own request screen). Deleting an approved
 * row makes that sum SMALLER, so the entitlement is LARGER in all three: the shopper can request
 * the same money a second time and the merchant's gate admits it, and a later reversal recovers
 * more than the referrer still owes while writing NO `referral.commission.shortfall` row -- which
 * is the sole evidence behind the owner question `J310`.
 *
 * The control is host-side (`packages/workdo/` is vendored): `ModuleStorefrontInputGuard`, which is
 * appended to the `web` group in `bootstrap/app.php`, so it survives `route:cache` and a module
 * route re-declaration. A route re-declaration would NOT work -- module route files load from
 * `app->booted()`, after `routes/web.php`, and `RouteCollection` keys on method+domain+uri.
 */
class AffiliatePayoutCancellationOwnershipTest extends SecurityTestCase
{
    use EnablesWorkdoModules;
    use RefreshDatabase;

    private function enable(array $modules): void
    {
        $failed = $this->enableWorkdoModules($modules);

        foreach ($modules as $module) {
            $this->assertNotEmpty(
                array_filter(Route::getRoutes()->getRoutes(), fn ($r) => str_starts_with(ltrim($r->getActionName(), '\\'), 'Workdo\\' . $module . '\\')),
                "Premise: {$module} is not loaded, so this test would reach nothing. Failed migrations: " . implode('; ', $failed)
            );
        }

        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('transaction_orders'), 'Premise: the payout table is missing.');
    }

    private function aShopperOf($store, string $tag): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Aff', 'last_name' => $tag, 'email' => 'aff-' . $tag . '-' . uniqid() . '@example.test',
            'mobile' => '555' . random_int(100000, 999999), 'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'status' => 1, 'register_type' => 'email', 'commission_amount' => 500,
        ]);
    }

    private function payout(int $storeId, int $customerId, int $status, float $amount = 100): int
    {
        return (int) DB::table('transaction_orders')->insertGetId([
            'req_amount' => $amount, 'req_user_id' => $customerId, 'status' => $status,
            'date' => now()->toDateString(), 'store_id' => $storeId, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * A SHOPPER AS PRODUCTION HAS ONE. `actingAs($c, 'customers')` also calls `shouldUse('customers')`,
     * which makes `auth()->user()` -- the DEFAULT guard, web-only by design -- answer with the Customer
     * and lets `StoreScope` resolve a tenant for a shopper. CLAUDE.md records that as a measured false
     * reading. The default guard goes back to `web`, which is what a real storefront request has.
     */
    private function asAShopper(Customer $customer): self
    {
        // Drop any guard a previous leg of the same test resolved (a merchant or the operator on
        // `web`), so that the premise below is a statement about this request and not about the last.
        $this->app['auth']->forgetGuards();
        $this->actingAs($customer, 'customers');
        $this->app['auth']->shouldUse('web');
        $this->assertNull(auth()->user(), 'Premise: the default guard holds nobody, as on a real storefront request.');

        return $this;
    }

    /** The raw row, never Eloquent: `TransactionOrder` is `Cachable`, so a model read can serve a row the table no longer holds. */
    private function rowExists(int $id): bool
    {
        return DB::table('transaction_orders')->where('id', $id)->exists();
    }

    /**
     * THE REASON, NOT THE STATUS -- and here the two refusals really are distinguishable, which
     * CLAUDE.md records is usually NOT the case for a flash.  `ModuleStorefrontInputGuard::deny()`
     * flashes `__('Permission denied')` and `requestCancel()`'s own else-branch flashes
     * `__('Permission Denied')`; `resources/lang/en.json` maps the first to `'Permission denied '`
     * (trailing space) and the second to itself, so after translation they are different strings.
     * A guard deleted would leave the handler's success flash instead, and this fails on it.
     */
    private function assertRefusedByTheGuard($response): void
    {
        $this->assertRefusedWithoutLogout($response);
        $response->assertSessionHas('error', __('Permission denied'));
        $this->assertNotSame(__('Permission Denied'), session('error'), 'The handler refused, not the guard: this request never reached the control under test.');
        $response->assertSessionMissing('success');
    }

    private function assertRefusedWithoutLogout($response): void
    {
        $this->assertTrue(
            $response->isRedirect() || $response->status() === 403,
            'Expected a redirect or a 403, got ' . $response->status()
        );
        $this->assertNotSame(401, $response->status(), 'A 401 is a forced logout in the shipped Flutter app.');
        $this->assertNotSame(404, $response->status(), 'A 404 means the route is not there and the row assertion proves nothing.');
    }

    // ---- (a) identity --------------------------------------------------------------------------

    public function test_a_shopper_cannot_cancel_another_shoppers_payout_request(): void
    {
        $this->enable(['ProductAffiliate']);
        [, $store] = $this->makeTenant();
        $victim = $this->aShopperOf($store, 'victim');
        $attacker = $this->aShopperOf($store, 'attacker');
        $victimsRow = $this->payout((int) $store->id, (int) $victim->id, 1);
        $attackersRow = $this->payout((int) $store->id, (int) $attacker->id, 1);

        $response = $this->asAShopper($attacker)->get('/request-amount-cancel/' . $victim->id);

        $this->assertRefusedByTheGuard($response);
        $this->assertTrue($this->rowExists($victimsRow), 'A shopper destroyed another shopper of the same store\'s payout request.');

        // POSITIVE CONTROL, and it is what makes the assertion above mean anything: the same
        // principal, the same route and verb, succeeding on the row they own. A plan gate or a
        // missing route cannot refuse one of these and admit the other.
        $this->asAShopper($attacker)->get('/request-amount-cancel/' . $attacker->id);
        $this->assertFalse($this->rowExists($attackersRow), 'Premise: a shopper can still cancel their OWN pending request.');
    }

    public function test_the_id_is_the_route_parameter_and_a_query_or_body_key_cannot_move_it(): void
    {
        $this->enable(['ProductAffiliate']);
        [, $store] = $this->makeTenant();
        $victim = $this->aShopperOf($store, 'victim');
        $attacker = $this->aShopperOf($store, 'attacker');
        $victimsRow = $this->payout((int) $store->id, (int) $victim->id, 1);
        $this->payout((int) $store->id, (int) $attacker->id, 1);

        // The handler takes `$id` as a METHOD ARGUMENT, so it reads the ROUTE parameter and a body key
        // cannot change it. A guard that authorised the QUERY's id would admit this request.
        $response = $this->asAShopper($attacker)->get('/request-amount-cancel/' . $victim->id . '?id=' . $attacker->id);

        $this->assertRefusedByTheGuard($response);
        $this->assertTrue($this->rowExists($victimsRow), 'A query id authorised a row the route did not name.');
    }

    // ---- cross-tenant: the handler states the store from the principal ---------------------------

    public function test_a_shopper_of_another_store_reaches_no_row_of_this_one(): void
    {
        $this->enable(['ProductAffiliate']);
        [, $storeA] = $this->makeTenant();
        [, $storeB] = $this->makeTenant();
        $this->assertNotSame((int) $storeA->id, (int) $storeB->id, 'Premise: two stores.');
        $victim = $this->aShopperOf($storeA, 'a-victim');
        $outsider = $this->aShopperOf($storeB, 'b-outsider');
        $victimsRow = $this->payout((int) $storeA->id, (int) $victim->id, 1);

        $this->asAShopper($outsider)->get('/request-amount-cancel/' . $victim->id);

        $this->assertTrue($this->rowExists($victimsRow), "A shopper of store B destroyed a store A row.");
    }

    // ---- (b) status: the approved payout ---------------------------------------------------------

    public function test_a_cancellation_cannot_destroy_a_payout_the_merchant_approved(): void
    {
        $this->enable(['ProductAffiliate']);
        [, $store] = $this->makeTenant();
        $shopper = $this->aShopperOf($store, 'paid');
        $approved = $this->payout((int) $store->id, (int) $shopper->id, 2, 100);

        // No attack and no foreign id: the shopper re-visits their own cancel link after the merchant
        // approved the request it was offered for.
        $response = $this->asAShopper($shopper)->get('/request-amount-cancel/' . $shopper->id);

        $this->assertRefusedByTheGuard($response);
        $this->assertTrue(
            $this->rowExists($approved),
            'A shopper destroyed the merchant\'s record of an approved payout, which raises their own entitlement by that amount at all three readers.'
        );
        $this->assertSame(
            100.0,
            round((float) DB::table('transaction_orders')->where('store_id', $store->id)->where('req_user_id', $shopper->id)->where('status', 2)->sum('req_amount'), 2),
            'The paid-out sum the reversal clamp and the merchant accept gate both read moved.'
        );
    }

    public function test_a_rejected_request_is_not_destroyed_either(): void
    {
        $this->enable(['ProductAffiliate']);
        [, $store] = $this->makeTenant();
        $shopper = $this->aShopperOf($store, 'rejected');
        $rejected = $this->payout((int) $store->id, (int) $shopper->id, 0, 70);

        $this->assertRefusedByTheGuard($this->asAShopper($shopper)->get('/request-amount-cancel/' . $shopper->id));

        $this->assertTrue($this->rowExists($rejected), "A shopper erased the merchant's rejection of their request.");
    }

    public function test_only_the_pending_row_goes_when_an_older_approved_one_sits_beside_it(): void
    {
        $this->enable(['ProductAffiliate']);
        [, $store] = $this->makeTenant();
        $shopper = $this->aShopperOf($store, 'both');
        $approved = $this->payout((int) $store->id, (int) $shopper->id, 2, 100);
        $pending = $this->payout((int) $store->id, (int) $shopper->id, 1, 60);

        $this->asAShopper($shopper)->get('/request-amount-cancel/' . $shopper->id);

        $this->assertFalse($this->rowExists($pending), 'Premise: the pending request is still cancellable.');
        $this->assertTrue($this->rowExists($approved), 'The approved payout beside it went too.');
    }

    // ---- every other principal --------------------------------------------------------------------

    public function test_no_principal_but_a_shopper_reaches_the_cancellation(): void
    {
        $this->enable(['ProductAffiliate']);
        [$merchant, $store] = $this->makeTenant();
        $victim = $this->aShopperOf($store, 'victim');
        $driver = \App\Models\DeliveryBoy::find(DB::table('delivery_boys')->insertGetId([
            'name' => 'Driver', 'email' => 'drv-' . uniqid() . '@example.test', 'password' => bcrypt('not-a-real-password'),
            'store_id' => $store->id, 'created_by' => $merchant->id, 'created_at' => now(), 'updated_at' => now(),
        ]));
        $operator = $this->makePlatformAdmin();

        // A MERCHANT'S AND A DRIVER'S SANCTUM TOKEN. `custom.auth` logs a token's owner into whichever
        // guard matches the TOKENABLE CLASS, so a merchant token leaves `auth('customers')` null and a
        // handler shaped `if (! auth('customers')->user()) { ... }` takes the attacker's branch. This
        // route carries no `custom.auth` at all -- asserted rather than assumed -- so the token is inert
        // here; a customer-token probe alone would prove nothing either way.
        $this->assertNotContains(
            \App\Http\Middleware\CustomAuth::class,
            app('router')->gatherRouteMiddleware(Route::getRoutes()->getByName('request.amount.cancel')),
            'The route now resolves a bearer token, so the token legs below are no longer inert.'
        );

        /*
         * ONE ROW PER PRINCIPAL, INSERTED IMMEDIATELY BEFORE ITS OWN REQUEST, because the handler
         * deletes the NEWEST row of that `req_user_id`: five rows inserted up front would let every
         * leg but the last pass while a deletion really happened, which is this suite's own
         * "the test cannot tell the two readings apart" trap.
         */
        $drive = function (string $who, callable $request) use ($store, $victim): void {
            $row = $this->payout((int) $store->id, (int) $victim->id, 1);
            $before = DB::table('transaction_orders')->where('req_user_id', $victim->id)->count();

            $this->assertRefusedWithoutLogout($request());

            $this->assertTrue($this->rowExists($row), "A {$who} destroyed a shopper's payout row through the shopper's own door.");
            $this->assertSame($before, DB::table('transaction_orders')->where('req_user_id', $victim->id)->count(), "A {$who} removed one of the victim's rows.");
        };

        $drive('anonymous caller', fn () => $this->get('/request-amount-cancel/' . $victim->id));
        $drive('merchant web session', fn () => $this->actingAs($merchant->fresh())->get('/request-amount-cancel/' . $victim->id));
        $drive('platform operator', fn () => $this->actingAs($operator->fresh())->get('/request-amount-cancel/' . $victim->id));
        $drive('merchant bearer token', fn () => $this->withHeader('Authorization', 'Bearer ' . $merchant->fresh()->createToken('probe')->plainTextToken)->get('/request-amount-cancel/' . $victim->id));
        $drive('driver bearer token', fn () => $this->withHeader('Authorization', 'Bearer ' . $driver->createToken('probe')->plainTextToken)->get('/request-amount-cancel/' . $victim->id));

        // THE PREMISE ALL FIVE LEGS REST ON: the victim's own newest row really is cancellable, so
        // "nothing was deleted" above is a refusal and not an inert route.
        $own = $this->payout((int) $store->id, (int) $victim->id, 1);
        $this->asAShopper($victim)->get('/request-amount-cancel/' . $victim->id);
        $this->assertFalse($this->rowExists($own), 'Premise: the shopper whose row it is can still cancel it, so the five refusals above mean something.');
    }

    // ---- the control is middleware, so prove the route carries it ------------------------------------

    public function test_the_route_carries_the_guard_that_owns_it(): void
    {
        $this->enable(['ProductAffiliate']);

        $route = Route::getRoutes()->getByName('request.amount.cancel');

        $this->assertNotNull($route, 'Premise: the route is not registered.');
        $this->assertContains(
            \App\Http\Middleware\ModuleStorefrontInputGuard::class,
            app('router')->gatherRouteMiddleware($route),
            'The guard is not on the route, so every refusal above came from somewhere else.'
        );
        $this->assertSame(
            'guarded:ModuleStorefrontInputGuard',
            \App\Support\ModuleRouteManifest::ANONYMOUS_BY_DESIGN['GET request-amount-cancel/{id}'] ?? null,
            'The classification no longer names the control that enforces it.'
        );
        $this->assertContains(
            'request.amount.cancel',
            \App\Http\Middleware\ModuleStorefrontInputGuard::ROUTE_NAMES,
            'The guard has no rule for this route name, so it passes the request straight through.'
        );
    }
}
