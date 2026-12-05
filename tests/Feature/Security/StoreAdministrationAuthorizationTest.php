<?php

namespace Tests\Feature\Security;

use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Directive §3 — explicit authorization on the sensitive StoreController operations.
 * =================================================================================================
 *
 * `GET /stores/{id}/edit` and `PUT /stores/{id}` administer OTHER PEOPLE'S stores. `update()` in
 * particular rewrites:
 *
 *   * `users.email` of the store's owner — an account-takeover primitive, because changing the
 *     address then lets password reset be driven against the new one;
 *   * `stores.slug` — the storefront's public identity, and the key every storefront handler
 *     resolves its tenant from (`getStore($slug)`, `getRouteStoreId()`).
 *
 * Shipped, both were gated on `auth()->user()->type == 'super admin'` and nothing else: no
 * permission, no policy, and no null handling, so an unresolvable id was a 500 on
 * `$store->created_by` rather than a refusal.
 *
 * WHAT THE CHANGE ACTUALLY FIXED — MEASURED, because the directive's premise was broader than
 * the defect and saying so is more useful than implying a bigger repair.
 *
 * Run against the SHIPPED controller, 8 cases: **6 pass, 2 fail.** The six that pass were already
 * passing. `type == 'super admin'` genuinely refused merchants and staff, and the route group
 * `['auth', 'xss', 'setlocate', 'verified']` admits any authenticated user to the method, which
 * then turned them away. So there was **no cross-tenant authorization hole here** — unlike the
 * product reads in `ProductReadTenancyTest`, which leaked for real.
 *
 * The two that fail are the defects:
 *
 *   * `PUT /stores/{unknown}` — 500, `$store->created_by` on null;
 *   * `GET /stores/{unknown}/edit` — 500, `$user->id` on null.
 *
 * A 500 on an authorization surface is worth fixing on its own, and the tenant predicate work
 * elsewhere in this change makes the null path ordinary rather than exceptional. Beyond that, the
 * change centralises an operator test that was repeated inline — which is how `UserPolicy` came
 * to have four methods checking operator status four different ways.
 *
 * **So treat the six as REGRESSION PINS, not as evidence of a repair.** They exist because this
 * surface rewrites a merchant's email and their storefront's slug, and nothing stopped a future
 * edit from loosening it. They are not proof that something was broken and is now fixed.
 *
 * WHAT THIS FILE PINS, AND WHAT IT DELIBERATELY DOES NOT.
 *
 * It pins that the surface stays operator-only and that the two null paths refuse. It does NOT
 * assert `UserPolicy::isOperator()` semantics here, because the operator test in this controller
 * is deliberately left byte-identical to what shipped — `== 'super admin'`. Normalising it would
 * ADMIT an actor whose `type` is `'Super Admin'` or carries a trailing space and who is refused
 * today, and the owner instruction of 2026-11-11 is *"Do not broaden operator permissions."*
 * `test_an_operator_spelling_mysql_accepts_is_still_refused_here` pins that gap as a KNOWN,
 * DELIBERATE divergence so that a future consistency pass has to read this note before closing it.
 * That divergence is reported as an owner decision; it is not a defect this file is hiding.
 */
class StoreAdministrationAuthorizationTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** @return array{0: User, 1: Store} a victim merchant and their store */
    private function victim(): array
    {
        [$merchant, $store] = $this->makeTenant();
        $merchant->forceFill(['email' => 'victim-' . $merchant->id . '@example.test'])->save();
        $merchant->flushCache();

        return [$merchant->fresh(), $store];
    }

    /** The payload that rewrites a store's identity and its owner's email. */
    private function takeoverPayload(): array
    {
        return [
            'name' => 'Attacker Controlled',
            'storename' => 'Attacker Store',
            'email' => 'attacker@example.test',
        ];
    }

    private function assertStoreUntouched(Store $store, User $owner, string $why): void
    {
        // Raw table, not Eloquent. `Store` is not in config/tenancy.php's `scoped_models` and has
        // no `store_id` of its own, and `User` is unscoped too, so a plain `Store::find()` here
        // would answer against whichever tenant happened to resolve rather than against the table.
        $storeRow = DB::table('stores')->where('id', $store->id)->first();
        $userRow = DB::table('users')->where('id', $owner->id)->first();

        $this->assertNotSame('Attacker Store', $storeRow->name, $why . ' (stores.name was rewritten)');
        $this->assertSame($store->slug, $storeRow->slug, $why . ' (stores.slug was rewritten — this is the storefront tenant key)');
        $this->assertNotSame('attacker@example.test', $userRow->email, $why . ' (the owner\'s email was rewritten — account takeover)');
        $this->assertNotSame('Attacker Controlled', $userRow->name, $why . ' (users.name was rewritten)');
    }

    // ---------------------------------------------------------------------------------------
    // Refusals
    // ---------------------------------------------------------------------------------------

    public function test_a_merchant_cannot_open_another_tenants_store_edit_form(): void
    {
        [$victim] = $this->victim();
        [$attacker] = $this->makeTenant();

        $response = $this->actingAs($attacker)->get('/stores/' . $victim->id . '/edit');

        /*
         * KEYED ON THE REASON, NOT ON `assertNotEquals(200, ...)`. `GAP-460` swept this file for
         * status-only assertions after its sibling `test_the_operator_can_still_open_the_store
         * _edit_form` was found holding a 302 refusal up as a success. In the refusal direction the
         * same weakness is the mirror image: `assertNotEquals(200, ...)` is satisfied by a **500**,
         * so a crash on this surface would read as a guard working.
         */
        $this->assertSame(
            302,
            $response->getStatusCode(),
            'A merchant did not get the gate\'s redirect from the platform store-administration '
            . 'form. 200 means they opened it; a 500 means it crashed, which is a finding on an '
            . 'authorization surface and not a refusal.'
        );

        $response->assertSessionHas('error', __('Permission denied.'));

        $this->assertStringNotContainsString(
            $victim->email,
            $response->getContent(),
            'the response carries the victim\'s email address, so the form rendered despite the '
            . 'redirect status'
        );
    }

    public function test_a_merchant_cannot_rewrite_another_tenants_store_or_its_owners_email(): void
    {
        [$victim, $victimStore] = $this->victim();
        [$attacker] = $this->makeTenant();

        $this->actingAs($attacker)->put('/stores/' . $victimStore->id, $this->takeoverPayload());

        $this->assertStoreUntouched(
            $victimStore,
            $victim,
            'A merchant rewrote another tenant\'s store through PUT /stores/{id}, which was '
            . 'gated on a bare type string comparison with no permission and no policy'
        );
    }

    public function test_permissionless_staff_cannot_rewrite_a_store_either(): void
    {
        [$victim, $victimStore] = $this->victim();
        [$owner] = $this->makeTenant();
        $staff = $this->makeStaff($owner);

        $this->actingAs(User::find($staff->id))
            ->put('/stores/' . $victimStore->id, $this->takeoverPayload());

        $this->assertStoreUntouched(
            $victimStore,
            $victim,
            'A staff member with no permissions rewrote a store and its owner\'s email'
        );
    }

    public function test_an_operator_spelling_mysql_accepts_is_still_refused_here(): void
    {
        // PINNED DIVERGENCE, NOT AN OVERSIGHT. MySQL's utf8mb4_unicode_ci treats 'Super Admin' as
        // equal to 'super admin', so this row IS the platform operator to the database and to
        // every query shaped `where('type', 'super admin')`. This controller's `==` refuses it.
        //
        // Resolving that by normalising would ADMIT an actor currently refused, which the owner
        // instruction of 2026-11-11 forbids: "Do not broaden operator permissions." So the
        // divergence is pinned here rather than closed, and a consistency pass that wants to
        // change it has to come through this test and the note on
        // StoreController::callerMayAdministerStores() first.
        [$victim, $victimStore] = $this->victim();

        $oddlyTyped = $this->makeMerchant();
        $oddlyTyped->type = 'Super Admin';
        $oddlyTyped->save();
        $oddlyTyped->flushCache();

        $this->actingAs(User::find($oddlyTyped->id))
            ->put('/stores/' . $victimStore->id, $this->takeoverPayload());

        $this->assertStoreUntouched(
            $victimStore,
            $victim,
            'A user whose type is "Super Admin" reached this surface. That may look like the '
            . 'right outcome, but it is a BROADENING of who may administer stores and it is not '
            . 'authorised. If the intent is to accept that spelling, raise it as an owner '
            . 'decision — do not relax the comparison to make a consistency pass tidy'
        );
    }

    // ---------------------------------------------------------------------------------------
    // Null handling -- these were 500s, and a 500 on an authorization surface is a finding
    // ---------------------------------------------------------------------------------------

    /**
     * **THIS CASE PASSED WITHOUT EVER REACHING THE NULL PATH.** `GAP-460`, third instance in this
     * file of the shape CLAUDE.md names.
     *
     * It built the operator with `makePlatformAdmin()` — no role, so no `Edit User` — and then
     * asserted `assertLessThan(500, ...)`. `StorePolicy::administerIdentity()` refused that fixture
     * at its first limb and `callerMayAdministerStores()` returned the gate's 302 **before**
     * `Store::find($id)` was ever called. So the case proved the gate refuses a roleless operator,
     * which is not what its name says and not what it was written for; the unguarded dereference it
     * exists to pin was never executed.
     *
     * AND THE FLASH MESSAGE CANNOT SEPARATE THEM, which is why the premise does the work. The gate
     * and both null branches of `StoreController::update()` answer with the SAME string,
     * `__('Permission denied.')`, so no assertion on the response can tell "refused by the policy"
     * from "the row did not resolve". The premise is asserted instead: the operator holds the
     * permission, therefore the 302 below is the null branch and nothing else.
     */
    public function test_an_unknown_store_id_is_refused_rather_than_erroring(): void
    {
        $operator = $this->grantOperatorGlobalRole($this->makePlatformAdmin());

        $this->assertTrue(
            Gate::forUser(User::find($operator->id))
                ->allows(\App\Policies\StorePolicy::ABILITY_ADMINISTER_IDENTITY, Store::class),
            'PREMISE: this operator passes the policy, so the refusal below is the unresolvable id '
            . 'and not the gate. Both answer 302 with the same flash, so without this the case '
            . 'cannot tell them apart.'
        );

        $response = $this->actingAs(User::find($operator->id))
            ->put('/stores/99999999', $this->takeoverPayload());

        $this->assertSame(
            302,
            $response->getStatusCode(),
            'PUT /stores/{unknown} did not refuse cleanly. `Store::find($id)` was dereferenced '
            . 'unguarded on `$store->created_by`, which was a 500; the tenant predicate makes the '
            . 'null path ordinary rather than exceptional, so it has to answer properly.'
        );

        $response->assertSessionHas('error', __('Permission denied.'));
    }

    /** As the case above: the roleless fixture was refused by the gate before `User::find($id)` ran. */
    public function test_an_unknown_user_id_on_the_edit_form_is_refused_rather_than_erroring(): void
    {
        $operator = $this->grantOperatorGlobalRole($this->makePlatformAdmin());

        $this->assertTrue(
            Gate::forUser(User::find($operator->id))
                ->allows(\App\Policies\StorePolicy::ABILITY_ADMINISTER_IDENTITY, Store::class),
            'PREMISE: this operator passes the policy, so the refusal below is the unresolvable id.'
        );

        $response = $this->actingAs(User::find($operator->id))->get('/stores/99999999/edit');

        $this->assertSame(
            302,
            $response->getStatusCode(),
            'GET /stores/{unknown}/edit did not refuse cleanly. `User::find($id)` was dereferenced '
            . 'unguarded on `$user->id`. Note this route takes a USER id while PUT /stores/{id} '
            . 'takes a STORE id — see the notes on both methods.'
        );

        $response->assertSessionHas('error', __('Permission denied.'));
    }

    // ---------------------------------------------------------------------------------------
    // The legitimate path -- a guard that breaks the feature gets reverted
    // ---------------------------------------------------------------------------------------

    /**
     * THE OPERATOR IS PROVISIONED THE WAY PRODUCTION PROVISIONS ONE, AND THAT IS THE FIX TO THIS
     * CASE — not a loosening of the door.
     * ---------------------------------------------------------------------------------------------
     * THIS CASE WENT RED ON THE INTEGRATED TREE and its own failure message invites exactly the
     * wrong response: *"someone will revert the whole change."* Measured instead of reverted.
     *
     * `P2.5-K-04` (owner, 2026-11-30) added a PERMISSION limb to this door:
     * `StorePolicy::administerIdentity()` asks `isAbleTo('Edit User')` BEFORE operator status.
     * In production that costs the operator nothing, because `Utility::addNewData()` grants
     * `Edit User` to the role named `super admin` and RUNS ON EVERY SUCCESSFUL LOGIN —
     * `P25K04StoreIdentityPolicyTest::test_the_grant_that_stays_is_untouched` drives that grant and
     * reads it back, so it is executed rather than claimed.
     *
     * But `makePlatformAdmin()` creates a `User` with `type => 'super admin'` AND NO ROLE AT ALL,
     * and `actingAs()` is not a login — so the grant never ran and this fixture's operator held no
     * permissions. **The door was right and the fixture was eleven days out of date.** Reverting
     * the guard on this evidence would have re-opened a door the owner deliberately narrowed.
     *
     * So the operator here is built the way the product builds one: the `super admin` role, held by
     * the actor, then `Utility::addNewData()` under their own session. The shape is
     * `P25K04StoreIdentityPolicyTest`'s.
     *
     * AND THE PREMISE IS ASSERTED, because a fixture that silently stopped granting would make this
     * case fail for a reason that has nothing to do with the door — which is the state it was just
     * in. If `isAbleTo('Edit User')` is false the failure says so, instead of blaming the guard.
     */
    private function operatorAsProductionProvisionsOne(): User
    {
        $operator = $this->makePlatformAdmin();

        $role = \App\Models\Role::where('name', 'super admin')->whereNull('store_id')->first()
            ?: \App\Models\Role::forceCreate([
                'name' => 'super admin', 'display_name' => 'Super Admin',
                'guard_name' => 'web', 'created_by' => 1, 'store_id' => null,
            ]);

        $operator->addRole($role->name);
        $operator->flushCache();

        $this->actingAs(User::find($operator->id));
        \App\Models\Utility::addNewData();

        $operator = User::find($operator->id);
        $operator->flushCache();
        $operator = User::find($operator->id);

        $this->assertTrue(
            $operator->isAbleTo(\App\Policies\StorePolicy::PERMISSION),
            'PREMISE: this fixture\'s operator does not hold `' . \App\Policies\StorePolicy::PERMISSION
            . '`, which `StorePolicy::administerIdentity()` asks for before operator status. '
            . '`Utility::addNewData()` grants it to the `super admin` role on every login and this '
            . 'fixture runs it — so if this premise fails, the per-login grant is gone and the '
            . 'operator is locked out of this door in PRODUCTION too, which is `P2.5-K-04` part (2) '
            . 'being broken rather than this test being wrong.'
        );

        return $operator;
    }

    public function test_the_platform_operator_can_still_administer_a_store(): void
    {
        [$merchant, $store] = $this->victim();
        /*
         * THE OPERATOR AS A SEEDED DATABASE HAS THEM. `GAP-460`.
         *
         * This case was RED, and the reading looked like CLAUDE.md's operator-first defect:
         * `StorePolicy::administerIdentity()` asks `isAbleTo('Edit User')` BEFORE operator status,
         * and `isAbleTo()` alone refuses the platform operator because there is no super-admin
         * bypass. Probed directly it gave `status=302 | error='Permission denied.' |
         * optype='super admin' | isAbleTo('Edit User')=FALSE | store name unchanged`.
         *
         * THE FIXTURE WAS THE DEFECT, NOT THE POLICY, and that is measured rather than argued.
         * `makePlatformAdmin()` creates a `users` row with no role and no permission -- a state a
         * seeded database never produces. `PermissionTableSeeder` calls `Utility::addNewData()`,
         * which grants the role named `super admin` 29 names including `Edit User`, and the same
         * call runs on EVERY successful login. On a throwaway MariaDB 10.11, `migrate` plus the
         * real seeder chain, the seeded operator answers `isAbleTo('Edit User')` TRUE and
         * `administerIdentity()` TRUE:
         * `tests/Support/Security/bin/verify-operator-edit-user-grant-on-mysql.php`, 21 checks, 0
         * failures. So the guard does NOT refuse the principal this surface exists for, and
         * reordering its limbs -- which the owner's least-privilege decision of 2026-11-10 forbids
         * -- would have been a change made to satisfy an unrepresentative fixture.
         *
         * TWO LANES FOUND THIS INDEPENDENTLY AND FIXED IT THE SAME WAY. `grantOperatorGlobalRole()`
         * (SecurityTestCase) and `operatorAsProductionProvisionsOne()` (below) both CALL
         * `addNewData()` rather than listing permissions, so neither can grant something the
         * seeder does not. The local helper is used here because it already asserts this very
         * premise on `StorePolicy::PERMISSION`, which IS `Edit User` -- so the separate
         * assertion the analytics lane added beside its call would be the same check twice.
         */
        $operator = $this->operatorAsProductionProvisionsOne();

        $this->actingAs(User::find($operator->id))->put('/stores/' . $store->id, [
            'name' => 'Renamed Owner',
            'storename' => 'Renamed Store',
            'email' => 'renamed@example.test',
        ]);

        $storeRow = DB::table('stores')->where('id', $store->id)->first();
        $userRow = DB::table('users')->where('id', $merchant->id)->first();

        $this->assertSame(
            'Renamed Store',
            $storeRow->name,
            'The platform operator can no longer administer a store. The guards added here must '
            . 'only refuse MORE than the shipped code did — if this fails they refuse the one '
            . 'principal the surface exists for, and someone will revert the whole change.'
        );

        $this->assertSame('Renamed Owner', $userRow->name, 'the owner name update must still land');
        $this->assertSame('renamed@example.test', $userRow->email, 'the owner email update must still land');
    }

    /**
     * **THIS CASE USED TO PHOTOGRAPH A REFUSAL AS A SUCCESS.** `GAP-460`.
     *
     * It asserted `assertLessThan(400, $response->getStatusCode())` and nothing else. The refusal
     * is `redirect()->back()->with('error', __('Permission denied.'))` — a **302** — so the
     * assertion held while the operator was being turned away, and it stayed green through the
     * whole period in which its sibling `test_the_platform_operator_can_still_administer_a_store`
     * was red for exactly that reason. CLAUDE.md states the rule verbatim: a 302 from a gate and a
     * 302 from success are the same status and opposite facts, so key the assertion on the REASON
     * or on an effect.
     *
     * KEYED ON AN EFFECT. The form renders `$user->name` and `$store->name` (`store/edit.blade.php`
     * — cited as the view, not a line, because CLAUDE.md records line citations going stale four
     * times in one task), and neither can appear in a refusal's body, because a refusal never
     * reaches the view. The merchant's own name in the response is therefore something only a
     * caller past the gate can see. The status is pinned at 200 as well, which `assertLessThan`
     * could not do: 302 was the entire bug.
     */
    public function test_the_operator_can_still_open_the_store_edit_form(): void
    {
        [$merchant] = $this->victim();

        /*
         * AN APOSTROPHE ON PURPOSE, AND THE ASSERTION BELOW ESCAPES.
         *
         * This case failed once in a full `tests/Feature/Security` run -- 8,627 passed, this one
         * red -- against a CORRECT page, and the drawn name was `Lennie O'Reilly`. `makeTenant()`
         * builds the merchant from `User::factory()`, whose name is `fake()->name()`, and **1.52%
         * of that list carries an apostrophe** (measured here, 200,000 draws: 3,041 hits, 1 in 66,
         * `O'Reilly` / `D'Amore` / `O'Hara` among them). The view prints the name through Blade's
         * `{{ }}`, so the page carries `O&#039;Reilly` and an assertion spelling the raw name
         * cannot match it. The status was 200 and the identity WAS on the page the whole time.
         *
         * This is the hazard `SecurityTestCase::uniqueFixtureRef()`'s docblock records for `1970`,
         * arriving from the other side: there a fixture could CAUSE the defect the test hunts for,
         * here a fixture could cause a failure the test is not hunting for at all. Both are a
         * random fixture deciding the verdict.
         *
         * PINNED RATHER THAN LEFT TO THE DRAW, because `e()` alone would fix the flake and then go
         * unexercised in 65 runs out of 66 -- a fix that passes for the wrong reason almost every
         * time. With the name fixed here the escaping path runs every time, and reverting the
         * `e()` below turns this case red on demand (measured in both directions).
         */
        $merchant->forceFill(['name' => "Lennie O'Reilly"])->save();
        $merchant->flushCache();
        $merchant = $merchant->fresh();

        $operator = $this->grantOperatorGlobalRole($this->makePlatformAdmin());

        // Reached with the OWNER'S USER ID, which is what this route takes.
        $response = $this->actingAs(User::find($operator->id))->get('/stores/' . $merchant->id . '/edit');

        $this->assertSame(
            200,
            $response->getStatusCode(),
            'The operator can no longer open the store edit form. A 302 here is the gate refusing '
            . 'with `Permission denied.`, which is what this case was blind to before GAP-460; a '
            . '404 means the id is wrong — it takes the store OWNER\'S user id, not the store id.'
        );

        $this->assertStringContainsString(
            e($merchant->name),
            $response->getContent(),
            'the form answered 200 but does not carry the merchant it was opened for, so the '
            . 'status alone is not evidence that the identity form was rendered'
        );
    }
}
