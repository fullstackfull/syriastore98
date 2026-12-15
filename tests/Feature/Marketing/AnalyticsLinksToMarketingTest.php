<?php

namespace Tests\Feature\Marketing;

use App\Services\MarketingScreenAccess;
use App\Support\Marketing\MarketingSection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\StripsSourceComments;

/**
 * `MKT-001` (b) — THE REVERSE DIRECTION, DRIVEN AS A REQUEST RATHER THAN READ AS SOURCE.
 * =================================================================================================
 *
 * `ReverseMarketingLinkCoverageTest` is a CENSUS: it proves the include is written on every screen
 * the Reports/Finance menu leads to, and that the set is exactly those screens. It cannot prove the
 * link RENDERS, and CLAUDE.md is explicit about why that distinction has teeth — a gate can answer
 * `redirect()->route('dashboard')`, which is HTTP 200 on the dashboard, and a status-code assertion
 * photographs that as the screen. Two things the census is structurally blind to:
 *
 *   1. **THE SECTION MIGHT NOT BE YIELDED.** Ten of the thirteen screens had an existing
 *      `@section('action-button')`; `finance/index` and `reports/finance_report` had NONE and the
 *      section was created for them. A `@section` nothing yields renders nothing at all, in perfect
 *      silence — the same class of defect as the two Breeze views that rendered empty content areas
 *      behind correct chrome for months. `layouts/app.blade.php` does yield it (unconditionally,
 *      inside `page-header-icon`), but "the layout yields it" is a claim about a file.
 *   2. **THE GATE MIGHT REFUSE EVERYONE.** `MarketingScreenAccess::refusal()` carries two store
 *      guards after the permission check, so a principal for whom `getCurrentStore()` resolves
 *      nothing is refused the link on all thirteen screens. A source census stays green through
 *      that; the whole feature would be invisible in production.
 *
 * -------------------------------------------------------------------------------------------------
 * WHY THE ASSERTIONS ARE SCOPED TO THE ACTION REGION, AND NOT TO THE PAGE
 * -------------------------------------------------------------------------------------------------
 *
 * `route('marketing.overview')` IS ALREADY ON EVERY ONE OF THESE PAGES for a principal holding
 * `Manage Marketing` — the SIDEBAR emits it. `CompanyMenuListener` registers the overview as a child
 * of `marketing` with `permission => Manage Marketing`, `Menu::permits()` is `isAbleTo()` alone, and
 * `menu-tree.blade.php` renders `<a href>` for it. So `assertStringContainsString(route(...), $body)`
 * is satisfied by the sidebar and measures NOTHING about this partial.
 *
 * THE PARTIAL'S ICON IS NOT A MARKER EITHER, and that was measured before this file was written:
 * (a)'s test could use `ti ti-chart-line` because the sidebar's Analytics entry is `home`. Here the
 * menu entry's icon is `'confetti'` and `menu-tree` renders `ti ti-{{ $node['icon'] }}` — the
 * BYTE-IDENTICAL string the partial emits. There is no unique string to look for.
 *
 * So the subject is the REGION: `<div class="page-header-icon …">`, which occurs exactly once in
 * `layouts/app.blade.php` and nowhere else in `resources/views/`, and which the sidebar is not
 * inside. {@see self::test_the_premise_that_the_action_region_excludes_the_sidebar()} proves the
 * instrument on a page that has the sidebar copy and no reverse link, so a region that silently
 * started swallowing the whole document would be caught rather than making every case below pass.
 *
 * -------------------------------------------------------------------------------------------------
 * THE PRINCIPALS, AND WHY (b) NEEDS A DIFFERENT SET FROM (a)
 * -------------------------------------------------------------------------------------------------
 *
 * (a)'s destination is `/analytics`, gated by `ReportAccess::permits()`, which gives the TENANT
 * OWNER a `creatorId() === id` pass. (b)'s destination is `/marketing`, gated by
 * `MarketingScreenAccess::refusal()`, which deliberately does NOT: an owner holds the link only
 * through a `Manage Marketing` row. That asymmetry is an existing owner decision, not a defect, and
 * it changes the fixture — so the merchant here is granted `Manage Marketing` explicitly and the
 * four principals are:
 *
 *   - the merchant, granted `Manage Marketing` -> sees it;
 *   - a staff member holding every report-family permission but NOT `Manage Marketing` -> must see
 *     nothing, because following the link would be refused;
 *   - the same staff member granted `Manage Marketing` -> sees it;
 *   - the platform OPERATOR, who holds no Laratrust role at all -> sees it, which is the case
 *     `@permission('Manage Marketing')` would have got wrong, and the same operator with no store
 *     chosen -> sees nothing, which is `GAP-223(b)`.
 */
final class AnalyticsLinksToMarketingTest extends SecurityTestCase
{
    use RefreshDatabase;
    use StripsSourceComments;

    /**
     * The thirteen destinations, as URIs.
     *
     * `ReverseMarketingLinkCoverageTest` owns the claim that this set is exactly the Reports,
     * Order-reports and Finance menu destinations, and derives it from `CompanyMenuListener` in both
     * directions. It is spelled as URIs here because this file drives requests, and a route NAME
     * cannot be driven without resolving it anyway.
     */
    private const SCREENS = [
        'analytics centre' => '/analytics',
        'finance dashboard' => '/finance',
        'finance report' => '/finance-reports',
        'reports hub' => '/reports',
        'order report' => '/order-reports',
        'product sales report' => '/product-order-sale-reports',
        'category sales report' => '/category-order-sale-reports',
        'downloadable report' => '/order-downloadable-reports',
        'brand sales report' => '/Brand-order-sale-reports',
        'country report' => '/order-country-reports',
        'order status report' => '/Status-reports',
        'top five report' => '/top-all-reports',
        'stock report' => '/stock-reports',
    ];

    /**
     * EVERY PERMISSION THE THIRTEEN DOORS ASK FOR, granted so that the LINK is what is measured.
     *
     * Four distinct names, not one: `ReportPermission::ACTIONS` maps the report actions onto
     * `Manage Reports`, `Manage Order Reports`, `Manage Stock Reports` and `View Finance Dashboard`,
     * and `/finance` is gated separately by the `finance` Gate on the last of those. Withholding any
     * of them would turn a screen's 302 into a silent reason this file measured nothing there, which
     * is what the premise test exists to catch.
     */
    private const DOOR_PERMISSIONS = [
        'Manage Reports',
        'Manage Order Reports',
        'Manage Stock Reports',
        'View Finance Dashboard',
    ];

    /** The destination's own permission — the one the partial's predicate asks about. */
    private const MARKETING = 'Manage Marketing';

    /** The layout's action area. Occurs ONCE in `resources/views/`, measured. */
    private const REGION_OPEN = '<div class="page-header-icon';

    protected function setUp(): void
    {
        parent::setUp();

        /*
         * `APP_DEBUG` OFF. CLAUDE.md records that the debug bar injects its own markup into every
         * rendered page; this file slices the document by tag depth, so an extra `<div>` inside the
         * region would change what the slice contains.
         */
        config(['app.debug' => false]);
    }

    private function body(string $uri, $as): string
    {
        $response = $this->actingAs($as)->get($uri);

        $this->assertSame(200, $response->status(), sprintf(
            '%s answered %d, so nothing below it measured the marketing link.',
            $uri,
            $response->status()
        ));

        return (string) $response->getContent();
    }

    /**
     * THE ACTION REGION ONLY: the layout's `page-header-icon` div and its contents.
     *
     * Walks `<div` / `</div>` with a depth counter from the region's opening tag, so a nested div
     * inside the action area (the ten screens that already had one wrap their buttons in exactly
     * that) does not end the slice early. Fails loudly rather than returning the whole page, because
     * a slice that silently became the document would make every positive assertion in this file
     * pass for the wrong reason.
     */
    private function actionRegion(string $body, string $screen): string
    {
        $open = strpos($body, self::REGION_OPEN);

        $this->assertNotFalse($open, sprintf(
            'The %s screen rendered no "%s" region, so the layout no longer has the action area '
            . 'this file reads — or this screen does not extend layouts.app.',
            $screen,
            self::REGION_OPEN
        ));

        $length = strlen($body);
        $depth = 0;
        $i = $open;

        while ($i < $length) {
            if (substr($body, $i, 4) === '<div') {
                $depth++;
                $i += 4;

                continue;
            }

            if (substr($body, $i, 6) === '</div>') {
                $depth--;
                $i += 6;

                if ($depth === 0) {
                    return substr($body, $open, $i - $open);
                }

                continue;
            }

            $i++;
        }

        $this->fail(sprintf(
            'The %s screen\'s action region never closed, so the slice would have been the rest of '
            . 'the document.',
            $screen
        ));
    }


    /**
     * ASSERT A PREDICATE ONLY WITH THE PRINCIPAL SIGNED IN. `MarketingScreenAccess::refusal()` takes
     * the user as an argument for the PERMISSION check and then calls `getCurrentStore()` for the
     * two store guards — and `getCurrentStore()` reads `auth()->user()`, not the argument. So the
     * same predicate asked from a test body with nobody signed in answers `NO_STORE` for EVERY
     * principal, including ones it admits in a request. CLAUDE.md records the identical trap for
     * `module_is_active()`, whose principal comes from `Auth::check()` first.
     *
     * Two consequences this file depends on: every premise below signs the principal in, and every
     * refusal premise asserts the REASON rather than just "refused" — a `NO_STORE` where `DENIED`
     * is meant is a case measuring the wrong guard while reading green.
     */
    private function refusalFor(\App\Models\User $user): ?string
    {
        $this->actingAs($user);

        return MarketingSection::permitsOverview($user);
    }

    /** A merchant who may open all thirteen screens AND the marketing overview. */
    private function permittedMerchant(): \App\Models\User
    {
        [$merchant] = $this->makeTenant();

        foreach (self::DOOR_PERMISSIONS as $permission) {
            $this->grantPermission($merchant, $permission);
        }

        $this->grantPermission($merchant, self::MARKETING);

        return $merchant->fresh();
    }

    public function test_the_premise_that_all_thirteen_screens_render_for_a_permitted_merchant(): void
    {
        $merchant = $this->permittedMerchant();

        foreach (self::SCREENS as $name => $uri) {
            $response = $this->actingAs($merchant->fresh())->get($uri);

            $this->assertSame(200, $response->status(), sprintf(
                'The %s (%s) answered %d for a merchant holding every permission its door asks '
                . 'for, so this file cannot measure whether it links back to marketing.',
                $name,
                $uri,
                $response->status()
            ));
        }
    }

    /**
     * THE INSTRUMENT'S OWN PREMISE, in both directions: the sidebar really does emit this URL, and
     * the region really does exclude it.
     *
     * `/coupon` is the control. It is a MARKETING screen, so it carries (a)'s analytics link and not
     * (b)'s marketing link, and a principal holding `Manage Marketing` gets the sidebar entry on it.
     * If this test ever fails because the URL appears in the region, the region has stopped being a
     * region; if it fails because the URL is absent from the body, the sidebar has stopped emitting
     * it and the scoping below is no longer load-bearing (harmless, but the docblock above would be
     * wrong).
     */
    public function test_the_premise_that_the_action_region_excludes_the_sidebar(): void
    {
        [$merchant] = $this->makeTenant();

        $this->grantPermission($merchant, 'Manage Coupon');
        $this->grantPermission($merchant, self::MARKETING);

        $body = $this->body('/coupon', $merchant->fresh());

        $this->assertStringContainsString(route('marketing.overview'), $body,
            'The sidebar no longer emits the marketing overview URL for a principal holding '
            . self::MARKETING . ', so the page-scoped assertions this file avoids would no longer '
            . 'have been vacuous. Nothing is broken, but the reason for slicing the document has '
            . 'changed and the docblock above should say so.');

        $this->assertStringNotContainsString(
            route('marketing.overview'),
            $this->actionRegion($body, 'coupon'),
            'The coupon screen\'s ACTION REGION contains the marketing overview URL. Either the '
            . 'reverse link has been included on a marketing screen (which would be a link from a '
            . 'section to itself), or the region walk is swallowing the sidebar — in which case '
            . 'every positive assertion in this file passes for the wrong reason.'
        );
    }

    public function test_every_reporting_screen_offers_the_way_back_to_marketing(): void
    {
        $merchant = $this->permittedMerchant();

        $this->assertNull($this->refusalFor($merchant->fresh()),
            'Premise: this merchant must be ADMITTED to the marketing overview, or the link is '
            . 'correctly withheld and every assertion below would be demanding a link to a '
            . 'refusal.');

        foreach (self::SCREENS as $name => $uri) {
            $region = $this->actionRegion($this->body($uri, $merchant->fresh()), $name);

            $this->assertStringContainsString(route('marketing.overview'), $region, sprintf(
                'The %s offers no way back to the marketing section. MKT-001 (b) asks for the '
                . 'mirror of (a) on every analytics, report and finance screen, and this is one '
                . 'of the thirteen the requirement was measured against.',
                $name
            ));

            $this->assertStringContainsString('<span>' . __('Marketing') . '</span>', $region, sprintf(
                'The %s has the marketing URL in its action area but no visible label for it.',
                $name
            ));
        }
    }

    /**
     * THE NEGATIVE CASE, and the one that matters: a staff member who may read every report but may
     * not open the marketing section is shown no link, because following it would be refused.
     */
    public function test_a_staff_member_without_the_marketing_permission_is_shown_no_link(): void
    {
        [$merchant] = $this->makeTenant();

        $staff = $this->makeStaff($merchant);

        foreach (self::DOOR_PERMISSIONS as $permission) {
            $this->grantPermission($staff, $permission);
        }

        $this->assertSame(MarketingScreenAccess::DENIED, $this->refusalFor($staff->fresh()),
            'Premise: this staff member must be refused the marketing overview FOR LACK OF THE '
            . 'PERMISSION. A NO_STORE refusal instead would mean the fixture has no resolvable '
            . 'store, so the negative case below would be measuring the wrong guard while reading '
            . 'green. If they are ADMITTED, makeStaff() has started resolving creatorId() to their '
            . 'own id or the grant leaked.');

        foreach (self::SCREENS as $name => $uri) {
            $body = $this->body($uri, $staff->fresh());

            $this->assertStringNotContainsString(route('marketing.overview'), $body, sprintf(
                'The %s offered the marketing link to a staff member whom '
                . 'MarketingScreenAccess::refusal() turns away on arrival. A link to a refusal is '
                . 'the defect the partial\'s gate exists to prevent.',
                $name
            ));
        }
    }

    /** And the same staff member, once granted the permission, is shown it. */
    public function test_the_same_staff_member_granted_manage_marketing_is_shown_the_link(): void
    {
        [$merchant] = $this->makeTenant();

        $staff = $this->makeStaff($merchant);

        foreach (self::DOOR_PERMISSIONS as $permission) {
            $this->grantPermission($staff, $permission);
        }

        $this->grantPermission($staff, self::MARKETING);

        $this->assertNull($this->refusalFor($staff->fresh()),
            'Premise: the grant did not take, so the positive case below would be meaningless.');

        foreach (self::SCREENS as $name => $uri) {
            /*
             * THE REGION, NOT THE PAGE. This principal HOLDS `Manage Marketing`, so the sidebar
             * emits the overview URL on all thirteen pages whether the partial rendered or not.
             */
            $this->assertStringContainsString(
                route('marketing.overview'),
                $this->actionRegion($this->body($uri, $staff->fresh()), $name),
                sprintf('The %s withheld the marketing link from a staff member holding %s.',
                    $name, self::MARKETING)
            );
        }
    }

    /**
     * THE PRINCIPAL `@permission` WOULD HAVE GOT WRONG. The platform operator holds no Laratrust
     * role, so `isAbleTo()` refuses them — and `MarketingScreenAccess::refusal()` admits them.
     *
     * This case needs no region scoping to be meaningful, and says so: `Menu::permits()` IS
     * `isAbleTo()` alone, so the SIDEBAR entry is filtered out for this principal and the partial is
     * the only thing on the page that could emit the URL. Both assertions are made anyway, because
     * the second is the one that would survive the sidebar changing.
     */
    public function test_the_platform_operator_who_holds_no_role_is_shown_the_link(): void
    {
        [$merchant, $store] = $this->makeTenant();

        $operator = $this->makePlatformAdmin(['current_store' => $store->id]);

        $this->assertFalse($operator->fresh()->isAbleTo(self::MARKETING),
            'Premise: the operator must hold NO ' . self::MARKETING . ' row, or this case stops '
            . 'being about the operator path through the predicate.');

        $this->assertNull($this->refusalFor($operator->fresh()),
            'Premise: the marketing overview must ADMIT this operator, or the link is correctly '
            . 'absent and the assertion below would be wrong to demand it.');

        $region = $this->actionRegion($this->body('/analytics', $operator->fresh()), 'analytics centre');

        $this->assertStringContainsString(route('marketing.overview'), $region,
            'The analytics centre hid the marketing link from the platform operator — the exact '
            . 'principal @permission(\'' . self::MARKETING . '\') would have hidden it from, since '
            . 'Laratrust has no super-admin bypass.');
    }

    /**
     * `GAP-223(b)`: AN OPERATOR WHO HAS CHOSEN NO STORE IS REFUSED THE DESTINATION, so no screen may
     * offer the link. The predicate's second guard, driven rather than read.
     *
     * NO STATUS IS ASSERTED, AND THE REASON IS A MEASUREMENT RATHER THAN A STYLE CHOICE. The first
     * draft demanded 200 from `/analytics` and got **302** against correct behaviour:
     * `MerchantAnalyticsController::resolveStore()` carries the SAME `GAP-223(b)` guard as the
     * marketing predicate and refuses such an operator outright -- *"`dashboard` rather than
     * `back()` because `back()` on a refused GET resolves to this handler and loops"*. So on some
     * of these thirteen screens the question never arises, while others narrow their SCOPE to
     * `OperatorStoreSelection::NO_STORE` and render. `OperatorUnchosenStoreReportsTest` declines to
     * assert a status over its own five URIs for exactly this reason: the rule is about what is in
     * the response, not about its shape.
     *
     * SO THE REFUSAL IS KEYED ON ITS REASON, not on the 302. CLAUDE.md records that a bare 302 is
     * also what `['auth','xss','setlocate','verified']` gives, and that a gateless handler's own
     * "not found" branch is a 302 too -- a status alone cannot tell a gate from an accident. The
     * flash message is this handler's own signature.
     */
    public function test_an_operator_who_has_chosen_no_store_is_shown_no_link(): void
    {
        $this->makeTenant();

        $operator = $this->makePlatformAdmin(['current_store' => null]);

        $this->assertSame(MarketingScreenAccess::NO_STORE, $this->refusalFor($operator->fresh()),
            'Premise: an operator with no store chosen must be refused the overview for the '
            . 'NO_STORE reason specifically. A different refusal means this case is measuring a '
            . 'different guard than GAP-223(b).');

        $refused = $this->actingAs($operator->fresh())->get('/analytics');

        $refused->assertRedirect(route('dashboard'));
        $refused->assertSessionHas('error', __('No store is selected.'));

        foreach (self::SCREENS as $name => $uri) {
            $body = (string) $this->actingAs($operator->fresh())->get($uri)->getContent();

            $this->assertStringNotContainsString(route('marketing.overview'), $body, sprintf(
                'The %s offered the marketing link to an operator who has chosen no store, whom '
                . 'the overview refuses with NO_STORE. getCurrentStore() hands such a principal '
                . 'the literal store 1, which is what that guard exists to stop.',
                $name
            ));
        }
    }

    /**
     * The label is translated, and the page is laid out for it.
     *
     * THE PREMISE IS WHAT MAKES THIS REAL, AND THE MUTATION HARNESS PROVED IT: without the
     * `assertNotSame` below, deleting `"Marketing"` from `ar.json` left this case PASSING. The
     * expectation is `__('Marketing', [], 'ar')`, which falls back to the KEY when the entry is
     * gone -- so the page rendered `<span>Marketing</span>`, the expectation became
     * `<span>Marketing</span>`, and the assertion compared a broken page against an equally broken
     * translator. A key that renders identically in both languages is the one failure mode no page
     * assertion can see, which is why `CouponListShowsRedemptionsTest` carries the same premise.
     *
     * `__($key, [], 'ar')` AND NOT A BARE `__()`: the request's own `setlocate` middleware puts the
     * container's locale back, so a translator asked after driving the request answers in English.
     * That cost a red run on correct code in the sibling file.
     */
    public function test_an_arabic_merchant_sees_the_arabic_label(): void
    {
        $merchant = $this->permittedMerchant();

        $this->assertNotSame('Marketing', __('Marketing', [], 'ar'),
            'The marketing label has no `ar.json` entry, so an Arabic merchant reads English '
            . 'inside an RTL page -- and every assertion below would still pass, because the '
            . 'expectation falls back to the same key the page renders.');

        $merchant->language = 'ar';
        $merchant->save();

        /*
         * `User` IS `Cachable`. An Eloquent write does flush, but `CouponListShowsRedemptionsTest`
         * flushes explicitly at the same point and this file mirrors the proven fixture rather than
         * relying on the subtler of two readings -- CLAUDE.md records three measured false readings
         * from the cache layer, and a bilingual case that silently read the pre-save row would
         * assert the English label against an English page and pass.
         */
        (new \App\Models\User)->flushCache();

        $merchant = \App\Models\User::find($merchant->id);

        foreach (self::SCREENS as $name => $uri) {
            $body = $this->body($uri, $merchant->fresh());

            $this->assertStringContainsString('dir="rtl"', $body, sprintf(
                'The %s did not render right-to-left for an Arabic merchant.', $name
            ));

            $this->assertStringContainsString(
                '<span>' . __('Marketing', [], 'ar') . '</span>',
                $this->actionRegion($body, $name),
                sprintf('The %s showed an Arabic merchant an untranslated marketing label.', $name)
            );
        }
    }

    /**
     * THE PREDICATE IS THE DESTINATION'S OWN, not a second rule — the mirror of (a)'s last test.
     *
     * Comments stripped: CLAUDE.md records eight occasions on which a census was satisfied or broken
     * by prose ABOUT the thing it measures, and this partial's docblock names `@permission` four
     * times while explaining why it must not be used.
     */
    public function test_the_links_gate_is_the_same_predicate_the_marketing_route_enforces(): void
    {
        $partial = $this->sourceWithoutComments('resources/views/marketing/_marketing_link.blade.php');

        $this->assertStringContainsString('MarketingSection::permitsOverview', $partial,
            'The reverse link no longer asks MarketingSection::permitsOverview(). A second copy of '
            . 'the checks would drift from the gate behind the link.');

        $this->assertStringNotContainsString('@permission', $partial,
            'The link is gated by @permission, which is isAbleTo() alone: it refuses the platform '
            . 'operator, whom the marketing overview admits.');

        $controller = $this->sourceWithoutComments(
            'app/Http/Controllers/MarketingOverviewController.php'
        );

        $this->assertStringContainsString('MarketingSection::permitsOverview', $controller,
            'MarketingOverviewController no longer asks the predicate this link asks, so the link '
            . 'and the gate are now two rules that can drift.');

        $section = $this->sourceWithoutComments('app/Support/Marketing/MarketingSection.php');

        $this->assertStringContainsString('MarketingScreenAccess::refusal', $section,
            'MarketingSection::permitsOverview() no longer delegates to the shared predicate the '
            . 'five marketing screens use, so the link, the overview and the section have become '
            . 'three rules.');
    }
}
