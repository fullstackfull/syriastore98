<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\Api\StoreStaffApiController;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * `STAFF-001` — WHO MAY READ A STORE'S TEAM FROM THE PHONE, WHAT TRAVELS, AND THE OPERATOR TRAP.
 * =================================================================================================
 *
 * `GET api/admin/store-staff` is the admin-API twin of the web `users` roster. This file asks the
 * questions only an HTTP test can: who gets through `custom.auth`, which tenant's team a principal
 * resolves, that NO contact PII travels, and — the one worth reading — that the PLATFORM OPERATOR
 * is refused even though `User::creatorId()` returns `$this->id` for a `super admin` and so answers
 * the owner limb's `creatorId() === id` true. The gate's `type === 'admin'` check is what refuses
 * them, and {@see test_the_platform_operator_is_refused_even_with_a_store} drives exactly that.
 */
class StoreStaffApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const STORE_B = 22;

    private const MERCHANT_A = 7;   // tenant owner of A (type admin, created_by null)
    private const MERCHANT_B = 8;   // tenant owner of B
    private const OPERATOR = 9;     // platform operator (super admin)
    private const STAFF_MGR = 10;   // staff of A holding Manage User
    private const STAFF_PLAIN = 13; // staff of A holding a role WITHOUT Manage User
    private const STAFF_B = 14;     // staff of B

    private const URI = '/api/admin/store-staff';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
    }

    public function test_the_owning_merchant_reads_their_team_with_roles(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_id', self::STORE_A);

        $names = collect($response->json('data.staff'))->pluck('name')->all();
        // The roster is the STAFF (created_by = owner), never the owner row itself (created_by null).
        $this->assertContains('Mgr A', $names);
        $this->assertContains('Plain A', $names);
        $this->assertNotContains('Merchant A', $names, 'the owner is not in their own roster (created_by null)');

        // Role names travel so a merchant can tell an accountant from a warehouse manager.
        $mgr = collect($response->json('data.staff'))->firstWhere('name', 'Mgr A');
        $this->assertContains('useradmin', $mgr['roles']);
        $this->assertArrayHasKey('login_enabled', $mgr);
        $this->assertArrayHasKey('is_active', $mgr);
    }

    public function test_a_staff_member_with_manage_user_reads_the_team_and_sees_themselves_flagged(): void
    {
        $response = $this->bearer(User::find(self::STAFF_MGR))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);

        $self = collect($response->json('data.staff'))->firstWhere('name', 'Mgr A');
        $this->assertTrue($self['is_self'], 'the signed-in colleague is flagged');
        $other = collect($response->json('data.staff'))->firstWhere('name', 'Plain A');
        $this->assertFalse($other['is_self']);
    }

    public function test_a_staff_member_without_manage_user_is_refused(): void
    {
        $response = $this->bearer(User::find(self::STAFF_PLAIN))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_the_platform_operator_is_refused_even_holding_manage_user_and_a_store(): void
    {
        // THE REGRESSION THIS CATCHES: in production the `super admin` role is seeded WITH
        // `Manage User` (`Utility::addNewData()`), so the permission limb of `permits()` admits the
        // operator, and `AdminApiStore`'s operator branch resolves an UNSCOPED store — letting an
        // operator read any tenant's owner row by naming a store_id. The first draft of the door had
        // only the owner-limb `type === 'admin'` check and was defeated by exactly this. So the
        // fixture gives the operator `Manage User` AND a selected store AND names a store_id: without
        // the up-front `isOperator` refusal this would return status 1, so this test fails without it.
        DB::table('users')->where('id', self::OPERATOR)->update(['current_store' => self::STORE_A]);
        DB::table('role_user')->insert(['role_id' => 5, 'user_id' => self::OPERATOR, 'user_type' => User::class]);
        (new User())->flushCache();

        $response = $this->bearer(User::find(self::OPERATOR))->getJson(self::URI . '?store_id=' . self::STORE_A);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_foreign_merchant_reads_only_their_own_team(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_B))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_id', self::STORE_B);

        $names = collect($response->json('data.staff'))->pluck('name')->all();
        $this->assertContains('Staff B', $names);
        $this->assertNotContains('Mgr A', $names, 'merchant B never reads store A staff');
        $this->assertNotContains('Plain A', $names);
    }

    public function test_a_shoppers_token_is_refused(): void
    {
        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A,
        ]);

        $response = $this->bearer($customer)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_drivers_token_is_refused(): void
    {
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A,
            'created_by' => self::MERCHANT_A,
        ]);

        $response = $this->bearer($driver)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_no_contact_pii_travels(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        // The roster carries who they are and what they may do — never how to reach them.
        $forbidden = ['email', 'phone', 'mobile', 'password', 'remember_token', 'email_verified_at'];
        $this->assertNoKeys($response->json('data'), $forbidden);
    }

    public function test_the_door_writes_nothing(): void
    {
        $before = DB::table('users')->count();
        $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI)->assertOk();
        $this->assertSame($before, DB::table('users')->count(), 'the door created or deleted no user');
    }

    // =============================================================================================

    private function assertNoKeys($data, array $keys): void
    {
        if (! is_array($data)) {
            return;
        }
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $this->assertNotContains($key, $keys, "the envelope must carry no `$key` key");
            }
            $this->assertNoKeys($value, $keys);
        }
    }

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }

    private function seedPrincipals(): void
    {
        DB::table('users')->insert([
            [
                'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => null, 'is_active' => 1, 'is_enable_login' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::MERCHANT_B, 'name' => 'Merchant B', 'email' => 'b@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_B,
                'created_by' => null, 'is_active' => 1, 'is_enable_login' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::OPERATOR, 'name' => 'Operator', 'email' => 'op@example.test',
                'type' => 'super admin', 'password' => bcrypt('secret'), 'current_store' => null,
                'created_by' => null, 'is_active' => 1, 'is_enable_login' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::STAFF_MGR, 'name' => 'Mgr A', 'email' => 'mgr@example.test',
                'type' => 'staff', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => self::MERCHANT_A, 'is_active' => 1, 'is_enable_login' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                // Login ENABLED so its token clears `custom.auth` (which 401s a login-disabled
                // user) and the test exercises the PERMISSION gate, not the middleware.
                'id' => self::STAFF_PLAIN, 'name' => 'Plain A', 'email' => 'plain@example.test',
                'type' => 'staff', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => self::MERCHANT_A, 'is_active' => 1, 'is_enable_login' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::STAFF_B, 'name' => 'Staff B', 'email' => 'staffb@example.test',
                'type' => 'staff', 'password' => bcrypt('secret'), 'current_store' => self::STORE_B,
                'created_by' => self::MERCHANT_B, 'is_active' => 1, 'is_enable_login' => 1,
                'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        // Roles: `useradmin` carries Manage User; `warehouse` carries nothing relevant.
        DB::table('roles')->insert([
            ['id' => 5, 'name' => 'useradmin', 'display_name' => 'User admin', 'guard_name' => 'web',
                'store_id' => self::STORE_A, 'created_by' => self::MERCHANT_A, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 6, 'name' => 'warehouse', 'display_name' => 'Warehouse', 'guard_name' => 'web',
                'store_id' => self::STORE_A, 'created_by' => self::MERCHANT_A, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('permissions')->insert([
            'id' => 4, 'name' => StoreStaffApiController::PERMISSION,
            'display_name' => StoreStaffApiController::PERMISSION, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permission_role')->insert(['permission_id' => 4, 'role_id' => 5]);
        DB::table('role_user')->insert([
            ['role_id' => 5, 'user_id' => self::STAFF_MGR, 'user_type' => User::class],
            ['role_id' => 6, 'user_id' => self::STAFF_PLAIN, 'user_type' => User::class],
        ]);

        DB::table('stores')->insert([
            ['id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a@example.test',
                'theme_id' => '1', 'slug' => 'store-a', 'created_by' => self::MERCHANT_A, 'created_at' => now(), 'updated_at' => now()],
            ['id' => self::STORE_B, 'name' => 'Store B', 'email' => 'store-b@example.test',
                'theme_id' => '1', 'slug' => 'store-b', 'created_by' => self::MERCHANT_B, 'created_at' => now(), 'updated_at' => now()],
        ]);

        (new User())->flushCache();
    }
}
