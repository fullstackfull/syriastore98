<?php

namespace Tests\Contract;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `TAX-RATES` — THE SHAPE REPO B WILL PARSE FOR THE TAX-RATES SCREEN, FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/tax-rates` is new, so nothing is installed against it yet — which is exactly when
 * the contract is worth pinning. The admin app reads keys through helpers that do not throw on a
 * missing one, so a server-side rename yields a NULL or an empty list rather than an error, and a
 * merchant is shown no tax rates when real ones are configured. This file holds the envelope so that
 * rename reddens CI instead.
 *
 * WHAT IS PINNED:
 *   1. **THE TOP-LEVEL DATA** — `tax_enabled`, `classes`, `page`, `per_page`, `total`, `last_page`,
 *      `store_id`, `locale`.
 *   2. **A TAX CLASS** — `id`, `name`, `method_count`, `methods`.
 *   3. **A TAX METHOD** — `id`, `name`, `tax_rate`, `priority`, `shipping_taxed`, `country`, `state`,
 *      `city`.
 *   4. **NO MONEY** — a tax rate is a percentage, not a currency amount; the ONLY numeric on the raw
 *      envelope is `ApiResponser::success()`'s own `max_price => 0`, pinned as a constant.
 *   5. **A REFUSAL CARRIES `data.outcome` AND NEVER A 401.**
 */
class TaxRateApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const MERCHANT_A = 7;
    private const TAX_A = 41;
    private const COUNTRY_A = 101;

    private const URI = '/api/admin/tax-rates';

    /** The top-level keys under `data`. A rename of any one reddens this file. */
    private const DATA_KEYS = ['tax_enabled', 'classes', 'page', 'per_page', 'total', 'last_page', 'store_id', 'locale'];

    /** The keys on one tax class. */
    private const CLASS_KEYS = ['id', 'name', 'method_count', 'methods'];

    /** The keys on one tax method (a rate). */
    private const METHOD_KEYS = ['id', 'name', 'tax_rate', 'priority', 'shipping_taxed', 'country', 'state', 'city', 'country_id', 'state_id', 'city_id'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
        $this->seedTaxes();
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

        $this->assertIsArray($response->json('data.classes'));
        $this->assertIsBool($response->json('data.tax_enabled'));
        $this->assertIsInt($response->json('data.total'));
        $this->assertIsInt($response->json('data.per_page'));
        $this->assertIsInt($response->json('data.last_page'));
        $this->assertSame(self::STORE_A, $response->json('data.store_id'));
    }

    public function test_a_class_and_its_method_carry_every_key(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        $classes = $response->json('data.classes');
        $this->assertNotEmpty($classes, 'a store with a configured tax class must list at least one');

        $class = $classes[0];
        foreach (self::CLASS_KEYS as $key) {
            $this->assertArrayHasKey($key, $class, "a tax class is missing `$key`");
        }
        $this->assertIsInt($class['id']);
        $this->assertIsString($class['name']);
        $this->assertIsInt($class['method_count']);
        $this->assertIsArray($class['methods']);

        $this->assertNotEmpty($class['methods'], 'the seeded class has a method');
        $method = $class['methods'][0];
        foreach (self::METHOD_KEYS as $key) {
            $this->assertArrayHasKey($key, $method, "a tax method is missing `$key`");
        }
        $this->assertIsInt($method['id']);
        $this->assertIsString($method['name']);
        $this->assertIsString($method['tax_rate'], 'the rate travels as a trimmed string');
        $this->assertIsInt($method['priority']);
        $this->assertIsBool($method['shipping_taxed']);

        /* 15.00 stored reads "15": a string, trailing zeros trimmed, a percentage not a currency. */
        $this->assertSame('15', $method['tax_rate']);
        /* The jurisdiction country this method names is resolved to a name; state/city are null. */
        $this->assertSame('Syria', $method['country']);
        $this->assertNull($method['state']);
        $this->assertNull($method['city']);

        /* AND THE RAW IDS beside the names, so the edit write door (TAX-RATES(b)) can round-trip the
           jurisdiction rather than resetting a regional rate to "everywhere". An id is an int or
           null, never a money figure. */
        $this->assertSame(self::COUNTRY_A, $method['country_id']);
        $this->assertNull($method['state_id']);
        $this->assertNull($method['city_id']);
    }

    public function test_the_raw_envelope_carries_no_money(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        /* A tax rate is a percentage, not a currency amount, so NO money travels on this door. The
           only numeric on the raw envelope is `ApiResponser::success()`'s own `max_price => 0`,
           pinned here as a constant so a real figure cannot slip in beside it unseen. */
        $this->assertSame(0, $response->json('max_price'));

        /* And nothing money-shaped rode into `data`: no price, total, amount, cost or currency key. */
        foreach (array_keys($response->json('data')) as $key) {
            $this->assertDoesNotMatchRegularExpression(
                '/(price|amount|total_tax|currency|cost|money)/i',
                (string) $key,
                "an unexpected money-shaped key `$key` appeared on the tax-rates envelope"
            );
        }
    }

    public function test_a_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        /* A driver's token PASSES `custom.auth` but is not a `User`, so this is a refusal with an
           outcome and no 401 — the shipped app force-clears its session on a 401. */
        $driver = \App\Models\DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-taxc@example.test',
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
            'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a-taxc@example.test',
            'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
            'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('stores')->insert([
            'id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a-taxc@example.test',
            'theme_id' => '1', 'slug' => 'store-a-taxc', 'created_by' => self::MERCHANT_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new User())->flushCache();
    }

    private function seedTaxes(): void
    {
        DB::table('countries')->insert([
            'id' => self::COUNTRY_A, 'name' => 'Syria', 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('taxes')->insert([
            'id' => self::TAX_A, 'name' => 'VAT', 'store_id' => self::STORE_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('tax_methods')->insert([
            'name' => 'Standard', 'tax_rate' => '15.00', 'tax_id' => self::TAX_A,
            'country_id' => self::COUNTRY_A, 'priority' => '1', 'enable_shipping' => '1',
            'store_id' => self::STORE_A, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
