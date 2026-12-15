<?php

namespace Tests\Feature\Commerce;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `P04-RET-03` — TWO BUILT, TENANT-SAFE, TESTED SCREENS A SHOPPER COULD NOT REACH.
 * =================================================================================================
 *
 * The directive's rule is that *"a controller, an endpoint, a table or a backend alone is not a
 * finished feature"*. Measured across `resources/`, `themes/`, `public/` and `app/` before this
 * slice: the route names `order.return.list` (the shopper's own returns and exchanges) and
 * `reward.list` (their reward-point history) were referenced by **nothing** — no link, no tab, no
 * redirect — neither had a page route, both answer `response()->json(['html' => ...])` rather than a
 * document, and `front_end/common/account-tab.blade.php` offered Orders, Address, Wishlist, My
 * Account, Support Ticket, Communication preferences and Logout. Both handlers were already
 * correct: `order_return_list()` carries the `P1-ORD-07` customer predicate, the `J41`/`RET-003`
 * exchange reads and the `J330` settlement reads. The journey was missing its entrance.
 *
 * -------------------------------------------------------------------------------------------------
 * AND BOTH FRAGMENTS ASSUMED A PARENT THAT DOES NOT EXIST ON THE STOREFRONT
 * -------------------------------------------------------------------------------------------------
 *
 * Routing a page to them would have shipped a reachable screen that still did not work. Measured,
 * five separate defects, none of which a status-code assertion can see:
 *
 *   1. The pagination controls called `get_order(url)` and `get_reward(url)`. Neither function is
 *      defined anywhere in the repository — those two fragments hold the only occurrences of either
 *      name. Clicking a control raised a ReferenceError.
 *   2. The previous-page URL was computed under `currentPage() < 1`, which is never true, so Back
 *      was dead by arithmetic even with the function supplied.
 *   3. `order-history-tbl`, `d-flex`, `btn-primary`, `me-2`, `continue-btn` and the rest are
 *      defined in `public/css/custom.css` / `rtl-custom.css`, which only the MERCHANT ADMIN layouts
 *      load. The table and both buttons were styled by nothing on the storefront.
 *   4. The row's only control was `<i class="ti ti-eye text-white">` in a button with no text. `ti`
 *      is the Tabler font, which no storefront theme loads, so a shopper saw a blank button and a
 *      screen reader announced "button".
 *   5. `text-right` on the old summary line IS a real Tailwind utility, and the storefront loads the
 *      runtime JIT build that picks up classes on nodes inserted after load — so that one class did
 *      apply, on the wrong side of every Arabic page.
 *
 * So the fragments are ported to the parent that exists rather than given the parent they named:
 * the undefined-function contract is DELETED (anchors inside `.pagination`, which is what the one
 * account fragment that was already reachable does, and which the host intercepts), and the
 * presentation follows `front_end/pages/account.blade.php`'s table.
 *
 * -------------------------------------------------------------------------------------------------
 * HOW THE CASES ARE KEYED
 * -------------------------------------------------------------------------------------------------
 *
 * THE SIDEBAR IS RENDERED DIRECTLY, for the reason `CommunicationPreferencesAreReachableTest`
 * records: there is exactly one copy of that partial, no theme overrides it, and its fixture is a
 * store from BEFORE this feature — the order item's two flags set and nothing newer — so a negative
 * case has a control and an `account_tab_<x>_status` flag this change deliberately does not add
 * would read as off.
 *
 * THE PAGE CASES THEN FOLLOW THE HREF, so "reachable" rests on the real chain rather than on a
 * partial render.
 *
 * THE SOURCE CENSUSES ARE COMMENT-STRIPPED. This file's own subject is a pair of function names,
 * and the ported fragments' docblocks NAME them while explaining that they are gone — which is
 * exactly the census-reads-comments trap CLAUDE.md records being hit eight times. A census that
 * read the comments would be satisfied by the prose about the thing it measures, in both directions.
 */
final class ShopperReturnsNavigationTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    private const RETURN_LIST_FRAGMENT = 'resources/views/front_end/sections/order_return_list.blade.php';

    private const REWARD_LIST_FRAGMENT = 'resources/views/front_end/sections/reward_list.blade.php';

    private const PAGINATION_PARTIAL = 'resources/views/front_end/pages/partials/account-pagination.blade.php';

    private function shopper(Store $store): Customer
    {
        return Customer::forceCreate([
            'first_name' => 'Nour',
            'last_name' => 'Saleh',
            'email' => 'ret03-' . uniqid() . '@example.test',
            'password' => bcrypt('not-a-real-credential'),
            'store_id' => $store->id,
            'status' => 1,
            'register_type' => 'email',
            'billable_id' => $store->created_by,
            'billable_type' => \App\Models\User::class,
        ]);
    }

    private function refundableOrder(Store $store, Customer $owner, string $marker): Order
    {
        return $this->makeOrder($store, [
            'product_order_id' => $marker,
            'customer_id' => $owner->id,
            'is_guest' => 0,
            'delivered_status' => 1,
            'delivery_date' => now()->subDay()->toDateString(),
            'product_price' => 400,
            'delivery_price' => 20,
            'tax_price' => 20,
            'coupon_price' => 0,
            'final_price' => 440,
            'product_json' => json_encode([
                ['product_id' => 777, 'name' => 'Widget', 'variant_id' => 0, 'qty' => 4, 'final_price' => 400],
            ]),
        ]);
    }

    private function seedRefund(Store $store, Order $order): int
    {
        return (int) DB::table('order_refunds')->insertGetId([
            'order_id' => $order->id,
            'store_id' => $store->id,
            'refund_status' => 'Processing',
            'refund_reason' => 'Damaged on arrival',
            'custom_refund_reason' => null,
            'product_refund_id' => json_encode([
                ['product_refund_id' => 777, 'return_price' => 300, 'quantity' => 3],
            ]),
            'product_refund_price' => 300,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * The sidebar as a store that predates this feature renders it: see the class docblock.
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
         * The default guard goes back to `web`, per CLAUDE.md: `actingAs($c, 'customers')` also
         * calls `shouldUse('customers')`, so `auth()->user()` — which `getCurrentStore()` reads —
         * would answer with the Customer and resolve a tenant production never resolves.
         */
        $this->app['auth']->shouldUse('web');

        $this->assertNull(auth()->user(), 'premise: the default guard holds nobody, as in production');
        $this->assertNotNull(auth('customers')->user(), 'premise: the shopper session is held');
    }

    // =============================================================================================
    // 1. THE ENTRANCE
    // =============================================================================================

    public function test_the_account_sidebar_offers_a_signed_in_shopper_both_screens(): void
    {
        [, $store] = $this->makeTenant();
        $this->asTheShopper($this->shopper($store));

        $html = $this->sidebar($store);

        $this->assertStringContainsString(route('returns', $store->slug), $html,
            'the shopper\'s own returns and exchanges list is linked from nowhere, so it is '
            . 'reachable only by typing a URL that did not exist');
        $this->assertStringContainsString(__('Returns and exchanges'), $html,
            'the returns entry has no label a shopper can read');

        $this->assertStringContainsString(route('rewards', $store->slug), $html,
            'the shopper\'s reward-point history is linked from nowhere');
        $this->assertStringContainsString(__('Rewards'), $html,
            'the rewards entry has no label a shopper can read');
    }

    /**
     * BOTH ENTRIES CARRY THE SLUG OF THE STORE THE SIDEBAR IS RENDERING FOR. A link built with no
     * argument would resolve the route's own default and point a shopper at a URL whose required
     * `{storeSlug}` is missing — which is the shape that sends a signed-out shopper to the MERCHANT
     * login, the correction `marketing.preferences.show` records.
     */
    public function test_both_entries_are_store_scoped_urls(): void
    {
        [, $store] = $this->makeTenant();
        $this->asTheShopper($this->shopper($store));

        $html = $this->sidebar($store);

        $this->assertStringContainsString('/' . $store->slug . '/returns', $html);
        $this->assertStringContainsString('/' . $store->slug . '/rewards', $html);
    }

    public function test_a_signed_out_visitor_is_offered_neither(): void
    {
        [, $store] = $this->makeTenant();

        $html = $this->sidebar($store);

        $this->assertStringNotContainsString(route('returns', $store->slug), $html,
            'a visitor is offered a link whose route refuses them, sending them to a login page '
            . 'instead of the thing they clicked');
        $this->assertStringNotContainsString(route('rewards', $store->slug), $html);

        $this->assertStringContainsString(route('order', $store->slug), $html,
            'premise: the sidebar rendered its ordinary items, so the two absences above are the '
            . 'guard rather than an empty render');
    }

    /** CLAUDE.md: a missing key makes `__()` return the key, so an Arabic page prints ENGLISH. */
    public function test_the_arabic_sidebar_prints_the_arabic_labels(): void
    {
        [, $store] = $this->makeTenant();
        $this->asTheShopper($this->shopper($store));

        app()->setLocale('ar');

        $html = $this->sidebar($store);

        $this->assertStringContainsString('المرتجعات والاستبدالات', $html,
            'the Arabic sidebar printed the English label, so the key is not reaching the catalogue');
        $this->assertStringContainsString('المكافآت', $html);
        $this->assertStringNotContainsString('Returns and exchanges', $html,
            'both languages are printed at once, which is what a half-missing key looks like');
        $this->assertStringNotContainsString('>Rewards<', $html);
    }

    // =============================================================================================
    // 2. THE PAGES THE ENTRANCE OPENS
    // =============================================================================================

    /**
     * The real chain: the href the sidebar offers, followed.
     *
     * AND THE ASSERTION THAT MATTERS IS THE FRAGMENT URL, not the status. The panel is filled from
     * the gated fragment route, so a page that renders a heading and names no fragment is a screen
     * whose content never arrives — HTTP 200 with an empty panel, which is exactly the shape
     * CLAUDE.md records a status-code assertion photographing as success.
     */
    public function test_the_returns_page_opens_and_is_wired_to_the_gated_fragment(): void
    {
        [, $store] = $this->makeTenant();
        $this->asTheShopper($this->shopper($store));

        $response = $this->get(route('returns', $store->slug));

        $response->assertOk();
        $response->assertSee(__('Returns and exchanges'), false);
        $this->assertStringContainsString(route('order.return.list', $store->slug),
            (string) $response->getContent(),
            'the page renders a container it never fills: nothing on it names the fragment route');
    }

    public function test_the_rewards_page_opens_and_is_wired_to_the_gated_fragment(): void
    {
        [, $store] = $this->makeTenant();
        $this->asTheShopper($this->shopper($store));

        $response = $this->get(route('rewards', $store->slug));

        $response->assertOk();
        $response->assertSee(__('Rewards'), false);
        $this->assertStringContainsString(route('reward.list', $store->slug),
            (string) $response->getContent(),
            'the page renders a container it never fills: nothing on it names the fragment route');
    }

    /**
     * A SIGNED-OUT SHOPPER IS SENT TO THE STORE'S OWN LOGIN, NOT THE MERCHANT'S.
     *
     * This is why `{storeSlug}` is REQUIRED on both routes. With an optional slug the bare
     * `/returns` is a valid URL and the one `route()` builds with no argument, and for that shape
     * `EnsureCustomerAuthenticated` has no slug to build the store's customer login from and falls
     * back to `route('customer.login')` — i.e. `/login`, which `routes/auth.php` claims first and
     * which is the MERCHANT login. The assertion is keyed on the DESTINATION, because a redirect to
     * the right login and a redirect to the wrong one are the same status code.
     */
    public function test_a_signed_out_shopper_is_sent_to_this_store_s_customer_login(): void
    {
        [, $store] = $this->makeTenant();

        foreach (['returns', 'rewards'] as $name) {
            $response = $this->get(route($name, $store->slug));

            $response->assertRedirect();
            $target = (string) $response->headers->get('Location');

            $this->assertStringContainsString('/' . $store->slug . '/', $target, sprintf(
                '`%s` sent a signed-out shopper to %s, which is not inside their store', $name, $target
            ));
            $this->assertNotSame(url('/login'), rtrim($target, '/'), sprintf(
                '`%s` sent a shopper to the MERCHANT login', $name
            ));
        }
    }

    /**
     * THE SLUG IS A REQUIRED SEGMENT ON BOTH ROUTES, asserted on the route table rather than on a
     * response — because the defect it prevents only appears for the URL `route('returns')` builds
     * with NO argument, which no case above produces. `{storeSlug?}` would make the bare `/returns`
     * valid, and `EnsureCustomerAuthenticated` then has no slug to build the store's customer login
     * from. This is the one decision in the slice that a driven request cannot reach, so it is
     * keyed on the declaration.
     */
    public function test_neither_page_route_accepts_a_missing_store(): void
    {
        foreach (['returns', 'rewards'] as $name) {
            $uri = (string) app('router')->getRoutes()->getByName($name)->uri();

            $this->assertStringContainsString('{storeSlug}', $uri, sprintf(
                '`%s` is declared as `%s`: an OPTIONAL slug makes the bare URL valid and sends a '
                . 'signed-out shopper to the merchant login', $name, $uri
            ));
            $this->assertStringNotContainsString('{storeSlug?}', $uri);
        }
    }

    /** The pages read nothing, so a store with no slug match must still 404 rather than 500. */
    public function test_an_unknown_slug_is_not_an_error_page(): void
    {
        [, $store] = $this->makeTenant();
        $this->asTheShopper($this->shopper($store));

        $this->get('/no-such-store-' . uniqid() . '/returns')->assertNotFound();
    }

    // =============================================================================================
    // 3. THE PORTED FRAGMENT
    // =============================================================================================

    public function test_the_return_list_renders_a_row_action_a_shopper_can_see_and_name(): void
    {
        [, $store] = $this->makeTenant();
        $owner = $this->shopper($store);
        $order = $this->refundableOrder($store, $owner, 'RET03MARKER1');
        $this->seedRefund($store, $order);

        $html = (string) $this->actingAs($owner, 'customers')
            ->get('/' . $store->slug . '/order-return-list')->json('html');

        $this->assertStringContainsString('RET03MARKER1', $html,
            'premise: the shopper\'s own refund request is listed, so the assertions below are '
            . 'about the row rather than about an empty table');

        $this->assertStringContainsString(__('View Details'), $html,
            'the row\'s only control carries no text, so it is a blank button on the storefront: '
            . 'the Tabler icon font it used is loaded by the admin layouts and by no theme');
        $this->assertStringNotContainsString('ti ti-eye', $html,
            'the admin icon font is back, which renders as nothing here');
    }

    /**
     * THE UNDEFINED-FUNCTION CONTRACT IS GONE FROM BOTH FRAGMENTS.
     *
     * Comment-stripped, because both files' new docblocks NAME these functions while recording that
     * they are gone — a census over raw source is satisfied by the prose about its own subject.
     */
    public function test_neither_fragment_names_a_host_function_that_does_not_exist(): void
    {
        foreach ([self::RETURN_LIST_FRAGMENT, self::REWARD_LIST_FRAGMENT] as $file) {
            $source = $this->sourceWithoutComments($file);

            foreach (['get_order(', 'get_reward('] as $ghost) {
                $this->assertStringNotContainsString($ghost, $source, sprintf(
                    '%s calls %s, which is defined nowhere in the repository, so the control raises '
                    . 'a ReferenceError and does nothing', $file, $ghost
                ));
            }

            $this->assertStringContainsString('account-pagination', $source, sprintf(
                'premise: %s paginates through the shared partial, so the absence above is the port '
                . 'rather than a file that lost its pagination', $file
            ));
        }
    }

    /**
     * BACK WORKS, WHICH IS THE HALF THE MISSING FUNCTION HID.
     *
     * The old block computed the previous URL under `currentPage() < 1`. Supplying the function
     * would not have fixed it: `currentPage()` is never below one, so Back was always the empty
     * string. Keyed on page 2 carrying a previous-page ANCHOR, and page 1 not — a status assertion
     * reads identically either way.
     */
    public function test_the_second_page_of_returns_offers_a_way_back(): void
    {
        [, $store] = $this->makeTenant();
        $owner = $this->shopper($store);

        for ($i = 1; $i <= 12; $i++) {
            $this->seedRefund($store, $this->refundableOrder($store, $owner, 'RET03PAGE' . $i));
        }

        $first = (string) $this->actingAs($owner, 'customers')
            ->get('/' . $store->slug . '/order-return-list?page=1')->json('html');
        $second = (string) $this->actingAs($owner, 'customers')
            ->get('/' . $store->slug . '/order-return-list?page=2')->json('html');

        $this->assertMatchesRegularExpression('/class="[^"]*\bpagination\b[^"]*"/', $first,
            'premise: twelve requests over a page size of ten produced no pagination at all');
        $this->assertStringContainsString('page=2', $first,
            'page one offers no way forward');

        $this->assertStringContainsString('page=1', $second,
            'page two offers no way back, which is what `currentPage() < 1` produced for every '
            . 'shopper on every page');
        $this->assertMatchesRegularExpression('/<a[^>]+href="[^"]*page=1[^"]*"/', $second,
            'the way back is not an anchor, so the host\'s `.pagination a` interception never sees '
            . 'it and it is not reachable by keyboard either');
    }

    /**
     * NO PHYSICAL-DIRECTION UTILITY IN THE MARKUP THIS SLICE OWNS.
     *
     * Scoped to the three files rather than asked of the repository, and comment-stripped: both
     * fragments' docblocks quote the `text-right` they removed. The logical pair
     * `ltr:text-left rtl:text-right` is deliberately NOT a match — the negative lookbehind keeps
     * the prefix form, which is the storefront's own convention (`front_end/pages/account.blade.php`).
     *
     * IT ALSO REFUSES BOOTSTRAP'S `me-`/`pe-` SPACING, and that is wanted rather than incidental:
     * those are logical rather than physical, so they would be harmless if they did anything — but
     * they are defined in the admin's `custom.css` and in no storefront sheet, so on this surface
     * they are dead markup that reads like applied spacing. Measured: restoring the old row button
     * reddens this case on `me-2` as well as the row-action case on the missing label.
     */
    public function test_the_ported_markup_carries_no_hardcoded_side(): void
    {
        $pattern = '/(?<![\w:-])(?:text-(?:left|right)|[mp][lre]-\d|float-(?:left|right))/';

        foreach ([self::RETURN_LIST_FRAGMENT, self::REWARD_LIST_FRAGMENT, self::PAGINATION_PARTIAL] as $file) {
            $source = $this->sourceWithoutComments($file);

            $this->assertDoesNotMatchRegularExpression($pattern, $source, sprintf(
                '%s carries a physical-direction utility. The storefront loads the Tailwind runtime '
                . 'build, which picks up classes on nodes inserted after load, so this really '
                . 'applies — on the wrong side of every Arabic page', $file
            ));
        }

        // The control: the convention this census must NOT refuse.
        $this->assertMatchesRegularExpression('/(?:ltr|rtl):text-(?:left|right)/',
            $this->sourceWithoutComments(self::RETURN_LIST_FRAGMENT),
            'premise: the head still follows the document direction, so the census above is not '
            . 'passing because the direction handling was simply deleted');
    }

    /**
     * ARABIC ON THE REAL PAGE, THROUGH THE REAL LOCALE LADDER.
     *
     * `app()->setLocale('ar')` in a test body does NOT work here and the first version of this case
     * measured an English page twice: the `themelanguage` middleware re-resolves the locale per
     * request, and `?lang=ar` is honoured only on an indexable public SEO route, which this is not.
     * `stores.default_language` is the handle the ladder actually reads for a store page.
     */
    public function test_the_returns_page_renders_in_arabic_for_an_arabic_store(): void
    {
        [, $store] = $this->makeTenant();
        DB::table('stores')->where('id', $store->id)->update(['default_language' => 'ar']);

        $this->asTheShopper($this->shopper($store));

        $response = $this->get(route('returns', $store->slug));

        $response->assertOk();
        $html = (string) $response->getContent();

        $this->assertStringContainsString('المرتجعات والاستبدالات', $html,
            'the Arabic store rendered the English heading');
        $this->assertStringContainsString('dir="rtl"', $html,
            'the Arabic page is not laid out right to left');
    }
}
