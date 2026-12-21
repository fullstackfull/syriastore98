<?php

namespace Tests\Feature\Api\V1;

use App\Models\Customer;
use App\Models\DeliveryAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * Phase 07 (Amendment 04) — Stream A, A3: api/v1 profile + delivery addresses.
 *
 * Proves every row is keyed to the authenticated shopper: a customer edits only
 * their own profile and addresses, and cannot read, update or delete another
 * customer's address even with its id (the request-id trap).
 */
final class ProfileAddressTest extends SecurityTestCase
{
    use RefreshDatabase;

    private int $storeAId;
    private string $slug;
    private Customer $alice;
    private Customer $bob;
    private int $countryId;
    private int $stateId;
    private int $cityId;

    protected function setUp(): void
    {
        parent::setUp();
        [, $storeA] = $this->makeTenant();
        $this->storeAId = (int) $storeA->id;
        $this->slug = $storeA->slug;

        $this->alice = Customer::create(['first_name' => 'Alice', 'last_name' => 'A', 'email' => 'alice@example.test', 'password' => bcrypt('secret'), 'store_id' => $this->storeAId]);
        $this->bob = Customer::create(['first_name' => 'Bob', 'last_name' => 'B', 'email' => 'bob@example.test', 'password' => bcrypt('secret'), 'store_id' => $this->storeAId]);

        $this->countryId = (int) DB::table('countries')->insertGetId(['name' => 'Syria', 'created_at' => now(), 'updated_at' => now()]);
        $this->stateId = (int) DB::table('states')->insertGetId(['name' => 'Damascus', 'country_id' => $this->countryId, 'created_at' => now(), 'updated_at' => now()]);
        $this->cityId = (int) DB::table('cities')->insertGetId(['name' => 'Damascus City', 'state_id' => $this->stateId, 'country_id' => $this->countryId, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function bearer(object $o)
    {
        return $this->withHeader('Authorization', 'Bearer ' . $o->createToken('auth_token')->plainTextToken);
    }

    private function url(string $path): string
    {
        return '/api/v1/' . $this->slug . '/' . $path;
    }

    private function addressBody(bool $default = true): array
    {
        return ['title' => 'Home', 'address' => '1 Test St', 'country' => $this->countryId, 'state' => $this->stateId, 'city' => $this->cityId, 'postcode' => '0000', 'default_address' => $default];
    }

    public function test_profile_shows_and_updates_the_authenticated_customer(): void
    {
        $this->bearer($this->alice)->getJson($this->url('profile'))
            ->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.customer.email', 'alice@example.test');

        $this->bearer($this->alice)->putJson($this->url('profile'), ['first_name' => 'Alicia', 'mobile' => '0999000111'])
            ->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.customer.first_name', 'Alicia');

        $this->assertSame('Alicia', (string) $this->alice->fresh()->first_name);
        $this->assertSame('0999000111', (string) $this->alice->fresh()->mobile);
    }

    public function test_profile_requires_authentication(): void
    {
        $this->getJson($this->url('profile'))->assertStatus(401);
    }

    public function test_address_create_list_is_owned_and_default_is_reconciled(): void
    {
        $this->bearer($this->alice)->getJson($this->url('addresses'))
            ->assertOk()->assertJsonCount(0, 'data.addresses');

        $first = $this->bearer($this->alice)->postJson($this->url('addresses'), $this->addressBody(true));
        $first->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.address.default_address', 1);
        $firstId = $first->json('data.address.id');

        // Row is owned by Alice and carries the store.
        $row = DeliveryAddress::find($firstId);
        $this->assertSame((int) $this->alice->id, (int) $row->customer_id);
        $this->assertSame($this->storeAId, (int) $row->store_id);

        // A second default demotes the first.
        $second = $this->bearer($this->alice)->postJson($this->url('addresses'), $this->addressBody(true));
        $secondId = $second->json('data.address.id');
        $this->assertSame(0, (int) DeliveryAddress::find($firstId)->default_address);
        $this->assertSame(1, (int) DeliveryAddress::find($secondId)->default_address);

        $this->bearer($this->alice)->getJson($this->url('addresses'))->assertOk()->assertJsonCount(2, 'data.addresses');
    }

    public function test_a_customer_cannot_update_or_delete_another_customers_address(): void
    {
        $aliceAddr = $this->bearer($this->alice)->postJson($this->url('addresses'), $this->addressBody(true))->json('data.address.id');

        // Bob tries to update Alice's address by id → not_found, and the row is untouched.
        $this->bearer($this->bob)->putJson($this->url('addresses/' . $aliceAddr), array_merge($this->addressBody(true), ["title" => "Hijacked"]))
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'not_found');
        $this->assertSame('Home', (string) DeliveryAddress::find($aliceAddr)->title);

        // Bob tries to delete Alice's address by id → not_found, and it still exists.
        $this->bearer($this->bob)->deleteJson($this->url('addresses/' . $aliceAddr))
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'not_found');
        $this->assertNotNull(DeliveryAddress::find($aliceAddr));

        // Alice can update her own.
        $this->bearer($this->alice)->putJson($this->url('addresses/' . $aliceAddr), array_merge($this->addressBody(true), ["title" => "Office"]))
            ->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.address.title', 'Office');
    }

    public function test_a_merchant_token_is_refused_from_the_profile(): void
    {
        [$merchant] = $this->makeTenant();
        $this->bearer(\App\Models\User::find($merchant->id))->getJson($this->url('profile'))
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'forbidden');
    }
}
