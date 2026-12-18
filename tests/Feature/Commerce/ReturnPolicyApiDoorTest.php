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
 * `RET-02` — WHO MAY READ THE RETURN WINDOW FROM THE PHONE, AND WHAT TRAVELS.
 * =================================================================================================
 *
 * `GET api/admin/return-policy` is the admin-API read door onto the return window the web panel
 * configures ({@see \App\Http\Controllers\ReturnPolicySettingController::update()}). The figure, the
 * fallback-to-default and the statutory carve-out are all pinned against the service by
 * `ReturnWindowPolicyTest`; this file asks only the questions an HTTP test on the ADMIN API can:
 * *who gets through `custom.auth`, that the gate is the web twin's own (operator / tenant owner /
 * `Manage Setting`), which store a principal resolves, that a foreign `store_id` is never adopted,
 * that the configured figure and the authorised default both come back correctly, and that NO money
 * travels* — because a `Customer`'s and a `DeliveryBoy`'s token both PASS `custom.auth` while
 * `auth('web')` stays null.
 *
 * WHY THERE IS NO SIBLING-STORE LEG, unlike `ORD-009`: the web twin gates on
 * `StoreSettingsAccess::permits(Auth::user())` with NO store argument — it is store-UNAWARE — so the
 * faithful mirror is store-unaware too, and a staff member permissioned in one of a merchant's stores
 * reading another is exactly what the web panel also permits. The rule is to mirror EACH web twin's
 * own gate; the follow-up door's twin is store-scoped and so is its API door, and this door's twin is
 * store-unaware and so is this. {@see test_the_gate_is_store_unaware_in_faithful_parity_with_the_web_panel}
 * states that premise so a later tightening of one surface and not the other reads as a failure.
 *
 * THE CENSUS LEGS, named so `AdminApiCensusVerdictCoverageGateTest` can cite them:
 *   - {@see test_a_staff_member_without_manage_setting_is_refused} — the permission verdict.
 *   - {@see test_the_owning_merchant_reads_the_window} — the positive control.
 *   - {@see test_a_foreign_store_id_resolves_no_store} — the tenancy control.
 *
 * Every refusal is HTTP 200 + `status: 0`, keyed on `data.outcome`, asserted to be anything but 401.
 * READ ONLY: this door mints no row and writes no setting.
 */
class ReturnPolicyApiDoorTest extends SecurityTestCase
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

    /** @var \App\Models\Store */
    private $storeAModel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame(':memory:', config('database.connections.sqlite.database'));

        [$merchantA, $storeA] = $this->makeTenant();
        $this->merchantA = User::find($merchantA->id);
        $this->storeAModel = $storeA;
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

    // ---- the census legs ------------------------------------------------------------------------

    public function test_the_owning_merchant_reads_the_window(): void
    {
        $this->setWindow($this->storeA, 30);

        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_id', $this->storeA);
        $response->assertJsonPath('data.window_days', 30);
        $response->assertJsonPath('data.default_window_days', ReturnWindowPolicy::DEFAULT_WINDOW_DAYS);
        $response->assertJsonPath('data.max_window_days', ReturnWindowPolicy::MAX_WINDOW_DAYS);
        $response->assertJsonPath('data.basis', ReturnWindowPolicy::BASIS_CONFIRMED_DELIVERY);
        $response->assertJsonPath('data.terms_version', ReturnWindowPolicy::TERMS_VERSION);
        $this->assertSame(
            ReturnWindowPolicy::PROTECTED_REASONS,
            $response->json('data.protected_reasons'),
            'the statutory carve-out travels as the exact stored strings'
        );
    }

    public function test_a_staff_member_without_manage_setting_is_refused(): void
    {
        $response = $this->bearer($this->staffNoPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->getStatusCode());
    }

    public function test_a_foreign_store_id_resolves_no_store(): void
    {
        // Merchant A names merchant B's store. `AdminApiStore` selects only among the principal's OWN
        // stores, so a foreign id is never adopted — it resolves nothing.
        $response = $this->bearer($this->merchantA)->getJson(self::URI . '?store_id=' . $this->storeB);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
    }

    // ---- the gate ------------------------------------------------------------------------------

    public function test_a_staff_member_with_manage_setting_reads_the_window(): void
    {
        $this->setWindow($this->storeA, 21);

        $response = $this->bearer($this->staffWithPermission)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_id', $this->storeA);
        $response->assertJsonPath('data.window_days', 21);
    }

    public function test_the_gate_is_store_unaware_in_faithful_parity_with_the_web_panel(): void
    {
        // The premise: the web twin's gate takes NO store argument. If this ever gains one, the mirror
        // must gain one too, and this assertion is what says so.
        $reflection = new \ReflectionMethod(StoreSettingsAccess::class, 'permits');
        $this->assertSame(
            1,
            $reflection->getNumberOfParameters(),
            'StoreSettingsAccess::permits() is store-unaware (one parameter: the user); the API door mirrors that'
        );

        // And the behaviour: staff permissioned under merchant A read merchant A's window with no
        // store-scoping check beyond the principal's own store resolution — exactly as the web panel.
        $this->setWindow($this->storeA, 7);
        $response = $this->bearer($this->staffWithPermission)->getJson(self::URI);
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.window_days', 7);
    }

    public function test_an_unconfigured_store_reads_the_authorised_default(): void
    {
        // No setting row at all → the one authority's fallback, not zero.
        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.window_days', ReturnWindowPolicy::DEFAULT_WINDOW_DAYS);
    }

    public function test_an_unusable_stored_value_falls_back_to_the_default(): void
    {
        // A typo in the settings field must not silently remove the entitlement — the service parses
        // with FILTER_VALIDATE_INT and falls back. The door reads through that one authority.
        $this->setWindow($this->storeA, 'not-a-number');

        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        $response->assertJsonPath('data.window_days', ReturnWindowPolicy::DEFAULT_WINDOW_DAYS);
    }

    public function test_a_window_of_zero_is_read_as_zero_not_defaulted(): void
    {
        // 0 is a legitimate configuration (the delivery day itself); it must not be confused with
        // "unset" and defaulted.
        $this->setWindow($this->storeA, 0);

        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        $response->assertJsonPath('data.window_days', 0);
    }

    public function test_the_operator_naming_a_store_reads_its_window(): void
    {
        $this->setWindow($this->storeA, 45);

        $response = $this->bearer($this->operator)->getJson(self::URI . '?store_id=' . $this->storeA);

        $response->assertOk();
        $response->assertJsonPath('status', 1);
        $response->assertJsonPath('data.store_id', $this->storeA);
        $response->assertJsonPath('data.window_days', 45);
    }

    public function test_the_operator_without_a_store_is_asked_to_choose_one(): void
    {
        $response = $this->bearer($this->operator)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'no_store');
    }

    // ---- the token traps -----------------------------------------------------------------------

    public function test_a_shopper_token_is_refused(): void
    {
        $customer = Customer::create([
            'first_name' => 'Shop',
            'last_name' => 'Per',
            'email' => $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret-secret'),
            'store_id' => $this->storeA,
        ]);

        $token = $customer->createToken('auth_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->getStatusCode());
    }

    public function test_a_driver_token_is_refused(): void
    {
        $driver = DeliveryBoy::create([
            'name' => 'Driver',
            'email' => $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret-secret'),
            'store_id' => $this->storeA,
            'created_by' => $this->merchantA->id,
        ]);

        $token = $driver->createToken('auth_token')->plainTextToken;

        $response = $this->withHeader('Authorization', 'Bearer ' . $token)->getJson(self::URI);

        $response->assertOk();
        $response->assertJsonPath('status', 0);
        $response->assertJsonPath('data.outcome', 'not_authorised');
        $this->assertNotSame(401, $response->getStatusCode());
    }

    // ---- read-only + no-money ------------------------------------------------------------------

    public function test_no_money_travels_on_the_body(): void
    {
        $this->setWindow($this->storeA, 14);

        $response = $this->bearer($this->merchantA)->getJson(self::URI);

        // The admin API stamps a fixed `max_price => 0` on every envelope (a default, not a charge);
        // pin it so a real figure cannot appear here unnoticed.
        $this->assertSame(0, $response->json('max_price'));

        $body = $response->json();
        $flat = json_encode($body);
        foreach (['price', 'total', 'amount', 'currency', 'cost'] as $moneyWord) {
            // `max_price` is the one allowed occurrence of "price"; strip it before the money scan.
            $this->assertStringNotContainsStringIgnoringCase(
                $moneyWord,
                str_replace('max_price', '', (string) $flat),
                "no {$moneyWord} travels on the return-policy door"
            );
        }
    }

    public function test_the_door_writes_no_setting(): void
    {
        $before = Setting::where('store_id', $this->storeA)->count();

        $this->bearer($this->merchantA)->getJson(self::URI)->assertOk();

        $this->assertSame(
            $before,
            Setting::where('store_id', $this->storeA)->count(),
            'a read door creates no settings row'
        );
    }

    // --------------------------------------------------------------------------------------------

    /** Write the per-store return-window setting through Eloquent (which flushes the model cache). */
    private function setWindow(int $storeId, $value): void
    {
        Setting::updateOrCreate(
            ['name' => ReturnWindowPolicy::SETTING_NAME, 'store_id' => $storeId],
            ['value' => (string) $value, 'created_by' => $this->merchantA->id]
        );
    }

    private function bearer(object $owner)
    {
        return $this->withHeader(
            'Authorization',
            'Bearer ' . $owner->createToken('auth_token')->plainTextToken
        );
    }
}
