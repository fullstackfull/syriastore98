<?php

namespace Tests\Support\Security;

use App\Http\Middleware\DocumentationEditorialAccessOnly;
use App\Http\Middleware\KycReviewerOnly;
use App\Http\Middleware\PlatformOperatorOnly;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;

/**
 * HOW A CENSUS RECOGNISES A PLATFORM-OPERATOR SCREEN — in ONE place, because three had a copy.
 * =================================================================================================
 *
 * `str_contains($middleware, 'PlatformOperatorOnly')` was written three times, in three files, by
 * three workstreams, and on 2026-12-02 all three went blind at once. Owner ruling `I10`/`I19`
 * replaced the gate on `platform/documentation` and `platform/documentation/{category}/{article}`
 * with `DocumentationEditorialAccessOnly` — a NAMED RULE whose operator limb is
 * `PlatformOperatorOnly`'s own — so that a delegated reviewer is not `abort(403)`ed before the
 * handler runs. Nothing about the screens changed. What changed is the spelling of the gate, and
 * each census reported its own blindness as a fact about the product:
 *
 *   `OperatorPlatformNavigationTest`      "platform.documentation.index is no longer a
 *                                          parameterless platform/<x> GET screen behind the
 *                                          operator gate"  — it is.
 *   `OperatorContrastSurfaceCensusTest`   "a declared NOT_A_SURFACE entry no longer names a live
 *                                          operator-gated GET route"  — it does, and the reason
 *                                          still applies; the exemption read as STALE, which is
 *                                          the false reading that gets an exemption deleted and
 *                                          the screen silently re-enrolled.
 *   `HostUtilityCensusPopulationTest`     "these routes were in GAP-179's operator-gated GET
 *                                          population and are not any more" — that one is TRUE,
 *                                          see the note on scope below.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE SAFE SET IS ENUMERATED: *WHICH RULES ADMIT THE OPERATOR*, NOT *WHICH SPELLINGS LOOK LIKE A
 *  GATE*.
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md: *A SAFE-SET CENSUS HAS TWO AXES AND INVERTING ONLY THE FIRST IS NOT ENOUGH: what
 * counts as SAFE, and how the thing is RECOGNISED.* All three censuses had inverted the first axis
 * correctly — every one computes its subject from the booted route table rather than a typed list —
 * and all three recognised membership by one spelling. A fourth spelling will arrive; what this
 * trait buys is that it then has to be declared in ONE file, and the declaration is the place the
 * operator limb is written down.
 *
 * `NAMED_OPERATOR_RULES` IS NOT A LOOPHOLE AND IT IS NOT THE RECOGNITION EITHER. A census that
 * asks "is this an operator screen" should treat a screen behind an undeclared rule as IN, and
 * `OperatorPlatformNavigationTest::test_every_operator_screen_is_gated_and_every_named_rule_is_declared`
 * is the one place the declared set is pinned against the booted table in BOTH directions — a new
 * rule fails it until somebody writes down what the rule is, and a declared rule that gates nothing
 * fails it rather than leaving a stale exemption behind. Cited rather than copied: a second copy of
 * a set comparison is the same hazard as a second copy of a figure.
 *
 * -------------------------------------------------------------------------------------------------
 *  SCOPE: A CENSUS WHOSE POPULATION *IS* THE MIDDLEWARE MUST NOT USE THIS.
 * -------------------------------------------------------------------------------------------------
 *
 * `HostUtilityCensusPopulationTest` pins GAP-179's dated population, which is BY DEFINITION the
 * routes its `PlatformOperatorOnly` filter found — the figures and ratios attributed to it were
 * measured over exactly that set. Widening its filter would silently redefine the population the
 * register's numbers belong to, so that census declares the DEPARTURE instead, and is right to.
 * Two censuses asking what looks like the same question have different right answers, which is why
 * this is a shared recognition and not a shared route list.
 *
 * -------------------------------------------------------------------------------------------------
 *  READ FROM THE BOOTED TABLE, NEVER FROM `routes/web.php`.
 * -------------------------------------------------------------------------------------------------
 *
 * A later declaration replaces an earlier one for the same method+uri and silently drops the
 * earlier middleware, so a file-reading census credits middleware that is not there. Enumerating
 * the table also needs a database in this application — several payment-gateway controllers query
 * `users` from their constructors — which is why every consumer of this trait is a Feature test.
 */
trait RecognisesOperatorGatedRoutes
{
    /**
     * THE NAMED RULES THAT ADMIT THE PLATFORM OPERATOR, each with the limb that does it.
     *
     * THE LIMB AND ITS ORDERING, not a reassurance. There is no super-admin bypass in this
     * codebase: operator status is a string comparison on `users.type` and `isAbleTo()` ALONE
     * REFUSES the platform operator, so a named rule that forgets its operator limb — or asks a
     * permission before it — locks the operator out of their own screen, and a census that trusted
     * the rule's name would then demand a navigation entry for a screen the request refuses.
     *
     * VERIFIED BY READING THE CHAIN, 2026-12-02, and driven end to end by
     * `OperatorPlatformNavigationTest::test_the_operator_can_open_every_platform_screen_the_navigation_offers`:
     *
     *   `DocumentationEditorialAccessOnly::handle()`
     *     -> `$user = auth()->user()`; a null user is PASSED ON, because `auth` runs first and owns
     *        the anonymous case (`PlatformOperatorOnly` has the identical early return);
     *     -> `DocumentationEditorialAccess::allows($user)`
     *          -> `! $actor instanceof User` -> false. FIRST, and the order is the control:
     *             `customers` has a `type` column in `Customer::$fillable`, and CLAUDE.md records a
     *             `Customer` typed `super admin` reaching a real handler and disabling a plan.
     *          -> `UserPolicy::isOperator($actor)` -> TRUE. The operator limb, BEFORE
     *             `isAbleTo('Review Documentation')` and before the delegation lookup.
     *
     * @var array<class-string, string> rule => how it admits the platform operator
     */
    private const NAMED_OPERATOR_RULES = [
        DocumentationEditorialAccessOnly::class =>
            'App\Support\Docs\DocumentationEditorialAccess::allows() — `instanceof User` first, '
            . 'then UserPolicy::isOperator() returning true, BEFORE the Review Documentation '
            . 'permission and the documentation_reviewers delegation lookup. Owner ruling I10/I19; '
            . 'the only principal it admits that PlatformOperatorOnly did not is a user holding '
            . 'that permission AND an unrevoked delegation row, which only the operator can write.',
        KycReviewerOnly::class =>
            'App\Support\Kyc\KycAccess::permitsReview() — `instanceof User` first, then '
            . 'UserPolicy::isOperator() returning true, BEFORE the KycReviewers::isDelegate() '
            . 'lookup. Owner-delegated ruling J31; the only principal it admits that '
            . 'PlatformOperatorOnly did not is a user holding Review Store Verification AND an '
            . 'unrevoked kyc_reviewers row, which only the operator can write. Its decision door '
            . 'is NARROWER still — KycAccess::permitsReviewOf() adds a conflict-of-interest clause '
            . 'so a delegate cannot approve a verification of their own tenant — but that is a '
            . 'per-RECORD check inside the handler, not part of what admits a principal to the '
            . 'screen, which is what this list is about.',
    ];

    /** @return list<class-string> */
    private function declaredNamedOperatorRules(): array
    {
        return array_keys(self::NAMED_OPERATOR_RULES);
    }

    /**
     * The route's resolved middleware, with any `:parameters` kept as written.
     *
     * @return list<string>
     */
    private function resolvedMiddlewareOf(RoutingRoute $route): array
    {
        return array_values(array_filter(
            app('router')->gatherRouteMiddleware($route), 'is_string'));
    }

    /**
     * Does this route carry the operator gate, or a rule declared above?
     *
     * MATCHED ON THE CLASS, NOT ON A SUBSTRING. `str_contains($m, 'PlatformOperatorOnly')` is also
     * true of a class merely NAMED after it, and a bare class comparison says what it means.
     */
    private function routeIsOperatorGated(RoutingRoute $route): bool
    {
        $accepted = array_merge([PlatformOperatorOnly::class], $this->declaredNamedOperatorRules());

        foreach ($this->resolvedMiddlewareOf($route) as $middleware) {
            if (in_array(explode(':', $middleware)[0], $accepted, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every GET route behind the operator gate or a declared named rule.
     *
     * Keyed by route name, falling back to the uri for the handful of operator routes declared as
     * closures with no name — which is how `census-host-utility-surfaces.php` emits them too.
     *
     * @return array<string, string> route name (or uri) => uri
     */
    private function operatorGatedGetRoutes(): array
    {
        $routes = [];

        foreach (Route::getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }

            if (! $this->routeIsOperatorGated($route)) {
                continue;
            }

            $routes[(string) $route->getName() ?: $route->uri()] = $route->uri();
        }

        ksort($routes);

        return $routes;
    }
}
