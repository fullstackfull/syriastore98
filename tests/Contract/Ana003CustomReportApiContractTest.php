<?php

namespace Tests\Contract;

use App\Http\Controllers\Api\CustomReportDefinitionApiController;
use App\Models\User;
use App\Services\Reports\CustomReportDefinitions;
use App\Support\Reports\CustomReportDefinition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `ANA-003` — THE SHAPE REPO B WILL PARSE FOR CUSTOM REPORT DEFINITIONS, FIELD BY FIELD.
 * =================================================================================================
 *
 * `api/admin/analytics-custom-reports` is new, so nothing parses it yet — which is when the contract
 * is worth pinning. The admin app reads keys through helpers that do not throw on a missing one, so a
 * server-side rename yields an empty list or a missing vocabulary rather than an error, and a merchant
 * is shown a builder that cannot build. This file holds the envelope so a rename reddens CI instead.
 *
 * WHAT IS PINNED:
 *   1. **THE TOP-LEVEL DATA** — `reports`, `vocabulary`, `limits`, `store_id`, `locale`.
 *   2. **THE VOCABULARY** — `dimensions`, `measures` (each a `{key,label,definition}` entry),
 *      `order_states` (each a `{key,label}`), and `population_note`.
 *   3. **EACH SAVED REPORT** — `name`, `dimension`, `measures` (a list), `order_state` (int or null).
 *   4. **THE LIMITS** — `max_reports`, `max_measures`, `max_name`.
 *   5. **A BAD SAVE carries `data.outcome` AND `data.field`; a refusal NEVER a 401.**
 *
 * NO MONEY AND NO PII TRAVEL. A definition is metadata — no figure is computed — so the ONLY numeric
 * on the raw envelope is `ApiResponser::success()`'s own `max_price => 0`, pinned here as a constant
 * so a real figure cannot slip in beside it unseen.
 */
class Ana003CustomReportApiContractTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const STORE_A = 11;
    private const MERCHANT_A = 7;
    private const STAFF_A = 10;

    private const URI = '/api/admin/analytics-custom-reports';
    private const RUN_URI = '/api/admin/analytics-custom-report-run';

    private const DATA_KEYS = ['reports', 'vocabulary', 'limits', 'store_id', 'locale'];
    private const VOCAB_KEYS = ['dimensions', 'measures', 'order_states', 'population_note'];
    private const ENTRY_KEYS = ['key', 'label', 'definition'];
    private const REPORT_KEYS = ['name', 'dimension', 'measures', 'order_state'];
    private const LIMIT_KEYS = ['max_reports', 'max_measures', 'max_name'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->seedPrincipals();

        app(CustomReportDefinitions::class)->remember(
            self::STORE_A,
            CustomReportDefinition::fromArray([
                'name' => 'Weekly sales',
                'dimension' => CustomReportDefinition::DIM_WEEK,
                'measures' => [CustomReportDefinition::MEASURE_ORDERS, CustomReportDefinition::MEASURE_ORDER_VALUE],
                'order_state' => \App\Http\Controllers\HomeController::ORDER_STATUS_DELIVERED,
            ]),
            self::MERCHANT_A
        );
    }

    public function test_the_envelope_carries_every_key_the_app_reads(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);

        foreach (self::DATA_KEYS as $key) {
            $this->assertArrayHasKey($key, $response->json('data'), "data.$key is part of the contract");
        }
        foreach (self::VOCAB_KEYS as $key) {
            $this->assertArrayHasKey($key, $response->json('data.vocabulary'), "vocabulary.$key is part of the contract");
        }
        foreach (self::LIMIT_KEYS as $key) {
            $this->assertArrayHasKey($key, $response->json('data.limits'), "limits.$key is part of the contract");
        }

        // Each dimension and measure entry is a {key,label,definition}; order states are {key,label}.
        $this->assertSame(self::ENTRY_KEYS, array_keys($response->json('data.vocabulary.dimensions.0')));
        $this->assertSame(self::ENTRY_KEYS, array_keys($response->json('data.vocabulary.measures.0')));
        $this->assertSame(['key', 'label'], array_keys($response->json('data.vocabulary.order_states.0')));

        // The seeded report round-trips with every key the app reads, measures as a list.
        $this->assertSame(self::REPORT_KEYS, array_keys($response->json('data.reports.0')));
        $this->assertSame('Weekly sales', $response->json('data.reports.0.name'));
        $this->assertIsArray($response->json('data.reports.0.measures'));
        $this->assertSame(
            \App\Http\Controllers\HomeController::ORDER_STATUS_DELIVERED,
            $response->json('data.reports.0.order_state')
        );
    }

    public function test_the_raw_body_carries_no_money_but_the_constant_max_price(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::URI);
        $response->assertOk();

        $body = $response->json();

        // The ONLY numeric money-shaped key on this API's envelope is the constant `max_price => 0`
        // that `ApiResponser::success()` adds to every response. Pin it, so a real figure beside it
        // would move the value and fail here.
        $this->assertSame(0, $body['max_price'] ?? null, 'max_price is the success envelope constant, not a figure');

        // No other money or PII key appears anywhere in the body — a definition is metadata.
        $forbidden = [
            'payments', 'profit', 'revenue', 'currency', 'currency_code', 'price', 'final_price',
            'refund', 'amount', 'credit', 'total_price', 'money', 'customer', 'customer_id', 'email',
        ];
        $this->assertNoKeys($body, $forbidden);
    }

    public function test_a_bad_save_carries_the_outcome_and_field_and_is_never_a_401(): void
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
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_permission_refusal_carries_the_outcome_and_is_never_a_401(): void
    {
        $response = $this->bearer(User::find(self::STAFF_A))->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_the_run_envelope_carries_money_as_a_string_and_counts_as_ints(): void
    {
        // Two orders today so the default window has rows and the summed value is known.
        $this->order(self::STORE_A, 100);
        $this->order(self::STORE_A, 250);

        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::RUN_URI . '?report=Weekly+sales');

        $response->assertOk();
        $response->assertJsonPath('status', 1);

        // The columns name which measure is money so the app can format correctly.
        $columns = collect($response->json('data.columns'))->keyBy('key');
        $this->assertTrue($columns[CustomReportDefinition::MEASURE_ORDER_VALUE]['is_money']);
        $this->assertFalse($columns[CustomReportDefinition::MEASURE_ORDERS]['is_money']);

        // THE CONTRACT: a money measure travels as a STRING (never a float the app would re-round);
        // a count as an int. The totals carry both.
        $totals = $response->json('data.totals');
        $this->assertIsString($totals[CustomReportDefinition::MEASURE_ORDER_VALUE]);
        $this->assertStringContainsString('350', $totals[CustomReportDefinition::MEASURE_ORDER_VALUE]);
        $this->assertIsInt($totals[CustomReportDefinition::MEASURE_ORDERS]);
        $this->assertSame(2, $totals[CustomReportDefinition::MEASURE_ORDERS]);

        // Every run row carries key/label/partial/values, and currency/caveats/notes/period ride too.
        $this->assertSame(['key', 'label', 'partial', 'values'], array_keys($response->json('data.rows.0')));
        foreach (['report', 'columns', 'rows', 'totals', 'currency', 'caveats', 'notes', 'period', 'store_id', 'locale'] as $key) {
            $this->assertArrayHasKey($key, $response->json('data'), "run data.$key is part of the contract");
        }
    }

    public function test_running_an_unknown_report_is_report_not_found_never_a_401(): void
    {
        $response = $this->bearer(User::find(self::MERCHANT_A))->getJson(self::RUN_URI . '?report=Nope');

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'report_not_found');
        $this->assertNotSame(401, $response->status());
    }

    // =============================================================================================

    /** An order in store A dated now so it falls inside the default window. */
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
            // The seeded `Weekly sales` report filters to DELIVERED, so the orders must be in that
            // state to land in the result (ORDER_STATUS_DELIVERED is 1, not 2).
            'payment_status' => 'Paid', 'delivered_status' => \App\Http\Controllers\HomeController::ORDER_STATUS_DELIVERED,
            'store_id' => $storeId,
        ]);
        $order->save();
    }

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
                'id' => self::STAFF_A, 'name' => 'Staff A', 'email' => 'staff@example.test',
                'type' => 'staff', 'password' => bcrypt('secret'), 'current_store' => self::STORE_A,
                'created_by' => self::MERCHANT_A, 'created_at' => now(), 'updated_at' => now(),
            ],
        ]);

        DB::table('roles')->insert([
            'id' => 3, 'name' => 'admin', 'display_name' => 'admin', 'guard_name' => 'web',
            'store_id' => null, 'created_by' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permissions')->insert([
            'id' => 4, 'name' => CustomReportDefinitionApiController::PERMISSION,
            'display_name' => CustomReportDefinitionApiController::PERMISSION,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('permission_role')->insert(['permission_id' => 4, 'role_id' => 3]);
        DB::table('role_user')->insert([
            ['role_id' => 3, 'user_id' => self::MERCHANT_A, 'user_type' => User::class],
        ]);

        DB::table('stores')->insert([
            'id' => self::STORE_A, 'name' => 'Store A', 'email' => 'store-a@example.test',
            'theme_id' => '1', 'slug' => 'store-a', 'created_by' => self::MERCHANT_A,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        (new User())->flushCache();
    }
}
