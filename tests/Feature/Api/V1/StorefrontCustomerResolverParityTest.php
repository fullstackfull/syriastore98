<?php

namespace Tests\Feature\Api\V1;

use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use App\Support\Api\StorefrontCustomerResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * Phase 07 (Amendment 04) — the shared StorefrontCustomerResolver governs BOTH the
 * new api/v1 customer API and the legacy {slug}/ storefront API, and cannot drift.
 *
 * ApiController::resolveStoreCustomer() now delegates to this one implementation
 * (ApiController.php), and V1CustomerAuth uses it directly. CLAUDE.md records
 * copying a tenant check as a defect source, so the point of this test is to prove
 * — by EXECUTION, not by inspecting a byte-identical copy — that the same predicate
 * decides both surfaces:
 *
 *   - a merchant (User) token and a driver (DeliveryBoy) token BOTH pass custom.auth
 *     but are refused by the resolver, so BOTH surfaces turn them away;
 *   - a customer of THIS store is admitted by BOTH surfaces;
 *   - a customer of ANOTHER store is refused.
 *
 * This is a genuine ratchet: mutate the resolver's instanceof/empty/store-match
 * branches and the merchant/driver/cross-store assertions below flip red. The
 * legacy probe is {slug}/cart-list (ApiController::cart_list), which 401s exactly
 * when resolveStoreCustomer() returns null and proceeds past it otherwise.
 */
final class StorefrontCustomerResolverParityTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $merchantA;
    private int $storeAId;
    private string $storeASlug;
    private int $storeBId;

    protected function setUp(): void
    {
        parent::setUp();
        [$merchantA, $storeA] = $this->makeTenant();
        $this->merchantA = User::find($merchantA->id);
        $this->storeAId = (int) $storeA->id;
        $this->storeASlug = $storeA->slug;
        [, $storeB] = $this->makeTenant();
        $this->storeBId = (int) $storeB->id;
    }

    private function bearer(object $owner)
    {
        return $this->withHeader('Authorization', 'Bearer ' . $owner->createToken('auth_token')->plainTextToken);
    }

    private function customer(?int $storeId, string $email): Customer
    {
        return Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => $email,
            'password' => bcrypt('secret'), 'store_id' => $storeId,
        ]);
    }

    private function v1Session(string $slug): string
    {
        return '/api/v1/' . $slug . '/session';
    }

    private function legacyCartList(string $slug): string
    {
        return '/api/' . $slug . '/cart-list';
    }

    public function test_a_merchant_token_is_refused_by_both_surfaces(): void
    {
        // v1: forbidden (200, status 0).
        $this->bearer($this->merchantA)->getJson($this->v1Session($this->storeASlug))
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'forbidden');

        // legacy cart-list: the resolver returns null → the 401 branch (ApiController.php:391-392).
        $this->bearer($this->merchantA)->postJson($this->legacyCartList($this->storeASlug))
            ->assertStatus(401);
    }

    public function test_a_driver_token_is_refused_by_both_surfaces(): void
    {
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-parity@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeAId,
            'created_by' => $this->merchantA->id,
        ]);
        $this->bearer($driver)->getJson($this->v1Session($this->storeASlug))
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'forbidden');
        $this->bearer($driver)->postJson($this->legacyCartList($this->storeASlug))
            ->assertStatus(401);
    }

    public function test_a_customer_of_this_store_is_admitted_by_both_surfaces(): void
    {
        $customer = $this->customer($this->storeAId, 'parity-a@example.test');

        // v1: active session.
        $this->bearer($customer)->getJson($this->v1Session($this->storeASlug))
            ->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.authenticated', true);

        // legacy cart-list: NOT the resolver's 401 — the predicate admitted the customer.
        $this->assertNotSame(
            401,
            $this->bearer($customer)->postJson($this->legacyCartList($this->storeASlug))->status(),
            'a valid store customer must pass resolveStoreCustomer() on the legacy surface too'
        );
    }

    public function test_a_customer_of_another_store_is_refused_on_v1(): void
    {
        $customerB = $this->customer($this->storeBId, 'parity-b@example.test');
        $this->bearer($customerB)->getJson($this->v1Session($this->storeASlug))
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'forbidden');
    }

    public function test_the_resolver_fails_closed_without_an_authenticated_customer(): void
    {
        // Direct unit-style pin of the empty/unauthenticated branches: no customers guard login.
        $this->assertNull(StorefrontCustomerResolver::resolve(null));
        $this->assertNull(StorefrontCustomerResolver::resolve((object) ['id' => $this->storeAId]));
    }
}
