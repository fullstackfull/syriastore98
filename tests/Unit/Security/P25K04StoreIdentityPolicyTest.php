<?php

namespace Tests\Unit\Security;

use App\Models\Store;
use App\Models\User;
use App\Policies\StorePolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * `P2.5-K-04` — THE MERCHANT-IDENTITY DOOR GETS A PERMISSION AND A POLICY.
 * =================================================================================================
 *
 * THE RULING, verbatim from `docs/development/OWNER-DECISION-PACKAGE.md`'s *DECIDED 2026-11-30
 * (batch six)* table: **"Decline §8.1; the grant stays; gate the merchant-identity door."** Three
 * parts, and this file is the third:
 *
 *   (1) *"Directive §8.1 is declined as superseded."*  §8.1 of
 *       `docs/security/P0-USER-DELETION-CASCADE.md` proposes creating ONE Laratrust role
 *       `platform-operator` carrying exactly `Edit User`. It is declined, so that role is NOT
 *       created — `test_the_declined_role_from_section_8_1_was_not_created` asserts the absence,
 *       because "we did not build it" is otherwise unobservable.
 *   (2) *"The operator's automatic per-login user-management grant is intended and stays — an
 *       operator who cannot manage users cannot run the platform; the 'narrow it' option was offered
 *       and not taken."*  So `Utility::addNewData()` is untouched;
 *       `test_the_grant_that_stays_is_untouched` drives it and asserts the operator's role really
 *       does come out holding `Edit User`.
 *   (3) *"`StoreController::edit()`/`update()` gets a permission and a policy: it rewrites a
 *       merchant's NAME and EMAIL gated on `type == 'super admin'` alone, and in this codebase that
 *       string comparison is the only control on the door. Identity change with no permission, no
 *       policy and no audit basis."*
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE PERMISSION IS `Edit User`, AND WHY IT IS ASKED *BEFORE* OPERATOR STATUS
 * -------------------------------------------------------------------------------------------------
 *
 * The door rewrites `users.name` and `users.email` — the same two columns `UserController::update()`
 * writes behind `UserPolicy::update()`, whose own first line is `if (! $actor->isAbleTo('Edit
 * User')) return false;`. Using the web's own ability rather than a new name is this codebase's
 * stated convention, and the ordering is not a style choice: it is the owner's recorded decision of
 * 2026-11-10, quoted in §8.1 — *"Do not grant operators unrestricted user-editing privileges.
 * Preserve least-privilege authorization. Use existing explicit roles and permissions. Do not
 * reorder the policy merely to bypass a permission denial."* `CrossTenantPolicyGridTest::test_an
 * _operator_without_edit_user_may_not_update_anyone` pins that asymmetry on the sibling door, and
 * this policy is the same shape, so the two identity doors cannot drift.
 *
 * AND THE OPERATOR TEST STAYS BYTE-IDENTICAL. `StoreController` compared `$actor->type == 'super
 * admin'` and its own docblock records why it is NOT `UserPolicy::isOperator()`: that helper
 * normalises case and a trailing space to match MySQL's collation, so switching to it would ADMIT a
 * `'Super Admin'` row this door currently refuses — a broadening, against the owner instruction of
 * 2026-11-11 (*"Do not broaden operator permissions."*). The comparison moved into the policy
 * unchanged, so there is now ONE spelling of it instead of one per method, and
 * `test_the_operator_test_is_not_broadened` drives all four variants.
 *
 * SO THIS POLICY CAN ONLY REFUSE MORE THAN THE DOOR DID. Every principal the shipped comparison
 * refused is still refused, and the one it admitted is now also asked for `Edit User`.
 */
class P25K04StoreIdentityPolicyTest extends TestCase
{
    use RefreshDatabase;

    /** The ability, and the permission it requires. Read from the policy so the test cannot drift. */
    private const ABILITY = StorePolicy::ABILITY_ADMINISTER_IDENTITY;

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * Laratrust caches a user's roles and permissions, and these cases grant a permission and
         * ask about it in the same request lifecycle -- the cache would serve the pre-grant answer
         * and make an authorization test pass for the wrong reason. The same line, for the same
         * reason, is in `SecurityTestCase::setUp()`.
         */
        config(['laratrust.cache.enabled' => false]);
    }

    private function user(string $type): User
    {
        return User::factory()->create([
            'type' => $type,
            'created_by' => null,
            'is_active' => 1,
            'email_verified_at' => now(),
        ]);
    }

    private function grantEditUser(User $user): User
    {
        $permission = \App\Models\Permission::firstOrCreate(
            ['name' => 'Edit User'],
            ['display_name' => 'Edit User']
        );

        $role = \App\Models\Role::forceCreate([
            'name' => 'p25k04-role-' . $user->id,
            'display_name' => 'P25K04 Role',
            'guard_name' => 'web',
            'created_by' => $user->id,
            'store_id' => $user->current_store,
        ]);

        $role->givePermission($permission);
        $user->addRole($role);
        $user->flushCache();

        return User::find($user->id);
    }

    private function allows(?User $actor, ?Store $store = null): bool
    {
        return Gate::forUser($actor)->allows(self::ABILITY, $store ?: Store::class);
    }

    // ---------------------------------------------------------------------------------------------
    //  PART 3 -- the policy's truth table
    // ---------------------------------------------------------------------------------------------

    public function test_the_policy_is_registered_for_the_store_model(): void
    {
        $this->assertInstanceOf(StorePolicy::class, Gate::getPolicyFor(Store::class),
            'No policy resolves for App\Models\Store, so `Gate::allows(\'' . self::ABILITY . '\', '
            . 'Store::class)` answers FALSE for everybody including the operator -- which is a '
            . 'lockout dressed as a gate, not the control the owner asked for.');
    }

    public function test_an_operator_holding_edit_user_may_administer_merchant_identity(): void
    {
        $operator = $this->grantEditUser($this->user('super admin'));

        $this->assertTrue($this->allows($operator),
            'The platform operator holding `Edit User` was refused the merchant-identity door. The '
            . 'owner\'s decision is to GATE it, not to close it: "an operator who cannot manage '
            . 'users cannot run the platform". A gate that refuses everybody passes every hostile '
            . 'case in this file and breaks the product.');
    }

    /**
     * THE CONTROL THE OWNER DECIDED ON 2026-11-10, applied to this door. It is the half an
     * implementation would most easily drop, because dropping it leaves every test above green.
     */
    public function test_an_operator_without_edit_user_may_not(): void
    {
        $operator = $this->user('super admin');

        $this->assertSame([], $operator->allPermissions()->pluck('name')->all(),
            'Premise: this operator must hold nothing, or the case below is not measuring the '
            . 'permission limb.');

        $this->assertFalse($this->allows($operator),
            'An operator holding NO permission was admitted to a door that rewrites a merchant\'s '
            . 'name and e-mail. That is `type == \'super admin\'` alone -- exactly the state the '
            . 'owner\'s decision describes as "no permission, no policy" -- and it is the same '
            . 'control `CrossTenantPolicyGridTest::test_an_operator_without_edit_user_may_not_update_anyone'
            . '_update_anyone` pins on the sibling user door.');
    }

    /**
     * AND THE PERMISSION IS NOT A BYPASS OF THE OPERATOR TEST. The decision says the door is gated,
     * not opened: a permission-holding non-operator must still be refused, because these methods
     * edit ANY merchant's store and rewrite that merchant's e-mail and their storefront's public
     * slug.
     */
    public function test_a_permission_holding_non_operator_may_not(): void
    {
        foreach (['admin', 'staff', 'company', ''] as $type) {
            $actor = $this->grantEditUser($this->user($type));

            $this->assertTrue($actor->isAbleTo('Edit User'),
                'Premise: this ' . var_export($type, true) . ' actor must really hold `Edit User`, '
                . 'or the case below passes on the permission limb instead of the operator one.');

            $this->assertFalse($this->allows($actor),
                'A `' . $type . '` holding `Edit User` -- a permission every merchant can grant '
                . 'inside their own tenant -- was admitted to a PLATFORM-level door that rewrites '
                . 'any merchant\'s identity and any storefront\'s public slug. The permission is '
                . 'added to the operator test, not offered instead of it.');
        }
    }

    public function test_a_guest_may_not(): void
    {
        $this->assertFalse($this->allows(null),
            'The ability answered true for no principal at all.');
    }

    /**
     * THE OPERATOR TEST IS NOT BROADENED, and the four variants are the ones MySQL's
     * `utf8mb4_unicode_ci` and PHP's `==` disagree about.
     *
     * `StoreController`'s shipped comparison was `== 'super admin'`, and its docblock records that
     * normalising it would ADMIT an actor it currently refuses -- against the owner instruction of
     * 2026-11-11. The disagreement with the engine's collation is real and stays REPORTED rather
     * than resolved here, exactly as that docblock left it; this case is what stops a later
     * "cleanup" from resolving it in the admitting direction.
     */
    public function test_the_operator_test_is_not_broadened(): void
    {
        foreach (['Super Admin', 'SUPER ADMIN', 'super admin ', ' super admin'] as $type) {
            $actor = $this->grantEditUser($this->user($type));

            $this->assertFalse($this->allows($actor),
                'A user whose `type` is ' . var_export($type, true) . ' was admitted. The shipped '
                . 'door compared `== \'super admin\'` and refused this row; routing the comparison '
                . 'through `UserPolicy::isOperator()` (which matches the database collation) would '
                . 'ADMIT it, and the owner instruction of 2026-11-11 is "Do not broaden operator '
                . 'permissions."');
        }
    }

    /** The subject, when one is passed, is not read as a tenant predicate -- the grant stays. */
    public function test_the_store_subject_does_not_narrow_the_operator(): void
    {
        $operator = $this->grantEditUser($this->user('super admin'));
        $merchant = $this->user('admin');

        $store = Store::create([
            'name' => 'P25K04 Store', 'email' => 'p25k04-' . uniqid() . '@example.test',
            'theme_id' => 'stylique', 'slug' => 'p25k04-' . uniqid(),
            'created_by' => $merchant->id, 'is_active' => 1,
        ]);

        $this->assertTrue($this->allows($operator, $store),
            'The operator was refused a store they do not own. Part (2) of the decision keeps the '
            . 'operator\'s platform-level reach -- "the grant stays" -- so this ability must not '
            . 'acquire a same-tenant limb on its own.');
    }

    // ---------------------------------------------------------------------------------------------
    //  PART 1 -- §8.1 is declined, so the role it proposed does not exist
    // ---------------------------------------------------------------------------------------------

    /**
     * §8.1 proposes *"Create ONE Laratrust role, `platform-operator`, carrying exactly: Edit User
     * ... and nothing else. Assign it to accounts whose `users.type` is already `super admin`."*
     * The owner declined it as superseded. Nothing in this repository may create it, by seeder,
     * migration or product code.
     */
    public function test_the_declined_role_from_section_8_1_was_not_created(): void
    {
        $this->assertNull(\App\Models\Role::where('name', 'platform-operator')->first(),
            'A role named `platform-operator` exists after a from-zero migration. Directive §8.1 is '
            . 'DECLINED AS SUPERSEDED by the owner decision of 2026-11-30, and creating it would '
            . 'broaden an operator capability -- the category the owner reserved.');

        $sources = array_merge(
            glob(base_path('database/migrations/*.php')) ?: [],
            glob(base_path('database/seeders/*.php')) ?: [],
            glob(base_path('database/*.php')) ?: [],
            glob(base_path('app/Models/Utility.php')) ?: []
        );

        foreach ($sources as $path) {
            $this->assertStringNotContainsString('platform-operator', (string) file_get_contents($path),
                basename($path) . ' names the role §8.1 proposed. That directive is declined.');
        }
    }

    // ---------------------------------------------------------------------------------------------
    //  PART 2 -- the grant stays, and it is DRIVEN rather than asserted from the source
    // ---------------------------------------------------------------------------------------------

    /**
     * `Utility::addNewData()` grants `Edit User` to the role named `super admin`, and it runs on
     * every successful login. Part (2) of the decision says that is intended and stays. This case
     * runs it and reads the grant back, so "we did not narrow it" is executed rather than claimed --
     * and it is also the premise of the whole design above: the permission this door now asks for is
     * one the operator is handed by product code at every login, so gating the door does not lock
     * the operator out of it.
     */
    public function test_the_grant_that_stays_is_untouched(): void
    {
        $role = \App\Models\Role::forceCreate([
            'name' => 'super admin', 'display_name' => 'Super Admin',
            'guard_name' => 'web', 'created_by' => 1, 'store_id' => null,
        ]);

        $operator = $this->user('super admin');
        $this->actingAs($operator);

        \App\Models\Utility::addNewData();

        $this->assertTrue($role->fresh()->hasPermission('Edit User'),
            'The operator\'s automatic per-login grant of `Edit User` is gone. Part (2) of the '
            . 'owner\'s decision is that it "is intended and stays -- an operator who cannot manage '
            . 'users cannot run the platform; the \'narrow it\' option was offered and not taken". '
            . 'And the merchant-identity door now asks for this permission, so removing the grant '
            . 'closes that door on the operator.');

        foreach (['Manage User', 'Create User', 'Delete User', 'Reset Password'] as $name) {
            $this->assertTrue($role->fresh()->hasPermission($name),
                'The operator\'s per-login grant lost `' . $name . '`. The decision preserves the '
                . 'whole user-management grant, not the one name this door reads.');
        }
    }
}
