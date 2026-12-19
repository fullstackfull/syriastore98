<?php

namespace Tests\Contract;

use App\Models\DeliveryBoy;
use App\Models\Order;
use App\Models\User;
use App\Support\Orders\FulfilmentStateMachine;
use App\Support\Orders\OrderFollowUp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ORD-009` — THE SHAPE REPO B WILL PARSE FOR THE FOLLOW-UP CENTRE, FIELD BY FIELD.
 * =================================================================================================
 *
 * `GET api/admin/order-follow-up` is new, so nothing parses it yet — which is when the contract is
 * worth pinning. The admin app reads keys through helpers that do not throw on a missing one, so a
 * server-side rename yields a NULL or an empty list rather than an error, and a merchant is shown an
 * empty or wrong follow-up centre while real orders wait. This file holds the envelope so a rename
 * reddens CI instead.
 *
 * WHAT IS PINNED:
 *   1. **THE TOP-LEVEL DATA** — `orders`, `counts`, `reasons`, `fulfilment_available`, `store_id`,
 *      `locale`, `page`, `per_page`, `total`, `last_page`.
 *   2. **AN ORDER ROW** — `id`, `reference`, `order_date`, `status`, `state`, `fulfilment_stage`,
 *      `reasons`.
 *   3. **A REASON** — `key`, `label`, `guidance` (the heading and next step composed server-side, so
 *      the app renders them without a second copy of the vocabulary).
 *   4. **`counts` and `reasons`** cover the whole {@see OrderFollowUp::REASONS} vocabulary, in order.
 *   5. **A REFUSAL CARRIES `data.outcome` AND NEVER A 401.**
 *
 * READ ONLY, AND NO MONEY TRAVELS. A reason is a fact about `delivered_status`/`return_status`; the
 * ONLY numeric on the raw envelope is `ApiResponser::success()`'s own `max_price => 0`, pinned here
 * as a constant so a real figure cannot slip in beside it unseen — the same control the sibling doors
 * keep.
 */
class Ord009FollowUpApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const MERCHANT_A = 7;

    private const URI = '/api/admin/order-follow-up';

    /** The top-level keys under `data`. A rename of any one reddens this file. */
    private const DATA_KEYS = [
        'orders', 'counts', 'reasons', 'fulfilment_available',
        'store_id', 'locale', 'page', 'per_page', 'total', 'last_page',
    ];

    /** Every key on one order row. */
    private const ROW_KEYS = ['id', 'reference', 'order_date', 'status', 'state', 'fulfilment_stage', 'reasons'];

    /** Every key on one reason. */
    private const REASON_KEYS = ['key', 'label', 'guidance'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
        $this->seedOrders();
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

        $this->assertIsArray($response->json('data.orders'));
        $this->assertIsArray($response->json('data.counts'));
        $this->assertIsArray($response->json('data.reasons'));
        $this->assertIsBool($response->json('data.fulfilment_available'));
        $this->assertSame(self::STORE_A, (int) $response->json('data.store_id'));
        $this->assertIsInt($response->json('data.page'));
        $this->assertIsInt($response->json('data.per_page'));
        $this->assertIsInt($response->json('data.total'));
        $this->assertIsInt($response->json('data.last_page'));

        // The whole reason vocabulary travels, in the engine's urgency order, so the app lays out its
        // groups without hard-coding the set.
        $this->assertSame(OrderFollowUp::REASONS, $response->json('data.reasons'));
        foreach (OrderFollowUp::REASONS as $reason) {
            $this->assertArrayHasKey($reason, $response->json('data.counts'), "counts is missing `$reason`");
        }
    }

    public function test_an_order_row_and_its_reasons_carry_every_key(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        $orders = $response->json('data.orders');
        $this->assertNotEmpty($orders, 'the seeded waiting orders must appear');

        foreach ($orders as $row) {
            foreach (self::ROW_KEYS as $key) {
                $this->assertArrayHasKey($key, $row, "an order row is missing `$key`");
            }
            $this->assertIsArray($row['reasons']);
            $this->assertNotEmpty($row['reasons'], 'a listed order carries at least one reason');

            foreach ($row['reasons'] as $reason) {
                foreach (self::REASON_KEYS as $key) {
                    $this->assertArrayHasKey($key, $reason, "a reason is missing `$key`");
                }
                $this->assertIsString($reason['key']);
                $this->assertIsString($reason['label']);
                $this->assertIsString($reason['guidance']);
            }
        }
    }

    public function test_the_raw_envelope_carries_no_money(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        /* No money travels on this door. `ApiResponser::success()`'s own `max_price => 0` is the ONLY
           numeric on the raw envelope, pinned so a real figure cannot slip in unseen. */
        $this->assertSame(0, $response->json('max_price'));

        foreach ($response->json('data.orders') as $row) {
            foreach (['price', 'final_price', 'total', 'amount', 'currency', 'currency_code', 'paid', 'value'] as $money) {
                $this->assertArrayNotHasKey($money, $row, "a follow-up row carried a money key `$money`");
            }
        }
    }

    public function test_a_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        /* A driver's token PASSES `custom.auth` but is not a `User`, so this is a refusal with an
           outcome and no 401 — the shipped app force-clears its session on a 401. */
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-ordfuc@example.test',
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
            'id' => self::MERCHANT_A, 'name' => 'Merchant A', 'email' => 'a-ordfuc@example.test',
            'type' => 'admin', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
            'created_by' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('stores')->insert([
            'id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a-ordfuc@example.test',
            'theme_id' => '1', 'slug' => 'store-a-ordfuc', 'created_by' => self::MERCHANT_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        (new User())->flushCache();
    }

    private function seedOrders(): void
    {
        // One pending order and one delivered order with a return request: two reasons across two rows.
        Order::create([
            'product_order_id' => 'ORDFUC-PENDING', 'order_date' => now(),
            'customer_id' => 0, 'is_guest' => 1, 'product_json' => '[]', 'final_price' => 100,
            'payment_type' => 'cod', 'payment_status' => 'Unpaid',
            'delivered_status' => FulfilmentStateMachine::PENDING, 'return_status' => 0,
            'store_id' => self::STORE_A,
        ]);
        Order::create([
            'product_order_id' => 'ORDFUC-RETURN', 'order_date' => now(),
            'customer_id' => 0, 'is_guest' => 1, 'product_json' => '[]', 'final_price' => 100,
            'payment_type' => 'cod', 'payment_status' => 'Paid',
            'delivered_status' => FulfilmentStateMachine::STATE_DELIVERED,
            'return_status' => OrderFollowUp::RETURN_REQUEST_PENDING,
            'store_id' => self::STORE_A,
        ]);
    }
}
