<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\Store;
use App\Models\User;
use App\Support\Channels\ChannelCatalogue;
use App\Support\Channels\ChannelDataOwnership;
use App\Support\Channels\ChannelSyncReason;
use App\Support\Channels\ExternalOrderImport;
use App\Support\Channels\MerchantChannelAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `CHAN-001` — WHO MAY READ THE SALES-CHANNEL LIST FROM THE PHONE, AND WHAT TRAVELS.
 * =================================================================================================
 *
 * `GET api/admin/sales-channels` is the admin-API door onto the channel screen the web panel renders
 * ({@see \App\Http\Controllers\MerchantChannelController::index()}): every channel this store
 * registered, its switches, authority, rule count and sync tally, and the ledger of external orders
 * claimed. The engines and their tenancy are pinned by `MerchantChannelScreenTest` and friends; this
 * file asks only the questions an HTTP test on the ADMIN API can: *who gets through `custom.auth`,
 * that the gate is the web twin's own `MerchantChannelAccess` (operator / `Manage Products`), which
 * store the principal resolves, that another store's channels never appear, that the whole envelope
 * travels, and that NO money travels* — because a `Customer`'s and a `DeliveryBoy`'s token both PASS
 * `custom.auth` while `auth('web')` stays null.
 *
 * THE CENSUS LEGS, named so `AdminApiCensusVerdictCoverageGateTest` can cite them:
 *   - {@see test_a_staff_member_without_manage_products_is_refused} — the permission verdict.
 *   - {@see test_the_owning_merchant_reads_its_channels} — the positive control.
 *   - {@see test_a_foreign_stores_channels_never_appear} — the tenancy control.
 *
 * Every refusal is HTTP 200 + `status: 0`, keyed on `data.outcome`, asserted to be anything but 401.
 * READ ONLY: this door mints no row and writes no channel column.
 */
class SalesChannelApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/api/admin/sales-channels';

    private User $merchantA;
    private User $merchantB;
    private User $staffWithPermission;
    private User $staffNoPermission;
    private User $operator;
    private Store $storeAModel;
    private Store $storeBModel;
    private int $storeA;
    private int $storeB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        [$this->merchantA, $this->storeAModel] = $this->tenant();
        $this->storeA = (int) $this->storeAModel->id;

        [$this->merchantB, $this->storeBModel] = $this->tenant();
        $this->storeB = (int) $this->storeBModel->id;

        $this->staffWithPermission = $this->makeStaff($this->merchantA);
        $this->grantPermission($this->staffWithPermission, MerchantChannelAccess::PERMISSION);
        $this->staffWithPermission = User::find($this->staffWithPermission->id);

        $this->staffNoPermission = $this->makeStaff($this->merchantA);

        $this->operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => $this->storeA]);
    }

    // ---- the census legs ------------------------------------------------------------------------

    public function test_the_owning_merchant_reads_its_channels(): void
    {
        $channelId = $this->makeChannel($this->storeA, ['code' => 'amz', 'name' => 'Amazon']);
        $this->catalogue()->setChannelState($this->storeA, $channelId, ['is_ready' => true]);
        $this->catalogue()->setCatalogueAuthority($this->storeA, $channelId, ChannelDataOwnership::CHANNEL);
        $this->seedImport($this->storeA, 'amz', 'shop-7', 'EXT-1');

        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_id', $this->storeA);
        $response->assertJsonPath('data.available', true);

        $channels = collect($response->json('data.channels'));
        $this->assertSame(1, $channels->count(), 'the one registered channel is listed');

        $row = $channels->first();
        $this->assertSame($channelId, $row['id']);
        $this->assertSame('amz', $row['code']);
        $this->assertSame('Amazon', $row['name']);
        $this->assertTrue($row['is_ready']);
        $this->assertSame(ChannelDataOwnership::CHANNEL, $row['catalogue_authority']);
        $this->assertSame(0, $row['rule_count']);
        // Every sync state key travels, as an int, even when zero.
        foreach (ChannelSyncReason::STATES as $state) {
            $this->assertArrayHasKey($state, $row['sync']);
            $this->assertIsInt($row['sync'][$state]);
        }

        $imports = $response->json('data.imports');
        $this->assertCount(1, $imports);
        $this->assertSame('amz', $imports[0]['channel_code']);
        $this->assertSame('EXT-1', $imports[0]['external_order_id']);
    }

    public function test_a_staff_member_without_manage_products_is_refused(): void
    {
        $response = $this->bearer($this->staffNoPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->getStatusCode());
    }

    public function test_a_foreign_stores_channels_never_appear(): void
    {
        // A channel really registered in store B, proven present through the raw table so its absence
        // for merchant A is the predicate and not an empty fixture.
        $foreign = $this->makeChannel($this->storeB, ['code' => 'ebay-b', 'name' => 'Store B eBay']);
        $this->assertTrue(
            DB::table('sales_channels')->where('id', $foreign)->where('store_id', $this->storeB)->exists(),
            'the foreign channel really exists in store B'
        );

        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_id', $this->storeA);
        $codes = array_column($response->json('data.channels'), 'code');
        $this->assertNotContains('ebay-b', $codes, 'store B\'s channel must never appear for merchant A');
    }

    // ---- the gate ------------------------------------------------------------------------------

    public function test_a_staff_member_with_manage_products_reads_the_channels(): void
    {
        $this->makeChannel($this->storeA, ['code' => 'etsy', 'name' => 'Etsy']);

        $response = $this->bearer($this->staffWithPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_id', $this->storeA);
        $this->assertSame(['etsy'], array_column($response->json('data.channels'), 'code'));
    }

    public function test_the_operator_naming_a_store_reads_its_channels(): void
    {
        $this->makeChannel($this->storeA, ['code' => 'op-chan', 'name' => 'Operator view']);

        // The operator's `current_store` points at store A (set in setUp), which is how
        // `MerchantChannelAccess` resolves an operator's store — the pointer, never a tenant guess.
        $response = $this->bearer($this->operator)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_id', $this->storeA);
        $this->assertSame(['op-chan'], array_column($response->json('data.channels'), 'code'));
    }

    public function test_the_operator_with_no_store_pointer_is_asked_to_choose_one(): void
    {
        $operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => null]);

        $response = $this->bearer($operator)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
    }

    public function test_the_envelope_names_the_whole_vocabulary(): void
    {
        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        $response->assertOk();
        $this->assertSame(ChannelDataOwnership::AUTHORITIES, $response->json('data.authorities'));
        $this->assertSame(ChannelCatalogue::PUBLICATION_STATES, $response->json('data.publication_states'));
        $this->assertSame(ChannelSyncReason::STATES, $response->json('data.sync_states'));
        $this->assertIsBool($response->json('data.available'));
        $this->assertIsBool($response->json('data.sync_available'));
    }

    // ---- the token traps -----------------------------------------------------------------------

    public function test_a_shopper_token_is_refused(): void
    {
        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per',
            'email' => $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret-secret'), 'store_id' => $this->storeA,
        ]);

        $response = $this->bearer($customer)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->getStatusCode());
    }

    public function test_a_driver_token_is_refused(): void
    {
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret-secret'), 'store_id' => $this->storeA,
            'created_by' => $this->merchantA->id,
        ]);

        $response = $this->bearer($driver)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->getStatusCode());
    }

    // ---- read-only + no-money ------------------------------------------------------------------

    public function test_no_money_travels_on_the_body(): void
    {
        $this->makeChannel($this->storeA, ['code' => 'nm', 'name' => 'No money']);

        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        // The admin API stamps a fixed `max_price => 0` on every envelope; pin it so a real figure
        // cannot appear unnoticed.
        $this->assertSame(0, $response->json('max_price'));

        $flat = str_replace('max_price', '', (string) json_encode($response->json()));
        foreach (['price', 'total', 'amount', 'currency', 'cost'] as $moneyWord) {
            $this->assertStringNotContainsStringIgnoringCase(
                $moneyWord, $flat, "no {$moneyWord} travels on the sales-channels door"
            );
        }
    }

    public function test_the_door_writes_no_channel(): void
    {
        $this->makeChannel($this->storeA, ['code' => 'ro', 'name' => 'Read only']);
        $before = DB::table('sales_channels')->where('store_id', $this->storeA)->count();

        $this->bearer($this->merchantA)->getJson(self::URI)->assertOk();

        $this->assertSame(
            $before,
            DB::table('sales_channels')->where('store_id', $this->storeA)->count(),
            'a read door registers no channel'
        );
    }

    // --------------------------------------------------------------------------------------------

    /** A type-admin merchant, their store, current_store set, granted Manage Products. */
    private function tenant(): array
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);
        $merchant->current_store = $store->id;
        $merchant->save();
        $this->grantPermission($merchant, MerchantChannelAccess::PERMISSION);

        return [User::find($merchant->id), $store];
    }

    private function catalogue(): ChannelCatalogue
    {
        return new ChannelCatalogue(DB::connection());
    }

    private function makeChannel(int $storeId, array $attributes): int
    {
        $id = $this->catalogue()->registerChannel($storeId, array_merge([
            'code' => 'chan-' . $this->uniqueFixtureRef(), 'name' => 'A channel',
        ], $attributes));

        $this->assertNotNull($id, 'the fixture channel was not registered');

        return (int) $id;
    }

    private function seedImport(int $storeId, string $code, string $channelStoreId, string $externalId): void
    {
        $result = (new ExternalOrderImport(DB::connection()))
            ->claim($code, $channelStoreId, $externalId, $storeId);

        $this->assertSame(ExternalOrderImport::CLAIMED, $result, 'the fixture import was not claimed');
    }

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }
}
