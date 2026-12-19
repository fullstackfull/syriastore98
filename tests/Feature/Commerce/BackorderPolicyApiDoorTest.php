<?php

namespace Tests\Feature\Commerce;

use App\Models\Category;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Http\Controllers\Api\BackorderPolicyApiController;
use App\Models\User;
use App\Services\Commerce\BackorderPromises;
use App\Support\Commerce\BackorderPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-006` — WHO MAY READ THE BACKORDER POLICY FROM THE PHONE, AND WHAT IT CARRIES.
 * =================================================================================================
 *
 * `GET api/admin/backorder-policy` is the admin-API door onto the readers the web panel's backorder
 * screen has used since `INV-006` — {@see BackorderPromises::defaultChoiceFor()} and
 * {@see BackorderPromises::promises()}. The service's own tenancy and date parsing are tested by its
 * unit suite and the web screen's Feature test; this file asks the questions only an HTTP test on
 * the admin API can — *who gets through `custom.auth`, which store a principal resolves, that the
 * store is never taken from the request, and that only permissive products are listed* — because a
 * `Customer`'s and a `DeliveryBoy`'s token both PASS that middleware while `auth('web')` stays null.
 *
 * THE CENSUS LEGS, named so `AdminApiCensusVerdictCoverageGateTest` can cite them:
 *   - {@see test_a_staff_member_without_manage_products_is_refused} — the permission verdict.
 *   - {@see test_the_owning_merchant_reads_the_backorder_policy} — the positive control, so "nobody
 *     got in" cannot pass for a working gate.
 *   - {@see test_a_foreign_merchant_sees_only_their_own_policy} — the tenancy control: the store is
 *     resolved from the PRINCIPAL, so a foreign merchant reads their own (empty) policy, never this
 *     store's default or promised dates.
 *
 * Every refusal is HTTP 200 + `status: 0`, keyed on `data.outcome`, and asserted to be anything but
 * 401 — the shipped admin app force-clears its session on a 401. READ ONLY: this door writes
 * nothing and cannot change any product's permission.
 */
class BackorderPolicyApiDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/api/admin/backorder-policy';

    private User $merchantA;
    private User $merchantB;
    private User $staffA;
    private User $operator;
    private int $storeA;
    private int $storeB;
    private int $categoryA;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        [$merchantA, $storeA] = $this->makeTenant();
        $this->grantPermission($merchantA, BackorderPolicyApiController::PERMISSION);
        $this->merchantA = User::find($merchantA->id);
        $this->storeA = (int) $storeA->id;
        $this->categoryA = $this->category($this->storeA);

        [$merchantB, $storeB] = $this->makeTenant();
        $this->grantPermission($merchantB, BackorderPolicyApiController::PERMISSION);
        $this->merchantB = User::find($merchantB->id);
        $this->storeB = (int) $storeB->id;

        /* Staff of store A, holding NO role — so `Manage Products` is a question that can be asked of
           them and the answer is no. */
        $this->staffA = $this->makeStaff($this->merchantA);

        /* The platform operator with no store selected: `isAbleTo()` alone refuses them, so the
           operator-first limb lets them past the permission gate; the store gate then refuses because
           they have selected none — never store 1 by a literal. */
        $this->operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => null]);
    }

    // ---- the census legs ------------------------------------------------------------------------

    public function test_the_owning_merchant_reads_the_backorder_policy(): void
    {
        $permissive = $this->product($this->storeA, BackorderPolicy::ALLOW);
        $notify = $this->product($this->storeA, BackorderPolicy::NOTIFY_CUSTOMER);
        $strict = $this->product($this->storeA, BackorderPolicy::NOT_ALLOW);
        $legacy = $this->product($this->storeA, '');

        $date = now()->addDays(30)->format('Y-m-d');
        $this->seedPolicy($this->storeA, BackorderPolicy::NOTIFY_CUSTOMER, [(string) $permissive => $date]);

        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_default', BackorderPolicy::NOTIFY_CUSTOMER);
        $response->assertJsonPath('data.choices', BackorderPolicy::CHOICES);

        $listed = collect($response->json('data.products'));
        $ids = $listed->pluck('id')->map(fn ($v) => (int) $v)->all();

        /* Only the two products whose own choice permits a backorder; the strict and the legacy
           NULL-equivalent row are both absent, exactly as the web screen lists them. */
        $this->assertContains($permissive, $ids);
        $this->assertContains($notify, $ids);
        $this->assertNotContains($strict, $ids, 'a product that refuses a backorder must not be listed');
        $this->assertNotContains($legacy, $ids, 'a legacy row with no stated choice is not an explicit permission');

        $permissiveRow = $listed->firstWhere('id', $permissive);
        $this->assertSame($date, $permissiveRow['promised_date'], 'the promised date did not travel');

        $notifyRow = $listed->firstWhere('id', $notify);
        $this->assertNull($notifyRow['promised_date'], 'a product with no promise must carry a null date');
    }

    public function test_a_staff_member_without_manage_products_is_refused(): void
    {
        $this->product($this->storeA, BackorderPolicy::ALLOW);

        $response = $this->bearer($this->staffA)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
        $this->assertNull($response->json('data.products'), 'a refusal must carry no policy');
    }

    public function test_a_foreign_merchant_sees_only_their_own_policy(): void
    {
        $permissive = $this->product($this->storeA, BackorderPolicy::ALLOW);
        $this->seedPolicy($this->storeA, BackorderPolicy::ALLOW, [(string) $permissive => now()->addDays(10)->format('Y-m-d')]);

        /* A valid token for a REAL merchant of another tenant. No `store_id` is read from the
           request; the store is resolved from the principal, so merchant B reads STORE_B's policy —
           its strict floor and empty product list — and never STORE_A's default or promised date. */
        $response = $this->bearer($this->merchantB)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_default', BackorderPolicy::NOT_ALLOW);
        $response->assertJsonPath('data.total', 0);

        $ids = array_map(static fn ($p) => (int) $p['id'], $response->json('data.products'));
        $this->assertNotContains($permissive, $ids, "store A's product must not leak to store B");
    }

    // ---- the operator's two different refusals --------------------------------------------------

    public function test_an_operator_who_selected_no_store_is_refused_no_store(): void
    {
        $this->product($this->storeA, BackorderPolicy::ALLOW);

        $response = $this->bearer($this->operator)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    // ---- the token-boundary trap: a merchant alone proves nothing -------------------------------

    public function test_a_shoppers_token_is_refused(): void
    {
        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper-bp@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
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
            'name' => 'Driver', 'email' => 'driver-bp@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
            'created_by' => $this->merchantA->id,
        ]);

        $response = $this->bearer($driver)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    // ---- pagination bounds the page -------------------------------------------------------------

    public function test_pagination_bounds_the_page(): void
    {
        $this->product($this->storeA, BackorderPolicy::ALLOW);
        $this->product($this->storeA, BackorderPolicy::ALLOW);

        $response = $this->bearer($this->merchantA)->getJson(self::URI . '?per_page=1&page=1');

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.per_page', 1);
        $response->assertJsonPath('data.total', 2);
        $response->assertJsonPath('data.last_page', 2);
        $this->assertCount(1, $response->json('data.products'), 'one product to a page of one');
    }

    // ---- READ ONLY: a GET writes no settings row ------------------------------------------------

    public function test_the_read_writes_no_settings_row(): void
    {
        $this->product($this->storeA, BackorderPolicy::ALLOW);

        $before = DB::table('settings')->where('store_id', $this->storeA)->count();

        $this->bearer($this->merchantA)->getJson(self::URI)->assertOk();

        $this->assertSame(
            $before,
            DB::table('settings')->where('store_id', $this->storeA)->count(),
            'a read of the backorder policy minted a settings row — a GET must write nothing'
        );
    }

    // =============================================================================================

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }

    private function category(int $storeId): int
    {
        return (int) Category::withoutGlobalScopes()->create([
            'name' => 'Cat-' . $this->uniqueFixtureRef(),
            'slug' => 'c-' . $this->uniqueFixtureRef(),
            'store_id' => $storeId,
            'created_by' => 1,
        ])->id;
    }

    /**
     * A stock-tracked product with an explicit backorder choice. `DB::table()` and not
     * `Product::create()`: `created_by` and `track_stock` are NOT NULL and not on `Product`'s
     * fillable set, so `create()` silently drops them and the INSERT fails — the web screen's test
     * records the same measurement.
     */
    private function product(int $storeId, string $choice): int
    {
        return (int) DB::table('products')->insertGetId([
            'name' => 'P-' . $this->uniqueFixtureRef(),
            'slug' => 'p-' . $this->uniqueFixtureRef(),
            'category_id' => $this->categoryA,
            'price' => 10,
            'track_stock' => 1,
            'product_stock' => 0,
            'stock_order_status' => $choice,
            'store_id' => $storeId,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** Seed the store's backorder-policy settings document directly. */
    private function seedPolicy(int $storeId, string $default, array $promised): void
    {
        DB::table('settings')->insert([
            'name' => BackorderPromises::SETTING_NAME,
            'value' => json_encode([
                BackorderPromises::DEFAULT_KEY => $default,
                BackorderPromises::PROMISED_KEY => $promised,
            ]),
            'store_id' => $storeId,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
