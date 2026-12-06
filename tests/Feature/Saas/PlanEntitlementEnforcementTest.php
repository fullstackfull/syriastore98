<?php

namespace Tests\Feature\Saas;

use App\Models\Plan;
use App\Models\User;
use App\Support\Saas\PlanEntitlements;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;

/**
 * SAAS-001 — «حدود الاستخدام» BINDS, AND THE REFUSAL IS READABLE.
 * =================================================================================================
 *
 * The requirement's fourth limb is *usage limits*, and a stored limit nobody enforces is not it.
 * These cases drive a merchant **on a restricted plan** at the quota doors and assert three things
 * the previous instruments did not:
 *
 *  1. the limit refuses — nothing is created past the cap;
 *  2. the merchant is told WHY, in words that are true of their own state (a plan whose cap is `0`
 *     is not "a limit used up", and an account with no plan has no limit at all);
 *  3. the refusal exists in BOTH shipped languages, asserted by resolving it under each locale
 *     rather than by reading a JSON file — a key present in `ar.json` but never looked up is the
 *     commonest way a bilingual claim is false.
 *
 * -------------------------------------------------------------------------------------------------
 * THE STAFF-SEAT DOOR IS THE ONE THIS FILE EXISTS FOR, AND IT WAS ANSWERING HTTP 500.
 * -------------------------------------------------------------------------------------------------
 *
 * `GAP-354` closed `StoreController::store()` and `ProductController::store()` against a plan that
 * may not exist, and `PlanRequestController` was closed as its third site.
 * `UserController::store()` — the staff seat — still read `$plan->max_users` on a `Plan::find()`
 * that can answer null, and no census looked at it. `test_the_staff_seat_door_refuses_a_merchant_
 * with_no_plan_instead_of_failing` is the case that would have caught it; it is driven against the
 * handler through the router, and the `assertNotSame(500, ...)` is keyed on the STATUS only as a
 * premise — the assertion that matters is that no `users` row was written and that the flash names
 * the cause.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY A SEPARATE AUTHORITY, ASSERTED RATHER THAN ASSUMED.
 * -------------------------------------------------------------------------------------------------
 *
 * `test_the_authority_agrees_with_the_expression_it_replaced` re-implements the exact comparison
 * the handler used to carry (`$used < $cap || $cap == -1`) and asserts agreement across the row
 * shapes `plans` can really hold, INCLUDING `'0'` (the column default) and `'-1'`. That is the
 * guard against the commonest regression in a consolidation: normalising `0` into the unlimited
 * sentinel, which would hand every merchant on a zero-seat plan an unlimited allowance.
 */
final class PlanEntitlementEnforcementTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
        Cache::forget('super_admin_details');
        Cache::forget('admin_details');
    }

    private function plan(array $overrides = []): Plan
    {
        return Plan::create(array_merge([
            'name' => 'Restricted ' . $this->uniqueFixtureRef(),
            'price' => 10,
            'duration' => 'Month',
            'max_stores' => 1,
            'max_products' => 1,
            'max_users' => 0,
            'storage_limit' => 10,
            'themes' => 'stylique',
            'trial' => 0,
            'trial_days' => 0,
        ], $overrides));
    }

    /** @return array{0: User, 1: Plan, 2: int} */
    private function merchantOn(array $planOverrides = []): array
    {
        $plan = $this->plan($planOverrides);

        [$merchant] = $this->makeTenant();
        $merchant->plan_id = $plan->id;
        $merchant->save();

        /* See `test_the_staff_seat_door_refuses_a_merchant_with_no_plan_instead_of_failing` for why
           the permission is granted in every fixture that drives the door. */
        $role = $this->grantPermission($merchant, 'Create User');

        return [$merchant->fresh(), $plan, (int) $role->id];
    }

    /**
     * A VALID seat payload, role included.
     *
     * `UserController::store()` refuses a role that is not the actor's own tenant's (the `S13`
     * privilege-escalation fix), so a payload with no role never reaches the creation this file's
     * control cases assert. The role is the one `grantPermission()` built, which already carries
     * `created_by = creatorId()` and `store_id = current_store`.
     */
    private function staffPayload(?int $roleId = null): array
    {
        $ref = $this->uniqueFixtureRef();

        return [
            'name' => 'Seat ' . $ref,
            'email' => 'seat' . $ref . '@example.test',
            'password' => 'Str0ng-passw0rd!',
            'password_confirmation' => 'Str0ng-passw0rd!',
            'role' => $roleId,
        ];
    }

    // ----------------------------------------------------------------- the staff-seat door

    /**
     * THE FOURTH `GAP-354` SITE. A merchant with no readable plan invites a staff member.
     */
    #[Test]
    public function test_the_staff_seat_door_refuses_a_merchant_with_no_plan_instead_of_failing(): void
    {
        [$merchant] = $this->makeTenant();
        $merchant->plan_id = null;
        $merchant->save();

        /* THE PERMISSION IS GRANTED SO THE QUOTA IS WHAT THE TEST MEASURES. Without it the handler
           answers a 401 JSON before the seat check runs, which would pass an "it was not created"
           assertion for the wrong reason — the fourth way a test passes falsely that CLAUDE.md
           records. */
        $this->grantPermission($merchant, 'Create User');

        $before = DB::table('users')->count();

        $response = $this->actingAs($merchant->fresh())->post(route('users.store'), $this->staffPayload());

        $this->assertNotSame(500, $response->getStatusCode(),
            'premise: a planless merchant must not fatal the staff-seat door. Before this slice '
            . 'this read 500 — ErrorException, "Attempt to read property \"max_users\" on null".');

        $this->assertSame($before, DB::table('users')->count(),
            'and no seat may be created for an account with no subscription');

        /* KEYED ON THE REASON, NOT THE STATUS. CLAUDE.md §1: a 302 from a missing row and a 302
           from a refusal are the same status and opposite facts. */
        $response->assertSessionHas('error');
        $this->assertStringContainsString('no subscription', (string) session('error'),
            'the refusal must say the account has no subscription — "your limit is over" is false '
            . 'for an account that has no limit');
    }

    #[Test]
    public function test_a_plan_with_no_seats_refuses_and_says_the_plan_does_not_include_one(): void
    {
        [$merchant, $plan] = $this->merchantOn(['max_users' => 0]);

        $before = DB::table('users')->count();

        $response = $this->actingAs($merchant)->post(route('users.store'), $this->staffPayload());

        $this->assertSame($before, DB::table('users')->count(),
            'a plan offering zero seats must create none');

        $response->assertSessionHas('error');
        $flash = (string) session('error');

        $this->assertStringContainsString($plan->name, $flash,
            'the refusal names the plan the merchant actually holds, so they know what to upgrade from');
        $this->assertStringContainsString('does not include a staff account', $flash,
            'a cap of zero is "not included", never "used up": the merchant has used nothing');
    }

    #[Test]
    public function test_a_plan_whose_seats_are_all_taken_refuses_and_says_so(): void
    {
        [$merchant, $plan] = $this->merchantOn(['max_users' => 1]);

        /* One seat, already taken. */
        $this->makeStaff($merchant);

        $before = DB::table('users')->count();

        $response = $this->actingAs($merchant->fresh())->post(route('users.store'), $this->staffPayload());

        $this->assertSame($before, DB::table('users')->count(),
            'the second seat on a one-seat plan must be refused');

        $flash = (string) session('error');
        $this->assertStringContainsString($plan->name, $flash);
        $this->assertStringContainsString('using all of them', $flash,
            'an exhausted allowance is worded as exhausted, which is true here and false for a zero cap');
    }

    /**
     * AND THE PLAN THAT DOES ALLOW IT STILL ALLOWS IT. The control — a consolidation that refuses
     * everything passes every refusal assertion above.
     */
    #[Test]
    public function test_a_plan_with_a_free_seat_still_admits_one(): void
    {
        [$merchant, , $roleId] = $this->merchantOn(['max_users' => 3]);

        $before = DB::table('users')->count();

        $this->actingAs($merchant)->post(route('users.store'), $this->staffPayload($roleId))
            ->assertSessionHasNoErrors();

        $this->assertSame($before + 1, DB::table('users')->count(),
            'a plan with seats left must create the seat: this slice refuses nothing new');
    }

    /**
     * THE UNLIMITED SENTINEL IS `-1` AND IT IS NOT `0`.
     */
    #[Test]
    public function test_an_unlimited_seat_plan_admits_a_seat_past_any_count(): void
    {
        [$merchant, , $roleId] = $this->merchantOn(['max_users' => -1]);

        $this->makeStaff($merchant);
        $this->makeStaff($merchant);
        $this->makeStaff($merchant);

        $before = DB::table('users')->count();

        $this->actingAs($merchant->fresh())->post(route('users.store'), $this->staffPayload($roleId));

        $this->assertSame($before + 1, DB::table('users')->count(),
            '`max_users = -1` is the no-cap sentinel every existing door reads');
    }

    // ----------------------------------------------------------------- the authority itself

    #[Test]
    public function test_the_authority_agrees_with_the_expression_it_replaced(): void
    {
        /* The expression `UserController::store()` carried, verbatim in its own terms. */
        $legacy = static fn (float $used, string $cap): bool => $used < $cap || $cap == -1;

        $cases = [
            ['0', 0.0], ['0', 5.0],
            ['1', 0.0], ['1', 1.0], ['1', 2.0],
            ['5', 4.0], ['5', 5.0],
            ['-1', 0.0], ['-1', 999.0],
        ];

        foreach ($cases as [$cap, $used]) {
            [$merchant] = $this->merchantOn(['max_users' => $cap]);

            $this->assertSame(
                $legacy($used, $cap),
                PlanEntitlements::forOwner($merchant)->allowsOneMore(PlanEntitlements::STAFF, $used),
                sprintf('cap %s with %s used must answer exactly as the replaced expression did', $cap, $used)
            );
        }
    }

    /**
     * A NON-NUMERIC CAP IS UNREADABLE, NOT UNLIMITED. `plans.max_users` is a string column, so an
     * imported or hand-edited row can hold anything; reading it as the sentinel would hand out an
     * unlimited allowance on a typo.
     */
    #[Test]
    public function test_an_unreadable_cap_refuses_rather_than_granting_everything(): void
    {
        [$merchant, $plan] = $this->merchantOn(['max_users' => 'unlimited']);

        $entitlements = PlanEntitlements::forOwner($merchant);

        $this->assertNull($entitlements->limit(PlanEntitlements::STAFF),
            'a cap that is not a number has no readable value');
        $this->assertFalse($entitlements->allowsOneMore(PlanEntitlements::STAFF, 0.0),
            'and an unreadable cap must refuse, never grant');
        $this->assertStringContainsString($plan->name, $entitlements->refusal(PlanEntitlements::STAFF));
        $this->assertStringContainsString('does not record a limit', $entitlements->refusal(PlanEntitlements::STAFF));
    }

    /**
     * THE QUOTA BELONGS TO THE ACCOUNT THAT PAYS FOR IT, so a staff member reads their merchant's
     * plan and not their own blank `plan_id`.
     */
    #[Test]
    public function test_a_staff_member_resolves_their_merchants_entitlements(): void
    {
        [$merchant, $plan] = $this->merchantOn(['max_products' => 7]);

        $staff = $this->makeStaff($merchant, ['plan_id' => null]);

        $entitlements = PlanEntitlements::forActor($staff->fresh());

        $this->assertNotNull($entitlements->plan(), 'a staff member is on their merchant`s plan');
        $this->assertSame((int) $plan->id, (int) $entitlements->plan()->id);
        $this->assertSame(7.0, $entitlements->limit(PlanEntitlements::PRODUCTS));
    }

    #[Test]
    public function test_no_principal_resolves_no_plan_and_refuses(): void
    {
        $entitlements = PlanEntitlements::forActor(null);

        $this->assertFalse($entitlements->hasReadablePlan());
        $this->assertNull($entitlements->limit(PlanEntitlements::STORES));
        $this->assertFalse($entitlements->allowsOneMore(PlanEntitlements::STORES, 0.0));
    }

    // ----------------------------------------------------------------- features, not only quotas

    #[Test]
    public function test_the_plans_feature_list_is_what_grants_a_module(): void
    {
        [$merchant] = $this->merchantOn(['modules' => 'Pos, LoyaltyProgram ,,Pos']);

        $entitlements = PlanEntitlements::forOwner($merchant);

        $this->assertSame(['Pos', 'LoyaltyProgram'], $entitlements->moduleNames(),
            'the stored list is trimmed and de-duplicated: a hand-edited " Pos" is not a second module');
        $this->assertTrue($entitlements->grantsModule('Pos'));
        $this->assertTrue($entitlements->grantsModule('LoyaltyProgram'));
        $this->assertFalse($entitlements->grantsModule('Zoom'),
            'a module the plan does not list is not granted');
    }

    #[Test]
    public function test_a_plan_with_no_feature_list_grants_no_module(): void
    {
        [$merchant] = $this->merchantOn(['modules' => '']);

        $this->assertSame([], PlanEntitlements::forOwner($merchant)->moduleNames());
        $this->assertFalse(PlanEntitlements::forOwner($merchant)->grantsModule('Pos'));
    }

    // ----------------------------------------------------------------- bilingual, by resolution

    /**
     * EVERY REFUSAL AND LABEL RESOLVES IN ARABIC, AND NOT TO ITS OWN ENGLISH KEY.
     *
     * Asserted by switching the application locale and resolving, because that is what a merchant
     * reading Arabic actually causes. A test that greps `ar.json` proves the key is in the file and
     * nothing about whether the code looks it up.
     */
    #[Test]
    public function test_every_quota_refusal_is_translated_into_arabic(): void
    {
        [$merchant] = $this->merchantOn(['max_stores' => 0, 'max_products' => 1, 'max_users' => 2, 'storage_limit' => 5]);

        $entitlements = PlanEntitlements::forOwner($merchant);

        $english = [];
        app()->setLocale('en');
        foreach (PlanEntitlements::QUOTAS as $quota) {
            $english[$quota] = $entitlements->refusal($quota);
            $english['label:' . $quota] = PlanEntitlements::label($quota);
        }

        app()->setLocale('ar');
        foreach (PlanEntitlements::QUOTAS as $quota) {
            $arabic = $entitlements->refusal($quota);

            $this->assertNotSame($english[$quota], $arabic,
                'the ' . $quota . ' refusal falls back to English for an Arabic reader. Append the '
                . 'key to resources/lang/ar.json.');
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $arabic,
                'the ' . $quota . ' refusal must contain Arabic script');

            $label = PlanEntitlements::label($quota);
            $this->assertNotSame($english['label:' . $quota], $label,
                'the ' . $quota . ' label is untranslated');
        }

        /* And the no-plan refusal, which is a different branch and the one a `J29` account reads. */
        $noPlan = PlanEntitlements::forOwner(new User());
        app()->setLocale('en');
        $en = $noPlan->refusal(PlanEntitlements::STORES);
        app()->setLocale('ar');
        $ar = $noPlan->refusal(PlanEntitlements::STORES);

        $this->assertNotSame($en, $ar, 'the no-subscription refusal is untranslated');
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $ar);
    }
}
