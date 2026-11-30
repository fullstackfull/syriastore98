<?php

namespace Tests\Feature\Security;

use App\Models\Plan;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;

/**
 * GAP-266 / GAP-020 / GAP-324 / OWNER DECISION I17 -- A PLAN'S SEAT CASCADE MAY NOT DEACTIVATE THE
 * ACCOUNT IT IS BEING APPLIED TO, AND A PLAN OFFERING FEWER THAN ONE SEAT DEACTIVATES NOBODY.
 * =================================================================================================
 *
 * DECIDED 2026-11-30. The owner's words, verbatim: **"Never select the subject; floor at 1 seat."**
 * Both halves are implemented in `User::assignPlan()` and both are pinned here.
 *
 * THIS FILE USED TO ASSERT THE OPPOSITE, and that is the point of it. Its two cases were named
 * `test_MEASURED_*` by this repository's convention for a pin on open behaviour, and its own
 * instruction was *"when I17 is decided, INVERT this file -- do not delete it"*. They are inverted
 * here, under names that say what now holds, and four cases are added for the coverage the decision
 * needs.
 *
 * THE MECHANISM, as found. `User::assignPlan()` ends in a seat cascade which selected
 *
 *     User::where('created_by', '=', $this->id)->where('type', '!=', 'super admin')->get()
 *
 * -- "the rows this subject created" -- and then deactivated everyone past `$plan->max_users`. A row
 * whose `created_by` equals its own `id` therefore SELECTED ITSELF. The existing exemption covered
 * `type = 'super admin'` only and a merchant is type `admin`, so the uncovered row was a merchant
 * who is its own creator -- which registration makes the merchant holding **id 1**, because it
 * hard-codes `created_by => 1` (`Auth\RegisteredUserController::store()`). The seat half was live
 * for ANY plan carrying the column default: `plans.max_users` is `string` DEFAULT 0 and NOT
 * nullable, so a plan inserted or imported without that field holds `'0'`, and `1 <= '0'` is false.
 *
 * THE FIX IS THE PREDICATE, NOT THE EXEMPTION LIST, and that was the owner's own constraint:
 * *"a cascade that can select its own subject is wrong for every principal, not just id 1"*, and
 * widening the `super admin` exemption *"is the same special-case shape that left this row
 * uncovered in the first place"*. So `whereKeyNot($this->id)` excludes the subject for EVERY
 * principal and the operator exemption is untouched -- it answers a different question (every
 * merchant carries `created_by = 1`, so an operator subject selects the whole platform) and
 * `PlanAssignmentCascadeSafetyTest` still owns it.
 *
 * THE TWO HALVES ARE ISOLATED FROM EACH OTHER, because a 0-seat plan applied to a self-created
 * subject is kept active by EITHER fix and such a case cannot tell them apart:
 *
 *   - `test_the_subject_no_longer_consumes_one_of_its_own_plans_seats` uses a **2-seat** plan, where
 *     the floor is inactive. Before the fix the subject occupied seat 1 and exactly one of its two
 *     staff fell off the end; after it, both keep a seat. Asserted as a COUNT of active staff, which
 *     is independent of the `->get()` order nobody specifies.
 *   - `test_a_plan_offering_fewer_than_one_seat_deactivates_nobody` uses a merchant whose
 *     `created_by` is the OPERATOR, so the subject was never in the set and only the floor can
 *     explain the result.
 *
 * WHAT THE FLOOR DOES AND DOES NOT DO. "Floor at 1 seat" is read as: the account itself always has
 * a seat, so a plan offering fewer than one cannot be read as "zero seats, switch everybody off". It
 * writes NOTHING in that case -- it does not activate staff either, because granting seats a 0-seat
 * plan does not offer would be the opposite error. A plan with N >= 1 seats still deactivates the
 * staff past N, which is the half that must keep working:
 * `PlanAssignmentCascadeSafetyTest::test_a_merchants_own_staff_are_still_limited_by_the_plan` (one
 * seat, three staff, `[1, 0, 0]`) is unchanged and green, and this file adds the two-seat case.
 *
 * THE STORE CASCADE IS DELIBERATELY NOT FLOORED. The decision names seats; the twin query below the
 * staff one caps `max_stores`, cannot select the subject (a store is not a user) and is left exactly
 * as it was. A 0-store plan therefore still deactivates the subject's stores -- carried to the owner
 * as a lead rather than fixed here, because extending a decision about seats to stores is a product
 * change nobody asked for. It is also why `planAllowing()` leaves `max_stores` generous: the store
 * cascade must not be what produces any result in this file.
 *
 * AND THE HTTP LEG HAS TWO PRECONDITIONS THAT COST A FALSE READING, recorded because they will cost
 * the next reader one too. A first version of this file asserted `auth('web')->check()` on a subject
 * built with `makeMerchant()`. It went red -- with NO plan applied at all, and `session('status')`
 * empty: a merchant with no store is signed out of `/dashboard` by design
 * (`HomeController::handleRegularUser()`'s `! $store` guard, flash `'You have been logged out.'`,
 * pinned by `StorelessMerchantDashboardTest`). A bare authentication assertion cannot tell this
 * defect from that one. So the subject here owns a store, `satisfyUpdaterGate()` is called, and the
 * dashboard case asserts 200 both before and after the plan is applied.
 */
class PlanSeatCascadeSelfLockoutTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** The exact string `SuspendedAccountGuard` flashes, and nothing else in the application does. */
    private const SUSPENSION_FLASH = 'Your Account is de-activate,please contact your Administrator.';

    private const PASSWORD = 'C0rrect-Horse-Battery-7';

    /**
     * A plan whose seat allowance is `$maxUsers`.
     *
     * ZERO IS THE COLUMN DEFAULT, so a plan inserted or imported without the field carries it; that
     * is why the sub-one cases use it rather than a contrived negative. `max_stores` is left
     * generous so the twin STORE cascade below the user one cannot be what produces any result
     * here.
     */
    private function planAllowing(int $maxUsers): Plan
    {
        return Plan::forceCreate([
            'name' => 'seat-' . $this->uniqueFixtureRef(),
            'price' => 0,
            'duration' => 'Unlimited',
            'max_users' => $maxUsers,
            'max_stores' => 99,
            'themes' => '[]',
            'storage_limit' => '100',
            'shipping_method' => 'off',
            'enable_chatgpt' => 0,
            'trial' => 0,
            'trial_days' => 0,
        ]);
    }

    /**
     * A merchant whose `created_by` equals its OWN id -- the precondition, built explicitly.
     *
     * A TENANT RATHER THAN A BARE MERCHANT, and the store is load-bearing: see the class docblock on
     * the storeless sign-out. Both columns are set directly rather than relying on insert order,
     * because a test that depends on "the first row gets id 1" is a test of the fixture.
     */
    private function selfCreatedMerchant(): User
    {
        [$merchant] = $this->makeTenant();

        DB::table('users')->where('id', $merchant->id)->update(['created_by' => $merchant->id]);

        /* THE MODEL CACHE, which would otherwise serve the pre-update row. `User` is one of the
           `Cachable` models (CLAUDE.md §1 holds the census; do not restate the figure) and the write
           above is RAW, so Eloquent -- route-model binding included -- would go on answering the old
           `created_by` for the rest of the test. CLAUDE.md records three measured false readings from
           exactly this. */
        (new User)->flushCache();

        $fresh = User::find($merchant->id);

        $this->assertSame(
            (int) $fresh->id,
            (int) $fresh->created_by,
            'premise: this merchant is its own creator, which is the only way the subject can be '
            . 'among the rows assignPlan() selects'
        );

        $this->assertSame('1', (string) $fresh->is_active, 'premise: the subject starts active');

        return $fresh;
    }

    /** @return array<int, User> */
    private function staffFor(User $owner, int $count): array
    {
        $staff = [];

        for ($i = 0; $i < $count; $i++) {
            $staff[] = $this->makeStaff($owner);
        }

        foreach ($staff as $member) {
            $this->assertSame('1', $this->isActive((int) $member->id),
                'premise: every staff member starts active, or a "still active" assertion below '
                . 'would hold whatever the cascade did');
        }

        return $staff;
    }

    private function isActive(int $userId): string
    {
        return (string) DB::table('users')->where('id', $userId)->value('is_active');
    }

    /** @param array<int, User> $staff */
    private function activeCountAmong(array $staff): int
    {
        return count(array_filter(
            $staff,
            fn (User $member) => $this->isActive((int) $member->id) === '1'
        ));
    }

    /*
    |--------------------------------------------------------------------------
    | HALF ONE -- THE SUBJECT IS NEVER SELECTED
    |--------------------------------------------------------------------------
    */

    /**
     * THE COLUMN. Applying a zero-seat plan to its own subject leaves that subject active.
     *
     * Inverted from `test_MEASURED_the_seat_cascade_deactivates_the_subject_of_its_own_plan`, which
     * asserted `'0'` here while I17 was open.
     */
    #[Test]
    public function test_the_seat_cascade_leaves_the_subject_of_its_own_plan_active(): void
    {
        $merchant = $this->selfCreatedMerchant();

        User::find($merchant->id)->assignPlan($this->planAllowing(0)->id);

        $this->assertSame(
            '1',
            $this->isActive($merchant->id),
            'THE CASCADE DEACTIVATED THE SUBJECT OF ITS OWN PLAN. That is GAP-266, closed by owner '
            . 'decision I17 on 2026-11-30 ("Never select the subject; floor at 1 seat") in '
            . '`User::assignPlan()`. Do not re-open it by widening the super admin exemption; the '
            . 'predicate excludes the subject for every principal.'
        );
    }

    /**
     * THE CONSEQUENCE THAT MADE IT URGENT: the subject stays in the panel on its next request.
     *
     * `SuspendedAccountGuard` is appended to the whole `web` group (`bootstrap/app.php`) and calls
     * `auth($guard)->logout()` for any principal `AccountSuspension::reasonFor()` answers for -- so
     * before I17 the row the cascade wrote became a sign-out, with the operator's deactivation
     * message, on an account that had just been given a plan. On a paid path that was a customer who
     * had just paid.
     *
     * Inverted from `test_MEASURED_the_subject_is_locked_out_of_the_panel_on_its_next_request`.
     */
    #[Test]
    public function test_the_subject_still_reaches_the_panel_after_its_own_plan_is_applied(): void
    {
        $this->satisfyUpdaterGate();

        $merchant = $this->selfCreatedMerchant();

        /* THE INSTRUMENT, BEFORE THE PLAN. Without this the 200 below could be a dashboard that
           answers 200 for everybody, and a 302 could be the storeless sign-out, the updater gate or
           any other diversion -- which is exactly what the first version of this file measured. */
        $before = $this->actingAs(User::find($merchant->id))->get('/dashboard');

        $this->assertSame(
            200,
            $before->getStatusCode(),
            'premise: this subject reaches its own dashboard BEFORE any plan is applied, so a '
            . 'refusal afterwards is attributable to the plan. Got ' . $before->getStatusCode()
            . ' -> ' . json_encode($before->headers->get('Location'))
            . ', session message ' . json_encode(session('message'))
        );

        User::find($merchant->id)->assignPlan($this->planAllowing(0)->id);

        $after = $this->actingAs(User::find($merchant->id))->get('/dashboard');

        $this->assertSame(
            200,
            $after->getStatusCode(),
            'THE SUBJECT WAS LOCKED OUT after its own plan was applied: '
            . $after->getStatusCode() . ' -> ' . json_encode($after->headers->get('Location'))
            . ', status flash ' . json_encode(session('status'))
            . '. If that flash is the suspension one, the seat cascade has written '
            . 'users.is_active = 0 on the subject again (GAP-266 / I17).'
        );

        $this->assertNotSame(
            self::SUSPENSION_FLASH,
            (string) session('status'),
            'the subject was signed out by `SuspendedAccountGuard`, which is the lockout I17 closed'
        );
    }

    /**
     * THE HALF THE FLOOR CANNOT EXPLAIN: the subject used to consume one of its own plan's seats.
     *
     * A TWO-seat plan, so the sub-one floor is not in play, and two staff. Before the fix the
     * selected set was {subject, staff A, staff B} against two seats, so exactly one staff member
     * fell off the end -- the subject had eaten a seat its own account should never have been
     * counted for. After it, the set is {staff A, staff B} and both keep one.
     *
     * ASSERTED AS A COUNT, not as a per-row pattern: the cascade has no `orderBy`, so WHICH of the
     * two used to fall off is the engine's row order and nothing specifies it. The count is the
     * order-independent statement of the same fact.
     *
     * THE OPERATOR IS CREATED FIRST so that the subject is NOT id 1, and that is not decoration:
     * without it a fix written as "exempt id 1" -- the shape the owner refused -- would skip this
     * subject's whole cascade and the case would pass for the wrong reason. Measured on exactly that
     * mutant.
     */
    #[Test]
    public function test_the_subject_no_longer_consumes_one_of_its_own_plans_seats(): void
    {
        $this->makePlatformAdmin();

        $merchant = $this->selfCreatedMerchant();

        $this->assertNotSame(1, (int) $merchant->id,
            'premise: the subject is not id 1, so an id-keyed exemption cannot answer this case');
        $staff = $this->staffFor($merchant, 2);

        User::find($merchant->id)->assignPlan($this->planAllowing(2)->id);

        $this->assertSame(
            2,
            $this->activeCountAmong($staff),
            'ON A TWO-SEAT PLAN WITH TWO STAFF, ONE STAFF MEMBER WAS DEACTIVATED -- so the subject '
            . 'is still being counted as its own staff and is consuming a seat. That is GAP-266\'s '
            . 'predicate, and the floor cannot explain this case: max_users is 2.'
        );

        $this->assertSame('1', $this->isActive($merchant->id),
            'the subject itself was deactivated on a two-seat plan');
    }

    /*
    |--------------------------------------------------------------------------
    | HALF TWO -- A PLAN OFFERING FEWER THAN ONE SEAT DEACTIVATES NOBODY
    |--------------------------------------------------------------------------
    */

    /**
     * THE FLOOR, ISOLATED FROM THE EXCLUSION. This merchant's `created_by` is the OPERATOR, so the
     * subject was never in the selected set and only the floor can explain the result.
     *
     * Before the fix all three staff were switched off, because `1 <= '0'` is false -- for every
     * merchant, not only for id 1, and for any plan carrying the column default.
     */
    #[Test]
    public function test_a_plan_offering_fewer_than_one_seat_deactivates_nobody(): void
    {
        $operator = $this->makePlatformAdmin();
        [$merchant] = $this->makeTenant();

        $this->assertSame((int) $operator->id, (int) $merchant->created_by,
            'premise: this merchant is created by the OPERATOR, as production creates one, so it '
            . 'is not in its own cascade and this case measures the floor alone');

        $staff = $this->staffFor($merchant, 3);

        User::find($merchant->id)->assignPlan($this->planAllowing(0)->id);

        $this->assertSame(
            3,
            $this->activeCountAmong($staff),
            'A PLAN OFFERING ZERO SEATS DEACTIVATED STAFF. Owner decision I17 (2026-11-30): a plan '
            . 'offering fewer than one seat deactivates nobody. Zero is the `plans.max_users` '
            . 'column default, so this is the reachable value and not a contrived one.'
        );
    }

    /**
     * AND IT MUST NOT BECOME A GRANT. A plan offering fewer than one seat writes nothing at all, so
     * a staff member who was ALREADY deactivated stays deactivated: activating seats a 0-seat plan
     * does not offer would be the opposite error to the one I17 closed.
     */
    #[Test]
    public function test_a_plan_offering_fewer_than_one_seat_activates_nobody_either(): void
    {
        $operator = $this->makePlatformAdmin();
        [$merchant] = $this->makeTenant();

        $this->assertSame((int) $operator->id, (int) $merchant->created_by,
            'premise: the merchant is created by the OPERATOR, so the row this case watches is a '
            . 'genuine staff member of a subject that is not its own creator');

        $staff = $this->staffFor($merchant, 1);

        DB::table('users')->where('id', $staff[0]->id)->update(['is_active' => 0]);
        (new User)->flushCache();

        $this->assertSame('0', $this->isActive((int) $staff[0]->id),
            'premise: this staff member starts deactivated');

        User::find($merchant->id)->assignPlan($this->planAllowing(0)->id);

        $this->assertSame(
            '0',
            $this->isActive((int) $staff[0]->id),
            'a zero-seat plan ACTIVATED a staff member. The floor means "deactivate nobody", not '
            . '"grant a seat"; an unlimited plan (max_users = -1) is the branch that activates.'
        );
    }

    /**
     * THE CASCADE MUST KEEP WORKING, which is the other direction of the same decision.
     *
     * Two seats and three staff: the third is past the allowance and is switched off. The one-seat
     * case is `PlanAssignmentCascadeSafetyTest::test_a_merchants_own_staff_are_still_limited_by_the_plan`
     * and is unchanged by I17.
     */
    #[Test]
    public function test_a_plan_with_seats_still_deactivates_the_staff_beyond_them(): void
    {
        $this->makePlatformAdmin();
        [$merchant] = $this->makeTenant();
        $staff = $this->staffFor($merchant, 3);

        User::find($merchant->id)->assignPlan($this->planAllowing(2)->id);

        $this->assertSame(
            2,
            $this->activeCountAmong($staff),
            'A TWO-SEAT PLAN WITH THREE STAFF LEFT ' . $this->activeCountAmong($staff) . ' ACTIVE. '
            . 'If it is 3 the cascade has been disabled rather than scoped, which is the failure '
            . 'mode of both halves of I17; if it is fewer, the allowance is being under-counted.'
        );

        /* The ROW the engine happened to drop, recorded for the reader and asserted because today
           it is deterministic: the cascade has no `orderBy`, so this is primary-key order and the
           last-created staff member is the one past the allowance. The count above is the
           order-independent half; this is the half that would notice an ordering change. */
        $this->assertSame('0', $this->isActive((int) $staff[2]->id),
            'the staff member past the allowance is no longer the last one in primary-key order; '
            . 'the engine\'s row order has changed, so re-read this case before trusting it');
    }

    /*
    |--------------------------------------------------------------------------
    | THE CONTROL -- A MERCHANT WHO IS NOT id 1 IS UNAFFECTED IN BOTH DIRECTIONS
    |--------------------------------------------------------------------------
    */

    /**
     * NEITHER HALF OF I17 CHANGES AN ORDINARY MERCHANT'S CASCADE, and this case passes identically
     * before and after the fix -- which is what makes it a control rather than a second measurement.
     *
     * An ordinary merchant carries `created_by = <operator id>`, so the subject was never in its own
     * set: its own `is_active` was untouched before the fix and is untouched after, and its staff
     * are limited by the plan exactly as they were. Both directions are asserted: the row that keeps
     * a seat and the row that loses one.
     */
    #[Test]
    public function test_a_merchant_who_is_not_user_one_is_unaffected_in_both_directions(): void
    {
        $operator = $this->makePlatformAdmin();
        [$merchant] = $this->makeTenant();

        $this->assertNotSame(1, (int) $merchant->id,
            'premise: this merchant is not id 1, so it is not the row GAP-266 was measured on');
        $this->assertSame((int) $operator->id, (int) $merchant->created_by,
            'premise: and it is created by the operator, which is production\'s shape');

        $staff = $this->staffFor($merchant, 2);

        User::find($merchant->id)->assignPlan($this->planAllowing(1)->id);

        $this->assertSame('1', $this->isActive((int) $merchant->id),
            'an ordinary merchant was deactivated by its own plan');
        $this->assertSame('1', $this->isActive((int) $staff[0]->id),
            'the first staff member lost the one seat the plan offers');
        $this->assertSame('0', $this->isActive((int) $staff[1]->id),
            'THE CASCADE NO LONGER LIMITS AN ORDINARY MERCHANT\'S STAFF. I17 excluded the SUBJECT '
            . 'and floored a sub-one allowance; it did not switch the feature off.');
    }

    /**
     * AND THE EXCLUSION IS UNCONDITIONAL, which was the owner's explicit constraint: *"a cascade
     * that can select its own subject is wrong for every principal, not just id 1"*.
     *
     * A merchant whose `created_by` equals its own id but whose id is NOT 1 and which is NOT a
     * `super admin`. Before the fix nothing covered this row -- the exemption reads `type = 'super
     * admin'` -- and a fix written as "exempt id 1" or as a wider exemption list would leave it
     * uncovered. Driven on a plan with seats, so the floor is not what answers.
     */
    #[Test]
    public function test_the_exclusion_covers_a_self_created_subject_that_is_not_user_one(): void
    {
        $this->makePlatformAdmin();

        $merchant = $this->selfCreatedMerchant();

        $this->assertNotSame(1, (int) $merchant->id,
            'premise: the subject is not id 1, so only an unconditional predicate covers it');
        $this->assertSame('admin', (string) $merchant->type,
            'premise: the subject is a merchant, not an operator, so the `super admin` exemption '
            . 'does not reach it');

        $staff = $this->staffFor($merchant, 1);

        User::find($merchant->id)->assignPlan($this->planAllowing(1)->id);

        $this->assertSame('1', $this->isActive($merchant->id),
            'a self-created merchant that is not id 1 was deactivated by its own plan, so the fix '
            . 'is keyed on the id rather than on the relationship');
        $this->assertSame(
            1,
            $this->activeCountAmong($staff),
            'the one seat went to the SUBJECT instead of to its one staff member, so the subject '
            . 'is still in its own cascade for principals other than id 1'
        );
    }

    /*
    |--------------------------------------------------------------------------
    | THE MEASURED PATH -- REGISTRATION, END TO END OVER HTTP
    |--------------------------------------------------------------------------
    */

    /**
     * THE EXACT PATH I17 WAS MEASURED ON: `POST /register` provisioned the user, the store, the
     * wallet and the role, and left `users.is_active = '0'`, after which `GET /dashboard` redirected
     * to `/login` flashing the suspension message.
     *
     * THE PRECONDITIONS ARE PRODUCTION'S, not contrived:
     *
     *   - plan 1 carries the `plans.max_users` COLUMN DEFAULT, asserted below, because that is what
     *     a plan row inserted or imported without the field holds. Registration reaches
     *     `assignPlan(1)` for any fresh merchant whose own `plan_id` resolves to no row.
     *   - the registered merchant IS id 1, which is what makes `created_by => 1` its own id. Nothing
     *     is created before the request, so the `users` table is empty when it arrives -- the
     *     "from-zero database" reachability the register row names.
     *   - the single global `admin` role with a null `store_id`, as `PermissionTableSeeder` creates
     *     it: without it `RegisteredUserController::store()` refuses before its first write
     *     (GAP-014).
     */
    #[Test]
    public function test_the_measured_registration_path_leaves_the_merchant_active_and_in_the_panel(): void
    {
        $this->satisfyUpdaterGate();

        if (Role::where('name', 'admin')->whereNull('store_id')->count() === 0) {
            Role::create(['name' => 'admin', 'created_by' => null]);
        }

        DB::table('plans')->insert([
            'id' => 1, 'name' => 'Free Plan', 'price' => 0, 'duration' => 'Unlimited',
            'max_stores' => 2, 'max_products' => 5,
            'storage_limit' => 100, 'shipping_method' => 'off', 'themes' => '[]',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->assertSame('0', (string) DB::table('plans')->where('id', 1)->value('max_users'),
            'premise: `plans.max_users` no longer defaults to 0, so this case is about something '
            . 'else and the measured precondition has gone');

        Cache::forget('admin_details');
        Cache::forget('super_admin_details');

        $this->assertSame(0, (int) DB::table('users')->count(),
            'premise: no user exists yet, so the registered merchant takes id 1 and its hard-coded '
            . '`created_by => 1` is its own id -- the row GAP-266 was measured on');

        $email = 'seat-cascade-' . $this->uniqueFixtureRef() . '@example.test';

        $registered = $this->post('/register', [
            'name' => 'Seat Cascade Merchant',
            'email' => $email,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'store_name' => 'Seat Cascade Store ' . $this->uniqueFixtureRef(),
        ]);

        $this->assertSame(302, $registered->getStatusCode(),
            'registration did not complete, so every assertion below would be about an absent '
            . 'merchant. Session errors: ' . json_encode(session('errors') ? session('errors')->all() : null)
            . ', status ' . json_encode(session('status')));

        $merchant = User::withoutGlobalScopes()->where('email', $email)->first();

        $this->assertNotNull($merchant, 'registration created no user row');
        $this->assertSame(1, (int) $merchant->id,
            'the registered merchant is not id 1, so this case is not the measured row');
        $this->assertSame(1, (int) $merchant->created_by,
            'registration no longer hard-codes `created_by => 1`, so the premise has changed');
        $this->assertNotNull(
            Store::withoutGlobalScopes()->where('created_by', $merchant->id)->first(),
            'registration provisioned no store, so the dashboard assertion below would be the '
            . 'storeless sign-out rather than the seat cascade'
        );

        $this->assertSame(
            '1',
            $this->isActive((int) $merchant->id),
            'REGISTRATION LEFT THE NEW MERCHANT DEACTIVATED. That is GAP-266 end to end: plan 1 '
            . 'carries zero seats, `created_by => 1` is this row\'s own id, and the cascade '
            . 'selected the account it had just provisioned. Closed by owner decision I17.'
        );

        /* AND THE SCREEN, because a flag is a row and a sign-out is the customer losing the product
           they have just signed up for. `SuspendedAccountGuard` reads that row on the very next
           request. */
        $dashboard = $this->actingAs(User::withoutGlobalScopes()->findOrFail($merchant->id))
            ->get('/dashboard');

        $this->assertSame(
            200,
            $dashboard->getStatusCode(),
            'the newly registered merchant cannot reach its own dashboard: '
            . $dashboard->getStatusCode() . ' -> '
            . json_encode($dashboard->headers->get('Location'))
            . ', status flash ' . json_encode(session('status'))
        );

        $this->assertNotSame(self::SUSPENSION_FLASH, (string) session('status'),
            'the merchant was signed out by `SuspendedAccountGuard` immediately after registering');
    }
}
