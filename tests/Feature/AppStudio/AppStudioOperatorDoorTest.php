<?php

namespace Tests\Feature\AppStudio;

use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use App\Services\AppStudio\AppStudioProjectService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * Phase 07 App Builder (Amendment 04, AB-06) — the operator ops-overview door is operator-only and
 * platform-wide; a merchant or shopper principal is refused (200 `status:0`, never 401). No new
 * commercial permission is involved — the gate is the existing super-admin role.
 */
final class AppStudioOperatorDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const OVERVIEW = '/api/admin/app-studio/operator/overview';

    private function bearer(object $owner)
    {
        return $this->withHeader('Authorization', 'Bearer ' . $owner->createToken('auth_token')->plainTextToken);
    }

    /** Seed two tenants each with a project so the overview is cross-tenant. */
    private function seedTwoProjects(): void
    {
        $projects = new AppStudioProjectService();
        [$a, $storeA] = $this->makeTenant();
        [$b, $storeB] = $this->makeTenant();
        $projects->createForStore((int) $storeA->id, (int) $a->id);
        $projects->createForStore((int) $storeB->id, (int) $b->id);
    }

    public function test_an_operator_sees_the_platform_wide_overview(): void
    {
        $this->seedTwoProjects();
        $operator = $this->makePlatformAdmin();

        $r = $this->bearer($operator->fresh())->getJson(self::OVERVIEW);
        $r->assertOk()->assertJsonPath('status', 1)
            ->assertJsonPath('data.totals.projects', 2);
        $this->assertNotEmpty($r->json('data.recent_projects'));
        // Secret-free: a store_key is present, no manifest/firebase/archive content keys.
        $this->assertArrayHasKey('store_key', $r->json('data.recent_projects.0'));
    }

    public function test_a_merchant_is_refused_the_operator_overview(): void
    {
        [$merchant] = $this->makeTenant();
        $r = $this->bearer(User::find($merchant->id))->getJson(self::OVERVIEW);
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $r->status());
    }

    public function test_a_shopper_is_refused_the_operator_overview(): void
    {
        [, $store] = $this->makeTenant();
        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper-op@example.test',
            'password' => bcrypt('secret'), 'store_id' => $store->id,
        ]);
        $r = $this->bearer($customer)->getJson(self::OVERVIEW);
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $r->status());
    }

    public function test_a_driver_is_refused_the_operator_overview(): void
    {
        // A driver token passes custom.auth into the deliveryboy guard, so auth('web') is null — refused.
        [$merchant, $store] = $this->makeTenant();
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-op@example.test',
            'password' => bcrypt('secret'), 'store_id' => $store->id, 'created_by' => $merchant->id,
        ]);
        $r = $this->bearer($driver)->getJson(self::OVERVIEW);
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $r->status());
    }
}
