<?php

namespace Tests\Contract;

use App\Models\DeliveryBoy;
use App\Models\User;
use App\Support\Channels\ChannelCatalogue;
use App\Support\Channels\ChannelDataOwnership;
use App\Support\Channels\ChannelSyncReason;
use App\Support\Channels\ExternalOrderImport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `CHAN-001` — THE SHAPE REPO B WILL PARSE FOR THE SALES-CHANNEL LIST, FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/sales-channels` is new, so nothing parses it yet — which is when the contract is
 * worth pinning. The admin app reads keys through helpers that do not throw on a missing one, so a
 * server-side rename yields a NULL or an empty list rather than an error, and a merchant is shown a
 * blank or wrong channel list. This file holds the envelope so a rename reddens CI instead.
 *
 * WHAT IS PINNED:
 *   1. **THE TOP-LEVEL DATA** — `channels`, `imports`, `authorities`, `publication_states`,
 *      `sync_states`, `available`, `sync_available`, `store_id`, `locale`.
 *   2. **A CHANNEL ROW** — `id`, `code`, `name`, `is_enabled`, `is_ready`, `catalogue_authority`,
 *      `default_publication`, `rule_count`, `sync` (with every state key).
 *   3. **AN IMPORT ROW** — `channel_code`, `channel_store_id`, `external_order_id`, `first_seen_at`,
 *      `last_seen_at`.
 *   4. **A REFUSAL CARRIES `data.outcome` AND NEVER A 401.**
 *
 * READ ONLY, AND NO MONEY TRAVELS. The ONLY numeric on the raw envelope is `ApiResponser::success()`'s
 * own `max_price => 0`, pinned here as a constant so a real figure cannot slip in beside it unseen.
 */
class Chan001SalesChannelApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const MERCHANT_A = 7;

    private const URI = '/api/admin/sales-channels';

    private const DATA_KEYS = [
        'channels', 'imports', 'authorities', 'publication_states', 'sync_states',
        'available', 'sync_available', 'store_id', 'locale',
    ];

    private const CHANNEL_KEYS = [
        'id', 'code', 'name', 'is_enabled', 'is_ready',
        'catalogue_authority', 'default_publication', 'rule_count', 'sync',
    ];

    private const IMPORT_KEYS = [
        'channel_code', 'channel_store_id', 'external_order_id', 'first_seen_at', 'last_seen_at',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
        $this->seedChannelAndImport();
    }

    public function test_the_envelope_carries_every_key_the_app_reads(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $this->assertIsString($response->json('message'));

        foreach (self::DATA_KEYS as $key) {
            $this->assertTrue(array_key_exists($key, $response->json('data')),
                "the envelope is missing `$key`, which the app reads");
        }

        $this->assertIsArray($response->json('data.channels'));
        $this->assertIsArray($response->json('data.imports'));
        $this->assertSame(ChannelDataOwnership::AUTHORITIES, $response->json('data.authorities'));
        $this->assertSame(ChannelCatalogue::PUBLICATION_STATES, $response->json('data.publication_states'));
        $this->assertSame(ChannelSyncReason::STATES, $response->json('data.sync_states'));
        $this->assertIsBool($response->json('data.available'));
        $this->assertIsBool($response->json('data.sync_available'));
        $this->assertSame(self::STORE_A, (int) $response->json('data.store_id'));
        $this->assertIsString($response->json('data.locale'));
    }

    public function test_a_channel_row_and_an_import_row_carry_every_key(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        $channels = $response->json('data.channels');
        $this->assertNotEmpty($channels, 'the seeded channel must appear');

        foreach ($channels as $row) {
            foreach (self::CHANNEL_KEYS as $key) {
                $this->assertArrayHasKey($key, $row, "a channel row is missing `$key`");
            }
            $this->assertIsBool($row['is_enabled']);
            $this->assertIsBool($row['is_ready']);
            $this->assertIsInt($row['rule_count']);
            $this->assertIsArray($row['sync']);
            foreach (ChannelSyncReason::STATES as $state) {
                $this->assertArrayHasKey($state, $row['sync'], "sync is missing `$state`");
                $this->assertIsInt($row['sync'][$state]);
            }
        }

        $imports = $response->json('data.imports');
        $this->assertNotEmpty($imports, 'the seeded import must appear');
        foreach ($imports as $import) {
            foreach (self::IMPORT_KEYS as $key) {
                $this->assertArrayHasKey($key, $import, "an import row is missing `$key`");
            }
        }
    }

    public function test_the_raw_envelope_carries_no_money(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        $this->assertSame(0, $response->json('max_price'));

        foreach ($response->json('data.channels') as $row) {
            foreach (['price', 'cost', 'total', 'amount', 'currency', 'currency_code'] as $money) {
                $this->assertArrayNotHasKey($money, $row, "a channel row carried a money key `$money`");
            }
        }
    }

    public function test_a_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-chan001c@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A, 'created_by' => self::MERCHANT_A,
        ]);

        $response = $this->bearer($driver)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $this->assertSame('not_authorised', $response->json('data.outcome'));
        $this->assertIsString($response->json('message'));
        $this->assertNotSame(401, $response->status());
    }

    // =============================================================================================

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
            'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a-chan001c@example.test',
            'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
            'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('stores')->insert([
            'id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a-chan001c@example.test',
            'theme_id' => '1', 'slug' => 'store-a-chan001c', 'created_by' => self::MERCHANT_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new User())->flushCache();

        // The merchant must hold `Manage Products`, the channel screen's own permission.
        $merchant = User::find(self::MERCHANT_A);
        $this->grantPermission($merchant, \App\Support\Channels\MerchantChannelAccess::PERMISSION);
    }

    private function seedChannelAndImport(): void
    {
        $catalogue = new ChannelCatalogue(DB::connection());
        $catalogue->registerChannel(self::STORE_A, ['code' => 'amz', 'name' => 'Amazon']);

        (new ExternalOrderImport(DB::connection()))->claim('amz', 'shop-7', 'EXT-1', self::STORE_A);
    }
}
