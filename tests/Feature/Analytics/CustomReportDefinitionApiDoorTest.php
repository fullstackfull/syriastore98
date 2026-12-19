<?php

namespace Tests\Feature\Analytics;

use App\Http\Controllers\Api\CustomReportDefinitionApiController;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use App\Services\Reports\CustomReportDefinitions;
use App\Support\Reports\CustomReportDefinition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ANA-003` — WHO MAY DEFINE A CUSTOM REPORT FROM THE PHONE, AND WHAT THE JOURNEY CARRIES.
 * =================================================================================================
 *
 * `api/admin/analytics-custom-reports` is the admin-API journey onto
 * {@see \App\Services\Reports\CustomReportDefinitions}, the per-store document the web
 * `analytics/reports` screen has read and written since `ANA-003`(b). The value object's parsing
 * and the service's storage are exercised by their own unit tests; this file asks the questions
 * only an HTTP test can — *who gets through `custom.auth`, which store a principal resolves, that
 * the vocabulary travels, that the three input refusals are named apart, that the cap holds, and
 * that NO money or PII travels* — because a `Customer`'s and a `DeliveryBoy`'s token both PASS that
 * middleware while `auth('web')` stays null.
 *
 * THE CENSUS LEGS, named so `AdminApiCensusVerdictCoverageGateTest` can cite them:
 *   - {@see test_a_staff_member_without_the_permission_is_refused} — the permission verdict.
 *   - {@see test_the_owning_merchant_lists_builds_and_deletes} — the positive control across all
 *     three doors, so "nobody got in" cannot pass for a working gate.
 *   - {@see test_a_foreign_merchant_cannot_delete_this_stores_report} — the tenancy control: the
 *     store is resolved from the PRINCIPAL, so a foreign merchant acts on their own store only.
 *   - {@see test_an_operator_who_selected_no_store_is_refused_no_store} — the two refusals are
 *     different facts (`not_authorised` vs `no_store`).
 *
 * Every refusal is HTTP 200 + `status: 0`, keyed on `data.outcome`, asserted anything but 401 — the
 * shipped admin app force-clears its session on a 401.
 */
class CustomReportDefinitionApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const STORE_B = 22;
    private const STORE_C = 33;

    private const MERCHANT_A = 7;
    private const MERCHANT_B = 8;
    private const STAFF_A = 10;
    private const OPERATOR = 9;
    /** A tenant OWNER (type `admin`) holding NO report role — admitted via the owner limb. */
    private const MERCHANT_C = 12;

    private const URI = '/api/admin/analytics-custom-reports';
    private const RUN_URI = '/api/admin/analytics-custom-report-run';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();
    }

    // ---- the census legs: the whole journey, by the owner -----------------------------------------

    public function test_the_owning_merchant_lists_builds_and_deletes(): void
    {
        /* Empty to begin with — an empty list, not a refusal, and the vocabulary is present so the
           client can render a builder before a single report exists. */
        $list = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $list->assertOk();
        $list->assertJsonPath('status', 1);
        $list->assertJsonPath('data.store_id', self::STORE_A);
        $this->assertSame([], $list->json('data.reports'));
        $this->assertNotEmpty($list->json('data.vocabulary.dimensions'));
        $this->assertNotEmpty($list->json('data.vocabulary.measures'));
        $this->assertNotEmpty($list->json('data.vocabulary.order_states'));
        $this->assertSame(CustomReportDefinitions::MAX_REPORTS, $list->json('data.limits.max_reports'));
        $this->assertSame(CustomReportDefinition::MAX_MEASURES, $list->json('data.limits.max_measures'));

        /* Build one. The envelope echoes the canonical definition — measures in the vocabulary's
           order, the order-state filter preserved. */
        $save = $this->bearer(User::find(self::MERCHANT_A))->postJson(self::URI, [
            'name' => 'Weekly sales',
            'dimension' => CustomReportDefinition::DIM_WEEK,
            'measures' => [CustomReportDefinition::MEASURE_ORDER_VALUE, CustomReportDefinition::MEASURE_ORDERS],
            'order_state' => \App\Http\Controllers\HomeController::ORDER_STATUS_DELIVERED,
        ]);
        $save->assertOk();
        $save->assertJsonPath('status', 1);
        $save->assertJsonPath('data.report.name', 'Weekly sales');
        $save->assertJsonPath('data.report.dimension', CustomReportDefinition::DIM_WEEK);
        /* Canonical order: `orders` precedes `order_value` in the vocabulary, so the stored list is
           re-ordered regardless of how it was posted. */
        $this->assertSame(
            [CustomReportDefinition::MEASURE_ORDERS, CustomReportDefinition::MEASURE_ORDER_VALUE],
            $save->json('data.report.measures')
        );
        $save->assertJsonPath('data.report.order_state', \App\Http\Controllers\HomeController::ORDER_STATUS_DELIVERED);

        /* It is now in the store's document. */
        $this->assertNotNull(app(CustomReportDefinitions::class)->find(self::STORE_A, 'Weekly sales'));

        /* And it lists back. */
        $list2 = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $list2->assertOk();
        $this->assertCount(1, $list2->json('data.reports'));
        $this->assertSame('Weekly sales', $list2->json('data.reports.0.name'));

        /* Delete it by name in the BODY. */
        $delete = $this->bearer(User::find(self::MERCHANT_A))->deleteJson(self::URI, ['name' => 'Weekly sales']);
        $delete->assertOk();
        $delete->assertJsonPath('status', 1);
        $delete->assertJsonPath('data.name', 'Weekly sales');
        $this->assertNull(app(CustomReportDefinitions::class)->find(self::STORE_A, 'Weekly sales'));
    }

    public function test_a_tenant_owner_without_the_report_permission_still_builds(): void
    {
        /* PARITY WITH THE WEB TWIN: the owner limb of `ReportAccess::permits()` admits a type-`admin`
           tenant root even without `Manage Reports`. */
        $save = $this->bearer(User::find(self::MERCHANT_C))->postJson(self::URI, [
            'name' => 'Owner report',
            'dimension' => CustomReportDefinition::DIM_DAY,
            'measures' => [CustomReportDefinition::MEASURE_ORDERS],
        ]);

        $save->assertOk();
        $save->assertJsonPath('status', 1);
        $save->assertJsonPath('data.store_id', self::STORE_C);
        $this->assertNotNull(app(CustomReportDefinitions::class)->find(self::STORE_C, 'Owner report'));
    }

    public function test_a_staff_member_without_the_permission_is_refused(): void
    {
        $response = $this->bearer(User::find(self::STAFF_A))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_foreign_merchant_cannot_delete_this_stores_report(): void
    {
        app(CustomReportDefinitions::class)->remember(
            self::STORE_A,
            CustomReportDefinition::fromArray([
                'name' => 'Private A',
                'dimension' => CustomReportDefinition::DIM_DAY,
                'measures' => [CustomReportDefinition::MEASURE_ORDERS],
            ]),
            self::MERCHANT_A
        );

        /* Merchant B drives DELETE with store A's report name. The store resolves from the PRINCIPAL,
           so this acts on store B, where no such report exists → not_found, and store A keeps it. */
        $response = $this->bearer(User::find(self::MERCHANT_B))->deleteJson(self::URI, ['name' => 'Private A']);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_found');
        $this->assertNotNull(app(CustomReportDefinitions::class)->find(self::STORE_A, 'Private A'), 'store A keeps its report');
    }

    public function test_a_foreign_merchant_lists_only_their_own_store(): void
    {
        app(CustomReportDefinitions::class)->remember(
            self::STORE_A,
            CustomReportDefinition::fromArray([
                'name' => 'Only A',
                'dimension' => CustomReportDefinition::DIM_DAY,
                'measures' => [CustomReportDefinition::MEASURE_ORDERS],
            ]),
            self::MERCHANT_A
        );

        $response = $this->bearer(User::find(self::MERCHANT_B))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_id', self::STORE_B);
        $this->assertSame([], $response->json('data.reports'), 'merchant B sees none of store A reports');
    }

    public function test_an_operator_who_selected_no_store_is_refused_no_store(): void
    {
        $response = $this->bearer(User::find(self::OPERATOR))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    // ---- the three input refusals, named apart ----------------------------------------------------

    public function test_a_save_with_no_name_is_refused_on_the_name_field(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->postJson(self::URI, [
            'name' => '   ',
            'dimension' => CustomReportDefinition::DIM_DAY,
            'measures' => [CustomReportDefinition::MEASURE_ORDERS],
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'invalid_definition');
        $response->assertJsonPath('data.field', 'name');
    }

    public function test_a_save_with_an_unknown_dimension_is_refused_on_the_dimension_field(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->postJson(self::URI, [
            'name' => 'Bad grouping',
            'dimension' => 'by_customer_email',
            'measures' => [CustomReportDefinition::MEASURE_ORDERS],
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'invalid_definition');
        $response->assertJsonPath('data.field', 'dimension');
    }

    public function test_a_save_with_no_measures_is_refused_on_the_measures_field(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->postJson(self::URI, [
            'name' => 'No columns',
            'dimension' => CustomReportDefinition::DIM_DAY,
            'measures' => [],
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'invalid_definition');
        $response->assertJsonPath('data.field', 'measures');
    }

    public function test_an_unknown_measure_is_dropped_not_accepted_as_text(): void
    {
        /* A measure outside the closed set never reaches a query — it is simply not stored. Posting
           one real and one fabricated measure stores the real one only. */
        $response = $this->bearer(User::find(self::MERCHANT_A))->postJson(self::URI, [
            'name' => 'Injection attempt',
            'dimension' => CustomReportDefinition::DIM_DAY,
            'measures' => [CustomReportDefinition::MEASURE_ORDERS, 'SUM(orders.final_price) AS x'],
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $this->assertSame([CustomReportDefinition::MEASURE_ORDERS], $response->json('data.report.measures'));
    }

    // ---- the cap ----------------------------------------------------------------------------------

    public function test_the_store_cannot_exceed_the_report_cap(): void
    {
        $service = app(CustomReportDefinitions::class);
        for ($i = 1; $i <= CustomReportDefinitions::MAX_REPORTS; $i++) {
            $service->remember(
                self::STORE_A,
                CustomReportDefinition::fromArray([
                    'name' => 'Report ' . $i,
                    'dimension' => CustomReportDefinition::DIM_DAY,
                    'measures' => [CustomReportDefinition::MEASURE_ORDERS],
                ]),
                self::MERCHANT_A
            );
        }

        /* A NEW name beyond the cap is refused, naming the cap as a fact the client can surface. */
        $response = $this->bearer(User::find(self::MERCHANT_A))->postJson(self::URI, [
            'name' => 'One too many',
            'dimension' => CustomReportDefinition::DIM_DAY,
            'measures' => [CustomReportDefinition::MEASURE_ORDERS],
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'too_many_reports');
        $response->assertJsonPath('data.max_reports', CustomReportDefinitions::MAX_REPORTS);

        /* But RE-SAVING an existing name at the cap updates rather than refusing. */
        $replace = $this->bearer(User::find(self::MERCHANT_A))->postJson(self::URI, [
            'name' => 'Report 1',
            'dimension' => CustomReportDefinition::DIM_MONTH,
            'measures' => [CustomReportDefinition::MEASURE_ITEMS],
        ]);
        $replace->assertOk();
        $replace->assertJsonPath('status', 1);
        $replace->assertJsonPath('data.report.dimension', CustomReportDefinition::DIM_MONTH);
    }

    // ---- the token-boundary trap: a merchant alone proves nothing ---------------------------------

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

    public function test_a_drivers_token_cannot_build_a_report(): void
    {
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver@example.test',
            'password' => bcrypt('secret'), 'store_id' => self::STORE_A,
            'created_by' => self::MERCHANT_A,
        ]);

        $response = $this->bearer($driver)->postJson(self::URI, [
            'name' => 'Driver report',
            'dimension' => CustomReportDefinition::DIM_DAY,
            'measures' => [CustomReportDefinition::MEASURE_ORDERS],
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
        $this->assertNull(app(CustomReportDefinitions::class)->find(self::STORE_A, 'Driver report'), 'the driver wrote nothing');
    }

    // ---- no money, no PII -------------------------------------------------------------------------

    public function test_the_envelope_carries_no_money_and_no_customer(): void
    {
        app(CustomReportDefinitions::class)->remember(
            self::STORE_A,
            CustomReportDefinition::fromArray([
                'name' => 'Any',
                'dimension' => CustomReportDefinition::DIM_DAY,
                'measures' => [CustomReportDefinition::MEASURE_ORDER_VALUE],
            ]),
            self::MERCHANT_A
        );

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        /* A definition is metadata: no figure is computed, so no money or customer key appears
           ANYWHERE in `data` — checked recursively, not just at the top. `order_value` is a measure
           KEY string, never a money VALUE, so the forbidden list is of keys. */
        $forbidden = [
            'payments', 'profit', 'revenue', 'currency', 'currency_code', 'price', 'final_price',
            'refund', 'amount', 'credit', 'total_price', 'money', 'customer', 'customer_id', 'email',
        ];
        $this->assertNoKeys($response->json('data'), $forbidden);
    }

    // ---- read door writes nothing -----------------------------------------------------------------

    public function test_the_read_door_writes_nothing(): void
    {
        $before = DB::table('settings')->count();

        $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI)->assertOk();

        $this->assertSame($before, DB::table('settings')->count(), 'listing wrote no setting row');
    }

    // ---- the run door: compute a saved report -----------------------------------------------------

    public function test_the_owner_runs_a_saved_report_and_money_travels_as_a_string(): void
    {
        app(CustomReportDefinitions::class)->remember(
            self::STORE_A,
            CustomReportDefinition::fromArray([
                'name' => 'Daily value',
                'dimension' => CustomReportDefinition::DIM_DAY,
                'measures' => [CustomReportDefinition::MEASURE_ORDERS, CustomReportDefinition::MEASURE_ORDER_VALUE],
            ]),
            self::MERCHANT_A
        );
        $this->order(self::STORE_A, 100);
        $this->order(self::STORE_A, 250);

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::RUN_URI . '?report=Daily+value');

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.report.name', 'Daily value');

        // Columns name which measure is money.
        $columns = collect($response->json('data.columns'))->keyBy('key');
        $this->assertTrue($columns[CustomReportDefinition::MEASURE_ORDER_VALUE]['is_money'], 'order_value is money');
        $this->assertFalse($columns[CustomReportDefinition::MEASURE_ORDERS]['is_money'], 'orders is a count');

        // The orders count is an INTEGER; the order value is a STRING (never a float on the wire).
        $totals = $response->json('data.totals');
        $this->assertIsInt($totals[CustomReportDefinition::MEASURE_ORDERS]);
        $this->assertSame(2, $totals[CustomReportDefinition::MEASURE_ORDERS]);
        $this->assertIsString($totals[CustomReportDefinition::MEASURE_ORDER_VALUE]);
        $this->assertStringContainsString('350', $totals[CustomReportDefinition::MEASURE_ORDER_VALUE]);

        $this->assertIsString($response->json('data.currency'));
        $this->assertIsArray($response->json('data.caveats'));
        $this->assertIsArray($response->json('data.rows'));
    }

    public function test_running_an_unknown_report_is_report_not_found(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::RUN_URI . '?report=Does+not+exist');

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'report_not_found');
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_foreign_merchant_cannot_run_this_stores_report(): void
    {
        app(CustomReportDefinitions::class)->remember(
            self::STORE_A,
            CustomReportDefinition::fromArray([
                'name' => 'A only',
                'dimension' => CustomReportDefinition::DIM_DAY,
                'measures' => [CustomReportDefinition::MEASURE_ORDERS],
            ]),
            self::MERCHANT_A
        );

        // Merchant B drives run with store A's report name; the store resolves to B, where it does
        // not exist → report_not_found. B never computes over A's orders.
        $response = $this->bearer(User::find(self::MERCHANT_B))->getJson(self::RUN_URI . '?report=A+only');

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'report_not_found');
    }

    public function test_a_staff_member_without_the_permission_cannot_run(): void
    {
        $response = $this->bearer(User::find(self::STAFF_A))->getJson(self::RUN_URI . '?report=anything');

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_the_run_door_writes_nothing(): void
    {
        app(CustomReportDefinitions::class)->remember(
            self::STORE_A,
            CustomReportDefinition::fromArray([
                'name' => 'Run me',
                'dimension' => CustomReportDefinition::DIM_DAY,
                'measures' => [CustomReportDefinition::MEASURE_ORDERS],
            ]),
            self::MERCHANT_A
        );
        $this->order(self::STORE_A, 100);

        $before = [
            'orders' => DB::table('orders')->count(),
            'settings' => DB::table('settings')->count(),
        ];

        $this->bearer(User::find(self::MERCHANT_A))->getJson(self::RUN_URI . '?report=Run+me')->assertOk();

        $this->assertSame($before['orders'], DB::table('orders')->count(), 'the run wrote no order');
        $this->assertSame($before['settings'], DB::table('settings')->count(), 'the run wrote no setting');
    }

    /** An order in the given store, dated now so it falls inside the default window. */
    private function order(int $storeId, float $finalPrice): void
    {
        $order = new \App\Models\Order();
        $order->forceFill([
            'product_order_id' => 'ORD-' . uniqid('', false),
            'order_date' => now(),
            'customer_id' => 1,
            'product_json' => json_encode([['product_id' => 501, 'variant_id' => 0, 'qty' => 1, 'name' => 'Line']]),
            'product_id' => '501',
            'final_price' => $finalPrice, 'product_price' => $finalPrice, 'delivery_price' => 0,
            'tax_price' => 0, 'coupon_price' => 0, 'payment_type' => 'stripe',
            'payment_status' => 'Paid', 'delivered_status' => 2,
            'store_id' => $storeId,
        ]);
        $order->save();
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
                'id' => self::STAFF_A, 'name' => 'Staff A', 'email' => 'staff@example.test',
                'type' => 'staff', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => self::MERCHANT_A, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
                'id' => self::OPERATOR, 'name' => 'Operator', 'email' => 'op@example.test',
                'type' => 'super admin', 'password' => bcrypt('secret'), 'current_store' => null,
                'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
            ],
            [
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
        return CustomReportDefinitionApiController::PERMISSION;
    }
}
