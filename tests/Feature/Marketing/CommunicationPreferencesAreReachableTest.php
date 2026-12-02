<?php

namespace Tests\Feature\Marketing;

use App\Models\Customer;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-009`(d) — THE ONLY PAGE THAT CAN RECORD A MARKETING GRANT HAD NO LINK ANYWHERE.
 * =================================================================================================
 *
 * `{storeSlug}/communication-preferences` is, in the words of the requirement row, *"the ONLY
 * first-party surface that can record a shopper's marketing GRANT"* — the unsubscribe token beside
 * it can only WITHDRAW the one contact it was issued for. The page is routed, gated by the customer
 * session, tested by `CommunicationPreferencesTest` and translated. Measured 2026-12-02: **no view,
 * theme or partial in the repository linked to it**, so a shopper could reach it only by typing the
 * URL. A consent surface nobody can navigate to is not a consent surface.
 *
 * THIS CHANGES WHAT A SHOPPER CAN RECORD, NOT WHAT ANY SENDER DOES. `D8` enforcement is off by
 * owner decision and nothing here turns it on; no consent rule, default or audience is invented.
 * The link is a link.
 *
 * -------------------------------------------------------------------------------------------------
 * THREE DECISIONS, AND THE FIRST ONE IS THE ONLY INTERESTING ONE
 * -------------------------------------------------------------------------------------------------
 *
 * 1. IT IS NOT BEHIND A THEME SETTING, UNLIKE EVERY SIBLING IN THAT SIDEBAR — and that is the
 *    decision, not an oversight. The other six items are each gated on an
 *    `account_tab_<x>_status` flag with their label in `account_tab_<x>_title`, so a new item in
 *    that shape would need new settings in three themes' default data AND a row in every store's
 *    existing settings. Stores created before the feature have no such row, so the flag would read
 *    as OFF and **the link would still be unreachable for every existing store** — the defect
 *    re-created by the mechanism meant to fix it. The label therefore comes from `__()`, the same
 *    string the page's own `<title>` uses, which is already translated.
 *
 * 2. ONLY FOR A SIGNED-IN SHOPPER. The route is behind `EnsureCustomerAuthenticated`, so offering
 *    the link to a visitor would offer a redirect to a login page. The `Log out` item beside it
 *    already reads `auth('customers')->user()` for the same reason.
 *
 * 3. THE SIDEBAR PARTIAL IS RENDERED DIRECTLY HERE, not reached through a storefront page. There
 *    is exactly ONE copy of it — measured: no theme overrides `front_end/common/account-tab`,
 *    unlike the four copies of `front_end/layouts/app` that CLAUDE.md records — so one render
 *    covers every theme, and the assertion is about the partial rather than about whichever page
 *    happens to include it. The route's own reachability is asserted separately by following the
 *    href.
 */
class CommunicationPreferencesAreReachableTest extends SecurityTestCase
{
    use RefreshDatabase;

    /** @return array{0: Store, 1: Customer} */
    private function storeWithShopper(): array
    {
        [, $store] = $this->makeTenant();

        $customer = Customer::forceCreate([
            'first_name' => 'Nour',
            'last_name' => 'Saleh',
            'email' => 'shopper-'.$this->uniqueFixtureRef().'@example.test',
            'password' => bcrypt('x'),
            'store_id' => $store->id,
            'mobile' => '963900000001',
        ]);

        return [$store, $customer->fresh()];
    }

    /**
     * The account sidebar for a store whose settings know the OLD items and nothing newer.
     *
     * THE ORDER ITEM'S TWO FLAGS ARE SET AND NOTHING ELSE IS, which is the fixture's whole point:
     * it is a real store from before this feature, so a `account_tab_preferences_status` flag
     * would be ABSENT here and read as off. That is the state decision 1 above refuses to ship
     * into, and it also gives every negative case a CONTROL — if the sidebar renders the order
     * link, an absence is the gate rather than an empty render.
     */
    private function sidebar(Store $store): string
    {
        return View::make('front_end.common.account-tab', [
            'themeSettings' => [
                'account_tab_status' => '1',
                'account_tab_order_status' => '1',
                'account_tab_order_title' => 'My orders',
            ],
            'store' => $store,
            'slug' => $store->slug,
        ])->render();
    }

    private function asTheShopper(Customer $customer): void
    {
        $this->actingAs($customer, 'customers');

        /*
         * THE DEFAULT GUARD GOES BACK TO `web`, per CLAUDE.md: `actingAs($c, 'customers')` also
         * calls `shouldUse('customers')`, so `auth()->user()` — which `getCurrentStore()` reads —
         * starts answering with the Customer and resolves a tenant for a shopper that production
         * never resolves. Nothing in this partial reads it today; the guard is put back anyway so
         * the fixture is a production shopper rather than a convenient one.
         */
        $this->app['auth']->shouldUse('web');

        $this->assertNull(auth()->user(), 'premise: the default guard holds nobody, as in production');
        $this->assertNotNull(auth('customers')->user(), 'premise: the shopper session is held');
    }

    public function test_the_account_sidebar_links_a_signed_in_shopper_to_their_preferences(): void
    {
        [$store, $customer] = $this->storeWithShopper();

        $this->asTheShopper($customer);

        $html = preg_replace('/\s+/', ' ', $this->sidebar($store));

        $this->assertStringContainsString(route('marketing.preferences.show', $store->slug), $html,
            'the only page a shopper can record a marketing grant on is linked from nowhere, so it '
            .'is reachable only by typing the URL');

        $this->assertStringContainsString(__('Communication preferences'), $html,
            'the link has no label a shopper can read');
    }

    /** A premise for the case above AND the property: an unreachable link is not an offer. */
    public function test_the_link_it_offers_really_opens_the_page(): void
    {
        [$store, $customer] = $this->storeWithShopper();

        $this->asTheShopper($customer);

        $href = route('marketing.preferences.show', $store->slug);

        $response = $this->get($href);

        $response->assertOk();
        $response->assertSee(__('Communication preferences'), false);
    }

    public function test_a_signed_out_visitor_is_not_offered_it(): void
    {
        [$store] = $this->storeWithShopper();

        $html = $this->sidebar($store);

        $this->assertStringNotContainsString(route('marketing.preferences.show', $store->slug), $html,
            'a visitor is offered a link whose route refuses them, which sends them to a login '
            .'page instead of the thing they clicked');

        // And the fixture can see anything at all: the sidebar itself rendered.
        $this->assertStringContainsString(route('order', $store->slug), $html,
            'premise: the sidebar rendered its ordinary items, so the absence above is the gate '
            .'rather than an empty render');
    }

    /**
     * ARABIC RENDERS THE ARABIC WORDS. CLAUDE.md: a missing key makes `__()` return the key, so an
     * Arabic page prints ENGLISH and no test sees it unless something asserts the translated text.
     */
    public function test_the_arabic_sidebar_prints_the_arabic_label(): void
    {
        [$store, $customer] = $this->storeWithShopper();

        $this->asTheShopper($customer);

        app()->setLocale('ar');

        $html = $this->sidebar($store);

        $this->assertStringContainsString('تفضيلات التواصل', $html,
            'the Arabic sidebar printed the English label, so the key is not reaching the catalogue');
        $this->assertStringNotContainsString('Communication preferences', $html,
            'both languages are printed at once, which is what a half-missing key looks like');
    }
}
