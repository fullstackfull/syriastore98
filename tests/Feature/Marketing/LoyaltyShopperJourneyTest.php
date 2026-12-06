<?php

namespace Tests\Feature\Marketing;

use App\Models\Customer;
use App\Support\Loyalty\LoyaltyLedger;
use App\Support\Loyalty\LoyaltyProgramme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-005` — THE SHOPPER'S END OF THE LOYALTY JOURNEY, OVER HTTP.
 * =================================================================================================
 *
 * Three things a shopper has to be able to do, and none of them existed:
 *
 *   1. see how many points they have and what those are worth;
 *   2. read the history behind the number -- «سجل حركات», the requirement's own words;
 *   3. spend them.
 *
 * -------------------------------------------------------------------------------------------------
 * `asAShopper()` AND NOT `actingAs(..., 'customers')`
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md: `actingAs($customer, 'customers')` makes `customers` the DEFAULT guard, which hides the
 * defect class this whole journey sits in -- a storefront handler must take its store from the route
 * and its customer from the `customers` session, never from `auth()->user()`. Every case here signs
 * the shopper in and then puts the default guard back to `web` with nobody in it, which is the real
 * condition of a storefront request.
 *
 * -------------------------------------------------------------------------------------------------
 * AND THE SPEND DOOR IS DRILLED AS A MONEY DOOR
 * -------------------------------------------------------------------------------------------------
 *
 * `POST {slug}/loyalty/redeem` debits a balance and issues a discount code. So: a guest is refused;
 * a shopper of another store cannot spend this store's points; a second press spends nothing; and a
 * press made after the merchant switched the programme off redeems nothing, because the entitlement
 * is re-asked at write time rather than inherited from the rendered button.
 */
final class LoyaltyShopperJourneyTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->requireTable('loyalty_point_transactions');
    }

    private function asAShopper(Customer $customer): self
    {
        $this->actingAs($customer, 'customers');
        $this->app['auth']->shouldUse('web');

        return $this;
    }

    private function programme($store, array $overrides = []): LoyaltyProgramme
    {
        $values = $overrides + [
            'enabled' => true,
            'pointsPerUnit' => 1.0,
            'pointValue' => 0.01,
            'minRedeemPoints' => 100,
            'maxOrderSharePercent' => 50,
            'couponDays' => 90,
        ];

        return LoyaltyProgramme::saveFor(
            (int) $store->id,
            1,
            (bool) $values['enabled'],
            (float) $values['pointsPerUnit'],
            (float) $values['pointValue'],
            (int) $values['minRedeemPoints'],
            (int) $values['maxOrderSharePercent'],
            (int) $values['couponDays'],
        );
    }

    private function shopper($store): Customer
    {
        return Customer::withoutGlobalScopes()->forceCreate([
            'first_name' => 'Shopper',
            'last_name' => 'Points',
            'email' => 'pts-' . uniqid('', true) . '@example.test',
            'password' => bcrypt('placeholder-password-for-tests-only'),
            'store_id' => $store->id,
            'created_by' => 1,
            'status' => 1,
            'register_type' => 'email',
        ]);
    }

    private function credit($store, Customer $shopper, float $amount, int $orderId): void
    {
        LoyaltyProgramme::earnForOrder((int) $store->id, (int) $shopper->id, $orderId, $amount);
    }

    private function account($store): string
    {
        return '/' . $store->slug . '/my-account';
    }

    private function redeemUri($store): string
    {
        return '/' . $store->slug . '/loyalty/redeem';
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * Premises
     * ---------------------------------------------------------------------------------------------
     */

    public function test_premise_the_spend_door_exists_and_carries_the_customer_guard(): void
    {
        $this->assertTrue(Route::has('loyalty.redeem'));

        $route = Route::getRoutes()->getByName('loyalty.redeem');

        $this->assertContains('POST', $route->methods(), 'a door that spends a balance must not be a GET');
        $this->assertContains('auth:customers', $route->gatherMiddleware(),
            'this file\'s own neighbour records that only the `my-account` resource was ever inside '
            . '`auth:customers` and every other account route sat outside it, which was the largest '
            . 'single finding of that pass. A points-spending door must not repeat it.');
    }

    public function test_premise_the_programme_can_operate_in_this_suite(): void
    {
        $this->assertTrue(LoyaltyProgramme::substrateAvailable());
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 1 and 2. The panel and the history
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_account_page_shows_the_balance_what_it_is_worth_and_the_history(): void
    {
        [, $store] = $this->makeTenant();
        $this->programme($store, ['pointValue' => 0.05]);
        $shopper = $this->shopper($store);

        $this->credit($store, $shopper, 300.0, 91001);
        $this->credit($store, $shopper, 100.0, 91002);

        $response = $this->asAShopper($shopper)->get($this->account($store));

        $response->assertOk();
        $response->assertSee('Your points');
        $response->assertSee('400.00');
        $response->assertSee('Your points history');
        $response->assertSee('Earned on an order');
        $response->assertSee('#91001', false);
        $response->assertSee('#91002', false);

        // 400 points at 0.05 is 20.00.
        $response->assertSee('20.00');
    }

    public function test_no_panel_where_the_store_has_no_programme(): void
    {
        [, $store] = $this->makeTenant();
        $shopper = $this->shopper($store);

        $this->asAShopper($shopper)->get($this->account($store))
            ->assertOk()
            ->assertDontSee('Your points');
    }

    public function test_no_panel_where_the_programme_was_switched_off(): void
    {
        [, $store] = $this->makeTenant();
        $this->programme($store);
        $shopper = $this->shopper($store);
        $this->credit($store, $shopper, 500.0, 91003);

        $this->programme($store, ['enabled' => false]);

        $this->asAShopper($shopper)->get($this->account($store))
            ->assertOk()
            ->assertDontSee('Your points');
    }

    public function test_a_shopper_below_the_floor_is_told_the_number_rather_than_shown_a_dead_button(): void
    {
        [, $store] = $this->makeTenant();
        $this->programme($store, ['minRedeemPoints' => 500]);
        $shopper = $this->shopper($store);
        $this->credit($store, $shopper, 120.0, 91004);

        $response = $this->asAShopper($shopper)->get($this->account($store));

        $response->assertOk();
        $response->assertSee('120.00');
        $response->assertSee('You need 500 points before you can turn them into a discount code.');
        $response->assertDontSee('Turn my points into a discount code');
    }

    public function test_one_shoppers_panel_never_shows_another_shoppers_points(): void
    {
        [, $store] = $this->makeTenant();
        $this->programme($store);

        $mine = $this->shopper($store);
        $theirs = $this->shopper($store);

        $this->credit($store, $mine, 111.0, 91005);
        $this->credit($store, $theirs, 777.0, 91006);

        $response = $this->asAShopper($mine)->get($this->account($store));

        $response->assertSee('111.00');
        $response->assertDontSee('777.00');
        $response->assertDontSee('#91006', false);
    }

    public function test_the_panel_renders_in_arabic_and_right_to_left(): void
    {
        /*
         * THE STOREFRONT LADDER IS `ThemeLanguage`'s, not `SetLocate`'s -- an addressed locale, then
         * the `LANGUAGE` cookie, then the signed-in user, then `stores.default_language`. The
         * session key the merchant admin uses is nowhere in it. The expected strings are literals,
         * because the locale leaks between requests and `__()` at assertion time answers in
         * whichever one is current.
         */
        [, $store] = $this->makeTenant();
        $store->default_language = 'ar';
        $store->save();

        $this->programme($store);
        $shopper = $this->shopper($store);
        $this->credit($store, $shopper, 500.0, 91007);

        $response = $this->asAShopper($shopper)->get($this->account($store));

        $response->assertOk();
        $response->assertSee('dir="rtl"', false);
        $response->assertSee('نقاطك');
        $response->assertSee('سجل حركات نقاطك');
        $response->assertSee('حوّل نقاطي إلى رمز خصم');
        $response->assertDontSee('Your points history');
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 3. Spending them
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_shopper_above_the_floor_spends_their_points_for_a_code(): void
    {
        [, $store] = $this->makeTenant();
        $this->programme($store, ['minRedeemPoints' => 100, 'pointValue' => 0.05]);
        $shopper = $this->shopper($store);
        $this->credit($store, $shopper, 400.0, 91008);

        $response = $this->asAShopper($shopper)->post($this->redeemUri($store));

        $this->assertTrue($response->isRedirect());
        $this->assertNull(session('error'), 'the redemption was refused: ' . (string) session('error'));

        $coupon = DB::table('coupons')->where('store_id', $store->id)->first();

        $this->assertNotNull($coupon, 'no discount code was issued');
        $this->assertSame(20.0, (float) $coupon->discount_amount);

        $this->assertStringContainsString((string) $coupon->coupon_code, (string) session('success'),
            'the shopper has to be TOLD the code, or the redemption is money they cannot find');

        $this->assertSame(0.0, LoyaltyProgramme::balanceFor((int) $store->id, (int) $shopper->id));
    }

    public function test_a_guest_cannot_spend_anybodys_points(): void
    {
        [, $store] = $this->makeTenant();
        $this->programme($store, ['minRedeemPoints' => 1]);
        $shopper = $this->shopper($store);
        $this->credit($store, $shopper, 500.0, 91009);

        $this->assertTrue($this->post($this->redeemUri($store))->isRedirect());

        $this->assertSame(0, DB::table('coupons')->where('store_id', $store->id)->count());
        $this->assertSame(500.0, LoyaltyProgramme::balanceFor((int) $store->id, (int) $shopper->id));
    }

    public function test_a_shopper_of_another_store_cannot_spend_this_stores_points(): void
    {
        [, $store] = $this->makeTenant();
        [, $other] = $this->makeTenant();

        $this->programme($store, ['minRedeemPoints' => 1]);
        $this->programme($other, ['minRedeemPoints' => 1]);

        $outsider = $this->shopper($other);
        $this->credit($other, $outsider, 500.0, 91010);

        session()->forget('error');

        $this->asAShopper($outsider)->post($this->redeemUri($store));

        $this->assertSame(0, DB::table('coupons')->where('store_id', $store->id)->count(),
            'a shopper bound to another store issued a coupon in this one');
        $this->assertSame(500.0, LoyaltyProgramme::balanceFor((int) $other->id, (int) $outsider->id),
            'and their own balance was not touched either');

        /*
         * AND THE REFUSAL MUST BE THE RIGHT REFUSAL, which is what distinguishes
         * `shopper($store)` from a bare `auth('customers')->user()` presence test. Both keep the
         * money safe here -- every read states the store, so an outsider's balance in THIS store is
         * zero either way -- so the money assertions above cannot tell them apart, and the mutation
         * `25. the spend door trusts a presence test` SURVIVED until this assertion existed.
         *
         * The difference is what the shopper is told. The presence test resolves the outsider as
         * this store's customer and answers "you need 1 points", or "this shop is not giving out
         * loyalty rewards" -- both false statements about a shop they do not belong to. The
         * store-bound resolution refuses them as not signed in to THIS shop, which is the truth.
         */
        $this->assertStringContainsString('login', (string) session('error'),
            'an outsider was given a points answer about a shop they are not a customer of, which '
            . 'means the door resolved them as its own shopper');
    }

    public function test_a_shopper_can_still_be_refused_for_the_right_reason_in_their_own_store(): void
    {
        /*
         * THE POSITIVE CONTROL for the assertion above: in their OWN store the same shopper gets the
         * points refusal and not the login one, so that assertion is measuring the resolution and
         * not an unconditional message.
         */
        [, $store] = $this->makeTenant();
        $this->programme($store, ['minRedeemPoints' => 1000]);

        $shopper = $this->shopper($store);

        session()->forget('error');

        $this->asAShopper($shopper)->post($this->redeemUri($store));

        $this->assertStringNotContainsString('login', (string) session('error'));
        $this->assertStringContainsString('1000', (string) session('error'));
    }

    public function test_pressing_the_button_twice_spends_the_balance_once(): void
    {
        [, $store] = $this->makeTenant();
        $this->programme($store, ['minRedeemPoints' => 1]);
        $shopper = $this->shopper($store);
        $this->credit($store, $shopper, 200.0, 91011);

        $this->asAShopper($shopper)->post($this->redeemUri($store));

        session()->forget('error');

        $this->asAShopper($shopper)->post($this->redeemUri($store));

        $this->assertSame(1, DB::table('coupons')->where('store_id', $store->id)->count());
        $this->assertNotNull(session('error'), 'the second press must say why nothing happened');
    }

    public function test_a_press_after_the_merchant_switched_the_programme_off_redeems_nothing(): void
    {
        /*
         * THE BUTTON IS NOT THE CONTROL. The panel was rendered while the programme was live; the
         * entitlement is re-asked at write time, so the press finds a programme that pays nobody.
         */
        [, $store] = $this->makeTenant();
        $this->programme($store, ['minRedeemPoints' => 1]);
        $shopper = $this->shopper($store);
        $this->credit($store, $shopper, 500.0, 91012);

        $this->asAShopper($shopper)->get($this->account($store))
            ->assertSee('Turn my points into a discount code');

        $this->programme($store, ['enabled' => false]);

        session()->forget('error');

        $this->asAShopper($shopper)->post($this->redeemUri($store));

        $this->assertSame(0, DB::table('coupons')->where('store_id', $store->id)->count());
        $this->assertNotNull(session('error'));

        /*
         * AND THE BALANCE IS INTACT. A refusal that debited anyway would be the worst outcome
         * available: points destroyed for no code.
         */
        $this->assertSame(500.0, (float) DB::table('loyalty_point_transactions')
            ->where('store_id', $store->id)
            ->where('customer_id', $shopper->id)
            ->sum('points_delta'));
    }

    public function test_a_shopper_below_the_floor_who_posts_anyway_is_refused_with_the_number(): void
    {
        [, $store] = $this->makeTenant();
        $this->programme($store, ['minRedeemPoints' => 1000]);
        $shopper = $this->shopper($store);
        $this->credit($store, $shopper, 10.0, 91013);

        session()->forget('error');

        $this->asAShopper($shopper)->post($this->redeemUri($store));

        $this->assertSame(0, DB::table('coupons')->where('store_id', $store->id)->count());
        $this->assertStringContainsString('1000', (string) session('error'),
            'a refusal on a points screen that does not name the number is indistinguishable from a '
            . 'bug to the person whose points they are');
    }

    public function test_the_redemption_appears_in_the_history_the_shopper_can_read(): void
    {
        [, $store] = $this->makeTenant();
        $this->programme($store, ['minRedeemPoints' => 1]);
        $shopper = $this->shopper($store);
        $this->credit($store, $shopper, 250.0, 91014);

        $this->asAShopper($shopper)->post($this->redeemUri($store));

        $response = $this->asAShopper($shopper)->get($this->account($store));

        $response->assertOk();
        $response->assertSee('Turned into a discount code');
        $response->assertSee('-250.00');

        $rows = LoyaltyProgramme::historyFor((int) $store->id, (int) $shopper->id);

        $this->assertCount(2, $rows);
        $this->assertSame(LoyaltyLedger::REDEEM, $rows[0]->kind, 'newest first');
        $this->assertSame(LoyaltyLedger::EARN, $rows[1]->kind);
    }
}
