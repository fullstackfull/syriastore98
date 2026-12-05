<?php

namespace Tests\Unit\Support;

use App\Support\Help\ContextualHelp;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * PHASE 06 `SUPPORT-002` — THE COVERAGE HALF OF «مساعدة سياقية», WHICH IS WHAT THE ROW ASKED FOR.
 * =================================================================================================
 *
 * `ContextualHelpTest` proves the MECHANISM: a surface resolves, its articles exist in both
 * languages, a hostile key reads no file. It says nothing at all about how much of the panel the
 * mechanism is pointed at, and `MASTER-PLAN-REQUIREMENT-TRACEABILITY.md`'s `SUPPORT-002` gap (a) is
 * exactly that: *"the surface COVERAGE of contextual help, not its mechanism.
 * `ContextualHelp::surfaceForRoute()` answers null for most of the panel and its own docblock
 * records that as expected rather than a defect"*.
 *
 * MEASURED BEFORE THIS TEST EXISTED, by driving `surfaceForRoute()` over the booted route table:
 * **537** named GET routes behind `web` + `auth` and not `PlatformOperatorOnly`, of which **86**
 * resolved a surface and **451** answered null — **16.0%**, spread over **181** first segments.
 *
 * -------------------------------------------------------------------------------------------------
 * THE SAFE SET IS ENUMERATED, NEVER A LIST OF SCREENS THAT LOOK LIKE THEY NEED HELP.
 *
 * CLAUDE.md: *"when a census hunts for something dangerous, enumerate the SAFE set instead. A list
 * of dangerous spellings is always short by the one nobody thought of."* A census that listed the
 * screens it expected to carry help would be short by every screen added after it was written —
 * which is the whole reason this requirement sat at 16% with a green suite. So the question is
 * inverted: EVERY merchant panel screen is a finding unless it is one of two safe things —
 *
 *   1. its route resolves a surface through `ContextualHelp::surfaceForRoute()`, or
 *   2. its first route segment is declared in `ContextualHelp::SEGMENTS_WITH_NO_MERCHANT_HELP`
 *      WITH A STATED REASON.
 *
 * A new merchant screen is therefore a RED TEST until somebody decides which it is, and the only
 * way to make it pass is to answer the question. Both halves are necessary: a census with only (1)
 * would demand help prose for a payment provider's callback URL, and a census with only (2) is
 * satisfied by declaring the whole panel exempt — which is why
 * `the_core_merchant_screens_resolve_a_surface` pins a named floor that no exclusion can reach.
 *
 * -------------------------------------------------------------------------------------------------
 * THE EXCLUSIONS ARE A CLAIM ABOUT ROUTES AND ARE CHECKED AGAINST THE ROUTER.
 *
 * `every_declared_exclusion_names_at_least_one_registered_route` is `ContextualHelpTest`'s existing
 * ratchet on the MAPPED segments applied to the excluded ones, for the same reason: a renamed route
 * silently turns an exclusion into a lie, and nothing else in the suite would say so.
 */
class ContextualHelpPanelCoverageTest extends TestCase
{
    /**
     * SCREENS A MERCHANT CAN REACH AND MUST BE ABLE TO GET HELP ON.
     *
     * One per functional area that this slice claims, named by route rather than by segment,
     * because the segment is what the implementation keys on and asserting it against itself would
     * prove nothing. If a mapping is dropped, or an area is quietly moved into the exclusion map to
     * make the census pass, this is what reddens.
     *
     * @return array<string, string>  route name => the surface it must resolve to
     */
    private const CORE_MERCHANT_SCREENS = [
        'dashboard' => 'overview',
        'product.index' => 'products',
        'category.index' => 'products',
        'product-attributes.index' => 'products',
        'product-brand.index' => 'products',
        'order.index' => 'orders',
        'refund-request.index' => 'orders',
        'customer.index' => 'customers',
        'customer-segments.index' => 'customers',
        'wishlist.index' => 'customers',
        'coupon.index' => 'promotions',
        'flash-sale.index' => 'promotions',
        'newsletter.index' => 'promotions',
        'reports.index' => 'reports',
        'analytics.index' => 'reports',
        'shipping-zone.index' => 'shipping',
        'shipping-method.index' => 'shipping',
        'deliveryboy.index' => 'shipping',
        'warehouses.index' => 'inventory',
        'inventory.index' => 'inventory',
        'setting.index' => 'settings',
        'taxes.index' => 'settings',
        'currency.index' => 'settings',
        'pages.index' => 'content',
        'menus.index' => 'content',
        'blog.index' => 'content',
        'faqs.index' => 'content',
        'support_ticket.index' => 'support',
        'support-access.index' => 'support',
        'pos.index' => 'pos',
        'finance.index' => 'account',
        'kyc.index' => 'account',
        'theme.index' => 'storefront',
        'users.index' => 'staff',
        'roles.index' => 'staff',
        'module.index' => 'plan',
    ];

    /**
     * Every named GET route a signed-in merchant can reach: `web` + `auth`, minus the platform
     * operator's own screens, which `SUPPORT-002` does not ask about — it is MERCHANT support.
     *
     * @return array<string, string>  route name => uri
     */
    private function merchantPanelScreens(): array
    {
        $screens = [];

        foreach (app('router')->getRoutes() as $route) {
            $name = (string) $route->getName();

            if ($name === '' || ! in_array('GET', $route->methods(), true)) {
                continue;
            }

            /*
             * `middleware()` AND NOT `gatherMiddleware()`, AND THE DIFFERENCE IS A RED TEST I HIT.
             *
             * `gatherMiddleware()` adds CONTROLLER middleware, and to read that it must RESOLVE
             * THE CONTROLLER out of the container. One of this application's controllers reaches
             * `getSuperAdminAllSetting()` while being constructed, which queries `users` — so the
             * first draft of this case died with *"SQLSTATE[HY000]: no such table: users"* in a
             * Unit test that touches no model and asserts nothing about data. Enumerating a route
             * table is not supposed to be a database operation.
             *
             * `middleware()` reads the route's own action, into which the router has already
             * merged every GROUP's middleware — which is where `web`, `auth` and
             * `PlatformOperatorOnly` all come from here. Measured against the other reader before
             * being trusted: both select exactly the same 537 routes, with no route in one and not
             * the other.
             */
            $middleware = $route->middleware();

            if (! in_array('web', $middleware, true) || ! in_array('auth', $middleware, true)) {
                continue;
            }

            foreach ($middleware as $layer) {
                /* `PlatformOperatorOnly` is matched on the CLASS, which is how the route declares
                   it; the aliases in play here are `web`, `auth`, `xss`, `setlocate` and
                   `verified`, measured. */
                if (is_string($layer) && str_contains($layer, 'PlatformOperatorOnly')) {
                    continue 2;
                }
            }

            $screens[$name] = $route->uri();
        }

        return $screens;
    }

    #[Test]
    public function every_merchant_panel_screen_is_either_covered_or_declared_without_help(): void
    {
        $undecided = [];

        foreach ($this->merchantPanelScreens() as $name => $uri) {
            if (ContextualHelp::surfaceForRoute($name) !== null) {
                continue;
            }

            if (array_key_exists(explode('.', $name)[0], ContextualHelp::SEGMENTS_WITH_NO_MERCHANT_HELP)) {
                continue;
            }

            $undecided[] = $name . ' [' . $uri . ']';
        }

        sort($undecided);

        $this->assertSame(
            [],
            $undecided,
            "These merchant panel screens neither resolve a contextual-help surface nor are declared\n"
            . "as screens that should not carry one. `SUPPORT-002`'s gap (a) is this number.\n"
            . "Either add the route's first segment to `ContextualHelp::routeSegments()` -- pointing at a\n"
            . "surface whose articles genuinely answer that screen -- or declare the segment in\n"
            . "`ContextualHelp::SEGMENTS_WITH_NO_MERCHANT_HELP` with the reason it should not.\n"
            . "Padding the map with a surface that does not answer the screen is worse than either.\n\n"
            . implode("\n", $undecided)
        );
    }

    #[Test]
    public function the_core_merchant_screens_resolve_a_surface(): void
    {
        $wrong = [];

        foreach (self::CORE_MERCHANT_SCREENS as $route => $expected) {
            $actual = ContextualHelp::surfaceForRoute($route);

            if ($actual !== $expected) {
                $wrong[] = $route . ': expected surface `' . $expected . '`, got '
                    . ($actual === null ? 'NULL' : '`' . $actual . '`');
            }
        }

        $this->assertSame(
            [],
            $wrong,
            "A named core merchant screen stopped resolving its surface.\n"
            . 'This is the floor the exclusion map cannot reach: the census above is satisfiable by '
            . "declaring the panel exempt, and this is what stops that being a passing run.\n\n"
            . implode("\n", $wrong)
        );
    }

    #[Test]
    public function every_declared_exclusion_states_a_reason(): void
    {
        $thin = [];

        foreach (ContextualHelp::SEGMENTS_WITH_NO_MERCHANT_HELP as $segment => $reason) {
            if (! is_string($segment) || $segment === '') {
                $thin[] = '(a non-string or empty segment key)';
                continue;
            }

            /* A REASON, NOT A SHRUG. 40 characters is not a quality bar -- nothing can assert that
               -- but it does stop `'operator'` and `'n/a'`, which is how an exclusion list becomes
               a way of not answering the question. */
            if (! is_string($reason) || strlen(trim($reason)) < 40) {
                $thin[] = $segment;
            }
        }

        sort($thin);

        $this->assertSame(
            [],
            $thin,
            "An excluded route segment carries no stated reason. An exclusion without a reason is\n"
            . "indistinguishable from an oversight, and this census would then be a way of hiding\n"
            . "uncovered screens rather than a way of counting them.\n\n"
            . implode("\n", $thin)
        );
    }

    #[Test]
    public function no_segment_is_both_mapped_and_declared_without_help(): void
    {
        $both = array_intersect(
            array_keys(ContextualHelp::routeSegments()),
            array_keys(ContextualHelp::SEGMENTS_WITH_NO_MERCHANT_HELP)
        );

        sort($both);

        $this->assertSame(
            [],
            array_values($both),
            'A route segment is both mapped to a help surface and declared as needing no help. '
            . 'The map wins at run time, so the declaration is a false statement in the source that '
            . "a reader would believe.\n\n" . implode("\n", $both)
        );
    }

    #[Test]
    public function every_declared_exclusion_names_at_least_one_registered_route(): void
    {
        $segments = [];

        foreach (app('router')->getRoutes() as $route) {
            $name = (string) $route->getName();

            if ($name !== '') {
                $segments[explode('.', $name)[0]] = true;
            }
        }

        $dead = [];

        foreach (array_keys(ContextualHelp::SEGMENTS_WITH_NO_MERCHANT_HELP) as $segment) {
            if (! isset($segments[$segment])) {
                $dead[] = $segment;
            }
        }

        sort($dead);

        $this->assertSame(
            [],
            $dead,
            "A segment is declared as needing no merchant help, and no registered route carries it.\n"
            . 'The same ratchet `ContextualHelpTest` puts on the MAPPED segments: a renamed route '
            . "turns an exclusion into a statement about nothing, and nothing else would say so.\n\n"
            . implode("\n", $dead)
        );
    }
}
