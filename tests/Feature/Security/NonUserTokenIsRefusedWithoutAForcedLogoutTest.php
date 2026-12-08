<?php

namespace Tests\Feature\Security;

use App\Models\Customer;
use App\Models\DeliveryBoy;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * OWNER RULING 2026-12-06 — TWO ADMIN-API PATHS ANSWERED **401** TO AN AUTHENTICATED PRINCIPAL.
 * =================================================================================================
 *
 * `Api\DashboardController::getCustomerOrdersApi()` and `::Top_orders()` both open with
 * `$adminUser = auth()->user(); if (! $adminUser) { … 401 }`. That limb is NOT the "no token" case:
 * `custom.auth` refuses a missing, unknown, expired or suspended bearer token with its own 401
 * before either handler runs. What reaches it is a FULLY AUTHENTICATED token whose owner is not a
 * `User` — `custom.auth` logs a token's owner into the guard matching its TOKENABLE CLASS, so a
 * `Customer` lands in `customers` and a `DeliveryBoy` in `deliveryboy` while `auth()->user()`, the
 * default `web` guard, stays null for both.
 *
 * So the answer was an authorization answer wearing an authentication status code, and the cost is
 * concrete: the shipped Flutter app force-clears its session on ANY 401 (`network.dart`'s
 * `case 401:` calls `onUnauthorized()`), so one stray call made with the wrong principal signed a
 * real merchant out of the whole app. The ruling: 403, body unchanged in kind.
 *
 * -------------------------------------------------------------------------------------------------
 * THE DIRECTION MATTERS, AND IT IS WHAT THIS FILE PINS
 * -------------------------------------------------------------------------------------------------
 *
 * This change **removes** a 401; it does not add one. Two halves, and both are asserted, because
 * only together do they say the right thing:
 *
 *   AN AUTHENTICATED NON-`User` TOKEN gets 403 — no forced logout for a principal who merely asked
 *   the wrong question.
 *
 *   A REQUEST WITH NO TOKEN STILL GETS 401 — `custom.auth`'s own, untouched. That 401 is correct
 *   and the app's logout on it is the desired behaviour: a client whose token is gone SHOULD be
 *   signed out. Narrowing the middleware too would be the real regression, so it is pinned here.
 *
 * AND THE STOP-AND-REPORT CONDITION THE RULING ATTACHED: a MERCHANT token must never reach that
 * limb. Driven, not reasoned about — a `User` token lands in `web`, so `auth()->user()` is the
 * merchant and the branch is skipped. The merchant legs are also the positive control that keeps
 * the four refusals meaningful: a door that refused everybody would fail them.
 *
 * SEVENTEEN SIBLINGS IN THE SAME FILE STILL ANSWER 401 ON THE IDENTICAL LIMB, every one measured
 * live with a real `Customer` token (`customerlist`, `destroyCustomer`, `getActivePaymentMethods`,
 * `searchProductsByName`, `indexAllPlan`, `get-currency-rates`, `update-currency-rate`,
 * `toggle-currency-status`, `updateStoreLanguage`, `getAvailableLanguages`, `updateCurrencyApi`,
 * `getCurrenciesApi`, `getCurrentLanguageAndCurrency`, `AddCustomer`, `updateStoreOwnerInfo`,
 * `update-customer`, `searchCustomerByName`). They are NOT changed here: the ruling named these two
 * paths, and a sweep keyed on whichever routes somebody happened to be looking at is how this
 * codebase has produced a defect before. The census went to the owner for one decision.
 */
class NonUserTokenIsRefusedWithoutAForcedLogoutTest extends SecurityTestCase
{
    use RefreshDatabase;

    public function test_a_shopper_token_is_refused_403_and_never_401_on_both_paths(): void
    {
        $f = $this->fixture();

        $token = 'Bearer ' . Customer::withoutGlobalScopes()
            ->findOrFail($f['customer']->id)
            ->createToken('ruling')->plainTextToken;

        foreach ($this->paths($f) as $name => $uri) {
            $response = $this->withHeader('Authorization', $token)->getJson($uri);

            $this->assertNotSame(401, $response->getStatusCode(),
                $name . ' answered 401 to an authenticated shopper token, which force-clears the '
                . 'shipped app\'s session and signs a real merchant out mid-task');
            $this->assertSame(403, $response->getStatusCode(), $name . ' is not refusing with 403');
            $this->assertSame(0, (int) $response->json('status'),
                $name . ' kept its 403 but stopped marking the body refused');

            /* THE BODY IS UNCHANGED IN KIND — `status`, `message`, `data.message` — because three
               shipped suites read that shape. Only the code and the sentence moved. */
            $this->assertSame('fail', $response->json('message'));
            $this->assertIsString($response->json('data.message'));
            $this->assertNotEmpty($response->json('data.message'));
        }
    }

    public function test_a_delivery_driver_token_is_refused_403_and_never_401_on_both_paths(): void
    {
        /* A `Customer` probe alone cannot test this limb's shape: CLAUDE.md records that a driver
           token passes `custom.auth` into the `deliveryboy` guard, which is a different null-`web`
           path to the same branch. */
        $f = $this->fixture();

        $token = 'Bearer ' . $f['driver']->createToken('ruling')->plainTextToken;

        foreach ($this->paths($f) as $name => $uri) {
            $response = $this->withHeader('Authorization', $token)->getJson($uri);

            $this->assertNotSame(401, $response->getStatusCode(),
                $name . ' answered 401 to an authenticated driver token');
            $this->assertSame(403, $response->getStatusCode());
            $this->assertSame(0, (int) $response->json('status'));
        }
    }

    /**
     * THE HALF THAT MUST NOT MOVE: no token is still 401, from `custom.auth`.
     *
     * `withHeader()` persists on the TestCase, so this case sends no header at all rather than
     * flushing one — a probe written the other way measured the shopper twice and read the second
     * reading as the anonymous answer.
     */
    public function test_a_request_with_no_token_still_gets_the_middlewares_401(): void
    {
        $f = $this->fixture();

        foreach ($this->paths($f) as $name => $uri) {
            $response = $this->getJson($uri);

            $this->assertSame(401, $response->getStatusCode(),
                $name . ' stopped answering 401 for a request with NO token. That 401 is '
                . '`custom.auth`\'s and it is correct: a client whose token is gone SHOULD be '
                . 'signed out, and this slice must not have narrowed the middleware');
        }
    }

    /**
     * THE RULING'S STOP-AND-REPORT CONDITION, AND THE POSITIVE CONTROL IN ONE CASE.
     *
     * If a merchant token could reach the limb at all, this change would be hiding a far more
     * serious finding behind a status code. It cannot: a `User` token lands in the `web` guard.
     */
    public function test_a_permitted_merchant_is_admitted_past_the_limb_on_both_paths(): void
    {
        $f = $this->fixture();

        $merchant = User::findOrFail($f['merchant']->id);
        $token = 'Bearer ' . $merchant->createToken('ruling')->plainTextToken;

        foreach ($this->paths($f) as $name => $uri) {
            $response = $this->withHeader('Authorization', $token)->getJson($uri);

            $this->assertNotSame(401, $response->getStatusCode(),
                $name . ' answers 401 to a MERCHANT token — that is a different and much more '
                . 'serious finding than the one this slice fixes');
            $this->assertSame(200, $response->getStatusCode(),
                $name . ' refused a permitted merchant, so the four refusals above would be '
                . 'satisfied by a door that refuses everyone');
            $this->assertSame(1, (int) $response->json('status'),
                $name . ' refused a permitted merchant in the body: '
                . (string) $response->json('data.message'));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Fixtures
    |--------------------------------------------------------------------------
    */

    /** @return array{merchant: User, store: Store, customer: Customer, driver: DeliveryBoy} */
    private function fixture(): array
    {
        [$merchant, $store] = $this->makeTenant();

        /* `Top_orders` asks `Manage Order`/`Show Order` through a helper with NO owner limb, and
           `getCustomerOrdersApi` asks `Manage Customer`, so the merchant is granted all three or
           the "admitted" case would measure a permission refusal instead of the limb. */
        foreach (['Manage Order', 'Show Order', 'Manage Customer'] as $name) {
            $this->grantPermission(User::findOrFail($merchant->id), $name);
        }

        $customerId = DB::table('customers')->insertGetId([
            'first_name' => 'Ruling', 'last_name' => 'Shopper',
            'email' => 'ruling-' . $this->uniqueFixtureRef() . '@example.test',
            'password' => bcrypt('secret'),
            'store_id' => $store->id,
            'created_by' => $store->created_by,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [
            'merchant' => User::findOrFail($merchant->id),
            'store' => $store,
            /* `Customer` IS in `scoped_models` and really filters, so a plain `find()` would answer
               against whichever tenant happens to be resolved rather than against the table. */
            'customer' => Customer::withoutGlobalScopes()->findOrFail($customerId),
            'driver' => DeliveryBoy::forceCreate([
                'name' => 'Driver',
                'email' => 'driver-' . $this->uniqueFixtureRef() . '@example.test',
                'password' => bcrypt('secret'),
                'store_id' => $store->id,
                /* `delivery_boys.created_by` is NOT NULL with no model default. */
                'created_by' => $store->created_by,
            ]),
        ];
    }

    /** @return array<string, string> */
    private function paths(array $f): array
    {
        return [
            'api/admin/Top_orders' => '/api/admin/Top_orders?store_id=' . $f['store']->id,
            'api/admin/customer/orders' => '/api/admin/customer/orders?store_id=' . $f['store']->id
                . '&id=' . $f['customer']->id,
        ];
    }
}
