<?php

namespace App\View\Composers;

use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

/**
 * `P03-C-02` — THE SECOND BRANCH OF THE FRONT-DOOR ROW, IMPLEMENTED HOST-SIDE.
 * =================================================================================================
 *
 * The row's gap is *"seven well-built, well-tested pages that no visitor path reaches … an
 * unreferenced island reachable only by typing the URL"*, and its `Next action` names two branches:
 * either `/platform` becomes what `/` serves, **or** the LandingPage content links to it. This
 * class is the second branch. `PHASE-03-C-FAMILY-DISPOSITIONS.md` §2 records the decision and why
 * the first branch is left as the operator's switch.
 *
 * WHY THIS IS NOT THE OPERATOR ACTION THE ROW WAS PREVIOUSLY READ AS.
 * The earlier reading was that an operator can already add a nav item of type `custom` whose slug
 * is `/platform`, through `landing-page::landingpage.menubar.index`, so no code was needed. That
 * measurement is correct and is kept in `PlatformFrontDoorTest`'s docblock. **It answers a
 * different question.** A capability nobody has configured links to nothing, and the row's gap is
 * about what a visitor reaches, not about what an operator could arrange. So the link ships, and
 * the operator's nav remains theirs to arrange on top of it.
 *
 * ===========================================================================================
 *  WHY A VIEW COMPOSER AND A STACK, RATHER THAN AN EDIT OR AN OVERRIDE VIEW
 * ===========================================================================================
 *
 * `packages/workdo/` is vendored and is not edited. The layout offers exactly two host-usable
 * extension points, measured in its own source: `@include('layouts.cookie_consent')` -- a host view,
 * but a cookie banner is the wrong place for this -- and `@stack('campaignsPage')`, which sits in
 * the page's content flow just after the banner. A composer pushing into that stack is how
 * `Workdo\Campaigns\app\Providers\ViewComposer` reaches the same page, so this is the surface's
 * native mechanism and not a workaround. Stacks concatenate, so Campaigns' own content is
 * unaffected whether or not that module is installed.
 *
 * A verbatim override view under `resources/views/vendor/landing-page/` would be the other host
 * route (P1-SEC-75 uses it for two Helpdesk views), and it is the wrong trade here: the layout is
 * **784 lines** and reads 28 settings keys of which it guards only 12, so a copy would duplicate
 * sixteen unguarded subscripts -- each of which answers HTTP 500 on a missing row -- into
 * first-party code, in order to add four anchors.
 *
 * ===========================================================================================
 *  THE ROUTE GUARD IS NOT DEFENSIVE NOISE
 * ===========================================================================================
 *
 * `/` is the platform's front door and it is already one missing settings row away from a white
 * error page (the sixteen unguarded subscripts above, enumerated in `PlatformFrontDoorTest`). A
 * composer that threw would add a second way to break it, and it would break it for every
 * anonymous visitor at once. `Route::has()` on each name means the worst case is that the section
 * is absent, which is the state this change improves on rather than a new failure.
 *
 * Registered BY NAME in `ViewServiceProvider`, for the reason the two composers above it give:
 * the `landing-page::` namespace exists only while the module is loaded. Here it always is --
 * `LandingPage` is one of the two entries in `PackageServiceProvider::$staticAddons`, so its
 * provider and views resolve with `add_on_managers` empty -- but the registration costs nothing
 * either way and a composer for a view that never renders does nothing.
 */
class LandingPageOfficialSiteLink
{
    /**
     * The vendored landing page layout, which `HomeController::Landing()` renders for `/`.
     *
     * `layouts.tab` is deliberately NOT here. The Campaigns composer lists it because the module's
     * settings tab needs its own push; this section belongs on the public page only.
     */
    public const VIEWS = ['landing-page::layouts.landingpage'];

    /**
     * Every route the pushed partial links to. All four must resolve or nothing is pushed, because
     * a partly-rendered section whose `route()` call throws would answer 500 at `/`.
     */
    public const REQUIRED_ROUTES = [
        'platform.home',
        'platform.features',
        'platform.pricing',
        'platform.docs.index',
    ];

    /**
     * The stack the vendored layout renders, and the single reason this works without an edit.
     *
     * `PlatformFrontDoorTest::test_premise_the_vendored_layout_still_renders_the_stack_the_link_is_pushed_into`
     * asserts it is still in the layout's source. Without that premise the failure would be
     * invisible in exactly the way CLAUDE.md warns about: the page would answer 200, the chrome
     * would be perfect, and the island would quietly be unlinked again.
     */
    public const STACK = 'campaignsPage';

    public function compose(View $view): void
    {
        foreach (self::REQUIRED_ROUTES as $name) {
            if (! Route::has($name)) {
                return;
            }
        }

        $view->getFactory()->startPush(self::STACK, view('platform.official_site_link'));
    }
}
