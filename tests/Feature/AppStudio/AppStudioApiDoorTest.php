<?php

namespace Tests\Feature\AppStudio;

use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * Phase 07 App Builder (Amendment 04, AB-04) — the App Studio admin-API doors isolate tenants and
 * refuse the token-boundary trap.
 *
 * The doors resolve the store from the authenticated principal (`AdminApiStore::forPrincipal`), never
 * from request input, so this drives all three principal kinds: a merchant's `User` token is served,
 * and a customer's and a driver's token — which both pass `custom.auth` — are refused with HTTP 200
 * `status:0` (never 401, which would force-log-out the Flutter app). A second merchant sees only its
 * own project.
 */
final class AppStudioApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const SHOW = '/api/admin/app-studio';
    private const CREATE = '/api/admin/app-studio/project';
    private const DRAFT = '/api/admin/app-studio/draft';

    private User $merchantA;
    private User $merchantB;
    private int $storeA;
    private int $storeB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        [$merchantA, $storeA] = $this->makeTenant();
        $this->merchantA = User::find($merchantA->id);
        $this->storeA = (int) $storeA->id;

        [$merchantB, $storeB] = $this->makeTenant();
        $this->merchantB = User::find($merchantB->id);
        $this->storeB = (int) $storeB->id;
    }

    /** A Sanctum bearer for any tokenable (User / Customer / DeliveryBoy), as `custom.auth` resolves it. */
    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }

    public function test_a_merchant_creates_and_reads_its_own_project(): void
    {
        // Before creation the read door says so rather than inventing a project.
        $this->bearer($this->merchantA)->getJson(self::SHOW)
            ->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.state', 'not_created');

        $created = $this->bearer($this->merchantA)->postJson(self::CREATE);
        $created->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.state', 'active');
        $key = $created->json('data.store_key');
        $this->assertStringStartsWith('st_', (string) $key);
        $this->assertNull($created->json('data.draft'));

        // A second create is idempotent — same key.
        $this->bearer($this->merchantA)->postJson(self::CREATE)
            ->assertOk()->assertJsonPath('data.store_key', $key);

        $this->bearer($this->merchantA)->getJson(self::SHOW)
            ->assertOk()->assertJsonPath('data.state', 'active')->assertJsonPath('data.store_key', $key);
    }

    public function test_draft_saves_read_back_and_optimistic_lock_refuses_a_stale_version(): void
    {
        $first = $this->bearer($this->merchantA)->postJson(self::DRAFT, ['form' => ['app_name' => 'Acme', 'primary_color' => '#0a7']]);
        $first->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.outcome', 'saved')
            ->assertJsonPath('data.draft.row_version', 1)->assertJsonPath('data.draft.has_configuration', true)
            // The saved secret-free config is read back so the workspace editor can prefill.
            ->assertJsonPath('data.draft.form.app_name', 'Acme')
            ->assertJsonPath('data.draft.form.primary_color', '#0a7');

        // And a fresh GET returns the same saved form (prefill on reopen).
        $this->bearer($this->merchantA)->getJson(self::SHOW)
            ->assertOk()->assertJsonPath('data.draft.form.app_name', 'Acme');

        $second = $this->bearer($this->merchantA)->postJson(self::DRAFT, ['form' => ['app_name' => 'Acme 2'], 'row_version' => 1]);
        $second->assertOk()->assertJsonPath('data.draft.row_version', 2);

        // A save carrying the now-stale version 1 is refused with a conflict, not a silent overwrite.
        $stale = $this->bearer($this->merchantA)->postJson(self::DRAFT, ['form' => ['app_name' => 'Hijack'], 'row_version' => 1]);
        $stale->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'conflict');
        $this->assertNotSame(401, $stale->status());
    }

    public function test_a_second_merchant_sees_only_its_own_project(): void
    {
        $a = $this->bearer($this->merchantA)->postJson(self::CREATE)->json('data.store_key');

        // Merchant B has created nothing, so B's read is not-created — never A's project.
        $this->bearer($this->merchantB)->getJson(self::SHOW)
            ->assertOk()->assertJsonPath('status', 1)->assertJsonPath('data.state', 'not_created');

        // When B does create, it gets its OWN distinct key.
        $b = $this->bearer($this->merchantB)->postJson(self::CREATE)->json('data.store_key');
        $this->assertNotSame($a, $b, "store B received store A's project key");
    }

    /**
     * The guard-class trap's direct refutation, nailing `AdminApiStore::forPrincipal` limb 1
     * ({@see \App\Support\Api\AdminApiStore} lines 107-111): merchant A sends `?store_id=<merchant B's
     * store>` — a caller-supplied id for a store A does not own. The ownership query returns no row, so
     * limb 1 resolves `null` and SHORT-CIRCUITS — it never falls through to A's own `current_store` —
     * so A is refused `no_store`. Either way B's project is never served: the refusal carries no
     * `store_key`, and A's own key (asserted distinct) does not appear.
     */
    public function test_a_caller_supplied_foreign_store_id_cannot_widen_the_resolved_store(): void
    {
        $aKey = $this->bearer($this->merchantA)->postJson(self::CREATE)->json('data.store_key');
        $bKey = $this->bearer($this->merchantB)->postJson(self::CREATE)->json('data.store_key');
        $this->assertNotSame($aKey, $bKey);

        // A drives the read door with B's store id in the query string.
        $r = $this->bearer($this->merchantA)->getJson(self::SHOW . '?store_id=' . $this->storeB);
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $r->status());

        // B's project — and A's own — are entirely absent from the refusal body.
        $body = $r->getContent();
        $this->assertStringNotContainsString((string) $bKey, $body, "merchant A's refusal leaked merchant B's store_key");
        $this->assertStringNotContainsString((string) $aKey, $body);
    }

    public function test_a_shoppers_token_is_refused_200_not_401(): void
    {
        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper-as@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
        ]);
        $r = $this->bearer($customer)->getJson(self::SHOW);
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $r->status());

        // And the write doors refuse the same token.
        $this->bearer($customer)->postJson(self::CREATE)->assertOk()->assertJsonPath('data.outcome', 'not_authorised');
        $this->bearer($customer)->postJson(self::DRAFT, ['form' => []])->assertOk()->assertJsonPath('data.outcome', 'not_authorised');
    }

    public function test_a_drivers_token_is_refused_200_not_401(): void
    {
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-as@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
            'created_by' => $this->merchantA->id,
        ]);
        $r = $this->bearer($driver)->getJson(self::SHOW);
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $r->status());
    }

    public function test_an_operator_with_no_store_selected_is_refused_no_store(): void
    {
        $operator = $this->makePlatformAdmin();
        $operator->current_store = null;
        $operator->save();

        $r = $this->bearer($operator->fresh())->getJson(self::SHOW);
        $r->assertOk()->assertJsonPath('status', 0)->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $r->status());
    }
}
