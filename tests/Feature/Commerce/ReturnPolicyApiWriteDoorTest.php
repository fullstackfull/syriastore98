<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\Setting;
use App\Models\User;
use App\Services\ReturnWindowPolicy;
use App\Services\StoreSettingsAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `RET-02` — WHO MAY SET THE RETURN WINDOW FROM THE PHONE, AND WHAT IT WRITES.
 * =================================================================================================
 *
 * `POST api/admin/return-policy` is the admin-API WRITE door onto the return window the web panel
 * configures ({@see \App\Http\Controllers\ReturnPolicySettingController::update()}). It mirrors that
 * handler's own gate ({@see StoreSettingsAccess::permits()}, store-UNAWARE, checked first), its own
 * validator (`integer|min:0|max:365`), and its own writer (`Setting::updateOrCreate` keyed on
 * `(name, store_id)`), inventing no rule. This file asks the questions an HTTP test on the ADMIN API
 * can: who gets through `custom.auth`, that a non-`User` principal is refused before anything is
 * written, which store a principal resolves and that a foreign or body `store_id` is never adopted,
 * that the web twin's range is enforced in both directions, that a write is read back through the one
 * authority, and that NO money travels — because a `Customer`'s and a `DeliveryBoy`'s token both PASS
 * `custom.auth` while `auth('web')` stays null.
 *
 * THE GUARD-STATE TRAP (CLAUDE.md): within one test method the `web` session guard persists across
 * `postJson()` calls, so a merchant request earlier leaves `auth('web')` holding that merchant for a
 * later driver request. Every multi-principal case here drives the NON-`User` principal FIRST and
 * calls `forgetGuards()` between requests. Production requests are independent processes, so the door
 * is safe; this is a test-harness artefact.
 *
 * THE CENSUS LEGS, named so `AdminApiCensusVerdictCoverageGateTest` can cite them:
 *   - {@see test_a_staff_member_without_manage_setting_is_refused_and_writes_nothing} — the permission verdict.
 *   - {@see test_the_owning_merchant_sets_the_window} — the positive control.
 *   - {@see test_a_foreign_store_id_resolves_no_store_and_writes_nothing} — the tenancy control.
 *
 * Every refusal is HTTP 200 + `status: 0`, keyed on `data.outcome`, asserted to be anything but 401.
 */
class ReturnPolicyApiWriteDoorTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/api/admin/return-policy';

    private User $merchantA;
    private User $merchantB;
    private User $staffWithPermission;
    private User $staffNoPermission;
    private User $operator;
    private int $storeA;
    private int $storeB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        [$merchantA, $storeA] = $this->makeTenant();
        $this->merchantA = User::find($merchantA->id);
        $this->storeA = (int) $storeA->id;

        [$merchantB, $storeB] = $this->makeTenant();
        $this->merchantB = User::find($merchantB->id);
        $this->storeB = (int) $storeB->id;

        $this->staffWithPermission = $this->makeStaff($this->merchantA);
        $this->grantPermission($this->staffWithPermission, StoreSettingsAccess::PERMISSION);
        $this->staffWithPermission = User::find($this->staffWithPermission->id);

        $this->staffNoPermission = $this->makeStaff($this->merchantA);

        $this->operator = $this->makeMerchant(['type' => 'super admin', 'current_store' => null]);
    }

    // ---- the premise ----------------------------------------------------------------------------

    public function test_the_write_route_is_declared_once_and_guarded(): void
    {
        $routes = collect(app('router')->getRoutes())
            ->filter(fn ($r) => $r->uri() === 'api/admin/return-policy' && in_array('POST', $r->methods(), true));

        $this->assertCount(1, $routes, 'POST api/admin/return-policy is declared exactly once');

        $route = $routes->first();
        $this->assertStringContainsString(
            'ReturnPolicyApiController@update',
            $route->getActionName(),
            'POST return-policy routes to the write handler'
        );
        $this->assertContains('custom.auth', $route->gatherMiddleware(), 'the write door carries custom.auth');
    }

    // ---- the census legs ------------------------------------------------------------------------

    public function test_the_owning_merchant_sets_the_window(): void
    {
        $response = $this->bearer($this->merchantA)->postJson(self::URI, ['return_window_days' => 30]);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.outcome', 'saved');
        $response->assertJsonPath('data.store_id', $this->storeA);
        $response->assertJsonPath('data.window_days', 30);
        // The envelope is the read door's own — the app adopts it without a second shape.
        $response->assertJsonPath('data.max_window_days', ReturnWindowPolicy::MAX_WINDOW_DAYS);
        $response->assertJsonPath('data.basis', ReturnWindowPolicy::BASIS_CONFIRMED_DELIVERY);

        $this->assertSame(
            '30',
            (string) Setting::where('store_id', $this->storeA)
                ->where('name', ReturnWindowPolicy::SETTING_NAME)->value('value'),
            'the window is stored on the principal\'s own store'
        );
        $this->assertSame(
            30,
            ReturnWindowPolicy::configuredDaysFor($this->storeA),
            'the one authority reads the written figure back'
        );
    }

    public function test_a_staff_member_without_manage_setting_is_refused_and_writes_nothing(): void
    {
        $response = $this->bearer($this->staffNoPermission)->postJson(self::URI, ['return_window_days' => 20]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->getStatusCode());

        $this->assertDatabaseMissing('settings', [
            'store_id' => $this->storeA,
            'name' => ReturnWindowPolicy::SETTING_NAME,
        ]);
    }

    public function test_a_foreign_store_id_resolves_no_store_and_writes_nothing(): void
    {
        // Merchant A names merchant B's store in the query. `AdminApiStore` selects only among the
        // principal's OWN stores, so a foreign id is never adopted — it resolves nothing, and B's
        // setting is untouched.
        $response = $this->bearer($this->merchantA)
            ->postJson(self::URI . '?store_id=' . $this->storeB, ['return_window_days' => 7]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');

        $this->assertDatabaseMissing('settings', [
            'store_id' => $this->storeB,
            'name' => ReturnWindowPolicy::SETTING_NAME,
        ]);
    }

    // ---- the gate -------------------------------------------------------------------------------

    public function test_a_staff_member_with_manage_setting_sets_the_window(): void
    {
        $response = $this->bearer($this->staffWithPermission)->postJson(self::URI, ['return_window_days' => 21]);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_id', $this->storeA);
        $response->assertJsonPath('data.window_days', 21);
    }

    public function test_the_operator_naming_a_store_sets_its_window(): void
    {
        $response = $this->bearer($this->operator)
            ->postJson(self::URI . '?store_id=' . $this->storeA, ['return_window_days' => 45]);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_id', $this->storeA);
        $response->assertJsonPath('data.window_days', 45);
        $this->assertSame(45, ReturnWindowPolicy::configuredDaysFor($this->storeA));
    }

    public function test_the_operator_without_a_store_is_asked_to_choose_one(): void
    {
        $response = $this->bearer($this->operator)->postJson(self::URI, ['return_window_days' => 12]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
    }

    // ---- the store_id is never taken from the body ----------------------------------------------

    public function test_a_body_store_id_is_ignored_and_the_principals_own_store_is_written(): void
    {
        // The write resolves the store from the principal via the QUERY, never from the posted body.
        // A merchant posting a foreign `store_id` in the body writes to their OWN store, and the
        // foreign store is untouched.
        $response = $this->bearer($this->merchantA)->postJson(self::URI, [
            'return_window_days' => 33,
            'store_id' => $this->storeB,
        ]);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_id', $this->storeA);

        $this->assertSame(33, ReturnWindowPolicy::configuredDaysFor($this->storeA));
        $this->assertDatabaseMissing('settings', [
            'store_id' => $this->storeB,
            'name' => ReturnWindowPolicy::SETTING_NAME,
        ]);
    }

    // ---- the validator, both directions ---------------------------------------------------------

    public function test_an_absent_window_is_refused(): void
    {
        $this->assertInvalidWindow([]);
    }

    public function test_a_non_integer_window_is_refused(): void
    {
        $this->assertInvalidWindow(['return_window_days' => 'soon']);
    }

    public function test_a_decimal_window_is_refused(): void
    {
        // `integer`, not numeric — the web validator refuses a decimal and so must this.
        $this->assertInvalidWindow(['return_window_days' => '3.5']);
    }

    public function test_a_negative_window_is_refused(): void
    {
        $this->assertInvalidWindow(['return_window_days' => -1]);
    }

    public function test_a_window_above_the_ceiling_is_refused(): void
    {
        $this->assertInvalidWindow(['return_window_days' => ReturnWindowPolicy::MAX_WINDOW_DAYS + 1]);
    }

    public function test_a_window_of_zero_is_stored_as_zero(): void
    {
        // 0 is a legitimate configuration — the delivery day itself — not "unset".
        $response = $this->bearer($this->merchantA)->postJson(self::URI, ['return_window_days' => 0]);

        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.window_days', 0);
        $this->assertSame(
            '0',
            (string) Setting::where('store_id', $this->storeA)
                ->where('name', ReturnWindowPolicy::SETTING_NAME)->value('value')
        );
    }

    public function test_the_ceiling_is_storable(): void
    {
        $response = $this->bearer($this->merchantA)
            ->postJson(self::URI, ['return_window_days' => ReturnWindowPolicy::MAX_WINDOW_DAYS]);

        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.window_days', ReturnWindowPolicy::MAX_WINDOW_DAYS);
    }

    public function test_a_write_then_a_read_round_trips_through_the_read_door(): void
    {
        $this->bearer($this->merchantA)->postJson(self::URI, ['return_window_days' => 28])->assertJsonPath('status', 1);

        $this->app['auth']->forgetGuards();

        $read = $this->bearer($this->merchantA)->getJson(self::URI);
        $read->assertJsonPath('status', 1);
        $read->assertJsonPath('data.window_days', 28);
    }

    // ---- the token traps ------------------------------------------------------------------------

    public function test_a_driver_token_is_refused_and_writes_nothing(): void
    {
        $driver = DeliveryBoy::create([
            'name' => 'Driver',
            'email' => $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret-secret'),
            'store_id' => $this->storeA,
            'created_by' => $this->merchantA->id,
        ]);

        $token = $driver->createToken('auth_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson(self::URI, ['return_window_days' => 9]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->getStatusCode());

        $this->assertDatabaseMissing('settings', [
            'store_id' => $this->storeA,
            'name' => ReturnWindowPolicy::SETTING_NAME,
        ]);
    }

    public function test_a_shopper_token_is_refused_and_writes_nothing(): void
    {
        $customer = Customer::create([
            'first_name' => 'Shop',
            'last_name' => 'Per',
            'email' => $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret-secret'),
            'store_id' => $this->storeA,
        ]);

        $token = $customer->createToken('auth_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)
            ->postJson(self::URI, ['return_window_days' => 9]);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->getStatusCode());

        $this->assertDatabaseMissing('settings', [
            'store_id' => $this->storeA,
            'name' => ReturnWindowPolicy::SETTING_NAME,
        ]);
    }

    public function test_no_bearer_token_is_a_401_from_the_middleware(): void
    {
        // The ONE 401 on this surface is `custom.auth`'s missing-token refusal, before the handler.
        $response = $this->postJson(self::URI, ['return_window_days' => 9]);

        $this->assertSame(401, $response->getStatusCode());
    }

    // ---- no money -------------------------------------------------------------------------------

    public function test_no_money_travels_on_the_write_body(): void
    {
        $response = $this->bearer($this->merchantA)->postJson(self::URI, ['return_window_days' => 14]);

        // The admin API stamps a fixed `max_price => 0` on every envelope (a default, not a charge).
        $this->assertSame(0, $response->json('max_price'));

        $flat = json_encode($response->json());
        foreach (['price', 'total', 'amount', 'currency', 'cost'] as $moneyWord) {
            $this->assertStringNotContainsStringIgnoringCase(
                $moneyWord,
                str_replace('max_price', '', (string) $flat),
                "no {$moneyWord} travels on the return-policy write door"
            );
        }
    }

    // ---------------------------------------------------------------------------------------------

    /** A refused write: HTTP 200, status 0, outcome `invalid_window`, and no settings row created. */
    private function assertInvalidWindow(array $body): void
    {
        $response = $this->bearer($this->merchantA)->postJson(self::URI, $body);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'invalid_window');
        $this->assertNotSame(401, $response->getStatusCode());

        $this->assertDatabaseMissing('settings', [
            'store_id' => $this->storeA,
            'name' => ReturnWindowPolicy::SETTING_NAME,
        ]);
    }

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }
}
