<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\Api\OrderStatusAnalyticsApiController;
use App\Http\Controllers\HomeController;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ANA-002` — WHO MAY READ THE ORDER-STATUS COUNT FROM THE PHONE, AND WHAT IT CARRIES.
 * =================================================================================================
 *
 * `GET api/admin/order-status-report` is the admin-API door onto
 * {@see \App\Support\Analytics\OrderStatusAnalytics}, the reader the web panel's order-status report
 * has rendered since `ANA-002`. The reader's aggregation is exercised by the web screen's own tests;
 * this file asks the questions only an HTTP test can — *who gets through `custom.auth`, which store a
 * principal resolves, that the period is opt-in, and that no money travels* — because a `Customer`'s
 * and a `DeliveryBoy`'s token both PASS that middleware while `auth('web')` stays null.
 *
 * THE CENSUS LEGS, named so `AdminApiCensusVerdictCoverageGateTest` can cite them:
 *   - {@see test_a_staff_member_without_the_permission_is_refused} — the permission verdict.
 *   - {@see test_the_owning_merchant_reads_status_counts} — the positive control, so "nobody got in"
 *     cannot pass for a working gate.
 *   - {@see test_a_foreign_merchant_sees_only_their_own_counts} — the tenancy control: the store is
 *     resolved from the PRINCIPAL, so a foreign merchant counts their own (empty) store, never this
 *     store's orders.
 *   - {@see test_an_operator_who_selected_no_store_is_refused_no_store} — the two refusals are
 *     different facts (`not_authorised` vs `no_store`).
 *
 * Every refusal is HTTP 200 + `status: 0`, keyed on `data.outcome`, and asserted to be anything but
 * 401 — the shipped admin app force-clears its session on a 401.
 */
class OrderStatusAnalyticsApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const STORE_B = 22;
    private const STORE_C = 33;

    private const MERCHANT_A = 7;
    private const MERCHANT_B = 8;
    private const STAFF_A = 10;
    private const OPERATOR = 9;
    /** A tenant OWNER (type `admin`) holding NO report role — the web admits them via the owner limb. */
    private const MERCHANT_C = 12;

    private const URI = '/api/admin/order-status-report';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
    }

    // ---- the census legs ------------------------------------------------------------------------

    public function test_the_owning_merchant_reads_status_counts(): void
    {
        $this->order(self::STORE_A, HomeController::ORDER_STATUS_PENDING);
        $this->order(self::STORE_A, HomeController::ORDER_STATUS_PENDING);
        $this->order(self::STORE_A, HomeController::ORDER_STATUS_DELIVERED);
        $this->order(self::STORE_A, HomeController::ORDER_STATUS_CANCEL);

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 4);
        $response->assertJsonPath('data.period.all_time', true);

        $this->assertSame(2, $this->countFor($response, HomeController::ORDER_STATUS_PENDING));
        $this->assertSame(1, $this->countFor($response, HomeController::ORDER_STATUS_DELIVERED));
        $this->assertSame(1, $this->countFor($response, HomeController::ORDER_STATUS_CANCEL));
        $this->assertSame(0, $this->countFor($response, HomeController::ORDER_STATUS_SHIPPED));

        /* All nine known statuses are always present, even at zero, so the client renders a stable
           row set rather than guessing which statuses exist. */
        $statuses = array_column($response->json('data.counts'), 'status');
        $this->assertCount(9, $statuses, 'the nine known statuses are always emitted');
    }

    public function test_a_tenant_owner_without_the_report_permission_still_reads(): void
    {
        /* PARITY WITH THE WEB TWIN. The door delegates to `ReportAccess::permits()`, whose middle
           limb admits a tenant OWNER (`creatorId() === id`) even when their seeded `admin` role
           predates the permission name — so a type-`admin` merchant who owns the store reads their
           own counts without holding `Manage Order Reports`, exactly as on the web report. A
           two-limb subset check would have refused them. */
        $this->order(self::STORE_C, HomeController::ORDER_STATUS_DELIVERED);

        $response = $this->bearer(User::find(self::MERCHANT_C))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 1);
        $this->assertSame(1, $this->countFor($response, HomeController::ORDER_STATUS_DELIVERED));
    }

    public function test_a_staff_member_without_the_permission_is_refused(): void
    {
        $this->order(self::STORE_A, HomeController::ORDER_STATUS_PENDING);

        $response = $this->bearer(User::find(self::STAFF_A))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_foreign_merchant_sees_only_their_own_counts(): void
    {
        $this->order(self::STORE_A, HomeController::ORDER_STATUS_PENDING);

        /* A valid token for a REAL merchant of another tenant. No `store_id` is read from the request;
           the store is resolved from the principal, so merchant B counts STORE_B's orders — none —
           and never STORE_A's. */
        $response = $this->bearer(User::find(self::MERCHANT_B))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 0);
    }

    public function test_an_operator_who_selected_no_store_is_refused_no_store(): void
    {
        $this->order(self::STORE_A, HomeController::ORDER_STATUS_PENDING);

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
        $this->order(self::STORE_A, HomeController::ORDER_STATUS_PENDING);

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
        $this->order(self::STORE_A, HomeController::ORDER_STATUS_PENDING);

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

    // ---- the count carries no money -------------------------------------------------------------

    public function test_the_count_carries_no_money_field(): void
    {
        $this->order(self::STORE_A, HomeController::ORDER_STATUS_DELIVERED);

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        /* A status is an operational fact, not a figure. A count row carries only the status value
           and how many — never a price, refund, revenue or entitlement. `RefundIntegrityService`
           owns money and a second answer is `ARCH-002`. */
        $money = ['price', 'final_price', 'refund', 'amount', 'credit', 'entitlement', 'revenue', 'total_price'];

        foreach ($response->json('data.counts') as $row) {
            foreach ($money as $forbidden) {
                $this->assertArrayNotHasKey($forbidden, $row, "a count row must carry no `$forbidden`");
            }
            $this->assertSame(['status', 'count'], array_keys($row), 'a count row is a status and a count, nothing else');
        }
    }

    // ---- the period is opt-in -------------------------------------------------------------------

    public function test_with_no_period_it_counts_all_time(): void
    {
        $this->order(self::STORE_A, HomeController::ORDER_STATUS_PENDING, now());
        $this->order(self::STORE_A, HomeController::ORDER_STATUS_PENDING, now()->subMonths(6));

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 2, 'with no period, both orders count');
        $response->assertJsonPath('data.period.all_time', true);
        $response->assertJsonPath('data.period.key', '');
    }

    public function test_an_opt_in_period_narrows_the_count(): void
    {
        $this->order(self::STORE_A, HomeController::ORDER_STATUS_PENDING, now());
        $this->order(self::STORE_A, HomeController::ORDER_STATUS_PENDING, now()->subMonths(6));

        $response = $this->bearer(User::find(self::MERCHANT_A))
            ->getJson(self::URI . '?' . \App\Support\Analytics\AnalyticsPeriod::KEY_PERIOD . '=last_30_days');

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.total', 1, 'only the recent order is inside the 30-day window');
        $response->assertJsonPath('data.period.all_time', false);
        $response->assertJsonPath('data.period.key', 'last_30_days');
        $this->assertNotSame('', $response->json('data.period.from'));
        $this->assertNotSame('', $response->json('data.period.to'));
    }

    // ---- the "other" bucket ---------------------------------------------------------------------

    public function test_an_out_of_range_status_lands_in_the_other_bucket(): void
    {
        $this->order(self::STORE_A, HomeController::ORDER_STATUS_PENDING);
        $this->order(self::STORE_A, 99); // a value outside the nine known statuses

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('data.total', 2);

        $this->assertSame(1, $this->countFor($response, OrderStatusAnalyticsApiController::STATUS_OTHER),
            'the out-of-range order is carried in the "other" bucket, never dropped');
        /* And a healthy store carries no empty "other" bucket. */
        $onlyKnown = collect($response->json('data.counts'))
            ->firstWhere('status', OrderStatusAnalyticsApiController::STATUS_OTHER);
        $this->assertNotNull($onlyKnown, 'the other bucket is present only because it is non-zero');
    }

    public function test_the_other_bucket_is_absent_for_a_healthy_store(): void
    {
        $this->order(self::STORE_A, HomeController::ORDER_STATUS_DELIVERED);

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);

        $response->assertOk();
        $statuses = array_column($response->json('data.counts'), 'status');
        $this->assertNotContains(OrderStatusAnalyticsApiController::STATUS_OTHER, $statuses,
            'no empty "other" bucket when every order is a known status');
    }

    // =============================================================================================

    private function countFor($response, int $status): int
    {
        $row = collect($response->json('data.counts'))->firstWhere('status', $status);

        return $row === null ? 0 : (int) $row['count'];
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
                /* Staff of store A, created_by the merchant, holding NO role — so the report
                   permission is a question that can be asked of them and the answer is no. */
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
            [
                /* A tenant OWNER: type `admin`, its own tenant root (`created_by` null), holding NO
                   report role — so `isAbleTo('Manage Order Reports')` is false but the owner limb of
                   `ReportAccess::permits()` admits them, matching the web report. */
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
        return OrderStatusAnalyticsApiController::PERMISSION;
    }

    /** An order in the given store at the given `delivered_status` and optional `order_date`. */
    private function order(int $storeId, int $deliveredStatus, $orderDate = null): Order
    {
        $order = new Order();
        $order->forceFill([
            'product_order_id' => 'ORD-' . uniqid('', false),
            'order_date' => $orderDate ?? now(),
            'customer_id' => 1,
            'product_json' => json_encode([['product_id' => 501, 'variant_id' => 0, 'qty' => 1, 'name' => 'Line']]),
            'product_id' => '501',
            'final_price' => 100, 'product_price' => 100, 'delivery_price' => 0,
            'tax_price' => 0, 'coupon_price' => 0, 'payment_type' => 'stripe',
            'payment_status' => 'Paid', 'delivered_status' => $deliveredStatus,
            'store_id' => $storeId,
        ]);
        $order->save();

        return $order;
    }
}
