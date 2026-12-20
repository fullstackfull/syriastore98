<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `RET-002` — WHO MAY READ THE RETURN-INSPECTION WORKLIST FROM THE PHONE, AND WHAT IT CARRIES.
 * =================================================================================================
 *
 * `GET api/admin/order-returns` is the admin-API door onto {@see \App\Support\Orders\ReturnInspectionQueue},
 * the builder the web panel's return queue has rendered since `RET-002`. The builder's own tenancy
 * and parsing are tested by its unit suite; this file asks the questions only an HTTP test can —
 * *who gets through `custom.auth`, which store a principal resolves, and that no money travels* —
 * because a `Customer`'s and a `DeliveryBoy`'s token both PASS that middleware while `auth('web')`
 * stays null.
 *
 * THE CENSUS LEGS, named so `AdminApiCensusVerdictCoverageGateTest` can cite them:
 *   - {@see test_a_staff_member_without_manage_order_is_refused} — the permission verdict.
 *   - {@see test_the_owning_merchant_reads_the_return_worklist} — the positive control, so "nobody
 *     got in" cannot pass for a working gate.
 *   - {@see test_another_stores_merchant_sees_only_their_own_worklist} — the tenancy control: the
 *     store is resolved from the PRINCIPAL, so a foreign merchant reads their own (empty) worklist,
 *     never this store's returns.
 *   - {@see test_an_operator_who_selected_no_store_is_refused_no_store} — the two refusals are
 *     different facts (`not_authorised` vs `no_store`).
 *
 * Every refusal is HTTP 200 + `status: 0`, keyed on `data.outcome`, and asserted to be anything but
 * 401 — the shipped admin app force-clears its session on a 401.
 */
class OrderReturnQueueApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const STORE_B = 22;

    private const MERCHANT_A = 7;
    private const MERCHANT_B = 8;
    private const STAFF_A = 10;
    private const OPERATOR = 9;

    private const URI = '/api/admin/order-returns';
    private const INSPECT_URI = '/api/admin/order-return-inspection';

    /** `Order::return_status` values the worklist shows: 1 = requested, 2 = approved. */
    private const RETURN_REQUESTED = 1;
    private const RETURN_APPROVED = 2;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
    }

    // ---- the census legs ------------------------------------------------------------------------

    public function test_the_owning_merchant_reads_the_return_worklist(): void
    {
        $order = $this->returnOrder(self::STORE_A, self::RETURN_REQUESTED);

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.available', true);
        $response->assertJsonPath('data.readable', true);
        $this->assertGreaterThanOrEqual(1, (int) $response->json('data.total_orders'));

        $ids = array_map(static fn ($o) => (int) $o['order_id'], $response->json('data.orders'));
        $this->assertContains((int) $order->id, $ids, 'the store’s own returned order is in the worklist');

        $row = collect($response->json('data.orders'))->firstWhere('order_id', (int) $order->id);
        $this->assertNotEmpty($row['lines'], 'the returned order shows its lines to inspect');
    }

    public function test_a_staff_member_without_manage_order_is_refused(): void
    {
        $this->returnOrder(self::STORE_A, self::RETURN_REQUESTED);

        $response = $this->bearer(User::find(self::STAFF_A))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_another_stores_merchant_sees_only_their_own_worklist(): void
    {
        $order = $this->returnOrder(self::STORE_A, self::RETURN_REQUESTED);

        /* A valid token for a REAL merchant of another tenant. No `store_id` is read from the
           request; the store is resolved from the principal, so merchant B reads STORE_B's worklist
           — which is empty — and never STORE_A's returned order. */
        $response = $this->bearer(User::find(self::MERCHANT_B))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total_orders', 0);

        $ids = array_map(static fn ($o) => (int) $o['order_id'], $response->json('data.orders'));
        $this->assertNotContains((int) $order->id, $ids, 'store A’s return must not leak to store B');
    }

    public function test_an_operator_who_selected_no_store_is_refused_no_store(): void
    {
        $this->returnOrder(self::STORE_A, self::RETURN_REQUESTED);

        /* The platform operator with no store selected resolves NO store — a different refusal from
           the permission one, and never store 1 by a hard-coded literal. */
        $response = $this->bearer(User::find(self::OPERATOR))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    // ---- the token-boundary trap: a merchant alone proves nothing -------------------------------

    public function test_a_shoppers_token_is_refused(): void
    {
        $this->returnOrder(self::STORE_A, self::RETURN_REQUESTED);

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
        $this->returnOrder(self::STORE_A, self::RETURN_REQUESTED);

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

    // ---- the worklist carries no money ----------------------------------------------------------

    public function test_the_worklist_carries_no_money_field(): void
    {
        $this->returnOrder(self::STORE_A, self::RETURN_REQUESTED);

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        /* Property (2) of the builder: no order-level figure is derived per row. A line carries only
           identifiers, a quantity, names and the verdict/condition — never a price, refund or
           entitlement. `RefundIntegrityService` owns money and a second answer is `ARCH-002`. */
        $money = ['price', 'final_price', 'refund', 'amount', 'credit', 'entitlement', 'total_price'];

        foreach ($response->json('data.orders') as $order) {
            foreach ($order['lines'] as $line) {
                foreach ($money as $forbidden) {
                    $this->assertArrayNotHasKey($forbidden, $line, "a return line must carry no `$forbidden`");
                }
            }
        }
    }

    // ---- the state filter and pagination --------------------------------------------------------

    public function test_the_state_filter_narrows_the_worklist(): void
    {
        $requested = $this->returnOrder(self::STORE_A, self::RETURN_REQUESTED);
        $approved = $this->returnOrder(self::STORE_A, self::RETURN_APPROVED);

        $response = $this->bearer(User::find(self::MERCHANT_A))
            ->getJson(self::URI . '?return_state=' . self::RETURN_REQUESTED);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.state', self::RETURN_REQUESTED);

        $ids = array_map(static fn ($o) => (int) $o['order_id'], $response->json('data.orders'));
        $this->assertContains((int) $requested->id, $ids);
        $this->assertNotContains((int) $approved->id, $ids, 'the approved return is filtered out');
    }

    public function test_pagination_bounds_the_page(): void
    {
        $this->returnOrder(self::STORE_A, self::RETURN_REQUESTED);
        $this->returnOrder(self::STORE_A, self::RETURN_REQUESTED);

        $response = $this->bearer(User::find(self::MERCHANT_A))
            ->getJson(self::URI . '?per_page=1&page=1');

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.per_page', 1);
        $response->assertJsonPath('data.total_orders', 2);
        $response->assertJsonPath('data.pages', 2);
        $this->assertCount(1, $response->json('data.orders'), 'one order to a page of one');
    }

    // ---- the write door: recording an inspection verdict ----------------------------------------

    public function test_the_owning_merchant_records_a_verdict(): void
    {
        $order = $this->returnOrder(self::STORE_A, self::RETURN_APPROVED);

        $response = $this->bearer(User::find(self::MERCHANT_A))->postJson(self::INSPECT_URI, [
            'order_id' => $order->id,
            'product_id' => 501,
            'verdict' => 'resellable',
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.verdict', 'resellable');
        $response->assertJsonPath('data.resellable', true);
        $response->assertJsonPath('data.condition', 'resellable');
        $this->assertSame(1, $this->inspectionRows($order));
    }

    public function test_a_staff_member_without_manage_order_cannot_record_a_verdict(): void
    {
        $order = $this->returnOrder(self::STORE_A, self::RETURN_APPROVED);

        $response = $this->bearer(User::find(self::STAFF_A))->postJson(self::INSPECT_URI, [
            'order_id' => $order->id, 'product_id' => 501, 'verdict' => 'resellable',
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertSame(0, $this->inspectionRows($order));
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_foreign_merchant_cannot_record_a_verdict(): void
    {
        $order = $this->returnOrder(self::STORE_A, self::RETURN_APPROVED);

        /* A real merchant of another tenant, holding `Manage Order`: refused by the OWNERSHIP limb
           of `updateStatus`, not the permission one, and nothing is written. */
        $response = $this->bearer(User::find(self::MERCHANT_B))->postJson(self::INSPECT_URI, [
            'order_id' => $order->id, 'product_id' => 501, 'verdict' => 'damaged',
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertSame(0, $this->inspectionRows($order));
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_shopper_and_a_driver_token_cannot_record_a_verdict(): void
    {
        $order = $this->returnOrder(self::STORE_A, self::RETURN_APPROVED);

        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper2@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A,
        ]);
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver2@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A, 'created_by' => self::MERCHANT_A,
        ]);

        foreach ([$customer, $driver] as $tokenHolder) {
            $response = $this->bearer($tokenHolder)->postJson(self::INSPECT_URI, [
                'order_id' => $order->id, 'product_id' => 501, 'verdict' => 'resellable',
            ]);
            $response->assertOk();
            $response->assertJsonPath('status', 0);
            $response->assertJsonPath('data.outcome', 'not_authorised');
            $this->assertNotSame(401, $response->status());
        }

        $this->assertSame(0, $this->inspectionRows($order));
    }

    public function test_an_invalid_verdict_is_refused_and_records_nothing(): void
    {
        $order = $this->returnOrder(self::STORE_A, self::RETURN_APPROVED);

        $response = $this->bearer(User::find(self::MERCHANT_A))->postJson(self::INSPECT_URI, [
            'order_id' => $order->id, 'product_id' => 501, 'verdict' => 'not_a_real_verdict',
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'invalid_verdict');
        $this->assertSame(0, $this->inspectionRows($order));
    }

    public function test_a_line_not_on_the_order_is_refused_by_its_own_reason(): void
    {
        $order = $this->returnOrder(self::STORE_A, self::RETURN_APPROVED);

        /* product 999 is not in this order's product_json: a different refusal from an invalid
           verdict, proving the door carries the state through rather than a generic error. */
        $response = $this->bearer(User::find(self::MERCHANT_A))->postJson(self::INSPECT_URI, [
            'order_id' => $order->id, 'product_id' => 999, 'verdict' => 'resellable',
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'line_not_on_order');
        $this->assertSame(0, $this->inspectionRows($order));
    }

    public function test_a_missing_order_is_order_not_found(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->postJson(self::INSPECT_URI, [
            'order_id' => 99999, 'product_id' => 501, 'verdict' => 'resellable',
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'order_not_found');
    }

    // =============================================================================================

    private function inspectionRows(Order $order): int
    {
        return (int) DB::table(\App\Services\ReturnInspection::TABLE)
            ->where('order_id', $order->id)->count();
    }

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
                /* Staff of store A, created_by the merchant, holding NO role — so `Manage Order` is a
                   question that can be asked of them and the answer is no. */
                'id' => self::STAFF_A, 'name' => 'Staff A', 'email' => 'staff@example.test',
                'type' => 'staff', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => self::MERCHANT_A, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                /* The platform operator. `isAbleTo()` alone refuses them, so the operator-first limb
                   lets them past the permission gate; the store gate then refuses because they have
                   selected none. */
                'id' => self::OPERATOR, 'name' => 'Operator', 'email' => 'op@example.test',
                'type' => 'super admin', 'password' => bcrypt('secret'), 'current_store' => null,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        DB::table('roles')->insert([
            'id' => 3, 'name' => 'admin', 'display_name' => 'admin', 'guard_name' => 'web',
            'store_id' => null, 'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permissions')->insert([
            'id' => 4, 'name' => self::manageOrder(), 'display_name' => self::manageOrder(),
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
        ]);

        (new User())->flushCache();
    }

    private static function manageOrder(): string
    {
        return \App\Http\Controllers\Api\OrderReturnQueueApiController::PERMISSION;
    }

    /**
     * An order in the given store with `return_status` set so the worklist shows it, carrying one
     * returned line. No GATE F ledger row is written: this door derives no figure, so none is read.
     */
    private function returnOrder(int $storeId, int $returnStatus): Order
    {
        $order = new Order();
        $order->forceFill([
            'product_order_id' => 'ORD-' . uniqid('', false), 'order_date' => now(),
            'customer_id' => 1,
            'product_json' => json_encode([
                [
                    'product_id' => 501, 'variant_id' => 0, 'qty' => 2,
                    'final_price' => 200, 'name' => 'Returned line', 'return' => 1,
                ],
            ]),
            'product_id' => '501',
            'final_price' => 200, 'product_price' => 180, 'delivery_price' => 20,
            'tax_price' => 0, 'coupon_price' => 0, 'payment_type' => 'stripe',
            'payment_status' => 'Paid', 'delivered_status' => 1,
            'return_status' => $returnStatus, 'store_id' => $storeId,
        ]);
        $order->save();

        return $order;
    }
}
