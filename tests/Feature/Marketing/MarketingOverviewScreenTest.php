<?php

namespace Tests\Feature\Marketing;

use App\Services\MarketingScreenAccess;
use App\Support\Marketing\MarketingSection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `MKT-001` (b) AND (c) — THE MARKETING SECTION'S LANDING PAGE, AND THE LINK BACK FROM ANALYTICS.
 * =================================================================================================
 *
 * `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `MKT-001` row classifies the requirement's residual
 * into six clauses and says of two of them that **neither needs an owner decision**:
 *
 *   **(b)** *"NOT IMPLEMENTED — the REVERSE direction. No analytics, report or finance screen links
 *   to any marketing screen. Buildable with no owner decision: it is the mirror of (a), one shared
 *   partial plus an include."*
 *
 *   **(c)** *"NOT IMPLEMENTED — a marketing landing/overview."*
 *
 * (c) was measurable before it was built: `CompanyMenuListener` registered `marketing` with
 * `'route' => ''`, so the sidebar parent was a container with nowhere to go.
 *
 * -------------------------------------------------------------------------------------------------
 * WHAT MAKES THESE CASES NON-VACUOUS, which is the part this project has paid for repeatedly
 * -------------------------------------------------------------------------------------------------
 *
 * 1. **A 200 on the dashboard is what a refusal looks like.** Every marketing refusal here is
 *    `redirect()->route('dashboard')->with('error', ...)`, and CLAUDE.md records that a status-code
 *    assertion photographs the dashboard as success. So every refusal below asserts the LANDED PATH
 *    **and the reason** — `MarketingScreenAccess::DENIED` versus `NO_STORE` are different facts and
 *    a merchant who reads the wrong one goes looking for the wrong problem.
 * 2. **A positive control for every negative.** The project skill's failure mode 16 is explicit that
 *    no flash assertion can name which middleware answered — `resources/lang/en.json` maps
 *    `"Permission denied"` onto `"Permission denied "`, so the guard's and the plan gate's messages
 *    are the same 18 bytes after translation. The discriminator is the same principal succeeding on
 *    a thing they are entitled to.
 * 3. **The tile set is asserted in BOTH directions.** "The coupon tile is there" passes whether or
 *    not the filter works; what measures the filter is that the newsletter tile is *absent* for a
 *    principal holding only `Manage Coupon`.
 * 4. **The handler is driven directly as well as over HTTP**, because a route with no middleware of
 *    its own is exactly the shape whose handler check CLAUDE.md calls invisible when one is added
 *    later.
 */
final class MarketingOverviewScreenTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/marketing';

    private const ANALYTICS = '/analytics';

    protected function setUp(): void
    {
        parent::setUp();

        /* APP_DEBUG OFF: with it on the debug bar injects markup a `assertDontSee` can trip over. */
        config(['app.debug' => false]);
    }

    private function merchantOn($store, $merchant)
    {
        $merchant->current_store = $store->id;
        $merchant->save();

        return $merchant->fresh();
    }

    /**
     * A TILE IS ASSERTED ON ITS OWN ANCHOR, NOT ON THE CAPABILITY'S URL.
     *
     * MEASURED, and it cost a false negative on the first run: the WorkDo layout's quick-create
     * control renders `data-url="http://localhost/coupon/create"` on EVERY merchant page, so
     * `assertDontSee(route('coupon.index'))` — the substring `http://localhost/coupon` — is
     * satisfied by the chrome whether or not the tile is there. A bare-URL assertion in either
     * direction is therefore measuring the layout.
     *
     * `href="<url>"` is the tile's own spelling: the quick-create link is `href="#"` and carries
     * its destination in a data attribute, so this matches the tile and nothing else.
     */
    private function tile(string $route): string
    {
        return 'href="' . route($route) . '"';
    }

    /**
     * AND A CROSS-SECTION LINK IS ASSERTED ON ITS BUTTON, NOT ON ITS HREF, FOR THE SAME REASON ONE
     * STEP WORSE: THIS SLICE MADE ITS OWN ASSERTION VACUOUS.
     *
     * The mutation roster caught it. Removing `@include('marketing._marketing_link')` from the
     * analytics screen — direction (b) reverted in full — left
     * `test_the_analytics_screen_links_back_to_marketing` GREEN, because the same slice added the
     * `marketing_overview` SIDEBAR child, and the sidebar renders
     * `<a href="http://localhost/marketing" class="dash-link">` on every merchant page. Two halves
     * of one slice, each correct, and together they made the test measure the chrome.
     *
     * So the discriminator is the `ss-btn` class the action-area partial carries and the sidebar
     * link does not. A regex rather than a literal tag, so that reordering the utility classes does
     * not fail a test about a link's existence.
     */
    private function actionButtonFor(string $route): string
    {
        return '/<a\s+href="' . preg_quote(route($route), '/') . '"[^>]*class="[^"]*ss-btn[^"]*"/';
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * (c) THE LANDING PAGE EXISTS AND ROUTES
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * THE PREMISE, AND IT IS THE ONE THAT WOULD HAVE MADE THIS WHOLE FILE VACUOUS.
     *
     * A row assertion is satisfied by a 404 (failure mode 2), and before this slice the route did
     * not exist at all.
     */
    public function test_the_premise_the_route_exists_and_the_permission_is_seeded(): void
    {
        $this->assertTrue(\Illuminate\Support\Facades\Route::has('marketing.overview'),
            'the overview route is gone, so every case below is measuring a 404');

        [$merchant, $store] = $this->makeTenant();

        $response = $this->actingAs($this->merchantOn($store, $merchant))->get(self::URI);

        $this->assertNotSame(404, $response->status(), 'the route resolves to no handler');

        /*
         * `Manage Marketing` MUST BE A ROW SOMETHING CAN GRANT. The project skill: *"a permission
         * that no row exists for can be held by no role, so gating on it is a permanent 403."*
         * `addNewData()` is the production mechanism and `grantOperatorGlobalRole()` calls it.
         */
        $this->assertStringContainsString('"Manage Marketing"',
            (string) file_get_contents(base_path('app/Models/Utility.php')),
            'the permission the overview gates on is no longer seeded by Utility::addNewData(), so '
            . 'no role can hold it and the screen is a permanent refusal for every merchant');
    }

    /** A MERCHANT HOLDING THE SECTION PERMISSION SEES THE PAGE. */
    public function test_a_merchant_with_the_section_permission_sees_the_overview(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Marketing');

        $response = $this->actingAs($this->merchantOn($store, $merchant)->fresh())->get(self::URI);

        $response->assertOk();
        $response->assertSee(__('Marketing'), false);
        $response->assertSee(__('Everything that brings shoppers back. Only the tools you can open are listed.'), false);
    }

    /**
     * THE TILE SET IS THIS PRINCIPAL'S, IN BOTH DIRECTIONS.
     *
     * The absence is what measures the filter. A test that only asserted the coupon tile present
     * would pass against a page that renders all seven for everybody — which is both a usability
     * defect (links to refusals) and a disclosure, telling a delegated staff member which
     * capabilities the store has that they may not touch.
     */
    public function test_only_the_capabilities_this_principal_may_open_are_listed(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Marketing');
        $this->grantPermission($merchant, 'Manage Coupon');

        $merchant = $this->merchantOn($store, $merchant)->fresh();

        $response = $this->actingAs($merchant)->get(self::URI);

        $response->assertOk();
        $response->assertSee($this->tile('coupon.index'), false);
        $response->assertSee(__('Discount codes a shopper types at checkout.'), false);

        $response->assertDontSee($this->tile('newsletter.index'), false);
        $response->assertDontSee(__('Addresses collected from the storefront.'), false);
        $response->assertDontSee($this->tile('flash-sale.index'), false);
    }

    /** AND GRANTING A SECOND CAPABILITY ADDS ITS TILE, so the filter is not simply a hardcoded one. */
    public function test_a_second_granted_capability_appears(): void
    {
        [$merchant, $store] = $this->makeTenant();

        foreach (['Manage Marketing', 'Manage Coupon', 'Manage Newsletter'] as $permission) {
            $this->grantPermission($merchant, $permission);
        }

        $response = $this->actingAs($this->merchantOn($store, $merchant)->fresh())->get(self::URI);

        $response->assertOk();
        $response->assertSee($this->tile('coupon.index'), false);
        $response->assertSee($this->tile('newsletter.index'), false);
    }

    /**
     * THE HONEST EMPTY STATE. Entitled to the section, entitled to nothing in it.
     *
     * A delegated staff member can really be in this state, and rendering an empty grid would read
     * as "this store has no marketing tools" — a different and false claim.
     */
    public function test_a_principal_entitled_to_the_section_and_nothing_in_it_is_told_so(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Marketing');

        $response = $this->actingAs($this->merchantOn($store, $merchant)->fresh())->get(self::URI);

        $response->assertOk();
        $response->assertSee(__('No marketing tools are available to you'), false);
        $response->assertDontSee($this->tile('coupon.index'), false);
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * THE REFUSALS, each keyed on its REASON and each followed by a control
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * NO PERMISSION, NO SCREEN — and the control is the same principal, same route, after a grant.
     *
     * Without the control this case passes against a route that refuses everybody, including a route
     * that does not exist.
     */
    public function test_a_merchant_without_the_section_permission_is_refused_with_a_reason(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $merchant = $this->merchantOn($store, $merchant);

        $refused = $this->actingAs($merchant)->get(self::URI);

        $refused->assertRedirect(route('dashboard'));

        /*
         * THE LITERAL, NOT THE CONSTANT, and the mutation roster is why. The first version asserted
         * `__(MarketingScreenAccess::DENIED)`, which reads the SAME constant the handler flashed —
         * so swapping the two refusal messages in the service moved both sides of the comparison
         * together and the case passed against a product that now tells a refused merchant to
         * choose a store. A test that asserts a value against its own source asserts nothing.
         *
         * Measured in this container: `__('Permission denied.')` is `Permission denied.` and
         * `__('No store is selected.')` is `No store is selected.` — distinct, so the literal
         * really discriminates. (CLAUDE.md records `en.json` mapping `"Permission denied"` onto
         * `"Permission denied "`; that is the key WITHOUT the full stop, and these two are not it.)
         */
        $this->assertSame(
            'Permission denied.',
            session('error'),
            'the refusal does not say WHY. A 302 to the dashboard is also what a missing row and a '
            . 'plan gate give, so the reason is the only thing that identifies this refusal.'
        );

        /* AND THE TWO REASONS ARE REALLY TWO, which is the premise the discrimination rests on. */
        $this->assertNotSame(MarketingScreenAccess::DENIED, MarketingScreenAccess::NO_STORE,
            'the two refusals now read identically, so no assertion anywhere can tell a permission '
            . 'refusal from a missing store and a merchant cannot either');

        /* THE POSITIVE CONTROL. */
        session()->forget('error');
        $this->grantPermission($merchant, 'Manage Marketing');

        $this->actingAs($merchant->fresh())->get(self::URI)->assertOk();
    }

    /**
     * AN ENTITLED PRINCIPAL WITH NO STORE AT ALL GETS THE *OTHER* REASON.
     *
     * `MarketingScreenAccess` returns two distinct strings on purpose — *"one says 'you may not',
     * the other says 'you may, but choose a store first', and a merchant who reads the wrong one
     * goes looking for the wrong problem."* A test that accepted either could not tell a working
     * store guard from a broken permission check.
     *
     * THE FIRST VERSION OF THIS CASE WAS WRONG ABOUT ITS OWN SCENARIO and the red run is the
     * evidence. It set `current_store = 0` on a merchant who OWNS a store and expected `NO_STORE`;
     * the screen rendered, 200. `getCurrentStore()` falls back to
     * `Store::where('created_by', $user->id)->first()` when `current_store` is empty, so a tenant
     * owner cannot reach this arm by clearing the column — the fallback is doing exactly its job.
     * The reachable scenario is an entitled principal with NO store row anywhere, which is a real
     * state: a merchant between registration and store creation. Keeping the unreachable version
     * would have been a case that could only ever fail.
     */
    public function test_an_entitled_principal_with_no_store_is_told_to_choose_one(): void
    {
        $merchant = $this->makeMerchant();
        $this->grantPermission($merchant, 'Manage Marketing');

        /* THE PREMISE: this principal really has no store, so the fallback has nothing to find. */
        $this->assertSame(0, \App\Models\Store::where('created_by', $merchant->id)->count());

        $response = $this->actingAs($merchant->fresh())->get(self::URI);

        $response->assertRedirect(route('dashboard'));

        /* THE LITERAL, for the reason the permission case above records. */
        $this->assertSame(
            'No store is selected.',
            session('error'),
            'an entitled merchant with no store was refused for the PERMISSION, which sends them '
            . 'to ask for access they already have instead of to create a store'
        );

        /* THE CONTROL: the same principal, once they have a store, is admitted. */
        session()->forget('error');
        $store = $this->makeStore($merchant);
        $this->actingAs($this->merchantOn($store, $merchant->fresh())->fresh())->get(self::URI)->assertOk();
    }

    /**
     * THE PLATFORM OPERATOR IS NOT LOCKED OUT — asserted at the PREDICATE, which is where it lives.
     *
     * Laratrust has no super-admin bypass, so `isAbleTo()` alone refuses the operator and a gate
     * written in the obvious order is a lockout rather than a tightening. The overview inherits the
     * shared predicate's operator-first limb, so this asserts the limb rather than re-testing the
     * service: an operator WITH a store selected is admitted, and one with none gets `NO_STORE`
     * rather than store 1's data (`GAP-223(b)`).
     *
     * -------------------------------------------------------------------------------------------
     * `actingAs()` IS LOAD-BEARING HERE AND THE FIRST VERSION OF THIS CASE DID NOT HAVE IT, which
     * made its NO_STORE arm pass for a reason that had nothing to do with the operator.
     * -------------------------------------------------------------------------------------------
     *
     * `MarketingScreenAccess::refusal()` takes `$user` as an argument, and its first two limbs use
     * it — but the final store check is `getStoreById(getCurrentStore())`, and `getCurrentStore()`
     * reads **`auth()->user()`**, the default `web` guard, NOT the argument. So calling this
     * predicate directly from a test body with nobody signed in returns `NO_STORE` for *every*
     * entitled principal: `auth()->user()` is null, `getCurrentStore()` falls off its own `if` and
     * answers null, and `Store::where('id', null)` matches nothing. That is CLAUDE.md's
     * default-guard trap arriving in a method whose signature says otherwise, and it is why the
     * admitted arm below is the one that proves the operator limb exists.
     */
    public function test_the_platform_operator_is_admitted_by_the_predicate_rather_than_locked_out(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $operator = $this->makeMerchant(['type' => 'super admin']);

        /* NO STORE CHOSEN: refused for the STORE, not for the permission — `GAP-223(b)`. */
        $this->actingAs($operator->fresh());

        $this->assertSame(
            MarketingScreenAccess::NO_STORE,
            MarketingSection::permitsOverview($operator->fresh()),
            'an operator with no store selected must be refused for the STORE and not for the '
            . 'permission — otherwise they would be served store 1 by default'
        );

        $operator->current_store = $store->id;
        $operator->save();

        /* THE SAME PRINCIPAL, SIGNED IN, with a store chosen. */
        $this->actingAs($operator->fresh());

        $this->assertNull(
            MarketingSection::permitsOverview($operator->fresh()),
            'THE OPERATOR IS LOCKED OUT. `isAbleTo()` alone refuses them (no super-admin bypass), '
            . 'so the operator limb must come first — reversing the two is a lockout, not a '
            . 'tightening.'
        );

        /*
         * AND THE OPERATOR HOLDS NO LARATRUST ROLE, which is what makes the arm above measure the
         * operator limb rather than a permission grant. `makeMerchant()` creates no role, and the
         * overview's own empty state is the honest consequence (`GAP-218`).
         */
        $this->assertFalse($operator->fresh()->isAbleTo('Manage Marketing'),
            'the operator holds the permission, so the admitted arm above would pass with the '
            . 'operator limb deleted and proves nothing about it');
    }

    /** A VISITOR WITH NO PRINCIPAL AT ALL. Defence in depth: the route sits behind `auth`. */
    public function test_nobody_is_refused(): void
    {
        $this->assertSame(MarketingScreenAccess::DENIED, MarketingSection::permitsOverview(null));
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * (b) THE REVERSE DIRECTION
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * `/analytics` LINKS TO `/marketing`, which is the clause (b) the row called unimplemented.
     *
     * Asserted on the HREF and not on the word "Marketing": that word appears in the sidebar of
     * every merchant page, so `assertSee(__('Marketing'))` would pass against a page with no link
     * at all. The route's own path is the thing only this partial puts in the action area.
     */
    public function test_the_analytics_screen_links_back_to_marketing(): void
    {
        [$merchant, $store] = $this->makeTenant();

        foreach (['Manage Reports', 'Manage Marketing'] as $permission) {
            $this->grantPermission($merchant, $permission);
        }

        $response = $this->actingAs($this->merchantOn($store, $merchant)->fresh())->get(self::ANALYTICS);

        $response->assertOk();

        $this->assertMatchesRegularExpression(
            $this->actionButtonFor('marketing.overview'),
            $response->getContent(),
            'the analytics screen carries no marketing BUTTON. `MKT-001`(b) is the link back, and '
            . 'the sidebar entry is not it: a merchant on a report screen must be able to return '
            . 'to the section the figures are about without going through the menu.'
        );
    }

    /**
     * AND IT IS ABSENT FOR A PRINCIPAL THE OVERVIEW WOULD REFUSE — the half that measures the gate.
     *
     * The partial asks the DESTINATION's predicate, not the caller's. A principal holding
     * `Manage Reports` and not `Manage Marketing` may read `/analytics` and may not read
     * `/marketing`, so they must be shown no link rather than a link to a refusal. This is also the
     * case that fails if somebody "simplifies" the partial to `ReportAccess::permits()` — the gate
     * on the screen it is included in, which carries a tenant-owner pass the marketing predicate
     * deliberately does not.
     */
    public function test_the_link_is_absent_for_a_principal_the_overview_would_refuse(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Reports');

        $merchant = $this->merchantOn($store, $merchant)->fresh();

        /* THE PREMISE: this principal really can read the analytics screen. */
        $response = $this->actingAs($merchant)->get(self::ANALYTICS);
        $response->assertOk();

        $this->assertDoesNotMatchRegularExpression(
            $this->actionButtonFor('marketing.overview'),
            $response->getContent(),
            'the analytics screen offered a marketing button to a principal the overview refuses, '
            . 'which is a link to a refusal — the thing `_analytics_link`\'s docblock says is worse '
            . 'than no link'
        );

        /* AND THE PREMISE OF THE PREMISE: the overview really would refuse them. */
        $this->assertSame(MarketingScreenAccess::DENIED, MarketingSection::permitsOverview($merchant));
    }

    /** AND THE OVERVIEW CARRIES THE FORWARD LINK TOO, so «مرتبط بالتحليلات» holds in both directions. */
    public function test_the_overview_links_forward_to_analytics(): void
    {
        [$merchant, $store] = $this->makeTenant();

        foreach (['Manage Marketing', 'Manage Reports'] as $permission) {
            $this->grantPermission($merchant, $permission);
        }

        $response = $this->actingAs($this->merchantOn($store, $merchant)->fresh())->get(self::URI);

        $response->assertOk();

        /* THE BUTTON, for the same reason: `/analytics` is in the sidebar of every merchant page. */
        $this->assertMatchesRegularExpression(
            $this->actionButtonFor('analytics.index'),
            $response->getContent(),
            'the overview stopped carrying `MKT-001`(a) — the forward link — so the section and '
            . 'the figures about it are no longer linked in either direction from this page'
        );
    }

    /*
     * ---------------------------------------------------------------------------------------------
     * BILINGUAL
     * ---------------------------------------------------------------------------------------------
     */

    /**
     * ARABIC. Every string this surface introduces is translated, and the page is RTL.
     *
     * The assertion is on the ARABIC text rather than on `__()`, which under the `ar` locale would
     * return the Arabic anyway and therefore pass against an untranslated key echoing the English.
     *
     * THE LOCALE IS SET ON THE *USER*, NOT WITH `app()->setLocale()`, and the red run is why.
     * `SetLocate` is appended to the whole `web` group and re-resolves the locale on every request
     * — session `LANGUAGE`, then the cookie, then `auth()->user()->language` — and then calls
     * `App::setLocale()` itself. So a locale set in the test body is overwritten before the handler
     * runs: the first version of this case asserted Arabic against a page rendered
     * `lang="en" dir="ltr"`. `MarketingLinksToAnalyticsTest` sets `$merchant->language`, which is
     * the production path, and this follows it.
     */
    public function test_the_overview_renders_in_arabic(): void
    {
        [$merchant, $store] = $this->makeTenant();

        foreach (['Manage Marketing', 'Manage Coupon'] as $permission) {
            $this->grantPermission($merchant, $permission);
        }

        $merchant = $this->merchantOn($store, $merchant);
        $merchant->language = 'ar';
        $merchant->save();

        $response = $this->actingAs($merchant->fresh())->get(self::URI);

        $response->assertOk();

        /* THE PREMISE: the page really is being rendered in Arabic and RTL. */
        $response->assertSee('dir="rtl"', false);

        $response->assertSee('التسويق', false);
        $response->assertSee('رموز خصم يكتبها المتسوّق عند إتمام الشراء.', false);
        $response->assertSee('كل ما يعيد المتسوقين إلى متجرك. تُعرض فقط الأدوات التي يمكنك فتحها.', false);
    }

    /** THE ARABIC EMPTY STATE TOO, because it is the arm a translator is most likely to miss. */
    public function test_the_empty_state_renders_in_arabic(): void
    {
        [$merchant, $store] = $this->makeTenant();
        $this->grantPermission($merchant, 'Manage Marketing');

        $merchant = $this->merchantOn($store, $merchant);
        $merchant->language = 'ar';
        $merchant->save();

        $response = $this->actingAs($merchant->fresh())->get(self::URI);

        $response->assertOk();
        $response->assertSee('dir="rtl"', false);
        $response->assertSee('لا تتوفر لك أي أدوات تسويق', false);
    }

    /**
     * NO HARD-CODED DIRECTION ANYWHERE IN THE TWO NEW FILES.
     *
     * An `ltr`, an `rtl` or a physical `mr-`/`ml-`/`pl-`/`pr-` utility is the thing that survives an
     * Arabic smoke test while laying out backwards for a real reader. Bootstrap's `me-*`/`ms-*` are
     * the logical pair and flip by themselves, so they are what the files use.
     */
    public function test_neither_new_view_hard_codes_a_direction(): void
    {
        foreach ([
            'resources/views/marketing/overview.blade.php',
            'resources/views/marketing/_marketing_link.blade.php',
        ] as $view) {
            /* Blade comments stripped: both files DISCUSS the physical utilities they avoid, which
               is the census-reads-comments trap CLAUDE.md records eight times over. */
            $source = preg_replace('/\{\{--.*?--\}\}/s', '', (string) file_get_contents(base_path($view)));

            foreach ([' mr-', ' ml-', ' pl-', ' pr-', 'dir="ltr"', 'dir="rtl"', 'text-left', 'text-right'] as $physical) {
                $this->assertStringNotContainsString(
                    $physical,
                    (string) $source,
                    "[{$view}] carries the physical direction token [{$physical}], which does not "
                    . 'mirror under `dir="rtl"`. Use the logical utility (`me-*`, `ms-*`, '
                    . '`text-start`, `text-end`).'
                );
            }
        }
    }
}
