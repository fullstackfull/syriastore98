<?php

namespace Tests\Feature\Iam;

use App\Support\Iam\OperatorAreas;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\Feature\Security\SecurityTestCase;

/**
 * `IAM-001` — EVERY OPERATOR-GATED ROUTE IS EITHER IN A DECLARED AREA OR IN A DECLARED RESIDUAL.
 * =================================================================================================
 *
 * WHY THIS IS THE LOAD-BEARING TEST OF THE FEATURE. `OperatorAreaAccess` can only refuse what it
 * can NAME. A new operator route under a path segment nobody declared is a route a restricted staff
 * account reaches silently, and nothing else in the suite would say so — which is exactly the
 * second-door shape `GAP-198` paid for: the two-person-approval action list was built by reading
 * the operator SURFACE and missed `plan.destroy`, because that route sits in the ordinary `auth`
 * group with its authorisation in the handler.
 *
 * CLAUDE.md: *"when a census hunts for something dangerous, enumerate the SAFE set instead"* — a
 * list of dangerous spellings is always short by the one nobody thought of. So the safe set is
 * `OperatorAreas::AREAS` plus `RESIDUAL_PREFIXES`, and anything else fails. Both directions are
 * asserted, because a declared area with no routes is a stale declaration and a stale declaration
 * is how a vocabulary stops describing the product.
 *
 * READ FROM THE BOOTED ROUTER AND NOT FROM `routes/web.php` AS TEXT. CLAUDE.md records a schedule
 * census that read the file and was blind to seven of eleven commands; here the hazard is the same
 * in two ways — route-level middleware is attached per declaration, and a later declaration for the
 * same method+URI REPLACES an earlier one, silently dropping its middleware.
 *
 * `getAction('middleware')` AND NOT `gatherMiddleware()`, measured: the latter resolves each route's
 * controller to collect controller middleware, which constructs `SspayController` and friends,
 * which call `getSuperAdminAllSetting()` and hit the database at route-collection time. The
 * route-level middleware this test is about is in the action array.
 */
class OperatorAreaCensusTest extends SecurityTestCase
{
    /**
     * @return array<string, list<string>> uri => list of operator-gated methods
     */
    private function operatorGatedRoutes(): array
    {
        $found = [];

        foreach (RouteFacade::getRoutes() as $route) {
            $middleware = (array) ($route->getAction('middleware') ?? []);

            foreach ($middleware as $entry) {
                if (is_string($entry) && str_contains($entry, 'PlatformOperatorOnly')) {
                    $found[$route->uri()] = $route->methods();

                    break;
                }
            }
        }

        return $found;
    }

    private function isResidual(string $uri): bool
    {
        foreach (OperatorAreas::RESIDUAL_PREFIXES as $prefix) {
            if ($uri === $prefix || str_starts_with($uri, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    /** FORWARD: no operator route is ungoverned and undeclared. */
    public function test_every_operator_gated_route_is_declared(): void
    {
        $routes = $this->operatorGatedRoutes();

        $this->assertNotEmpty($routes, 'the census found no operator-gated routes at all');

        $undeclared = [];

        foreach (array_keys($routes) as $uri) {
            if ($this->isResidual($uri)) {
                continue;
            }

            if (OperatorAreas::forPath($uri) !== null) {
                continue;
            }

            $undeclared[] = $uri;
        }

        sort($undeclared);

        $this->assertSame([], $undeclared,
            'these operator-gated routes belong to no declared area and no declared residual, so a '
            . 'restricted staff account reaches them silently. Add the first path segment to '
            . 'OperatorAreas::AREAS, or the family to RESIDUAL_PREFIXES with the reason: '
            . implode(', ', $undeclared));
    }

    /** BACKWARD: every declared area still has at least one route. */
    public function test_every_declared_area_still_exists(): void
    {
        $routes = array_keys($this->operatorGatedRoutes());

        $empty = [];

        foreach (OperatorAreas::AREAS as $area) {
            $has = false;

            foreach ($routes as $uri) {
                if (OperatorAreas::forPath($uri) === $area) {
                    $has = true;

                    break;
                }
            }

            if (! $has) {
                $empty[] = $area;
            }
        }

        $this->assertSame([], $empty,
            'these declared areas have no operator-gated route, so the vocabulary has stopped '
            . 'describing the product: ' . implode(', ', $empty));
    }

    /** BACKWARD, the other half: every declared residual still has at least one route. */
    public function test_every_declared_residual_still_exists(): void
    {
        $routes = array_keys($this->operatorGatedRoutes());

        $empty = [];

        foreach (OperatorAreas::RESIDUAL_PREFIXES as $prefix) {
            $has = false;

            foreach ($routes as $uri) {
                if ($this->isResidual($uri) && ($uri === $prefix || str_starts_with($uri, $prefix . '/'))) {
                    $has = true;

                    break;
                }
            }

            if (! $has) {
                $empty[] = $prefix;
            }
        }

        $this->assertSame([], $empty,
            'these residual families no longer exist and should be removed from the declaration, '
            . 'because a stated boundary that is not real understates this control\'s reach: '
            . implode(', ', $empty));
    }

    /**
     * THE RESIDUAL IS A STATED FACT AND IS ASSERTED AS ONE.
     *
     * If somebody brings the Lynomia or Zid families under an area, this case fails and they must
     * delete the sentence in `OperatorAreaAccess`'s docblock that says a restricted account reaches
     * them — rather than leaving a false reassurance in place, which is the stale-claim failure
     * this project has recorded repeatedly.
     */
    public function test_the_residual_families_are_the_two_declared_ones(): void
    {
        $this->assertSame(
            ['super-admin/lynomia-integration', 'zid'],
            OperatorAreas::RESIDUAL_PREFIXES
        );

        $residual = array_values(array_filter(
            array_keys($this->operatorGatedRoutes()),
            fn (string $uri): bool => $this->isResidual($uri)
        ));

        $this->assertNotEmpty($residual, 'the declared residual matches no route');
    }

    /** The path reader takes the segment from the path and refuses anything else. */
    public function test_the_path_reader_only_answers_for_platform_paths(): void
    {
        $this->assertSame('analytics', OperatorAreas::forPath('platform/analytics'));
        $this->assertSame('analytics', OperatorAreas::forPath('/platform/analytics/'));
        $this->assertSame('stores', OperatorAreas::forPath('platform/stores/7'));

        $this->assertNull(OperatorAreas::forPath('platform'));
        $this->assertNull(OperatorAreas::forPath(''));
        $this->assertNull(OperatorAreas::forPath(null));
        $this->assertNull(OperatorAreas::forPath('zid/4/orders'));
        $this->assertNull(OperatorAreas::forPath('dashboard'));

        // A segment that merely CONTAINS a declared area is not that area.
        $this->assertNull(OperatorAreas::forPath('platform/analytics-export'));
        $this->assertNull(OperatorAreas::forPath('notplatform/analytics'));
    }

    /**
     * EVERY VALUE IN THE SEGMENT MAP IS A DECLARED AREA, AND THE MAP IS NOT EMPTY.
     *
     * A map entry pointing at an undeclared area would make `permits()` ask `in_array()` against a
     * set that can never contain it, so the route would be refused for EVERY restricted account
     * with no way to grant it — a silent, unfixable denial rather than a scope.
     */
    public function test_every_segment_map_value_is_a_declared_area(): void
    {
        $this->assertNotSame([], OperatorAreas::SEGMENT_AREAS);

        foreach (OperatorAreas::SEGMENT_AREAS as $segment => $area) {
            $this->assertTrue(
                OperatorAreas::isKnown($area),
                'the segment ' . $segment . ' maps to the undeclared area ' . $area
            );

            $this->assertContains(
                $area,
                OperatorAreas::grantable(),
                'the segment ' . $segment . ' maps to an area nobody can be granted'
            );

            $this->assertNotSame('platform', $segment, 'the map is for paths OUTSIDE platform/');
        }
    }

    /**
     * THE EIGHT ROUTES THE CENSUS FOUND ON ITS FIRST RUN, PINNED BY NAME.
     *
     * They are the consequential ones — withdrawing a plan from sale, a subscription refund,
     * approving a bank transfer — and they are outside `platform/`, which is why a vocabulary keyed
     * on that prefix alone would have left them ungoverned. Pinned so that a later change which
     * moves or renames one has to say so here rather than quietly dropping it out of every area.
     */
    public function test_the_consequential_routes_outside_the_platform_prefix_are_governed(): void
    {
        $expected = [
            'order_approve/{id}' => 'payments',
            'order_reject/{id}' => 'payments',
            'refund/{id}/{user_id}' => 'payments',
            'plan-disable' => 'plans',
            'plan-coupon' => 'plans',
            'plan-coupon/create' => 'plans',
        ];

        $gated = $this->operatorGatedRoutes();

        foreach ($expected as $uri => $area) {
            $this->assertArrayHasKey($uri, $gated, $uri . ' is no longer operator-gated');
            $this->assertSame($area, OperatorAreas::forPath($uri), $uri . ' is no longer in ' . $area);
        }
    }

    /**
     * THE TWO AREA VOCABULARIES MUST AGREE WHERE THEY BOTH SPEAK.
     *
     * `SEGMENT_AREAS` maps a request path's first segment to an area; `ACTION_AREAS` maps a
     * GOVERNED action to one, because `RequiresTwoPersonApproval` holds requests before the route
     * middleware that would otherwise ask, and the only thing it has resolved at that point is the
     * action. Two declarations of "which area is this" can drift, so this asserts:
     *
     *   - every `ACTION_AREAS` value is a declared area;
     *   - every governed action is in `ACTION_AREAS` — an action with no area means the door asks
     *     nothing and a restricted operator can record it, which is the defect that put the map
     *     here in the first place;
     *   - where a governed action's uri first segment IS in `SEGMENT_AREAS`, the two agree.
     *
     * `plan.delete`'s uri is `plan/{plan}`, whose first segment is deliberately NOT in the path
     * vocabulary, so the third check covers `plan.disable` only. That asymmetry is the point rather
     * than an omission: a path-keyed area would have left the deletion door open.
     */
    public function test_a_governed_actions_area_agrees_with_the_path_vocabulary(): void
    {
        $governed = $this->governedActionsByUri();

        $this->assertNotEmpty($governed, 'no governed actions were found, so this census measures nothing');

        foreach (OperatorAreas::ACTION_AREAS as $action => $area) {
            $this->assertContains($area, OperatorAreas::AREAS, $action . ' names an undeclared area');
        }

        foreach ($governed as $action => $uri) {
            $this->assertNotNull(
                OperatorAreas::forAction($action),
                $action . ' is governed by the two-person door but belongs to no area, so a restricted '
                . 'operator can have it recorded'
            );

            $segment = explode('/', $uri)[0];

            if (array_key_exists($segment, OperatorAreas::SEGMENT_AREAS)) {
                $this->assertSame(
                    OperatorAreas::SEGMENT_AREAS[$segment],
                    OperatorAreas::forAction($action),
                    $action . ': the path vocabulary and the action vocabulary disagree'
                );
            }
        }
    }

    /**
     * The governed actions read from the middleware itself, so this census cannot be satisfied by a
     * copy of the list. Reflection because `GOVERNED` is private, which it should stay.
     *
     * @return array<string,string> action => uri
     */
    private function governedActionsByUri(): array
    {
        $map = (new \ReflectionClass(\App\Http\Middleware\RequiresTwoPersonApproval::class))
            ->getConstant('GOVERNED');

        $out = [];

        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $name = ltrim((string) $route->getActionName(), '\\');

            if (isset($map[$name])) {
                $out[$map[$name]] = $route->uri();
            }
        }

        return $out;
    }

    /** The self-governing area is declared, and it is not grantable. */
    public function test_the_self_governing_area_is_declared_but_never_grantable(): void
    {
        $this->assertContains(OperatorAreas::SELF_GOVERNING, OperatorAreas::AREAS);
        $this->assertNotContains(OperatorAreas::SELF_GOVERNING, OperatorAreas::grantable());

        $this->assertSame(
            count(OperatorAreas::AREAS) - 1,
            count(OperatorAreas::grantable()),
            'exactly one area is reserved'
        );
    }
}
