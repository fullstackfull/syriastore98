<?php

namespace Tests\Feature\Security;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Store;
use App\Models\User;
use App\Policies\RolePolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * P1-SEC-64b §f — THE LAST TWO FIRST-PARTY SINKS OF THE P0-TENANT-ROOT CLASS IN ROLE ADMINISTRATION.
 *
 * The class: `User::creatorId()` returns `created_by` for any row whose `type` is not
 * `admin`/`super admin`, and EVERY merchant carries `created_by = 1`. The product lets a merchant
 * change their own `type` to a role name they created — CLAUDE.md records this as a *supported
 * action* and the owner has reserved the question of forbidding it — so a merchant can move their
 * own `creatorId()` onto the platform operator. Ten shipped sinks already answer this with
 * `UserPolicy::merchantTenantRoot()`, which is `creatorId()` ONLY when that id names a type-`admin`
 * row and `null` otherwise; `StoreController::changeStore()` says so in as many words ("and refuses
 * a demoted row, which is why it is not `creatorId()`").
 *
 * `RolePolicy` was the straggler, in two places, and they are NOT the same exposure:
 *
 *   ownsRole()      KEYED ON BARE `creatorId()`, WITH NO STORE EXEMPTION AT ALL. This is the live
 *                   half. A merchant who demotes themselves — keeping their store, so no exotic
 *                   precondition — resolves tenant 1, and `update()`/`delete()` then admit any role
 *                   carrying `created_by = 1` AND `store_id = getCurrentStore()`. Such roles exist:
 *                   `changeStore()` lets a `super admin` switch into ANY store on the platform
 *                   (recorded as `operator_store_switched` and deliberately not gated on
 *                   `support_access.enforce`), and `RoleController::store()` then stamps
 *                   `created_by = Auth::user()->creatorId()` = 1 with `store_id` = that merchant's
 *                   store. So an operator-authored role left behind by a support visit is editable
 *                   and deletable by the merchant it was made for.
 *
 *   tenantOwner()   ALREADY CARRIES A STORE-OWNERSHIP LIMB for exactly this reason, and its own
 *                   docblock states the residual it does not cover: "a merchant with NO store who
 *                   demotes themselves still resolves to the operator". That precondition is NOT
 *                   reachable through the product as it ships — registration creates a store with
 *                   the account, `ownerstoredestroy()` refuses to delete a merchant's last store
 *                   (`$user_stores > 1`), and `StoreController::destroy()` always refuses — so this
 *                   is closed for legacy and out-of-band rows rather than against a live path. It is
 *                   closed anyway because the limb it patches is a workaround for a predicate that
 *                   already exists, and because "unusual" is not "impossible".
 *
 * WHAT THE NARROWING COSTS, STATED RATHER THAN ASSUMED, because narrowing a tenant predicate is how
 * you ship a lockout. It changes the answer only for a principal whose tenant root is not a
 * type-`admin` merchant: a demoted merchant (above) and OPERATOR-ROOTED STAFF. For the latter the
 * project has ALREADY taken this decision — `Gap279NullStoreRoleWriterTest` measures that they
 * resolve no store and are permanently refused role CREATION, by `merchantTenantRoot()`, and records
 * that "the capability removed IS the defect". The controls below pin the two principals that must
 * keep working: an ordinary merchant editing their own role, and a staff member editing their
 * merchant's — the delegation `FinancePermissionGrantTest` names as the design.
 */
final class RoleTenantRootNarrowingTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const CANDIDATES = ['Manage Product', 'Manage Plan', 'Manage Setting'];

    /**
     * THE LIVE HALF: `ownsRole()` admitted a demoted merchant to an operator-authored role.
     */
    public function test_a_demoted_merchant_cannot_edit_an_operator_authored_role_in_their_own_store(): void
    {
        [$merchant, $store, $role] = $this->operatorRoleInAMerchantsStore();

        $this->grantPermission(User::find($merchant->id), 'Edit Role');
        $this->demote($merchant);

        $actor = User::find($merchant->id);
        $this->assertTrue($actor->isAbleTo('Edit Role'),
            'PREMISE: the actor must hold `Edit Role`, or the refusal below is the permission '
            . 'check and not the ownership test — two different facts with the same status code.');

        $response = $this->actingAs($actor)->put('/roles/' . $role->id, [
            'name' => 'stolen-by-a-demoted-merchant',
            'permissions' => [$this->permissionId('Manage Product')],
        ]);

        // THE ROW FIRST AND THE STATUS SECOND, deliberately. A 302 here is the SUCCESS redirect --
        // measured: `ROLE NAME NOW: stolen-by-a-demoted-merchant` -- and CLAUDE.md records that a
        // 302 from a gate and a 302 from a handler are the same status and opposite facts, so the
        // assertion that names the harm has to be the one that fails first.
        $this->assertSame('operator-authored', Role::withoutGlobalScopes()->find($role->id)->name,
            'A merchant who demoted their own `type` REWROTE a role the platform operator authored '
            . 'in their store: `ownsRole()` keyed on `creatorId()`, which the demotion moved onto '
            . 'the operator.');

        $response->assertForbidden();
    }

    public function test_a_demoted_merchant_cannot_delete_an_operator_authored_role_in_their_own_store(): void
    {
        [$merchant, $store, $role] = $this->operatorRoleInAMerchantsStore();

        $this->grantPermission(User::find($merchant->id), 'Delete Role');
        $this->demote($merchant);

        $actor = User::find($merchant->id);
        $this->assertTrue($actor->isAbleTo('Delete Role'),
            'PREMISE: the actor must hold `Delete Role`, or this measures the permission check.');

        $response = $this->actingAs($actor)->delete('/roles/' . $role->id);

        $this->assertNotNull(Role::withoutGlobalScopes()->find($role->id),
            'A demoted merchant DELETED a role the platform operator authored in their store.');

        $response->assertForbidden();
    }

    /**
     * CONTROL — the ordinary merchant must still edit their own role. A remedy that refuses this
     * has broken the product, which this project treats as the defect and not the fix.
     */
    public function test_the_control_a_merchant_still_edits_their_own_role(): void
    {
        $this->makePlatformAdmin(['id' => 1]);

        [$merchant, $store] = $this->makeTenant();
        $role = $this->makeRole($merchant, $store, 'the-merchants-own');
        $this->grantPermission(User::find($merchant->id), 'Edit Role');
        $this->grantPermission(User::find($merchant->id), 'Manage Product');

        $this->actingAs(User::find($merchant->id))->put('/roles/' . $role->id, [
            'name' => 'renamed-by-its-owner',
            'permissions' => [$this->permissionId('Manage Product')],
        ])->assertRedirect();

        $this->assertSame('renamed-by-its-owner', Role::withoutGlobalScopes()->find($role->id)->name,
            'CONTROL: the merchant who created this role can no longer edit it — the narrowing has '
            . 'locked a merchant out of their own tenant.');
    }

    /**
     * CONTROL — and so must a staff member of that merchant, which is the delegation
     * `FinancePermissionGrantTest` pins as the design ("actor-bounding would fail this").
     */
    public function test_the_control_staff_still_edit_their_merchants_role(): void
    {
        $this->makePlatformAdmin(['id' => 1]);

        [$merchant, $store] = $this->makeTenant();
        $role = $this->makeRole($merchant, $store, 'composed-by-the-tenant');
        $this->grantPermission(User::find($merchant->id), 'Manage Product');

        $staff = $this->makeStaff(User::find($merchant->id), ['current_store' => $store->id]);
        $this->grantPermission(User::find($staff->id), 'Edit Role');

        $this->actingAs(User::find($staff->id))->put('/roles/' . $role->id, [
            'name' => 'renamed-by-delegated-staff',
            'permissions' => [$this->permissionId('Manage Product')],
        ])->assertRedirect();

        $this->assertSame('renamed-by-delegated-staff', Role::withoutGlobalScopes()->find($role->id)->name,
            'CONTROL: a staff member can no longer edit their own merchant\'s role, so delegated '
            . 'role composition is broken — the regression FinancePermissionGrantTest warned about.');
    }

    /**
     * THE RESIDUAL `tenantOwner()`'s OWN DOCBLOCK NAMES: a merchant with no store of their own.
     *
     * Driven through the policy rather than a route because the precondition is not reachable
     * through the product (see the class docblock) — a route case would have to fabricate the same
     * row and would then be measuring the fixture. What it measures is real either way: the grant
     * CEILING, which is what turns an editable role into an escalation.
     */
    public function test_a_storeless_merchant_who_demotes_themselves_grants_nothing(): void
    {
        $operator = $this->makePlatformAdmin(['id' => 1]);
        $operatorRole = $this->makeGlobalAdminRole();

        foreach (['Manage Plan', 'Manage Setting'] as $name) {
            $operatorRole->givePermission(Permission::firstOrCreate(['name' => $name], ['display_name' => $name]));
        }

        $operator->addRole($operatorRole);
        $operator->flushCache();

        // A type-`admin` row that owns no store. `makeMerchant()` alone, with no `makeStore()`.
        $merchant = $this->makeMerchant();
        $this->grantPermission(User::find($merchant->id), 'Manage Product');

        $policy = new RolePolicy;
        $before = $policy->grantableNames(User::find($merchant->id), self::CANDIDATES);

        $this->assertSame(['Manage Product'], array_values($before),
            'PREMISE: as a type-`admin` row the ceiling is their OWN held set.');
        $this->assertContains('Manage Plan', User::find(1)->allPermissions(['name'])->pluck('name')->all(),
            'PREMISE: the operator must hold a name the merchant does not, or this measures nothing.');

        $this->demote($merchant);
        $demoted = User::find($merchant->id);

        $this->assertSame(1, (int) $demoted->creatorId(),
            'PREMISE: the demotion must move `creatorId()` onto the operator.');
        $this->assertFalse(Store::withoutGlobalScopes()->where('created_by', $merchant->id)->exists(),
            'PREMISE: and the actor must own no store, or `tenantOwner()`\'s existing store limb '
            . 'answers before the fallback this case is about.');

        $after = $policy->grantableNames($demoted, self::CANDIDATES);

        $this->assertSame([], array_values(array_diff($after, $before)),
            'Demoting your own `type` WIDENED what a STORELESS merchant may grant: '
            . implode(', ', array_diff($after, $before)) . '. The ceiling moved from the actor to '
            . 'the platform operator through `tenantOwner()`\'s `User::find($ownerId)` fallback.');
    }

    /**
     * THE PREDICATE ITSELF, both directions, so the narrowing cannot be undone by a caller.
     */
    public function test_the_policy_resolves_a_demoted_row_to_no_tenant_owner(): void
    {
        $this->makePlatformAdmin(['id' => 1]);

        [$merchant, $store] = $this->makeTenant();
        $staff = $this->makeStaff(User::find($merchant->id), ['current_store' => $store->id]);

        $this->assertSame(
            (int) $merchant->id,
            (int) \App\Policies\UserPolicy::merchantTenantRoot(User::find($staff->id)),
            'PREMISE: genuine staff must resolve to their merchant, or the controls above pass for '
            . 'the wrong reason.');

        $storeless = $this->makeMerchant();
        $this->demote($storeless);

        $this->assertNull(
            \App\Policies\UserPolicy::merchantTenantRoot(User::find($storeless->id)),
            'PREMISE: a demoted row must resolve to NO merchant tenant root — this is the predicate '
            . 'the two fixes depend on, and it is asserted here rather than assumed.');
    }

    /**
     * §f ROW 3 -- THE READ-ONLY LISTINGS SCOPED BY `created_by = creatorId()`, MEASURED RATHER THAN
     * REASONED ABOUT, because that row's disposition is otherwise a sentence in a document.
     *
     * The worry is real on its face: `UserController::index()` is
     * `where('created_by', creatorId())`, every merchant on the platform carries `created_by = 1`,
     * and a demoted merchant's `creatorId()` IS 1 -- so the predicate alone selects the ENTIRE
     * MERCHANT ROSTER. What stops it is the SECOND predicate in the same query,
     * `where('current_store', getCurrentStore())`: another merchant's `current_store` points at
     * their own store, not at this caller's. So the disclosure is bounded by the store pointer and
     * not by the tenant term, which is a fragile thing to rely on and therefore worth an assertion.
     *
     * NOT FIXED HERE, deliberately. Narrowing the tenant term to `merchantTenantRoot()` would make
     * the roster EMPTY for a demoted merchant rather than wrong, which changes a read-only screen's
     * behaviour for a population the owner's fork is still open on, and closes nothing this
     * assertion shows to be open. The queue grades this row LOW; this case is what makes that grade
     * a measurement.
     */
    public function test_a_demoted_merchant_sees_no_other_merchant_on_the_staff_roster(): void
    {
        $this->makePlatformAdmin(['id' => 1]);

        [$merchant, $store] = $this->makeTenant();
        [$other, $otherStore] = $this->makeTenant();

        $this->grantPermission(User::find($merchant->id), 'Manage User');
        $this->demote($merchant);

        $actor = User::find($merchant->id);

        $this->assertSame(1, (int) $actor->creatorId(),
            'PREMISE: `creatorId()` must be the operator, or the predicate under test is not the '
            . 'one this case is about.');
        $this->assertSame(1, (int) User::find($other->id)->created_by,
            'PREMISE: and the other merchant must carry `created_by = 1`, which is what would make '
            . 'them selectable by the tenant term alone.');

        $response = $this->actingAs($actor)->get('/users');

        $response->assertStatus(200);

        // AND THE PAGE MUST LIST SOMEBODY, or the absence below is satisfied by an empty roster.
        // The actor themselves qualifies: `created_by = 1` and `current_store` = their own store is
        // exactly what both predicates select, which is also why this screen still works for them.
        $this->assertStringContainsString($actor->email, $response->getContent(),
            'PREMISE: the roster renders nobody at all, so the absence below measures an empty page '
            . 'rather than a tenant boundary.');

        $this->assertStringNotContainsString($other->email, $response->getContent(),
            'A demoted merchant was shown ANOTHER MERCHANT on their staff roster: the `created_by` '
            . 'term selected every merchant on the platform and the `current_store` term did not '
            . 'bound it.');
    }

    // ---- fixtures -----------------------------------------------------------------------------

    /**
     * The product's own supported self-demotion: `users.type` becomes a role name.
     */
    private function demote(User $user): void
    {
        $user->type = 'Shop Manager';
        $user->save();
        (new User)->flushCache();
    }

    /**
     * A role the PLATFORM OPERATOR authored while switched into a merchant's store — exactly what
     * `RoleController::store()` writes (`created_by = Auth::user()->creatorId()`, `store_id =
     * getCurrentStore()`) when a `super admin` has used `changeStore()` to visit that store.
     *
     * @return array{0: User, 1: Store, 2: Role}
     */
    private function operatorRoleInAMerchantsStore(): array
    {
        $this->makePlatformAdmin(['id' => 1]);

        [$merchant, $store] = $this->makeTenant();

        $role = Role::forceCreate([
            'name' => 'operator-authored',
            'display_name' => 'Operator Authored',
            'guard_name' => 'web',
            'created_by' => 1,
            'store_id' => $store->id,
        ]);

        $this->assertSame(1, (int) $role->created_by,
            'PREMISE: the target role must carry the OPERATOR as its author.');
        $this->assertSame((int) $store->id, (int) $role->store_id,
            'PREMISE: and the merchant\'s store, or `ownsRole()` refuses on the store limb and the '
            . 'case measures that instead.');

        return [$merchant, $store, $role];
    }

    private function permissionId(string $name): int
    {
        return (int) Permission::firstOrCreate(['name' => $name], ['display_name' => $name])->id;
    }
}
