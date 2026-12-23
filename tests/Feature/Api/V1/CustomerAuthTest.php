<?php

namespace Tests\Feature\Api\V1;

use App\Models\Customer;
use App\Scopes\StoreScope;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * Phase 07 (Amendment 04) — Stream A, A2: api/v1 customer identity.
 *
 * Proves register/login are STORE-SCOPED (the legacy global-email login defect
 * cannot recur on this surface), a new account always carries store_id, logout
 * ends the token, and the generic refusal does not leak account existence.
 */
final class CustomerAuthTest extends SecurityTestCase
{
    use RefreshDatabase;

    private int $storeAId;
    private string $storeASlug;
    private int $storeBId;
    private string $storeBSlug;

    protected function setUp(): void
    {
        parent::setUp();
        [, $storeA] = $this->makeTenant();
        $this->storeAId = (int) $storeA->id;
        $this->storeASlug = $storeA->slug;
        [, $storeB] = $this->makeTenant();
        $this->storeBId = (int) $storeB->id;
        $this->storeBSlug = $storeB->slug;
    }

    private function url(string $slug, string $path): string
    {
        return '/api/v1/' . $slug . '/' . $path;
    }

    private function registerPayload(string $email): array
    {
        return ['first_name' => 'Sam', 'last_name' => 'Shopper', 'email' => $email, 'mobile' => '0999123456', 'password' => 'secret123'];
    }

    public function test_register_creates_a_store_scoped_account_and_issues_a_working_token(): void
    {
        $r = $this->postJson($this->url($this->storeASlug, 'auth/register'), $this->registerPayload('new@example.test'));
        $r->assertOk()->assertJsonPath('status', 1)
            ->assertJsonPath('data.customer.email', 'new@example.test')
            ->assertJsonPath('data.token_type', 'Bearer');
        $token = $r->json('data.token');
        $this->assertNotEmpty($token);

        // The row carries this store — never a null store_id.
        $row = Customer::withoutGlobalScope(StoreScope::class)->where('email', 'new@example.test')->first();
        $this->assertNotNull($row);
        $this->assertSame($this->storeAId, (int) $row->store_id);

        // The token authenticates the v1 session for this store.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson($this->url($this->storeASlug, 'session'))
            ->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.store_id', $this->storeAId);
    }

    public function test_register_refuses_a_duplicate_email_in_the_same_store(): void
    {
        $this->postJson($this->url($this->storeASlug, 'auth/register'), $this->registerPayload('dup@example.test'))->assertOk();
        $this->postJson($this->url($this->storeASlug, 'auth/register'), $this->registerPayload('dup@example.test'))
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'email_taken');
    }

    public function test_the_same_email_may_register_in_a_different_store(): void
    {
        $this->postJson($this->url($this->storeASlug, 'auth/register'), $this->registerPayload('shared@example.test'))
            ->assertOk()->assertJsonPath('status', 1);
        // Per-store uniqueness: the same address is free in store B.
        $this->postJson($this->url($this->storeBSlug, 'auth/register'), $this->registerPayload('shared@example.test'))
            ->assertOk()->assertJsonPath('status', 1);
    }

    public function test_register_validates_required_fields(): void
    {
        $this->postJson($this->url($this->storeASlug, 'auth/register'), ['first_name' => 'X'])
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'validation');
    }

    public function test_login_succeeds_with_correct_credentials_and_the_token_works(): void
    {
        $this->postJson($this->url($this->storeASlug, 'auth/register'), $this->registerPayload('login@example.test'))->assertOk();

        $r = $this->postJson($this->url($this->storeASlug, 'auth/login'), ['email' => 'login@example.test', 'password' => 'secret123']);
        $r->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.customer.email', 'login@example.test');
        $token = $r->json('data.token');

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson($this->url($this->storeASlug, 'session'))
            ->assertOk()->assertJsonPath('status', 1);
    }

    public function test_login_with_a_wrong_password_is_refused_generically(): void
    {
        $this->postJson($this->url($this->storeASlug, 'auth/register'), $this->registerPayload('pw@example.test'))->assertOk();
        $this->postJson($this->url($this->storeASlug, 'auth/login'), ['email' => 'pw@example.test', 'password' => 'wrong'])
            ->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'invalid_credentials');
    }

    public function test_login_is_store_scoped_a_store_b_account_cannot_sign_in_via_store_a(): void
    {
        // The account exists ONLY in store B.
        $this->postJson($this->url($this->storeBSlug, 'auth/register'), $this->registerPayload('bonly@example.test'))->assertOk();

        // Signing in through store A's slug with the same credentials must fail —
        // the legacy global-email attempt would have matched the store-B row.
        $r = $this->postJson($this->url($this->storeASlug, 'auth/login'), ['email' => 'bonly@example.test', 'password' => 'secret123']);
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.code', 'invalid_credentials');
    }

    public function test_logout_ends_the_token(): void
    {
        $this->postJson($this->url($this->storeASlug, 'auth/register'), $this->registerPayload('out@example.test'))->assertOk();
        $token = $this->postJson($this->url($this->storeASlug, 'auth/login'), ['email' => 'out@example.test', 'password' => 'secret123'])->json('data.token');

        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson($this->url($this->storeASlug, 'auth/logout'))
            ->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.logged_out', true);

        // The token no longer authenticates — custom.auth 401s it.
        $this->withHeader('Authorization', 'Bearer ' . $token)
            ->getJson($this->url($this->storeASlug, 'session'))
            ->assertStatus(401);
    }
}
