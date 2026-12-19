<?php

namespace Tests\Feature\Marketing;

use App\Http\Controllers\Api\RecoveryQueueApiController;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use App\Support\Marketing\RecoveryCandidates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-007` — WHO MAY READ THE RECOVERY QUEUE FROM THE PHONE, AND WHAT IT CARRIES.
 * =================================================================================================
 *
 * `GET api/admin/recovery-queue` is the admin-API door onto {@see \App\Models\MarketingRecoveryCandidate},
 * the table the web panel's recovery queue has rendered since `MKT-007`. This file asks the questions
 * only an HTTP test can — *who gets through `custom.auth`, which store a principal resolves, that no
 * money travels, and that the door states it sends nothing* — because a `Customer`'s and a
 * `DeliveryBoy`'s token both PASS that middleware while `auth('web')` stays null.
 *
 * THE CENSUS LEGS, named so `AdminApiCensusVerdictCoverageGateTest` can cite them:
 *   - {@see test_a_staff_member_without_the_permission_is_refused} — the permission verdict.
 *   - {@see test_the_owning_merchant_reads_the_queue} — the positive control.
 *   - {@see test_a_foreign_merchant_sees_only_their_own_queue} — the tenancy control: the store is
 *     resolved from the PRINCIPAL, so a foreign merchant reads their own (empty) queue.
 *
 * Every refusal is HTTP 200 + `status: 0`, keyed on `data.outcome`, and asserted to be anything but
 * 401 — the shipped admin app force-clears its session on a 401.
 */
class RecoveryQueueApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const STORE_B = 22;
    private const STORE_C = 33;

    private const MERCHANT_A = 7;
    private const MERCHANT_B = 8;
    private const STAFF_A = 10;
    private const OPERATOR = 9;
    /** A tenant OWNER (type `admin`) holding NO recovery role — the web admits them via the owner limb. */
    private const MERCHANT_C = 12;

    private const URI = '/api/admin/recovery-queue';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
    }

    // ---- the census legs ------------------------------------------------------------------------

    public function test_the_owning_merchant_reads_the_queue(): void
    {
        $this->candidate(self::STORE_A, RecoveryCandidates::KIND_BASKET, 'cart', 501, 61);
        $this->candidate(self::STORE_A, RecoveryCandidates::KIND_PAYMENT, 'order', 777, 30);

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 2);
        $this->assertCount(2, $response->json('data.candidates'));

        /* Newest first: the payment candidate was detected 30 minutes ago, the basket 61. */
        $this->assertSame('incomplete_payment', $response->json('data.candidates.0.kind'));
        $this->assertSame('abandoned_basket', $response->json('data.candidates.1.kind'));
        $this->assertSame('held', $response->json('data.candidates.0.send_state'));
    }

    public function test_a_tenant_owner_without_the_recovery_permission_still_reads(): void
    {
        /* PARITY WITH THE WEB TWIN. The door's middle limb admits a tenant OWNER
           (`creatorId() === id`) even when their seeded `admin` role predates the permission name —
           so a type-`admin` merchant who owns the store reads their own queue without holding
           `Abandon Cart`, exactly as on the web screen. A two-limb subset check would refuse them. */
        $this->candidate(self::STORE_C, RecoveryCandidates::KIND_BASKET, 'cart', 900, 5);

        $response = $this->bearer(User::find(self::MERCHANT_C))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 1);
    }

    public function test_a_staff_member_without_the_permission_is_refused(): void
    {
        $this->candidate(self::STORE_A, RecoveryCandidates::KIND_BASKET, 'cart', 501, 61);

        $response = $this->bearer(User::find(self::STAFF_A))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_foreign_merchant_sees_only_their_own_queue(): void
    {
        $this->candidate(self::STORE_A, RecoveryCandidates::KIND_BASKET, 'cart', 501, 61);

        /* A valid token for a REAL merchant of another tenant. No `store_id` is read from the request;
           the store is resolved from the principal, so merchant B reads STORE_B's queue — empty —
           and never STORE_A's candidate. */
        $response = $this->bearer(User::find(self::MERCHANT_B))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 0);
        $this->assertCount(0, $response->json('data.candidates'));
    }

    public function test_a_caller_supplied_store_id_cannot_cross_tenants(): void
    {
        $this->candidate(self::STORE_A, RecoveryCandidates::KIND_BASKET, 'cart', 501, 61);

        /* Merchant B names STORE_A in the query. `AdminApiStore::forPrincipal` accepts an explicit
           store_id ONLY among the principal's OWN stores; STORE_A is not merchant B's, so it resolves
           NOTHING and the door refuses `no_store` fail-closed — it does not fall back to merchant B's
           own store, and STORE_A's candidate never appears in the body. */
        $response = $this->bearer(User::find(self::MERCHANT_B))->getJson(self::URI . '?store_id=' . self::STORE_A);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
        $this->assertNull($response->json('data.candidates'), 'a refusal carries no candidates');
    }

    public function test_an_operator_who_selected_no_store_is_refused_no_store(): void
    {
        $this->candidate(self::STORE_A, RecoveryCandidates::KIND_BASKET, 'cart', 501, 61);

        $response = $this->bearer(User::find(self::OPERATOR))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    // ---- the token-boundary trap: a merchant alone proves nothing -------------------------------

    public function test_a_shoppers_token_is_refused(): void
    {
        $this->candidate(self::STORE_A, RecoveryCandidates::KIND_BASKET, 'cart', 501, 61);

        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A,
        ]);

        $response = $this->bearer($customer)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_drivers_token_is_refused(): void
    {
        $this->candidate(self::STORE_A, RecoveryCandidates::KIND_BASKET, 'cart', 501, 61);

        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A,
            'created_by' => self::MERCHANT_A,
        ]);

        $response = $this->bearer($driver)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    // ---- the queue carries no money, and says it sends nothing ----------------------------------

    public function test_a_candidate_carries_no_money_field(): void
    {
        $this->candidate(self::STORE_A, RecoveryCandidates::KIND_BASKET, 'cart', 501, 61);

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        /* `marketing_recovery_candidates` has no amount column — a candidate is an operational fact,
           not a figure. A candidate row carries only its identity, who and when, state and reason. */
        $money = ['price', 'final_price', 'amount', 'value', 'basket_value', 'total', 'revenue', 'refund'];

        foreach ($response->json('data.candidates') as $row) {
            foreach ($money as $forbidden) {
                $this->assertArrayNotHasKey($forbidden, $row, "a candidate must carry no `$forbidden`");
            }
            $this->assertSame(
                ['id', 'kind', 'subject_type', 'subject_id', 'customer_id', 'detected_at', 'send_state', 'held_reason'],
                array_keys($row),
                'a candidate is its identity, subject, person, time, state and reason — nothing else'
            );
        }
    }

    public function test_the_door_states_that_nothing_is_sent(): void
    {
        $this->candidate(self::STORE_A, RecoveryCandidates::KIND_BASKET, 'cart', 501, 61);

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);

        $response->assertOk();
        /* Automatic sending is OFF by owner decision; there is no send control on this door. The app
           reads `enabled: false` and the two gate facts so it can say so in words. */
        $response->assertJsonPath('data.sending.enabled', false);
        $this->assertIsBool($response->json('data.sending.consent_enforced'));
        $this->assertIsBool($response->json('data.sending.cadence_configured'));
    }

    // ---- pagination bounds the page -------------------------------------------------------------

    public function test_the_limit_and_offset_bound_and_page_the_read(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->candidate(self::STORE_A, RecoveryCandidates::KIND_BASKET, 'cart', 600 + $i, 10 + $i);
        }

        $first = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI . '?limit=2&offset=0');
        $first->assertOk();
        $first->assertJsonPath('data.total', 5, 'total counts the whole queue, not the page');
        $first->assertJsonPath('data.limit', 2);
        $this->assertCount(2, $first->json('data.candidates'));

        $second = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI . '?limit=2&offset=2');
        $second->assertOk();
        $this->assertCount(2, $second->json('data.candidates'));

        /* The two pages do not overlap. */
        $firstIds = array_column($first->json('data.candidates'), 'id');
        $secondIds = array_column($second->json('data.candidates'), 'id');
        $this->assertSame([], array_intersect($firstIds, $secondIds), 'paged reads do not overlap');
    }

    public function test_an_out_of_range_limit_is_clamped_to_the_default(): void
    {
        $this->candidate(self::STORE_A, RecoveryCandidates::KIND_BASKET, 'cart', 501, 61);

        /* A limit above the ceiling falls back to the default rather than letting a caller ask for
           an unbounded page. */
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI . '?limit=99999');

        $response->assertOk();
        $response->assertJsonPath('data.limit', RecoveryQueueApiController::DEFAULT_LIMIT);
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
            [
                'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::MERCHANT_B, 'name' => 'Merchant B', 'email' => 'b@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_B,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                /* Staff of store A, created_by the merchant, holding NO role. */
                'id' => self::STAFF_A, 'name' => 'Staff A', 'email' => 'staff@example.test',
                'type' => 'staff', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => self::MERCHANT_A, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                /* The platform operator. The operator-first limb lets them past the permission gate;
                   the store gate then refuses because they have selected none. */
                'id' => self::OPERATOR, 'name' => 'Operator', 'email' => 'op@example.test',
                'type' => 'super admin', 'password' => bcrypt('secret'), 'current_store' => null,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                /* A tenant OWNER: type `admin`, its own tenant root, holding NO recovery role — so
                   `isAbleTo('Abandon Cart')` is false but the owner limb admits them. */
                'id' => self::MERCHANT_C, 'name' => 'Merchant C', 'email' => 'c@example.test',
                'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_C,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        DB::table('roles')->insert([
            'id' => 3, 'name' => 'admin', 'display_name' => 'admin', 'guard_name' => 'web',
            'store_id' => null, 'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permissions')->insert([
            'id' => 4, 'name' => self::permission(), 'display_name' => self::permission(),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permission_role')->insert(['permission_id' => 4, 'role_id' => 3]);
        DB::table('role_user')->insert([
            ['role_id' => 3, 'user_id' => self::MERCHANT_A, 'user_type' => User::class],
            ['role_id' => 3, 'user_id' => self::MERCHANT_B, 'user_type' => User::class],
        ]);

        DB::table('stores')->insert([
            [
                'id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a@example.test',
                'theme_id' => '1', 'slug' => 'store-a', 'created_by' => self::MERCHANT_A,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::STORE_B, 'name' => 'Store B', 'email' => 'store-b@example.test',
                'theme_id' => '1', 'slug' => 'store-b', 'created_by' => self::MERCHANT_B,
                'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::STORE_C, 'name' => 'Store C', 'email' => 'store-c@example.test',
                'theme_id' => '1', 'slug' => 'store-c', 'created_by' => self::MERCHANT_C,
                'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        (new User())->flushCache();
    }

    private static function permission(): string
    {
        return RecoveryQueueApiController::PERMISSION;
    }

    /**
     * A held recovery candidate in the given store. `detected_at` is set `$minutesAgo` minutes in the
     * past, so a larger `$minutesAgo` sorts OLDER (the door orders newest-detected first).
     */
    private function candidate(int $storeId, string $kind, string $subjectType, int $subjectId, int $minutesAgo): void
    {
        DB::table('marketing_recovery_candidates')->insert([
            'store_id' => $storeId,
            'kind' => $kind,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'customer_id' => 1,
            'detected_at' => now()->subMinutes($minutesAgo),
            'send_state' => 'held',
            'held_reason' => 'consent_enforcement_off',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
