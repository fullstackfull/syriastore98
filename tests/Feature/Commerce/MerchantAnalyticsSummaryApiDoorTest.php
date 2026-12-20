<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\Api\MerchantAnalyticsSummaryApiController;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ANA-SUMMARY` — WHO MAY READ THE MERCHANT ANALYTICS HEADLINE FROM THE PHONE, AND WHAT IT CARRIES.
 * =================================================================================================
 *
 * `GET api/admin/merchant-analytics` is the admin-API door onto
 * {@see \App\Support\Metrics\MerchantAnalyticsFigures::forStore()}, the aggregator the web `/analytics`
 * screen has rendered since `ANA-002`. The reader's arithmetic is exercised by the web screen's own
 * tests; this file asks the questions only an HTTP test can — *who gets through `custom.auth`, which
 * store a principal resolves, that the period is opt-in, and that NO money travels* — because a
 * `Customer`'s and a `DeliveryBoy`'s token both PASS that middleware while `auth('web')` stays null.
 *
 * THE CENSUS LEGS, named so `AdminApiCensusVerdictCoverageGateTest` can cite them:
 *   - {@see test_a_staff_member_without_the_permission_is_refused} — the permission verdict.
 *   - {@see test_the_owning_merchant_reads_its_kpis} — the positive control, so "nobody got in" cannot
 *     pass for a working gate.
 *   - {@see test_a_foreign_merchant_resolves_only_their_own_store} — the tenancy control: the store is
 *     resolved from the PRINCIPAL, so a foreign merchant reads their own store, never this one.
 *   - {@see test_an_operator_who_selected_no_store_is_refused_no_store} — the two refusals are
 *     different facts (`not_authorised` vs `no_store`).
 *
 * Every refusal is HTTP 200 + `status: 0`, keyed on `data.outcome`, and asserted to be anything but
 * 401 — the shipped admin app force-clears its session on a 401.
 */
class MerchantAnalyticsSummaryApiDoorTest extends SecurityTestCase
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

    private const URI = '/api/admin/merchant-analytics';

    /** The five operational KPIs this door surfaces. Money tiles are deliberately absent. */
    private const KPIS = ['orders', 'visits', 'conversion', 'customers', 'retention'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
    }

    // ---- the census legs ------------------------------------------------------------------------

    public function test_the_owning_merchant_reads_its_kpis(): void
    {
        $this->order(self::STORE_A);
        $this->order(self::STORE_A);

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_id', self::STORE_A);

        /* Every operational KPI is present, each as a {value, caveats, authoritative} triple so the
           client renders a stable tile set rather than guessing which figures exist. */
        foreach (self::KPIS as $kpi) {
            $this->assertSame(
                ['value', 'caveats', 'authoritative'],
                array_keys($response->json("data.kpis.$kpi")),
                "the `$kpi` KPI is a value, its caveat keys and whether it stands, nothing else"
            );
            $this->assertIsArray($response->json("data.kpis.$kpi.caveats"), "`$kpi` caveats is a list");
            $this->assertIsBool($response->json("data.kpis.$kpi.authoritative"), "`$kpi` authoritative is a bool");
        }

        /* The orders count read two orders in this store — a value, not null. */
        $this->assertNotNull($response->json('data.kpis.orders.value'));
    }

    public function test_a_tenant_owner_without_the_report_permission_still_reads(): void
    {
        /* PARITY WITH THE WEB TWIN. The door delegates to `ReportAccess::permits()`, whose middle limb
           admits a tenant OWNER (`creatorId() === id`) even when their seeded `admin` role predates the
           permission name — so a type-`admin` merchant who owns the store reads their own KPIs without
           holding `Manage Reports`, exactly as on the web dashboard. */
        $response = $this->bearer(User::find(self::MERCHANT_C))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_id', self::STORE_C);
    }

    public function test_a_staff_member_without_the_permission_is_refused(): void
    {
        $response = $this->bearer(User::find(self::STAFF_A))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_foreign_merchant_resolves_only_their_own_store(): void
    {
        $this->order(self::STORE_A);

        /* A valid token for a REAL merchant of another tenant. No `store_id` is read from the request;
           the store is resolved from the principal, so merchant B reads STORE_B and never STORE_A. */
        $response = $this->bearer(User::find(self::MERCHANT_B))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_id', self::STORE_B);
        $this->assertNotSame(self::STORE_A, $response->json('data.store_id'));
    }

    public function test_an_operator_who_selected_no_store_is_refused_no_store(): void
    {
        /* The platform operator with no store selected resolves NO store — a different refusal from the
           permission one, and never store 1 by a hard-coded literal. */
        $response = $this->bearer(User::find(self::OPERATOR))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    // ---- the token-boundary trap: a merchant alone proves nothing -------------------------------

    public function test_a_shoppers_token_is_refused(): void
    {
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

    // ---- no money travels -----------------------------------------------------------------------

    public function test_the_envelope_carries_no_money(): void
    {
        $this->order(self::STORE_A);

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        /* The money tiles (`payments`, `profit`) and currency stay on the web dashboard pending the
           owner's deferred financial review. This door surfaces only operational counts and ratios, so
           no money key appears ANYWHERE in `data` — checked recursively, not just at the top. */
        $forbidden = [
            'payments', 'profit', 'revenue', 'currency', 'currency_code', 'price', 'final_price',
            'refund', 'amount', 'credit', 'entitlement', 'total_price', 'money',
        ];
        $this->assertNoKeys($response->json('data'), $forbidden);
    }

    // ---- the period is opt-in -------------------------------------------------------------------

    public function test_with_no_period_it_uses_the_default_window(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        /* No `ss_period` → the screen's default window, not "all time" and not empty. */
        $response->assertJsonPath('data.period.was_asked_for', false);
        $this->assertNotSame('', $response->json('data.period.from'));
        $this->assertNotSame('', $response->json('data.period.to'));
        $this->assertIsInt($response->json('data.period.days'));
    }

    public function test_an_opt_in_period_is_echoed(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))
            ->getJson(self::URI . '?' . \App\Support\Analytics\AnalyticsPeriod::KEY_PERIOD . '=last_30_days');

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.period.was_asked_for', true);
        $response->assertJsonPath('data.period.key', 'last_30_days');
        $this->assertIsBool($response->json('data.period.clamped'));
    }

    // ---- read only ------------------------------------------------------------------------------

    public function test_the_door_writes_nothing(): void
    {
        $before = [
            'orders' => DB::table('orders')->count(),
            'saved_views' => DB::table('saved_views')->count(),
            'schedules' => DB::table('analytics_report_schedules')->count(),
        ];

        $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI)->assertOk();

        $this->assertSame($before['orders'], DB::table('orders')->count(), 'the door wrote no order');
        $this->assertSame($before['saved_views'], DB::table('saved_views')->count(), 'the door wrote no saved view');
        $this->assertSame($before['schedules'], DB::table('analytics_report_schedules')->count(), 'the door wrote no schedule');
    }

    // =============================================================================================

    /** Recursively assert none of [$keys] appears as an array key anywhere in [$data]. */
    private function assertNoKeys($data, array $keys): void
    {
        if (! is_array($data)) {
            return;
        }

        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $this->assertNotContains($key, $keys, "the envelope must carry no `$key` key");
            }
            $this->assertNoKeys($value, $keys);
        }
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
                   report role — so `isAbleTo('Manage Reports')` is false but the owner limb of
                   `ReportAccess::permits()` admits them, matching the web dashboard. */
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
        return MerchantAnalyticsSummaryApiController::PERMISSION;
    }

    /** An order in the given store, dated now so it falls inside any recent window. */
    private function order(int $storeId): Order
    {
        $order = new Order();
        $order->forceFill([
            'product_order_id' => 'ORD-' . uniqid('', false),
            'order_date' => now(),
            'customer_id' => 1,
            'product_json' => json_encode([['product_id' => 501, 'variant_id' => 0, 'qty' => 1, 'name' => 'Line']]),
            'product_id' => '501',
            'final_price' => 100, 'product_price' => 100, 'delivery_price' => 0,
            'tax_price' => 0, 'coupon_price' => 0, 'payment_type' => 'stripe',
            'payment_status' => 'Paid', 'delivered_status' => 2,
            'store_id' => $storeId,
        ]);
        $order->save();

        return $order;
    }
}
