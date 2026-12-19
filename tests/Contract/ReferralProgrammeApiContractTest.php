<?php

namespace Tests\Contract;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-005(a)` — THE SHAPE REPO B WILL PARSE FOR THE REFERRAL SCREEN, FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/referral-programme` is new, so nothing parses it yet — which is when the contract is
 * worth pinning. The admin app reads keys through helpers that do not throw on a missing one, so a
 * server-side rename yields a NULL, a ZERO or a dropped section rather than an error, and a merchant
 * is shown a blank referral screen when a real rule is set. This file holds the envelope so that
 * rename reddens CI instead. It is the sibling of {@see LoyaltyProgrammeApiContractTest}.
 *
 * WHAT IS PINNED:
 *   1. **THE TOP-LEVEL DATA** — `programme`, `summary`, `substrate_available`, `availability`.
 *   2. **THE PROGRAMME BLOCK** — `configured_on`, `percentage`, `minimum_payout`.
 *   3. **THE SUMMARY BLOCK** — `referrers`, `referred`, `rewards`, `granted`, `granted_is_partial`,
 *      `reversals`.
 *   4. **THE TWO MONEY FIGURES ARE STRINGS TO THE MINOR UNIT** — `minimum_payout` and `granted` — so
 *      no float reaches the client; `percentage` is a number and the counts are integers.
 *   5. **`availability` IS ONE OF THE THREE WORDS THE APP BRANCHES ON.**
 *   6. **A REFUSAL CARRIES `data.outcome` AND NEVER A 401.**
 *   7. **SUMMARY ONLY** — no reward ledger row, so no `final_price`/`commission` field travels.
 *
 * READ ONLY. `ApiResponser::success()`'s own `max_price => 0` constant is pinned so a per-order
 * figure cannot slip in beside it unseen.
 */
class ReferralProgrammeApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const OPERATOR = 9;

    private const URI = '/api/admin/referral-programme';

    private const DATA_KEYS = ['programme', 'summary', 'substrate_available', 'availability'];
    private const PROGRAMME_KEYS = ['configured_on', 'percentage', 'minimum_payout'];
    private const SUMMARY_KEYS = ['referrers', 'referred', 'rewards', 'granted', 'granted_is_partial', 'reversals'];

    /** The three words {@see \App\Http\Controllers\Api\ReferralProgrammeApiController::availability()} emits. */
    private const AVAILABILITY_WORDS = ['active', 'unavailable', 'off'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->requireTable('affiliate_settings');
        $this->requireTable('affiliate_transactions');
        $this->seedOperatorAndStore();

        // A switched-on rule and two reward rows, so every field is exercised.
        DB::table('affiliate_settings')->insert([
            'percentage' => 10, 'minimum_threshold_amount' => 50, 'is_enable' => 1,
            'store_id' => self::STORE_A, 'created_by' => self::OPERATOR,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ([[200.0, 10], [120.0, 10]] as [$finalPrice, $commission]) {
            DB::table('affiliate_transactions')->insert([
                'company_id' => self::STORE_A, 'order_id' => 1, 'product_order_id' => 1,
                'final_price' => $finalPrice, 'commission' => $commission, 'affiliate_code' => 123456,
                'store_id' => self::STORE_A, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function test_the_envelope_carries_every_key_the_app_reads(): void
    {
        $response = $this->bearer(User::find(self::OPERATOR))->getJson(self::URI . '?store_id=' . self::STORE_A);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $this->assertIsString($response->json('message'));

        foreach (self::DATA_KEYS as $key) {
            $this->assertTrue(array_key_exists($key, $response->json('data')),
                "the envelope is missing `$key`, which the app reads");
        }
        foreach (self::PROGRAMME_KEYS as $key) {
            $this->assertTrue(array_key_exists($key, $response->json('data.programme')),
                "the programme block is missing `$key`");
        }
        foreach (self::SUMMARY_KEYS as $key) {
            $this->assertArrayHasKey($key, $response->json('data.summary'), "the summary block is missing `$key`");
        }

        $this->assertIsBool($response->json('data.programme.configured_on'));
        $this->assertIsBool($response->json('data.substrate_available'));
        $this->assertIsBool($response->json('data.summary.granted_is_partial'));
        $this->assertIsInt($response->json('data.summary.referrers'));
        $this->assertIsInt($response->json('data.summary.referred'));
        $this->assertIsInt($response->json('data.summary.rewards'));
        $this->assertIsInt($response->json('data.summary.reversals'));
    }

    public function test_the_two_money_figures_are_strings_and_percentage_is_a_number(): void
    {
        $response = $this->bearer(User::find(self::OPERATOR))->getJson(self::URI . '?store_id=' . self::STORE_A);
        $response->assertOk();

        // Money travels as a string to the minor unit — never a float.
        $this->assertIsString($response->json('data.programme.minimum_payout'));
        $this->assertIsString($response->json('data.summary.granted'));
        $this->assertSame('50.00', $response->json('data.programme.minimum_payout'));
        $this->assertMatchesRegularExpression('/^\d+\.\d{2}$/', (string) $response->json('data.summary.granted'));

        // The percentage is a number (10), not a money string.
        $this->assertSame(10.0, (float) $response->json('data.programme.percentage'));
        $this->assertSame(2, (int) $response->json('data.summary.rewards'));
    }

    public function test_availability_is_one_of_the_three_words(): void
    {
        $response = $this->bearer(User::find(self::OPERATOR))->getJson(self::URI . '?store_id=' . self::STORE_A);
        $response->assertOk();

        $this->assertContains($response->json('data.availability'), self::AVAILABILITY_WORDS);
        // This fixture has a rule and substrate, so it is specifically `active`.
        $this->assertSame('active', $response->json('data.availability'));
    }

    public function test_the_raw_envelope_carries_no_money_and_no_ledger_row(): void
    {
        $response = $this->bearer(User::find(self::OPERATOR))->getJson(self::URI . '?store_id=' . self::STORE_A);
        $response->assertOk();

        /* `ApiResponser::success()`'s own `max_price => 0` is pinned so a per-order figure cannot slip
           in beside it unseen, and no ledger field (`final_price`/`commission`) travels: summary only. */
        $this->assertSame(0, $response->json('max_price'));
        $body = json_encode($response->json());
        $this->assertStringNotContainsString('final_price', $body);
        $this->assertStringNotContainsString('"commission"', $body);
    }

    public function test_a_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        $driver = \App\Models\DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-ref-contract@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A, 'created_by' => self::OPERATOR,
        ]);

        $response = $this->bearer($driver)->getJson(self::URI . '?store_id=' . self::STORE_A);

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

    private function seedOperatorAndStore(): void
    {
        DB::table('users')->insert([
            'id' => self::OPERATOR, 'name' => 'Operator', 'email' => 'op-ref@example.test',
            'type' => 'super admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
            'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('stores')->insert([
            'id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a-ref@example.test',
            'theme_id' => '1', 'slug' => 'store-a-ref', 'created_by' => self::OPERATOR,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new User())->flushCache();
    }
}
