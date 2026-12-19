<?php

namespace Tests\Contract;

use App\Models\DeliveryBoy;
use App\Models\Setting;
use App\Models\User;
use App\Services\ReturnWindowPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `RET-02` — THE SHAPE REPO B WILL PARSE FOR THE RETURN WINDOW, FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/return-policy` is new, so nothing parses it yet — which is when the contract is
 * worth pinning. The admin app reads keys through helpers that do not throw on a missing one, so a
 * server-side rename yields a NULL rather than an error, and a merchant is shown a blank window or
 * the wrong carve-out. This file holds the envelope so a rename reddens CI instead.
 *
 * WHAT IS PINNED:
 *   1. **THE TOP-LEVEL DATA** — `window_days`, `default_window_days`, `max_window_days`, `basis`,
 *      `terms_version`, `protected_reasons`, `store_id`, `locale`.
 *   2. **THE TYPES** — the three day-counts are integers, `protected_reasons` is a list of strings.
 *   3. **THE CARVE-OUT** travels as the service's exact stored strings, so the app shows the real
 *      reasons a window can never bound.
 *   4. **A REFUSAL CARRIES `data.outcome` AND NEVER A 401.**
 *
 * THE WRITE DOOR SHARES THE SHAPE. `POST api/admin/return-policy` answers the SAME `data` envelope the
 * GET door does, with `outcome: saved` and a `message` the app flashes, so the client adopts the
 * authoritative figure rather than echoing what it posted. A write refusal (`invalid_window`,
 * `not_authorised`, `no_store`) carries `data.outcome` and is never a 401 either. Both verbs are pinned
 * here so a server-side rename of the write envelope reddens CI exactly as the read one does.
 *
 * NO MONEY TRAVELS ON EITHER VERB. A return window is a number of days and a policy; the ONLY numeric
 * on the raw envelope is `ApiResponser::success()`'s own `max_price => 0`, pinned here as a constant
 * so a real figure cannot slip in beside it unseen — the same control the sibling doors keep.
 */
class Ret02ReturnPolicyApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const MERCHANT_A = 7;

    private const URI = '/api/admin/return-policy';

    /** The top-level keys under `data`. A rename of any one reddens this file. */
    private const DATA_KEYS = [
        'window_days', 'default_window_days', 'max_window_days', 'basis',
        'terms_version', 'protected_reasons', 'store_id', 'locale',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
    }

    public function test_the_envelope_carries_every_key_the_app_reads(): void
    {
        Setting::create([
            'name' => ReturnWindowPolicy::SETTING_NAME, 'store_id' => self::STORE_A,
            'value' => '30', 'created_by' => self::MERCHANT_A,
        ]);

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $this->assertIsString($response->json('message'));

        foreach (self::DATA_KEYS as $key) {
            $this->assertTrue(array_key_exists($key, $response->json('data')),
                "the envelope is missing `$key`, which the app reads");
        }

        $this->assertIsInt($response->json('data.window_days'));
        $this->assertIsInt($response->json('data.default_window_days'));
        $this->assertIsInt($response->json('data.max_window_days'));
        $this->assertIsString($response->json('data.basis'));
        $this->assertIsInt($response->json('data.terms_version'));
        $this->assertIsString($response->json('data.locale'));
        $this->assertSame(self::STORE_A, (int) $response->json('data.store_id'));
        $this->assertSame(30, $response->json('data.window_days'));
    }

    public function test_the_carve_out_travels_as_the_services_exact_strings(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        $protected = $response->json('data.protected_reasons');
        $this->assertIsArray($protected);
        $this->assertSame(ReturnWindowPolicy::PROTECTED_REASONS, $protected);
        foreach ($protected as $reason) {
            $this->assertIsString($reason);
        }
    }

    public function test_the_raw_envelope_carries_no_money(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        /* No money travels on this door. `ApiResponser::success()`'s own `max_price => 0` is the ONLY
           numeric on the raw envelope, pinned so a real figure cannot slip in unseen. */
        $this->assertSame(0, $response->json('max_price'));

        foreach (['price', 'total', 'amount', 'currency', 'currency_code', 'cost'] as $money) {
            $this->assertArrayNotHasKey($money, $response->json('data'),
                "the return-policy envelope carried a money key `$money`");
        }
    }

    public function test_a_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        /* A driver's token PASSES `custom.auth` but is not a `User`, so this is a refusal with an
           outcome and no 401 — the shipped app force-clears its session on a 401. */
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-ret02c@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A, 'created_by' => self::MERCHANT_A,
        ]);

        $response = $this->bearer($driver)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $this->assertSame('not_authorised', $response->json('data.outcome'));
        $this->assertIsString($response->json('message'));
        $this->assertNotSame(401, $response->status());
    }

    public function test_the_write_door_answers_the_same_envelope_with_a_saved_outcome(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))
            ->postJson(self::URI, ['return_window_days' => 21]);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.outcome', 'saved');
        $this->assertIsString($response->json('data.message'));
        $this->assertIsString($response->json('message'));

        foreach (self::DATA_KEYS as $key) {
            $this->assertTrue(array_key_exists($key, $response->json('data')),
                "the write envelope is missing `$key`, which the app reads");
        }

        $this->assertIsInt($response->json('data.window_days'));
        $this->assertSame(21, $response->json('data.window_days'));
        $this->assertSame(self::STORE_A, (int) $response->json('data.store_id'));
    }

    public function test_a_write_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        /* A driver's token PASSES `custom.auth` but is not a `User`, so the write is refused with an
           outcome and no 401 — the shipped app force-clears its session on a 401. */
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-ret02cw@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A, 'created_by' => self::MERCHANT_A,
        ]);

        $response = $this->bearer($driver)->postJson(self::URI, ['return_window_days' => 10]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $this->assertSame('not_authorised', $response->json('data.outcome'));
        $this->assertIsString($response->json('message'));
        $this->assertNotSame(401, $response->status());
    }

    public function test_no_money_travels_on_the_write_body_beyond_max_price(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))
            ->postJson(self::URI, ['return_window_days' => 14]);
        $response->assertOk();

        $this->assertSame(0, $response->json('max_price'));

        foreach (['price', 'total', 'amount', 'currency', 'currency_code', 'cost'] as $money) {
            $this->assertArrayNotHasKey($money, $response->json('data'),
                "the return-policy write envelope carried a money key `$money`");
        }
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
            'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a-ret02c@example.test',
            'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
            'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('stores')->insert([
            'id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a-ret02c@example.test',
            'theme_id' => '1', 'slug' => 'store-a-ret02c', 'created_by' => self::MERCHANT_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new User())->flushCache();
    }
}
