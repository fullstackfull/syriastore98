<?php

namespace Tests\Feature\Api\V1;

use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * Phase 07 (Amendment 04) — Stream A, A11: api/v1 loyalty read.
 *
 * Delegates to the existing loyalty engine (loyality_program_json) behind the
 * authenticated chain. Returns are served by orders/returns (A10); no
 * customer-facing notification endpoint exists to reuse.
 */
final class LoyaltyTest extends SecurityTestCase
{
    use RefreshDatabase;

    private string $slugA;
    private int $ownerA;
    private Customer $alice;

    protected function setUp(): void
    {
        parent::setUp();
        [$mA, $storeA] = $this->makeTenant();
        $this->slugA = $storeA->slug;
        $this->ownerA = (int) $mA->id;
        $this->alice = Customer::create(['first_name' => 'Alice', 'last_name' => 'A', 'email' => 'alice-loy@example.test', 'password' => bcrypt('secret'), 'store_id' => (int) $storeA->id]);
    }

    private function bearer(object $o)
    {
        return $this->withHeader('Authorization', 'Bearer ' . $o->createToken('auth_token')->plainTextToken);
    }

    private function url(string $path): string
    {
        return '/api/v1/' . $this->slugA . '/' . $path;
    }

    public function test_a_merchant_is_refused_the_loyalty_read(): void
    {
        // First authenticated call — no lingering customers-guard login.
        $this->bearer(User::find($this->ownerA))->getJson($this->url('loyalty'))
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'forbidden');
    }

    public function test_a_store_customer_reaches_the_loyalty_engine(): void
    {
        $r = $this->bearer($this->alice)->getJson($this->url('loyalty'))->assertOk()->assertJsonStructure(['status']);
        $this->assertNotSame('forbidden', $r->json('data.code'));
    }
}
