<?php

namespace Tests\Feature\Api\V1;

use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * Phase 07 (Amendment 04) — Stream A, A0: the api/v1 customer-API foundation.
 *
 * Proves the two middlewares and the store/customer resolution spine every later
 * slice hangs off:
 *   - v1.store resolves the store from the route slug (never request input) and
 *     fails closed on an unknown slug with 200 {status:0, data.code:store_not_found};
 *   - a PUBLIC endpoint (config) is reachable by a guest and is secret-free;
 *   - custom.auth 401s a missing token on a protected endpoint (the Flutter app's
 *     expected unauthenticated signal);
 *   - v1.customer is the authZ control over the shared StorefrontCustomerResolver:
 *     a customer of THIS store passes; a customer of ANOTHER store, a merchant
 *     (User) token and a driver (DeliveryBoy) token — all of which pass custom.auth
 *     — are refused 200 {status:0, data.code:forbidden}, NEVER 401; a customer with
 *     a null store_id passes (the resolver's deliberate permissive branch).
 *
 * The resolver is the single implementation ApiController::resolveStoreCustomer now
 * delegates to, so these cases also pin that shared predicate's branches.
 */
final class V1FoundationTest extends SecurityTestCase
{
    use RefreshDatabase;

    private User $merchantA;
    private int $storeAId;
    private string $storeASlug;
    private int $storeBId;
    private string $storeBSlug;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        [$merchantA, $storeA] = $this->makeTenant();
        $this->merchantA = User::find($merchantA->id);
        $this->storeAId = (int) $storeA->id;
        $this->storeASlug = $storeA->slug;

        [, $storeB] = $this->makeTenant();
        $this->storeBId = (int) $storeB->id;
        $this->storeBSlug = $storeB->slug;
    }

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }

    private function customer(int $storeId, string $email): Customer
    {
        return Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => $email,
            'password' => bcrypt('secret'), 'store_id' => $storeId,
        ]);
    }

    private function configUrl(string $slug): string
    {
        return '/api/v1/' . $slug . '/config';
    }

    private function sessionUrl(string $slug): string
    {
        return '/api/v1/' . $slug . '/session';
    }

    public function test_config_is_public_and_secret_free(): void
    {
        $r = $this->getJson($this->configUrl($this->storeASlug));
        $r->assertOk()
            ->assertJsonPath('status', 1)
            ->assertJsonPath('data.api_version', 1)
            ->assertJsonPath('data.store.id', $this->storeAId)
            ->assertJsonPath('data.store.slug', $this->storeASlug);
        // Currency travels; no gateway key or other credential does.
        $this->assertNotNull($r->json('data.currency.code'));
        $body = strtolower($r->getContent());
        foreach (['secret', 'private_key', 'client_secret', 'api_key'] as $needle) {
            $this->assertStringNotContainsString($needle, $body, "config leaked a $needle");
        }
    }

    /**
     * R-FINAL 2026-12-22. A dinar store was announced to its own app as `$` / `USD`, while its
     * orders were stamped KWD: the shopper read one currency and owed another.
     */
    public function test_config_reports_the_currency_the_store_charges_in(): void
    {
        $store = \App\Models\Store::find($this->storeAId);
        $save = function (string $name, string $value) use ($store): void {
            \App\Models\Setting::updateOrCreate(
                ['name' => $name, 'store_id' => $store->id, 'created_by' => $store->created_by],
                ['value' => $value]
            );
        };
        // What SettingController writes for one currency choice.
        foreach (['defult_currancy' => 'KWD', 'CURRENCY_NAME' => 'KWD', 'defult_currancy_symbol' => 'KD',
            'CURRENCY' => 'KD', 'currency_format' => '3', 'site_currency_symbol_position' => 'post'] as $name => $value) {
            $save($name, $value);
        }

        $this->assertSame(
            ['code' => 'KWD', 'name' => 'KWD', 'symbol' => 'KD', 'decimals' => 3, 'symbol_position' => 'after'],
            $this->getJson($this->configUrl($this->storeASlug))->json('data.currency')
        );
        $this->assertSame('KWD', \App\Support\Money\OrderCurrencyStamp::codeFor($this->storeAId), 'an order is stamped with the same code');

        // Two names for one store, through the reader the merchant app's doors use: the second must
        // not be answered from the first one's cache entry, and a change must be seen.
        $this->assertSame('KD', \App\Models\Utility::GetValByName('CURRENCY', $this->storeAId));
        $this->assertSame('KWD', \App\Models\Utility::GetValByName('CURRENCY_NAME', $this->storeAId));
        $save('CURRENCY', 'SAR');
        $this->assertSame('SAR', \App\Models\Utility::GetValByName('CURRENCY', $this->storeAId));

        // A store that never chose a currency has the platform's, not the first store's: store 1 is the
        // one a guest was answered from.
        $this->assertSame(1, $this->storeAId, 'PREMISE: the store with the dinar is store 1.');
        $default = \App\Support\Money\OrderCurrencyStamp::DEFAULT_CODE;
        $this->assertSame($default, $this->getJson($this->configUrl($this->storeBSlug))->json('data.currency.code'));
        $this->assertNotSame('SAR', \App\Models\Utility::GetValByName('CURRENCY', $this->storeBId));

        // And with no store at all, not some merchant's setting: every store's row used to match.
        \App\Models\Setting::create(['name' => 'only_store_b_has', 'value' => 'b', 'store_id' => $this->storeBId, 'created_by' => 1]);
        $this->assertSame('b', \App\Models\Utility::GetValByName('only_store_b_has', $this->storeBId));
        $this->assertSame('', \App\Models\Utility::GetValByName('only_store_b_has'));
    }

    public function test_an_unknown_slug_fails_closed_without_a_401(): void
    {
        $r = $this->getJson($this->configUrl('no-such-store-slug'));
        $r->assertOk()
            ->assertJsonPath('status', 0)
            ->assertJsonPath('data.code', 'store_not_found');
        $this->assertNotSame(401, $r->status());
    }

    public function test_session_without_a_token_is_401(): void
    {
        // custom.auth turns away a missing token with the 401 the Flutter app expects.
        $this->getJson($this->sessionUrl($this->storeASlug))->assertStatus(401);
    }

    public function test_a_customer_of_this_store_sees_an_active_session(): void
    {
        $customer = $this->customer($this->storeAId, 'a-shopper@example.test');
        $r = $this->bearer($customer)->getJson($this->sessionUrl($this->storeASlug));
        $r->assertOk()
            ->assertJsonPath('status', 1)
            ->assertJsonPath('data.authenticated', true)
            ->assertJsonPath('data.customer.id', (int) $customer->id)
            ->assertJsonPath('data.store_id', $this->storeAId);
    }

    public function test_a_customer_of_another_store_is_refused_not_401(): void
    {
        $customerB = $this->customer($this->storeBId, 'b-shopper@example.test');
        $r = $this->bearer($customerB)->getJson($this->sessionUrl($this->storeASlug));
        $r->assertOk()
            ->assertJsonPath('status', 0)
            ->assertJsonPath('data.code', 'forbidden');
        $this->assertNotSame(401, $r->status());
    }

    public function test_a_merchant_token_is_refused_not_401(): void
    {
        $r = $this->bearer($this->merchantA)->getJson($this->sessionUrl($this->storeASlug));
        $r->assertOk()
            ->assertJsonPath('status', 0)
            ->assertJsonPath('data.code', 'forbidden');
        $this->assertNotSame(401, $r->status());
    }

    public function test_a_driver_token_is_refused_not_401(): void
    {
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-v1@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeAId,
            'created_by' => $this->merchantA->id,
        ]);
        $r = $this->bearer($driver)->getJson($this->sessionUrl($this->storeASlug));
        $r->assertOk()
            ->assertJsonPath('status', 0)
            ->assertJsonPath('data.code', 'forbidden');
        $this->assertNotSame(401, $r->status());
    }

    public function test_a_customer_with_a_null_store_id_passes_the_resolvers_permissive_branch(): void
    {
        $customer = Customer::create([
            'first_name' => 'Null', 'last_name' => 'Store', 'email' => 'null-store@example.test',
            'password' => bcrypt('secret'), 'store_id' => null,
        ]);
        $r = $this->bearer($customer)->getJson($this->sessionUrl($this->storeASlug));
        $r->assertOk()
            ->assertJsonPath('status', 1)
            ->assertJsonPath('data.authenticated', true);
    }
}
