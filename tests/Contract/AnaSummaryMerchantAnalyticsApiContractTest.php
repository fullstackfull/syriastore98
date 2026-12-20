<?php

namespace Tests\Contract;

use App\Http\Controllers\Api\MerchantAnalyticsSummaryApiController;
use App\Models\DeliveryBoy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ANA-SUMMARY` — THE SHAPE REPO B WILL PARSE FOR THE MERCHANT ANALYTICS HEADLINE, FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/merchant-analytics` is new, so nothing parses it yet — which is when the contract is
 * worth pinning. The admin app reads keys through helpers that do not throw on a missing one, so a
 * server-side rename yields a NULL or an empty tile rather than an error, and a merchant is shown a
 * blank or wrong figure. This file holds the envelope so a rename reddens CI instead.
 *
 * WHAT IS PINNED:
 *   1. **THE TOP-LEVEL DATA** — `kpis`, `period`, `store_id`, `locale`.
 *   2. **EVERY KPI** — `orders`, `visits`, `conversion`, `customers`, `retention`, each a
 *      `value` / `caveats` / `authoritative` triple. The caveats travel as MACHINE KEYS (a list),
 *      never web-locale prose, because the admin API does not run `SetLocate`.
 *   3. **THE PERIOD** — `key`, `from`, `to`, `days`, `was_asked_for`, `clamped`.
 *   4. **A REFUSAL CARRIES `data.outcome` AND NEVER A 401.**
 *
 * READ ONLY, AND NO MONEY TRAVELS. The money tiles (`payments`, `profit`) and currency stay on the
 * web dashboard pending the owner's deferred financial review; the ONLY numeric on the raw envelope is
 * `ApiResponser::success()`'s own `max_price => 0`, pinned here as a constant so a real figure cannot
 * slip in beside it unseen.
 */
class AnaSummaryMerchantAnalyticsApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const MERCHANT_A = 7;

    private const URI = '/api/admin/merchant-analytics';

    private const DATA_KEYS = ['kpis', 'period', 'store_id', 'locale'];

    private const KPIS = ['orders', 'visits', 'conversion', 'customers', 'retention'];

    private const KPI_KEYS = ['value', 'caveats', 'authoritative'];

    private const PERIOD_KEYS = ['key', 'from', 'to', 'days', 'was_asked_for', 'clamped'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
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

        $this->assertIsArray($response->json('data.kpis'));
        $this->assertSame(self::STORE_A, (int) $response->json('data.store_id'));
        $this->assertIsString($response->json('data.locale'));

        foreach (self::PERIOD_KEYS as $key) {
            $this->assertArrayHasKey($key, $response->json('data.period'), "the period is missing `$key`");
        }
        $this->assertIsString($response->json('data.period.from'));
        $this->assertIsString($response->json('data.period.to'));
        $this->assertIsInt($response->json('data.period.days'));
        $this->assertIsBool($response->json('data.period.was_asked_for'));
        $this->assertIsBool($response->json('data.period.clamped'));
    }

    public function test_every_kpi_is_a_value_caveats_authoritative_triple(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        foreach (self::KPIS as $kpi) {
            $tile = $response->json("data.kpis.$kpi");
            $this->assertIsArray($tile, "the `$kpi` KPI must be present");
            $this->assertSame(self::KPI_KEYS, array_keys($tile),
                "the `$kpi` KPI is a value, caveat keys and whether it stands, nothing else");
            $this->assertIsArray($tile['caveats'], "`$kpi` caveats is a list of machine keys");
            foreach ($tile['caveats'] as $caveat) {
                $this->assertIsString($caveat, "`$kpi` caveats carries machine keys, not prose objects");
            }
            $this->assertIsBool($tile['authoritative'], "`$kpi` authoritative is a bool");
            // value is a string or null — never a nested figure object or a number the app must format.
            $this->assertTrue(
                $tile['value'] === null || is_string($tile['value']),
                "`$kpi` value is a string or null"
            );
        }
    }

    public function test_the_raw_envelope_carries_no_money(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        $this->assertSame(0, $response->json('max_price'));

        // No money tile reaches the app: not among the KPIs, not beside them.
        foreach (['payments', 'profit', 'revenue', 'currency', 'currency_code'] as $money) {
            $this->assertArrayNotHasKey($money, $response->json('data.kpis'),
                "a money tile `$money` must not appear among the KPIs");
            $this->assertArrayNotHasKey($money, $response->json('data'),
                "a money tile `$money` must not appear beside the KPIs");
        }
    }

    public function test_a_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-anasummary@example.test',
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
            'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a-anasummary@example.test',
            'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
            'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('stores')->insert([
            'id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a-anasummary@example.test',
            'theme_id' => '1', 'slug' => 'store-a-anasummary', 'created_by' => self::MERCHANT_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new User())->flushCache();

        // The merchant holds `Manage Reports`, the analytics screen's own permission, so the permission
        // limb is exercised rather than only the owner limb.
        $merchant = User::find(self::MERCHANT_A);
        $this->grantPermission($merchant, MerchantAnalyticsSummaryApiController::PERMISSION);
    }
}
