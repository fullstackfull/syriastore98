<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\Api\StoreRoleApiController;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * `ROLE-001` — WHO MAY READ A STORE'S ROLES, WHAT TRAVELS, AND THE OPERATOR BOUNDARY.
 * =================================================================================================
 *
 * `GET api/admin/store-roles` is the companion to the staff roster and the admin-API twin of the web
 * `roles` roster. This file asks the HTTP-only questions: who gets through `custom.auth`, which
 * tenant's roles a principal resolves, that the `super admin` role is never listed, that NO PII
 * travels, and — the one worth driving — that the platform operator is refused even though they hold
 * every permission by seeding and `creatorId() === id` answers true for a `super admin`.
 */
class StoreRoleApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const STORE_B = 22;

    private const MERCHANT_A = 7;
    private const MERCHANT_B = 8;
    private const OPERATOR = 9;
    private const STAFF_MGR = 10;   // staff of A holding Manage Role
    private const STAFF_PLAIN = 13; // staff of A without Manage Role

    private const URI = '/api/admin/store-roles';

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
    }

    public function test_the_owning_merchant_reads_their_roles_with_permissions(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_id', self::STORE_A);

        $names = collect($response->json('data.roles'))->pluck('name')->all();
        $this->assertContains('manager', $names);
        $this->assertContains('warehouse', $names);
        // The operator role is never listed to a merchant.
        $this->assertNotContains('super admin', $names);

        $manager = collect($response->json('data.roles'))->firstWhere('name', 'manager');
        $this->assertContains('Manage Role', $manager['permissions']);
        $this->assertSame(count($manager['permissions']), $manager['permission_count']);
        $this->assertArrayHasKey('display_name', $manager);
    }

    public function test_a_staff_member_with_manage_role_reads_the_roles(): void
    {
        $response = $this->bearer(User::find(self::STAFF_MGR))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $this->assertNotEmpty($response->json('data.roles'));
    }

    public function test_a_staff_member_without_manage_role_is_refused(): void
    {
        $response = $this->bearer(User::find(self::STAFF_PLAIN))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_the_platform_operator_is_refused_even_holding_manage_role_and_a_store(): void
    {
        // Same regression class as the staff door: the operator holds Manage Role via seeding and
        // `creatorId() === id` is true for a super admin, so without the up-front isOperator refusal
        // both limbs would admit them and the unscoped operator store resolution would expose a
        // tenant's roles. The fixture gives the operator Manage Role + a store + a named store_id.
        DB::table('users')->where('id', self::OPERATOR)->update(['current_store' => self::STORE_A]);
        DB::table('role_user')->insert(['role_id' => 5, 'user_id' => self::OPERATOR, 'user_type' => User::class]);
        (new User())->flushCache();

        $response = $this->bearer(User::find(self::OPERATOR))->getJson(self::URI . '?store_id=' . self::STORE_A);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_foreign_merchant_reads_only_their_own_roles(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_B))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_id', self::STORE_B);

        $names = collect($response->json('data.roles'))->pluck('name')->all();
        $this->assertContains('roleb', $names);
        $this->assertNotContains('manager', $names, 'merchant B never reads store A roles');
        $this->assertNotContains('warehouse', $names);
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

    public function test_no_pii_travels(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        $forbidden = ['email', 'phone', 'mobile', 'password', 'remember_token', 'name_of_user'];
        $this->assertNoKeys($response->json('data'), $forbidden);
    }

    public function test_the_door_writes_nothing(): void
    {
        $before = DB::table('roles')->count();
        $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI)->assertOk();
        $this->assertSame($before, DB::table('roles')->count(), 'the door created or deleted no role');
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
            ['id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => null, 'is_active' => 1, 'is_enable_login' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['id' => self::MERCHANT_B, 'name' => 'Merchant B', 'email' => 'b@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_B,
                'created_by' => null, 'is_active' => 1, 'is_enable_login' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['id' => self::OPERATOR, 'name' => 'Operator', 'email' => 'op@example.test',
                'type' => 'super admin', 'password' => bcrypt('secret'), 'current_store' => null,
                'created_by' => null, 'is_active' => 1, 'is_enable_login' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['id' => self::STAFF_MGR, 'name' => 'Mgr A', 'email' => 'mgr@example.test',
                'type' => 'staff', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => self::MERCHANT_A, 'is_active' => 1, 'is_enable_login' => 1, 'created_at' => now(), 'updated_at' => now()],
            ['id' => self::STAFF_PLAIN, 'name' => 'Plain A', 'email' => 'plain@example.test',
                'type' => 'staff', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => self::MERCHANT_A, 'is_active' => 1, 'is_enable_login' => 1, 'created_at' => now(), 'updated_at' => now()],
        ]);

        // Tenant A's roles (created_by the merchant): `manager` carries Manage Role, `warehouse` not.
        // A `super admin` role exists and must never be listed. Tenant B has its own `roleb`.
        DB::table('roles')->insert([
            ['id' => 5, 'name' => 'manager', 'display_name' => 'Manager', 'guard_name' => 'web',
                'store_id' => self::STORE_A, 'created_by' => self::MERCHANT_A, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 6, 'name' => 'warehouse', 'display_name' => 'Warehouse', 'guard_name' => 'web',
                'store_id' => self::STORE_A, 'created_by' => self::MERCHANT_A, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 7, 'name' => 'super admin', 'display_name' => 'Super Admin', 'guard_name' => 'web',
                'store_id' => null, 'created_by' => self::MERCHANT_A, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 8, 'name' => 'roleb', 'display_name' => 'Role B', 'guard_name' => 'web',
                'store_id' => self::STORE_B, 'created_by' => self::MERCHANT_B, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('permissions')->insert([
            ['id' => 4, 'name' => StoreRoleApiController::PERMISSION, 'display_name' => StoreRoleApiController::PERMISSION, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 5, 'name' => 'Manage Product', 'display_name' => 'Manage Product', 'created_at' => now(), 'updated_at' => now()],
        ]);
        // `manager` grants Manage Role (+ Manage Product); the staff manager holds `manager`.
        DB::table('permission_role')->insert([
            ['permission_id' => 4, 'role_id' => 5],
            ['permission_id' => 5, 'role_id' => 5],
        ]);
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
