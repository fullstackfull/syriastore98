<?php

namespace Tests\Feature\Marketing;

use App\Models\Customer;
use App\Support\Referrals\ReferralProgramme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-005` — THE SHOPPER'S END OF THE REFERRAL JOURNEY, OVER HTTP.
 * =================================================================================================
 *
 * Three doors, in the order a real shopper meets them:
 *
 *   1. a referred friend opens `{slug}/register/{code}` and the code reaches the form;
 *   2. they submit the form and the attribution is written -- or refused;
 *   3. the referrer opens their account page and sees their link and what it has earned.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THESE CASES ARE DRIVEN OVER HTTP AND NOT AGAINST THE SERVICE
 * -------------------------------------------------------------------------------------------------
 *
 * `ReferralProgrammeServiceTest` asserts the predicates. What it cannot see is whether anything
 * CALLS them, and this journey had three separate places where the right answer was computed and
 * then lost:
 *
 *   - the registration form gated its hidden `ref_code` field on `module_is_active()`, which depends
 *     on the store owner's PLAN -- so on most stores the resolved code was dropped at the form,
 *     after the link had worked;
 *   - `linkFor()` named route parameters the route does not have, so Laravel appended them as a
 *     query string to a URL with no store segment and every generated link was dead;
 *   - the account page never rendered a referral panel at all.
 *
 * None of those is visible to a service-level test. A rendered page is the only instrument.
 *
 * -------------------------------------------------------------------------------------------------
 * THE GUARD THE STOREFRONT MAKES EASY TO GET WRONG
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md: `actingAs($customer, 'customers')` makes `customers` the DEFAULT guard, which hides
 * the very defect class this journey is about -- a storefront handler must take its store from the
 * route and its customer from the `customers` session, never from `auth()->user()`. So every
 * authenticated case here uses `asAShopper()`, which signs the shopper in and then puts the default
 * guard back to `web` with nobody in it, i.e. the real condition of a storefront request.
 */
final class ReferralShopperJourneyTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);

        $this->requireTable('affiliate_settings');
        $this->requireTable('affiliate_transactions');
    }

    private function asAShopper(Customer $customer): self
    {
        $this->actingAs($customer, 'customers');
        $this->app['auth']->shouldUse('web');

        return $this;
    }

    private function rule($store, float $percentage, int $enabled = 1): void
    {
        DB::table('affiliate_settings')->insert([
            'percentage' => $percentage,
            'minimum_threshold_amount' => 0,
            'is_enable' => $enabled,
            'store_id' => $store->id,
            'created_by' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function shopper($store, int $code = 0, int $usedCode = 0, float $balance = 0.0): Customer
    {
        return Customer::withoutGlobalScopes()->forceCreate([
            'first_name' => 'Shopper',
            'last_name' => 'Referral',
            'email' => 'ref-' . uniqid('', true) . '@example.test',
            'password' => bcrypt('placeholder-password-for-tests-only'),
            'store_id' => $store->id,
            'created_by' => 1,
            'status' => 1,
            'register_type' => 'email',
            'affiliate_code' => $code,
            'used_affiliate_code' => $usedCode,
            'commission_amount' => $balance,
        ]);
    }

    private function registrationBody(array $overrides = []): array
    {
        $password = 'placeholder-password-for-tests-only';

        return $overrides + [
            'first_name' => 'New',
            'last_name' => 'Friend',
            'email' => 'friend-' . uniqid('', true) . '@example.test',
            'password' => $password,
            'password_confirmation' => $password,
        ];
    }

    private function newestCustomer($store): ?Customer
    {
        return Customer::withoutGlobalScopes()
            ->where('store_id', $store->id)
            ->orderByDesc('id')
            ->first();
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 1. The link arrives
     * ---------------------------------------------------------------------------------------------
     */

    public function test_a_referral_link_reaches_the_registration_form_with_the_code(): void
    {
        [, $store] = $this->makeTenant();
        $this->rule($store, 10.0);
        $referrer = $this->shopper($store, 100001);

        $link = ReferralProgramme::linkFor((string) $store->slug, 100001);

        $response = $this->get($link);

        $response->assertStatus(200);

        $response->assertSee('name="ref_code"', false);
        $response->assertSee('value="100001"', false);
    }

    public function test_the_form_carries_the_code_even_where_the_vendored_module_is_outside_the_plan(): void
    {
        /*
         * THE DEFECT. The hidden field read `@if (isset($ref) && module_is_active('ProductAffiliate'))`
         * and `module_is_active()` answers from the store owner's PLAN. No test in this suite
         * inserts an `add_on_managers` row, so the module is INACTIVE here -- which is also the
         * commonest production state -- and the field was therefore never rendered. The code was
         * resolved against the store and then thrown away at the form.
         *
         * THE PREMISE IS ASSERTED, because if the module were active this case would pass against
         * the unfixed markup.
         */
        $this->assertFalse(module_is_active('ProductAffiliate'),
            'the module is active in this environment, so this case cannot see the defect it pins');

        [, $store] = $this->makeTenant();
        $this->rule($store, 10.0);
        $this->shopper($store, 100002);

        $this->get('/' . $store->slug . '/register/100002')
            ->assertStatus(200)
            ->assertSee('name="ref_code"', false)
            ->assertSee('value="100002"', false);
    }

    public function test_a_code_from_another_store_never_reaches_the_form(): void
    {
        [, $store] = $this->makeTenant();
        [, $other] = $this->makeTenant();

        $this->rule($store, 10.0);
        $this->rule($other, 10.0);

        $this->shopper($other, 100003);

        $response = $this->get('/' . $store->slug . '/register/100003');

        $response->assertStatus(200);
        $response->assertDontSee('value="100003"', false);
        $response->assertDontSee('name="ref_code"', false);
    }

    public function test_a_junk_code_in_the_path_renders_the_plain_form_rather_than_redirecting(): void
    {
        [, $store] = $this->makeTenant();
        $this->rule($store, 10.0);

        foreach (['999999', 'abc', '0', '1e5'] as $junk) {
            $response = $this->get('/' . $store->slug . '/register/' . $junk);

            $response->assertStatus(200);
            $response->assertDontSee('name="ref_code"', false);
        }
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 2. The attribution is written
     * ---------------------------------------------------------------------------------------------
     */

    public function test_registering_through_a_link_records_the_referrer(): void
    {
        [, $store] = $this->makeTenant();
        $this->rule($store, 10.0);
        $this->shopper($store, 100004);

        $this->post('/' . $store->slug . '/register-data', $this->registrationBody(['ref_code' => '100004']));

        $friend = $this->newestCustomer($store);

        $this->assertNotNull($friend);
        $this->assertSame(100004, (int) $friend->used_affiliate_code,
            'the attribution must be written at sign-up, which is the only moment it is offered');
    }

    public function test_registering_with_another_stores_code_records_no_referrer(): void
    {
        [, $store] = $this->makeTenant();
        [, $other] = $this->makeTenant();

        $this->rule($store, 10.0);
        $this->shopper($other, 100005);

        $this->post('/' . $store->slug . '/register-data', $this->registrationBody(['ref_code' => '100005']));

        $friend = $this->newestCustomer($store);

        $this->assertNotNull($friend, 'the account must still be created; only the referral is dropped');
        $this->assertSame(0, (int) $friend->used_affiliate_code,
            'THE DEFECT: `$request->ref_code` was written straight into the column with no store '
            . 'predicate, so another merchant\'s shopper became this shopper\'s referrer for ever, '
            . 'where the grant-time predicate can never pay it');
    }

    public function test_registering_with_a_code_that_names_nobody_records_no_referrer(): void
    {
        [, $store] = $this->makeTenant();
        $this->rule($store, 10.0);

        $this->post('/' . $store->slug . '/register-data', $this->registrationBody(['ref_code' => '424242']));

        $friend = $this->newestCustomer($store);

        $this->assertNotNull($friend);
        $this->assertSame(0, (int) $friend->used_affiliate_code);
    }

    public function test_registering_with_no_code_writes_a_zero_and_never_an_empty_string(): void
    {
        /*
         * THE COLUMN IS AN `integer` AND THE OLD WRITE WAS `$request->ref_code ?? ''`. That empty
         * string survives only because `config('database.connections.mysql.strict')` is false; in
         * strict mode every referral-less registration is error 1366. Asserted as a raw read,
         * because an Eloquent cast would hide the stored value.
         */
        [, $store] = $this->makeTenant();
        $this->rule($store, 10.0);

        $this->post('/' . $store->slug . '/register-data', $this->registrationBody());

        $friend = $this->newestCustomer($store);
        $this->assertNotNull($friend);

        $stored = DB::table('customers')->where('id', $friend->id)->value('used_affiliate_code');

        $this->assertSame(0, (int) $stored);
        $this->assertNotSame('', $stored);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * 3. The referrer sees their link
     * ---------------------------------------------------------------------------------------------
     */

    public function test_the_account_page_shows_the_link_and_what_it_has_earned(): void
    {
        [, $store] = $this->makeTenant();
        $this->rule($store, 10.0);

        $referrer = $this->shopper($store, 100006, balance: 4.0);

        $this->shopper($store, usedCode: 100006);
        $this->shopper($store, usedCode: 100006);

        DB::table('affiliate_transactions')->insert([
            'company_id' => 1,
            'order_id' => 55001,
            'product_order_id' => 55001,
            'final_price' => 100.0,
            'commission' => 10.0,
            'affiliate_code' => 100006,
            'store_id' => $store->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->asAShopper($referrer)->get('/' . $store->slug . '/my-account');

        $response->assertStatus(200);
        $response->assertSee('Refer a friend');
        $response->assertSee('100006');
        $response->assertSee('/' . $store->slug . '/register/100006', false);

        // Two friends, one rewarded order. The figures are the service's, so this asserts that the
        // page shows them rather than re-deriving them.
        $response->assertSee('Friends who signed up');
        $response->assertSee('Orders you have earned on');
        $response->assertSee('Earned in total');
    }

    public function test_a_shopper_with_no_code_is_issued_one_by_opening_their_account_page(): void
    {
        /*
         * POLICY DECISION 1. Registration-time issuance is gated on the module, i.e. on the plan, so
         * every shopper who registered while it was outside the plan has no code for ever -- and a
         * merchant who upgrades would find their existing customers unable to refer anybody.
         */
        [, $store] = $this->makeTenant();
        $this->rule($store, 10.0);

        $referrer = $this->shopper($store);

        $this->assertSame(0, (int) $referrer->affiliate_code);

        $this->asAShopper($referrer)->get('/' . $store->slug . '/my-account')->assertStatus(200);

        $issued = (int) $referrer->fresh()->affiliate_code;

        $this->assertGreaterThan(0, $issued, 'the panel must issue a code on demand');
        $this->assertGreaterThanOrEqual(100000, $issued);
    }

    public function test_no_panel_and_no_code_where_the_store_has_no_programme(): void
    {
        [, $store] = $this->makeTenant();

        $referrer = $this->shopper($store);

        $response = $this->asAShopper($referrer)->get('/' . $store->slug . '/my-account');

        $response->assertStatus(200);
        $response->assertDontSee('Refer a friend');

        $this->assertSame(0, (int) $referrer->fresh()->affiliate_code,
            'no code may be issued for a programme that rewards nobody');
    }

    public function test_no_panel_where_the_rule_is_switched_off(): void
    {
        [, $store] = $this->makeTenant();
        $this->rule($store, 10.0, enabled: 0);

        $referrer = $this->shopper($store, 100007);

        $this->asAShopper($referrer)
            ->get('/' . $store->slug . '/my-account')
            ->assertStatus(200)
            ->assertDontSee('Refer a friend');
    }

    public function test_one_shoppers_account_page_never_shows_another_shoppers_link(): void
    {
        [, $store] = $this->makeTenant();
        $this->rule($store, 10.0);

        $mine = $this->shopper($store, 100008);
        $theirs = $this->shopper($store, 100009);

        $response = $this->asAShopper($mine)->get('/' . $store->slug . '/my-account');

        $response->assertSee('100008');
        $response->assertDontSee('100009');
    }

    public function test_the_panel_renders_in_arabic_and_right_to_left(): void
    {
        /*
         * THE STOREFRONT'S LOCALE LADDER IS NOT THE PANEL'S, AND THE FIRST VERSION OF THIS CASE
         * DROVE THE WRONG ONE. It set `withSession(['LANGUAGE' => 'ar'])`, which is the merchant
         * admin's instrument (`SetLocate`); a storefront request goes through `ThemeLanguage`, whose
         * ladder is an addressed locale, then the `LANGUAGE` COOKIE, then the signed-in user, then
         * `stores.default_language`. The session key is nowhere in it, so the page came back
         * `lang="en"` and the case failed against correct markup.
         *
         * THE STORE'S OWN DEFAULT IS USED HERE because it is the condition a real Arabic shop is in
         * -- its shoppers are served Arabic without choosing it -- and because it drives the same
         * `App::setLocale()` the cookie arm does.
         *
         * THE EXPECTED STRINGS ARE LITERALS rather than `__()` at assertion time: the locale leaks
         * between requests, so `__()` in a test body answers in whichever one is current and an
         * assertion built that way passes against an untranslated page.
         */
        [, $store] = $this->makeTenant();
        $store->default_language = 'ar';
        $store->save();

        $this->rule($store, 10.0);

        $referrer = $this->shopper($store, 100010);

        $response = $this->asAShopper($referrer)->get('/' . $store->slug . '/my-account');

        $response->assertStatus(200);
        $response->assertSee('dir="rtl"', false);
        /*
         * THE TERMINOLOGY IS `إحالة` THROUGHOUT -- product strings, the panel heading and the
         * bilingual guide article. The first draft of this case asserted `دعوة صديق` ("invite a
         * friend"), which is good Arabic and is not what the product says; the article had been
         * written with that word and the 37 shipped keys with the other, so the test caught a
         * TERMINOLOGY split between the documentation and the screen rather than a rendering fault.
         * The article was aligned to the keys, since those are what a shopper reads.
         */
        $response->assertSee('أحِل صديقاً');
        $response->assertSee('رمزك');
        $response->assertDontSee('Refer a friend');
    }
}
