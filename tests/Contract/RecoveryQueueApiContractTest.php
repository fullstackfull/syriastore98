<?php

namespace Tests\Contract;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-007` — THE SHAPE REPO B PARSES FOR THE RECOVERY QUEUE, FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/recovery-queue` is new, so nothing is installed against it yet — which is exactly
 * when the contract is worth pinning. The admin app reads keys through helpers that do not throw on a
 * missing one, so a server-side rename yields a ZERO, an empty list or a NULL rather than an error. A
 * merchant would be shown an empty queue when baskets wait, or — worse here — a `sending.enabled`
 * that silently flipped true. This file holds the envelope so that a rename reddens CI instead.
 *
 * WHAT IS PINNED:
 *   1. **THE ENVELOPE** — `candidates`, `total`, `limit`, `offset`, `kinds`, `sending`.
 *   2. **A CANDIDATE ROW** — exactly its identity/subject/person/time/state/reason keys, AND NO
 *      MONEY KEY ANYWHERE in the body, so a future change that adds a figure must change this file.
 *   3. **THE SENDING BLOCK** — `enabled` is a boolean and is `false`: the door sends nothing.
 *   4. **A REFUSAL CARRIES `data.outcome` AND NEVER A 401.**
 */
class RecoveryQueueApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const MERCHANT_A = 7;

    private const URI = '/api/admin/recovery-queue';

    /** The envelope keys repo B reads. A rename of any one reddens this file. */
    private const ENVELOPE_KEYS = ['candidates', 'total', 'limit', 'offset', 'kinds', 'sending'];

    /** The keys on one candidate row — exactly these, nothing else. */
    private const CANDIDATE_KEYS = [
        'id', 'kind', 'subject_type', 'subject_id', 'customer_id', 'detected_at', 'send_state', 'held_reason',
    ];

    /** The keys on the sending block. */
    private const SENDING_KEYS = ['enabled', 'consent_enforced', 'cadence_configured'];

    /** No candidate row — and no part of the body — may carry any of these. */
    private const FORBIDDEN_MONEY_KEYS = [
        'price', 'final_price', 'amount', 'value', 'basket_value', 'total_price', 'revenue', 'refund',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
    }

    public function test_the_envelope_carries_every_key_the_app_reads(): void
    {
        $this->candidate('abandoned_basket', 'cart', 501);

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $this->assertIsString($response->json('message'));

        foreach (self::ENVELOPE_KEYS as $key) {
            $this->assertTrue(
                array_key_exists($key, $response->json('data')),
                "the envelope is missing `$key`, which the app reads"
            );
        }

        $this->assertIsArray($response->json('data.candidates'));
        $this->assertIsInt($response->json('data.total'));
        $this->assertIsInt($response->json('data.limit'));
        $this->assertIsInt($response->json('data.offset'));
        $this->assertIsArray($response->json('data.kinds'));
        $this->assertIsArray($response->json('data.sending'));
    }

    public function test_a_candidate_row_has_the_documented_keys_and_no_money(): void
    {
        $this->candidate('abandoned_basket', 'cart', 501);

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        $row = $response->json('data.candidates.0');
        $this->assertIsArray($row, 'the candidates list carries at least one row');

        $this->assertSame(self::CANDIDATE_KEYS, array_keys($row), 'a candidate row is exactly the documented keys');
        $this->assertIsInt($row['id']);
        $this->assertIsString($row['kind']);
        $this->assertIsString($row['send_state']);

        /* No money anywhere in the body — the raw encoded body, so a nested figure cannot hide from
           `array_keys()`. `ApiResponser::success()` stamps a constant `max_price => 0` on every
           envelope on this API, so the probe is scoped to `data`, where a real figure would land. */
        $encoded = json_encode($response->json('data'));
        foreach (self::FORBIDDEN_MONEY_KEYS as $forbidden) {
            $this->assertStringNotContainsString('"' . $forbidden . '"', $encoded, "the body must carry no `$forbidden`");
        }
    }

    public function test_the_sending_block_says_nothing_is_sent(): void
    {
        $this->candidate('abandoned_basket', 'cart', 501);

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        $sending = $response->json('data.sending');
        foreach (self::SENDING_KEYS as $key) {
            $this->assertArrayHasKey($key, $sending, "the sending block is missing `$key`");
        }

        $this->assertIsBool($sending['enabled']);
        $this->assertFalse($sending['enabled'], 'the door sends nothing: automatic sending is off by owner decision');
        $this->assertIsBool($sending['consent_enforced']);
        $this->assertIsBool($sending['cadence_configured']);
    }

    public function test_a_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        /* A driver's token PASSES `custom.auth` but is not a `User`, so this is a refusal with an
           outcome and no 401 — the shipped app force-clears its session on a 401. */
        $driver = \App\Models\DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver@example.test',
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
            'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a@example.test',
            'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('roles')->insert([
            'id' => 3, 'name' => 'admin', 'display_name' => 'admin', 'guard_name' => 'web',
            'store_id' => null, 'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permissions')->insert([
            'id' => 4, 'name' => \App\Http\Controllers\Api\RecoveryQueueApiController::PERMISSION,
            'display_name' => \App\Http\Controllers\Api\RecoveryQueueApiController::PERMISSION,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permission_role')->insert(['permission_id' => 4, 'role_id' => 3]);
        DB::table('role_user')->insert([
            'role_id' => 3, 'user_id' => self::MERCHANT_A, 'user_type' => User::class,
        ]);
        DB::table('stores')->insert([
            'id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a@example.test',
            'theme_id' => '1', 'slug' => 'store-a', 'created_by' => self::MERCHANT_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new User())->flushCache();
    }

    private function candidate(string $kind, string $subjectType, int $subjectId): void
    {
        DB::table('marketing_recovery_candidates')->insert([
            'store_id' => self::STORE_A,
            'kind' => $kind,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'customer_id' => 1,
            'detected_at' => now()->subMinutes(30),
            'send_state' => 'held',
            'held_reason' => 'consent_enforcement_off',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
