<?php

namespace Tests\Contract;

use App\Models\User;
use App\Support\Loyalty\LoyaltyLedger;
use App\Support\Loyalty\LoyaltyProgramme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-005(a)` — THE SHAPE REPO B WILL PARSE FOR THE LOYALTY SCREEN, FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/loyalty-programme` is new, so nothing parses it yet — which is when the contract is
 * worth pinning. The admin app reads keys through helpers that do not throw on a missing one, so a
 * server-side rename yields a NULL, a ZERO or a dropped section rather than an error, and a merchant
 * is shown a blank loyalty screen when real rules are set. This file holds the envelope so that
 * rename reddens CI instead.
 *
 * WHAT IS PINNED:
 *   1. **THE TOP-LEVEL DATA** — `programme`, `summary`, `substrate_available`, `vendored_installed`,
 *      `availability`.
 *   2. **THE PROGRAMME BLOCK** — `configured_on`, `rewards_anything`, `points_per_unit`,
 *      `point_value`, `min_redeem_points`, `max_order_share`, `coupon_days`.
 *   3. **THE SUMMARY BLOCK** — `members`, `earned`, `redeemed`, `reversed`, `outstanding`,
 *      `outstanding_value`, `redemptions`.
 *   4. **THE TWO MONEY FIGURES ARE STRINGS TO THE MINOR UNIT** — `point_value` and
 *      `outstanding_value` — so no float representation reaches the client; the point figures are
 *      numbers and the counts are integers.
 *   5. **`availability` IS ONE OF THE FOUR WORDS THE APP BRANCHES ON.**
 *   6. **A REFUSAL CARRIES `data.outcome` AND NEVER A 401.**
 *
 * READ ONLY. The only money is the merchant's own point value and the value of their own outstanding
 * balance, exactly as the web screen shows them; `ApiResponser::success()`'s own `max_price => 0`
 * constant is pinned so a per-order figure cannot slip in beside it unseen.
 */
class LoyaltyProgrammeApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const OPERATOR = 9;

    private const URI = '/api/admin/loyalty-programme';

    private const DATA_KEYS = ['programme', 'summary', 'substrate_available', 'vendored_installed', 'availability'];
    private const PROGRAMME_KEYS = ['configured_on', 'rewards_anything', 'points_per_unit', 'point_value', 'min_redeem_points', 'max_order_share', 'coupon_days'];
    private const SUMMARY_KEYS = ['members', 'earned', 'redeemed', 'reversed', 'outstanding', 'outstanding_value', 'redemptions'];

    /** The four words {@see \App\Http\Controllers\Api\LoyaltyProgrammeApiController::availability()} emits. */
    private const AVAILABILITY_WORDS = ['active', 'vendored_elsewhere', 'unavailable', 'off'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->requireTable('loyalty_point_transactions');
        $this->seedOperatorAndStore();

        // A switched-on programme with a non-trivial ledger, so every field is exercised.
        LoyaltyProgramme::saveFor(self::STORE_A, self::OPERATOR, true, 2.0, 0.05, 200, 25, 30);
        $this->ledgerRow(11, LoyaltyLedger::EARN, 120.0);
        $this->ledgerRow(11, LoyaltyLedger::REDEEM, -100.0);
        $this->ledgerRow(22, LoyaltyLedger::EARN, 80.0);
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
            $this->assertArrayHasKey($key, $response->json('data.programme'), "the programme block is missing `$key`");
        }
        foreach (self::SUMMARY_KEYS as $key) {
            $this->assertArrayHasKey($key, $response->json('data.summary'), "the summary block is missing `$key`");
        }

        $this->assertIsBool($response->json('data.programme.configured_on'));
        $this->assertIsBool($response->json('data.programme.rewards_anything'));
        $this->assertIsBool($response->json('data.substrate_available'));
        $this->assertIsBool($response->json('data.vendored_installed'));
        $this->assertIsInt($response->json('data.programme.min_redeem_points'));
        $this->assertIsInt($response->json('data.programme.max_order_share'));
        $this->assertIsInt($response->json('data.programme.coupon_days'));
        $this->assertIsInt($response->json('data.summary.members'));
        $this->assertIsInt($response->json('data.summary.redemptions'));
    }

    public function test_the_two_money_figures_are_strings_and_the_rest_are_numbers(): void
    {
        $response = $this->bearer(User::find(self::OPERATOR))->getJson(self::URI . '?store_id=' . self::STORE_A);
        $response->assertOk();

        // Money travels as a string to the minor unit — never a float.
        $this->assertIsString($response->json('data.programme.point_value'));
        $this->assertIsString($response->json('data.summary.outstanding_value'));
        $this->assertSame('0.05', $response->json('data.programme.point_value'));
        // outstanding (120 + 80 − 100 = 100 pts) × 0.05 = 5.00.
        $this->assertSame('5.00', $response->json('data.summary.outstanding_value'));

        // The point figures are numbers, and the summed values are the ledger's.
        $this->assertSame(200.0, (float) $response->json('data.summary.earned'));
        $this->assertSame(100.0, (float) $response->json('data.summary.redeemed'));
        $this->assertSame(100.0, (float) $response->json('data.summary.outstanding'));
        $this->assertSame(2, (int) $response->json('data.summary.members'));
    }

    public function test_availability_is_one_of_the_four_words(): void
    {
        $response = $this->bearer(User::find(self::OPERATOR))->getJson(self::URI . '?store_id=' . self::STORE_A);
        $response->assertOk();

        $this->assertContains($response->json('data.availability'), self::AVAILABILITY_WORDS);
        // This fixture is switched on with substrate present, so it is specifically `active`.
        $this->assertSame('active', $response->json('data.availability'));
    }

    public function test_the_raw_envelope_carries_no_per_order_money(): void
    {
        $response = $this->bearer(User::find(self::OPERATOR))->getJson(self::URI . '?store_id=' . self::STORE_A);
        $response->assertOk();

        /* `ApiResponser::success()`'s own `max_price => 0` is the only numeric on the raw envelope
           outside `data`; pinned so a real per-order figure cannot slip in beside it unseen. */
        $this->assertSame(0, $response->json('max_price'));
    }

    public function test_a_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        /* A driver's token PASSES `custom.auth` but is not a `User`, so this is a refusal with an
           outcome and no 401 — the shipped app force-clears its session on a 401. */
        $driver = \App\Models\DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-loy-contract@example.test',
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
            'id' => self::OPERATOR, 'name' => 'Operator', 'email' => 'op-loy@example.test',
            'type' => 'super admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
            'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('stores')->insert([
            'id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a-loy@example.test',
            'theme_id' => '1', 'slug' => 'store-a-loy', 'created_by' => self::OPERATOR,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new User())->flushCache();
    }

    private function ledgerRow(int $customerId, string $kind, float $delta): void
    {
        DB::table('loyalty_point_transactions')->insert([
            'store_id' => self::STORE_A,
            'customer_id' => $customerId,
            'kind' => $kind,
            'points_delta' => $delta,
            'source' => LoyaltyProgramme::SOURCE,
            'created_at' => now(),
        ]);
    }
}
