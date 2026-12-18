<?php

namespace Tests\Feature\Commerce;

use App\Http\Controllers\Api\BackorderPolicyApiController;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\User;
use App\Services\Commerce\BackorderPromises;
use App\Support\Commerce\BackorderPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `INV-006` — WHO MAY CHANGE THE BACKORDER POLICY FROM THE PHONE, AND WHAT A WRITE MAY TOUCH.
 * =================================================================================================
 *
 * The two POST doors beside the read ({@see \Tests\Feature\Commerce\BackorderPolicyApiDoorTest}):
 *
 *   - `POST api/admin/backorder-policy/default` ({@see BackorderPolicyApiController::storeDefault()})
 *     sets the store's default backorder choice for products CREATED FROM HERE ON. It does not touch
 *     any existing product's `stock_order_status`.
 *   - `POST api/admin/backorder-policy/products/{product}/promise`
 *     ({@see BackorderPolicyApiController::promise()}) promises a restock date for one product, or
 *     clears it with an empty date. The product id is the ROUTE parameter, never a body key.
 *
 * Both reuse the web twin's own authority — {@see BackorderPromises::rememberDefault()} and
 * {@see BackorderPromises::rememberPromise()} — and both are gated by `Edit Products`, the web
 * screen's own write permission, with the SAME safe operator-first limb the read door takes
 * (`AdminApiStore::forPrincipal()` never hands an operator store 1 by a literal, so the hazard that
 * keeps the web twin operator-less is absent here).
 *
 * THE CENSUS LEGS, named so `AdminApiCensusVerdictCoverageGateTest` can cite them for BOTH paths:
 *   - {@see test_a_staff_member_without_edit_products_is_refused_and_writes_nothing} — the verdict.
 *   - {@see test_the_owning_merchant_sets_the_store_default} and
 *     {@see test_a_date_is_promised_on_an_owned_product} — the positive controls.
 *   - {@see test_a_body_store_id_cannot_redirect_the_write} and
 *     {@see test_a_foreign_product_is_refused_as_foreign} — the tenancy controls: the store is
 *     resolved from the PRINCIPAL and the product's own store is re-checked by the writer, so a
 *     caller cannot write another tenant's policy by naming it in the body or the route.
 *
 * Every refusal is HTTP 200 + `status: 0`, keyed on `data.outcome`, asserted to be anything but 401 —
 * except the one true 401 that `custom.auth` answers to a missing bearer token.
 */
class BackorderPolicyApiWriteDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const DEFAULT_URI = '/api/admin/backorder-policy/default';

    /**
     * The promise door's route template, named VERBATIM (with its `{product}` placeholder) so both
     * census gates can match the stem — the `{product}` is not trailing, so neither gate strips it,
     * and a URI built only by concatenation would never carry the literal they look for.
     */
    private const PROMISE_ROUTE = 'backorder-policy/products/{product}/promise';

    private User $merchantA;
    private User $merchantB;
    private User $staffA;
    private User $operator;
    private int $storeA;
    private int $storeB;
    private int $categoryA;
    private int $categoryB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        [$merchantA, $storeA] = $this->makeTenant();
        $this->grantPermission($merchantA, BackorderPolicyApiController::PERMISSION_WRITE);
        $this->merchantA = User::find($merchantA->id);
        $this->storeA = (int) $storeA->id;
        $this->categoryA = $this->category($this->storeA);

        [$merchantB, $storeB] = $this->makeTenant();
        $this->grantPermission($merchantB, BackorderPolicyApiController::PERMISSION_WRITE);
        $this->merchantB = User::find($merchantB->id);
        $this->storeB = (int) $storeB->id;
        $this->categoryB = $this->category($this->storeB);

        /* Staff of store A holding NO role — so `Edit Products` is a question whose answer is no. */
        $this->staffA = $this->makeStaff($this->merchantA);

        $this->operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => null]);
    }

    /** The URI that promises a date for one product id, from the route template above. */
    private function promiseUri(int $productId): string
    {
        return '/api/admin/' . str_replace('{product}', (string) $productId, self::PROMISE_ROUTE);
    }

    // ---- premise: both write routes exist exactly once, behind the sibling middleware ----------

    public function test_both_write_routes_are_declared_once_and_guarded(): void
    {
        $default = collect(Route::getRoutes()->getRoutes())->filter(
            fn ($r) => $r->uri() === 'api/admin/backorder-policy/default' && in_array('POST', $r->methods(), true)
        );
        $promise = collect(Route::getRoutes()->getRoutes())->filter(
            fn ($r) => $r->uri() === 'api/admin/backorder-policy/products/{product}/promise'
                && in_array('POST', $r->methods(), true)
        );

        $this->assertCount(1, $default, 'the default-write route must be declared exactly once');
        $this->assertCount(1, $promise, 'the promise-write route must be declared exactly once');

        foreach (['custom.auth', 'AdminApiLog'] as $mw) {
            $this->assertContains($mw, $default->first()->gatherMiddleware(), "default write must carry {$mw}");
            $this->assertContains($mw, $promise->first()->gatherMiddleware(), "promise write must carry {$mw}");
        }
    }

    // ---- storeDefault: the owner, the verdict, the validator, the tenancy control --------------

    public function test_the_owning_merchant_sets_the_store_default(): void
    {
        $this->assertSame(BackorderPolicy::NOT_ALLOW, BackorderPromises::defaultChoiceFor($this->storeA));

        $response = $this->bearer($this->merchantA)
            ->postJson(self::DEFAULT_URI, ['choice' => BackorderPolicy::ALLOW]);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.outcome', 'saved');
        $response->assertJsonPath('data.store_default', BackorderPolicy::ALLOW);

        $this->assertSame(
            BackorderPolicy::ALLOW,
            BackorderPromises::defaultChoiceFor($this->storeA),
            'the store default was not persisted'
        );
    }

    public function test_a_staff_member_without_edit_products_is_refused_and_writes_nothing(): void
    {
        $before = DB::table('settings')->where('store_id', $this->storeA)->count();

        $response = $this->bearer($this->staffA)
            ->postJson(self::DEFAULT_URI, ['choice' => BackorderPolicy::ALLOW]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
        $this->assertNull($response->json('data.store_default'), 'a refusal must carry no policy');

        $this->assertSame(
            $before,
            DB::table('settings')->where('store_id', $this->storeA)->count(),
            'a refused write minted a settings row'
        );
        $this->assertSame(
            BackorderPolicy::NOT_ALLOW,
            BackorderPromises::defaultChoiceFor($this->storeA),
            'a refused write changed the default'
        );
    }

    public function test_an_invalid_choice_is_refused_and_writes_nothing(): void
    {
        $before = DB::table('settings')->where('store_id', $this->storeA)->count();

        $response = $this->bearer($this->merchantA)
            ->postJson(self::DEFAULT_URI, ['choice' => 'teleport']);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'invalid_choice');
        $this->assertNotSame(401, $response->status());

        $this->assertSame(
            $before,
            DB::table('settings')->where('store_id', $this->storeA)->count(),
            'an invalid choice minted a settings row'
        );
    }

    public function test_an_absent_choice_is_refused(): void
    {
        $response = $this->bearer($this->merchantA)->postJson(self::DEFAULT_URI, []);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'invalid_choice');
    }

    public function test_a_body_store_id_cannot_redirect_the_write(): void
    {
        /* Merchant A names store B in the body. The store is resolved from the PRINCIPAL, so A's own
           store takes the new default and store B is never touched. */
        $response = $this->bearer($this->merchantA)->postJson(
            self::DEFAULT_URI,
            ['choice' => BackorderPolicy::ALLOW, 'store_id' => $this->storeB]
        );

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.outcome', 'saved');

        $this->assertSame(
            BackorderPolicy::ALLOW,
            BackorderPromises::defaultChoiceFor($this->storeA),
            "the merchant's own store should have taken the default"
        );
        $this->assertSame(
            BackorderPolicy::NOT_ALLOW,
            BackorderPromises::defaultChoiceFor($this->storeB),
            "a body store_id must not write another tenant's default"
        );
    }

    // ---- promise: the owner, clearing, the tenancy control, the validator ----------------------

    public function test_a_date_is_promised_on_an_owned_product(): void
    {
        $product = $this->product($this->storeA, BackorderPolicy::ALLOW, $this->categoryA);
        $date = now()->addDays(30)->format('Y-m-d');

        $response = $this->bearer($this->merchantA)
            ->postJson($this->promiseUri($product), ['available_from' => $date]);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.outcome', 'saved');

        $this->assertSame(
            $date,
            BackorderPromises::promisedDateFor($this->storeA, $product),
            'the promised date was not persisted'
        );

        /* The refreshed read envelope lists the permissive product with its new date. */
        $listed = collect($response->json('data.products'))->firstWhere('id', $product);
        $this->assertNotNull($listed, 'the product should appear in the refreshed policy');
        $this->assertSame($date, $listed['promised_date'], 'the refreshed envelope did not carry the new date');
    }

    public function test_an_empty_date_clears_an_existing_promise(): void
    {
        $product = $this->product($this->storeA, BackorderPolicy::ALLOW, $this->categoryA);
        $this->seedPolicy($this->storeA, BackorderPolicy::ALLOW, [(string) $product => now()->addDays(20)->format('Y-m-d')]);

        $response = $this->bearer($this->merchantA)
            ->postJson($this->promiseUri($product), ['available_from' => '']);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.outcome', 'saved');

        $this->assertNull(
            BackorderPromises::promisedDateFor($this->storeA, $product),
            'the promise should have been cleared'
        );
    }

    public function test_a_foreign_product_is_refused_as_foreign(): void
    {
        $foreign = $this->product($this->storeB, BackorderPolicy::ALLOW, $this->categoryB);
        $before = DB::table('settings')->where('store_id', $this->storeA)->count();

        /* Merchant A promises a date on store B's product. The writer re-checks the product's own
           store and refuses AS foreign — never touching store A's policy. */
        $response = $this->bearer($this->merchantA)
            ->postJson($this->promiseUri($foreign), ['available_from' => now()->addDays(10)->format('Y-m-d')]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'product_not_in_store');
        $this->assertNotSame(401, $response->status());

        $this->assertSame(
            $before,
            DB::table('settings')->where('store_id', $this->storeA)->count(),
            'a foreign-product promise minted a settings row for the wrong store'
        );
        $this->assertNull(
            BackorderPromises::promisedDateFor($this->storeB, $foreign),
            "merchant A must not be able to promise a date on store B's product"
        );
    }

    public function test_an_unknown_product_is_refused(): void
    {
        $response = $this->bearer($this->merchantA)
            ->postJson($this->promiseUri(987654), ['available_from' => now()->addDays(10)->format('Y-m-d')]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'unknown_product');
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_past_date_is_refused(): void
    {
        $product = $this->product($this->storeA, BackorderPolicy::ALLOW, $this->categoryA);

        $response = $this->bearer($this->merchantA)
            ->postJson($this->promiseUri($product), ['available_from' => now()->subDay()->format('Y-m-d')]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'date_in_past');
        $this->assertNull(BackorderPromises::promisedDateFor($this->storeA, $product));
    }

    public function test_a_date_too_far_ahead_is_refused(): void
    {
        $product = $this->product($this->storeA, BackorderPolicy::ALLOW, $this->categoryA);
        $tooFar = now()->addDays(BackorderPromises::HORIZON_DAYS + 1)->format('Y-m-d');

        $response = $this->bearer($this->merchantA)
            ->postJson($this->promiseUri($product), ['available_from' => $tooFar]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'date_too_far');
        $this->assertNull(BackorderPromises::promisedDateFor($this->storeA, $product));
    }

    public function test_a_malformed_date_is_refused(): void
    {
        $product = $this->product($this->storeA, BackorderPolicy::ALLOW, $this->categoryA);

        $response = $this->bearer($this->merchantA)
            ->postJson($this->promiseUri($product), ['available_from' => '2026-13-40']);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'invalid_date');
        $this->assertNull(BackorderPromises::promisedDateFor($this->storeA, $product));
    }

    public function test_the_product_id_is_the_route_param_not_a_body_key(): void
    {
        $owned = $this->product($this->storeA, BackorderPolicy::ALLOW, $this->categoryA);
        $foreign = $this->product($this->storeB, BackorderPolicy::ALLOW, $this->categoryB);
        $date = now()->addDays(15)->format('Y-m-d');

        /* The route names the owned product; the body names the foreign one. The route parameter is
           what the handler promises against, so A's product is dated and B's is untouched. */
        $response = $this->bearer($this->merchantA)->postJson(
            $this->promiseUri($owned),
            ['available_from' => $date, 'product' => $foreign]
        );

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.outcome', 'saved');

        $this->assertSame($date, BackorderPromises::promisedDateFor($this->storeA, $owned));
        $this->assertNull(
            BackorderPromises::promisedDateFor($this->storeB, $foreign),
            "a body 'product' key must not redirect the promise"
        );
    }

    // ---- the operator's two outcomes -----------------------------------------------------------

    public function test_an_operator_naming_a_store_sets_the_default(): void
    {
        $response = $this->bearer($this->operator)
            ->postJson(self::DEFAULT_URI . '?store_id=' . $this->storeA, ['choice' => BackorderPolicy::NOTIFY_CUSTOMER]);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.outcome', 'saved');
        $this->assertSame(BackorderPolicy::NOTIFY_CUSTOMER, BackorderPromises::defaultChoiceFor($this->storeA));
    }

    public function test_an_operator_with_no_store_is_refused_no_store(): void
    {
        $response = $this->bearer($this->operator)
            ->postJson(self::DEFAULT_URI, ['choice' => BackorderPolicy::ALLOW]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
        $this->assertNotSame(401, $response->status());
    }

    // ---- the token-boundary trap: a non-User token passes custom.auth but not the gate ---------

    public function test_a_drivers_token_is_refused(): void
    {
        $driver = DeliveryBoy::create([
            'name' => 'Driver', 'email' => 'driver-bpw@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
            'created_by' => $this->merchantA->id,
        ]);

        $response = $this->bearer($driver)
            ->postJson(self::DEFAULT_URI, ['choice' => BackorderPolicy::ALLOW]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
        $this->assertSame(BackorderPolicy::NOT_ALLOW, BackorderPromises::defaultChoiceFor($this->storeA));
    }

    public function test_a_shoppers_token_is_refused(): void
    {
        $customer = Customer::create([
            'first_name' => 'Shop', 'last_name' => 'Per', 'email' => 'shopper-bpw@example.test',
            'password' => bcrypt('secret'), 'store_id' => $this->storeA,
        ]);

        $response = $this->bearer($customer)
            ->postJson(self::DEFAULT_URI, ['choice' => BackorderPolicy::ALLOW]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->status());
    }

    public function test_a_missing_bearer_token_is_the_one_401(): void
    {
        /* `custom.auth` answers 401 before the handler runs — the only 401 on this door. */
        $response = $this->postJson(self::DEFAULT_URI, ['choice' => BackorderPolicy::ALLOW]);

        $this->assertSame(401, $response->status());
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
     * `Product::create()`: `created_by` and `track_stock` are NOT NULL and not fillable, so
     * `create()` silently drops them and the INSERT fails — the read-door test records the same.
     */
    private function product(int $storeId, string $choice, int $categoryId): int
    {
        return (int) DB::table('products')->insertGetId([
            'name' => 'P-' . $this->uniqueFixtureRef(),
            'slug' => 'p-' . $this->uniqueFixtureRef(),
            'category_id' => $categoryId,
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
