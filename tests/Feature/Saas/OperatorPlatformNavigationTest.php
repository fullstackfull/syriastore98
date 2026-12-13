<?php

namespace Tests\Feature\Saas;

use App\Classes\Menu;
use App\Events\CompanyMenuEvent;
use App\Events\SuperAdminMenuEvent;
use App\Http\Middleware\DocumentationEditorialAccessOnly;
use App\Http\Middleware\KycReviewerOnly;
use App\Http\Middleware\PlatformOperatorOnly;
use App\Models\User;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route as RouteFacade;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Security\SecurityTestCase;
use Tests\Support\Security\RecognisesOperatorGatedRoutes;

/**
 * ADM-001 / GAP-231 — EVERY PLATFORM-WIDE OPERATOR SCREEN IS REACHABLE FROM THE NAVIGATION.
 * =================================================================================================
 *
 * The recovered decision is `لوحة قيادة شاملة للمنصة` — a COMPREHENSIVE platform command
 * dashboard. Whether the dashboard that exists is the one the plan describes is a product
 * judgement this repository cannot settle, and `GAP-231` puts that question to the owner. What is
 * NOT a judgement, and is what this file asserts, is the structural half: *comprehensive* cannot
 * be true of a command surface whose instruments are not on it.
 *
 * AND THEY WERE NOT. Measured before this file existed: `SuperAdminMenuListener` declared TEN
 * entries — dashboard, add-on-manager, users, coupons, plan, plan request, email templates,
 * settings, country, currency — and NOT ONE of the operator's five cross-tenant `platform/*`
 * screens. Analytics, revenue, resources, documentation and site-content were reachable only from
 * a link panel inside the dashboard body, which `OperatorDashboardPlatformLinksTest` added for
 * exactly this reason and recorded as a CROSS-AGENT DEPENDENCY in its own docblock:
 *
 *   > WHY THE DASHBOARD AND NOT THE SIDEBAR. The operator's navigation is built by
 *   > `SuperAdminMenuListener` and `MerchantPageDirectory`, neither of which belongs to this
 *   > workstream in this phase. [...] a sidebar entry is recorded as a cross-agent dependency
 *   > rather than smuggled into somebody else's file.
 *
 * ADM-001 is the requirement that dependency was deferred against, so this is where it is paid.
 *
 * ============================================================================================
 *  THE CENSUS ENUMERATES THE SCREENS FROM THE ROUTE TABLE, NOT FROM A LIST TYPED HERE.
 * ============================================================================================
 *
 * CLAUDE.md: *WHEN A CENSUS HUNTS FOR SOMETHING DANGEROUS, ENUMERATE THE SAFE SET INSTEAD. A list
 * of dangerous spellings is always short by the one nobody thought of.* A hard-coded list of six
 * screen names would be satisfied forever by whatever was true the day it was written, and the
 * NEXT operator screen would ship unreachable exactly as these five did.
 *
 * AND IT DID EXACTLY THAT, which is the only evidence that the mechanism works. On 2026-11-27 this
 * file was red on FOUR screens at once -- `kyc.queue`, `platform.approvals.index`,
 * `platform.incidents.index` and `platform.operations` -- each built, gated and tested by a
 * different workstream, and not one of them had a navigation entry. No list typed into this file
 * would have named them. NAV-004 added the four entries; nothing in this file changed to make it
 * pass, and the counted nouns in the prose below were corrected to say "every entry" instead,
 * because a number in a comment beside a computed set is the next thing to go stale.
 *
 * So the subject set is computed: every GET route whose uri is `platform/<one segment>` with no
 * route parameter, and which an anonymous visitor cannot open. That shape is a top-level operator
 * screen. It deliberately excludes `platform/analytics/export` (three segments — a download
 * reached from the screen it belongs to), `platform/documentation/{category}/{article}` and
 * `platform/stores/{store}` (parameterised sub-pages, which have no standalone address to put in
 * a sidebar), and the `POST` writer on `platform/site-content/{page}`.
 *
 * A NEW SCREEN OF THAT SHAPE JOINS THE CENSUS BY ITSELF AND REDDENS THIS FILE until somebody puts
 * it in the navigation. That is the whole mechanism.
 *
 * =================================================================================================
 *  AND THE RECOGNITION AXIS WAS THE HALF THAT WAS STILL A DANGEROUS-SPELLINGS LIST (2026-12-02).
 * =================================================================================================
 *
 * This file inverted the SAFE SET correctly from the first draft — the subject is computed from the
 * route table, not typed here — and then recognised its members by **one spelling of the gate**:
 * `str_contains($middleware, 'PlatformOperatorOnly')`. CLAUDE.md names that exact combination:
 * *A SAFE-SET CENSUS HAS TWO AXES AND INVERTING ONLY THE FIRST IS NOT ENOUGH: what counts as SAFE,
 * and how the thing is RECOGNISED* — and its measured instance is a route-coverage gate that
 * inverted the safe set and then keyed it on `/api/admin/<path>` literals, reporting 13 undriven
 * routes where there were zero.
 *
 * THE SCREEN THAT ARRIVED BEHIND A DIFFERENT SPELLING. Owner ruling `I10`/`I19` moved
 * `platform/documentation` from `PlatformOperatorOnly` to `DocumentationEditorialAccessOnly`, a
 * named rule whose operator limb is `PlatformOperatorOnly`'s own, so that a delegated reviewer is
 * not `abort(403)`ed before the handler runs. Nothing about the screen changed: same uri, same
 * shape, same place in the operator's sidebar. The census simply stopped seeing it, and its own
 * premise case said so — *"platform.documentation.index is no longer a parameterless platform/<x>
 * GET screen behind the operator gate"* — which is the census reporting its own blindness as a
 * fact about the product. Adding the new rule to a list of known gates would have fixed that one
 * screen and left the next named rule to do it again.
 *
 * SO THE RECOGNITION IS INVERTED TOO, AND THE SAFE SET IS *ANONYMOUS-OPEN*. A route of this shape
 * is an operator screen **by default**; it is excluded only when it gates nobody — which is what
 * the public official website under the same prefix looks like, and nothing else does. Whatever
 * gate a new screen carries, declared here or not, it is in the census. MEASURED 2026-12-02
 * against the booted route table, 22 routes of this shape:
 *
 *   8   anonymous-open, route-level middleware `['web', 'web', 'setlocate']` (+ a throttle on the
 *       sitemap) and no `Authenticate` anywhere in the resolved stack — Phase 03's official site.
 *   13  `PlatformOperatorOnly`.
 *   1   `DocumentationEditorialAccessOnly` — `platform/documentation`.
 *
 * `NAMED_OPERATOR_GATES` DECLARES THE SECOND KIND, in both directions, which is the other axis:
 * default inclusion puts a new named rule in the SUBJECT set, and the declaration case then fails
 * until somebody writes down what the rule is and how it admits the operator. The two together are
 * what the one-spelling check was pretending to be.
 *
 * THIS IS ALSO THE SECOND INSTANCE OF OWNER QUESTION `J431`, and the first on a READ screen. That
 * question asks whether a WRITE behind such a rule should carry an IAM disposition, with two
 * defensible answers: widen a census's input to any predicate that admits the operator, or declare
 * the named rules. Declaring them is what this file now does, which is consistent with either
 * answer and pre-empts neither: **no route's admitted set is changed here and no disposition is
 * required or removed.** `docs/development/OWNER-DECISION-PACKAGE.md` §`J431` and `GAP-1341`.
 */
final class OperatorPlatformNavigationTest extends SecurityTestCase
{
    use RecognisesOperatorGatedRoutes;
    use RefreshDatabase;

    /**
     * THE SHARED ROUTE-LEVEL MIDDLEWARE THAT GATES NOBODY, which is the safe set of the recognition
     * axis — everything else on a route of this shape is a GATE by default.
     *
     * Enumerated rather than hunted for, because a list of dangerous spellings is always short by
     * the one nobody thought of, and `DocumentationEditorialAccessOnly` was that one. Measured
     * 2026-12-02 from `$route->getAction('middleware')`: every one of the 22 routes of this shape
     * carries `['web', 'web', 'setlocate']`, the public sitemap adds `throttle:30,1`, and the 14
     * authenticated ones add `auth`, `xss`, `verified` and then their rule.
     *
     * `xss` IS HERE AND IT IS NOT A GATE: `XSS::handle()` mutates request VALUES and decides
     * nothing about who may open a screen. A parameterised name (`throttle:30,1`) is compared on
     * the part before the colon, because that is how `gatherRouteMiddleware()` returns it.
     *
     * @var list<string>
     */
    private const NON_GATING_ROUTE_MIDDLEWARE = ['web', 'setlocate', 'xss', 'throttle'];

    /**
     * REFUSES AN ANONYMOUS VISITOR AND ADMITS ANY MERCHANT, so it says "not public" and nothing
     * about WHICH principal. Separated from the rules below for exactly that reason: a route of
     * this shape carrying only these is authenticated-but-ungated, which the declaration case
     * reports rather than silently treating as an operator screen.
     *
     * @var list<string>
     */
    private const AUTHENTICATION_MIDDLEWARE = ['auth', 'verified'];

    /**
     * THE NAMED RULES THAT GATE AN OPERATOR SCREEN INSTEAD OF `PlatformOperatorOnly`.
     * =============================================================================================
     *
     * DECLARED, CLOSED AND PINNED IN BOTH DIRECTIONS by
     * `test_every_operator_screen_is_gated_and_every_named_rule_is_declared`: a screen behind an
     * UNDECLARED rule fails it, and a declared rule that no longer gates any screen fails it too
     * rather than leaving a stale exemption behind.
     *
     * THIS MAP IS NOT THE RECOGNITION. `operatorScreens()` does not read it — a screen behind a
     * rule nobody has declared is still in the subject set and still has to be in the navigation.
     * The map is what makes the rule a decision somebody wrote down, which is the shape
     * `AnalyticsRouteAuthorizationCensusTest::NAMED_GATE_PLATFORM_HANDLERS` uses for the same
     * prefix (keyed on the handler there; on the ROUTE NAME here, because a navigation entry names
     * a route and that is the key this file's assertions turn on). Both are pinned against the
     * booted table, so neither can go stale while the other is corrected.
     *
     * TWO KEYS, ONE DECLARED RULE SET, AND THE TWO CANNOT DRIFT.
     * `Tests\Support\Security\RecognisesOperatorGatedRoutes::NAMED_OPERATOR_RULES` is the single
     * place a RULE is declared — three censuses had a copy of the one-spelling recognition and all
     * three went blind on the same day — and the case below asserts that every `rule` named here
     * is in that set. This map is the per-ROUTE half: which screen, why that screen, and which
     * tests drive its refusals.
     *
     * `admits_the_operator_through` IS THE LIMB AND ITS ORDERING, not a reassurance. There is no
     * super-admin bypass in this codebase: `isAbleTo()` alone REFUSES the platform operator, so a
     * named rule that forgets its operator limb — or asks a permission first — locks the operator
     * out of their own screen, and a navigation entry pointing at it would offer what the request
     * refuses. Verified by reading the chain on 2026-12-02:
     * `DocumentationEditorialAccessOnly::handle()` → `DocumentationEditorialAccess::allows()` →
     * `instanceof User`, then `UserPolicy::isOperator()` and `return true`, BEFORE the
     * `isAbleTo(PERMISSION_REVIEW)` limb and the delegation lookup.
     *
     * @var array<string, array{rule: class-string, admits_the_operator_through: string, why: string, held_by: list<string>}>
     */
    private const NAMED_OPERATOR_GATES = [
        'platform.documentation.index' => [
            'rule' => DocumentationEditorialAccessOnly::class,
            'admits_the_operator_through' => 'App\Support\Docs\DocumentationEditorialAccess::allows()'
                . ' — the operator limb is UserPolicy::isOperator(), reached after the'
                . ' `instanceof User` clause and BEFORE the permission and delegation limbs.',
            'why' => 'Owner ruling I10/I19 asked for delegation on the documentation editorial '
                . 'workflow. PlatformOperatorOnly abort(403)s every non-operator before any '
                . 'handler runs and middleware cannot un-abort, so the delegation half would have '
                . 'been dead code that every HTTP test agreed with. The screen is still a '
                . 'platform-wide operator instrument and still belongs in the operator\'s '
                . 'navigation, which is why it is in this census and not exempt from it.',
            'held_by' => [
                'Tests\Feature\Documentation\EditorialWorkflowGateTest::test_a_merchant_cannot_open_it',
                'Tests\Feature\Documentation\DocumentationDelegationTest::test_the_editorial_screen_admits_a_delegate_and_refuses_the_three_others',
                'Tests\Feature\Security\AnalyticsRouteAuthorizationCensusTest::test_the_named_gate_platform_handlers_are_exactly_the_declared_ones',
            ],
        ],
        /*
         * ADDED 2026-12-06 AT INTEGRATION, and it is the SECOND named rule to appear on this
         * census -- which is worth a word, because the first one's note argued that declaring the
         * rules pre-empts neither answer to `J431` and this entry is the test of that claim. It
         * does not: no route's admitted set is changed here either, and nothing is exempted.
         *
         * THE SHAPE IS THE DOCUMENTATION SCREEN'S, DELIBERATELY RATHER THAN BY COINCIDENCE. Owner
         * ruling `J31` puts the verification approver set at the operator PLUS a delegated reviewer
         * -- a user holding `Review Store Verification` AND an unrevoked `kyc_reviewers` row that
         * only an operator can write -- and `PlatformOperatorOnly` `abort(403)`s every non-operator
         * before any handler runs, so the delegate's whole limb would have been dead code every
         * HTTP test agreed with. That is CLAUDE.md's *a handler-level check behind an `abort()`ing
         * middleware is invisible to an HTTP test* read forwards instead of backwards, and it is
         * the same reason the documentation screen left this gate under `I10`/`I19`.
         *
         * **AND THE SCREEN IS STILL IN THIS CENSUS, WHICH IS THE POINT OF DECLARING RATHER THAN
         * EXEMPTING.** `platform/verification` remains a platform-wide operator instrument and must
         * stay in the operator's navigation; what changed is who ELSE may open it, not whether the
         * operator can find it. A rule that forgot the operator limb would lock them out of their
         * own screen, which is why `admits_the_operator_through` names the call and its ORDER.
         */
        'kyc.queue' => [
            'rule' => KycReviewerOnly::class,
            'admits_the_operator_through' => 'App\Support\Kyc\KycAccess::permitsReview()'
                . ' — the operator limb is UserPolicy::isOperator(), reached after the'
                . ' `instanceof User` clause and BEFORE the delegation limb'
                . ' (KycReviewers::isDelegate()), so the operator is admitted without a'
                . ' `kyc_reviewers` row and cannot be locked out of their own screen.',
            'why' => 'Owner-delegated ruling J31 asked for a delegated reviewer on store '
                . 'verification. PlatformOperatorOnly abort(403)s every non-operator before any '
                . 'handler runs and middleware cannot un-abort, so the delegation half would have '
                . 'been dead code that every HTTP test agreed with — the documentation screen\'s '
                . 'I10/I19 precedent, followed rather than reinvented. The screen is still a '
                . 'platform-wide operator instrument and still belongs in the operator\'s '
                . 'navigation, which is why it is declared here and not exempt.',
            'held_by' => [
                'Tests\Feature\Kyc\KycReviewerDelegationTest::test_the_permission_alone_grants_nothing',
                'Tests\Feature\Kyc\KycReviewerDelegationTest::test_the_delegation_row_alone_grants_nothing',
                'Tests\Feature\Kyc\KycReviewerDelegationTest::test_both_halves_together_admit_the_reviewer',
                'Tests\Feature\Kyc\KycReviewerDelegationTest::test_a_reviewer_may_not_decide_a_record_of_their_own_tenant',
            ],
        ],
    ];

    /**
     * Every `platform/<x>` GET route of the top-level screen shape, keyed by route name.
     *
     * @return array<string, RoutingRoute>
     */
    private function topLevelPlatformRoutes(): array
    {
        $routes = [];

        foreach (RouteFacade::getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }

            $uri = $route->uri();

            if (! str_starts_with($uri, 'platform/') || str_contains($uri, '{')) {
                continue;
            }

            if (count(explode('/', $uri)) !== 2) {
                continue;
            }

            $name = (string) $route->getName();

            if ($name === '') {
                continue;
            }

            $routes[$name] = $route;
        }

        ksort($routes);

        return $routes;
    }

    /**
     * The route's own middleware with the shared non-gating names removed: what is left decides who
     * may open it. Empty means the route gates nobody.
     *
     * @return list<string>
     */
    private function gatesOf(RoutingRoute $route): array
    {
        $gates = [];

        foreach (array_filter((array) $route->getAction('middleware'), 'is_string') as $middleware) {
            if (in_array(explode(':', $middleware)[0], self::NON_GATING_ROUTE_MIDDLEWARE, true)) {
                continue;
            }

            $gates[] = $middleware;
        }

        return array_values(array_unique($gates));
    }

    /**
     * The gates that decide WHICH principal, i.e. everything but authentication.
     *
     * @return list<string>
     */
    private function principalGatesOf(RoutingRoute $route): array
    {
        return array_values(array_filter(
            $this->gatesOf($route),
            fn (string $gate): bool => ! in_array(
                explode(':', $gate)[0], self::AUTHENTICATION_MIDDLEWARE, true),
        ));
    }

    /** Is an anonymous visitor refused? The second, independent reading of the same question. */
    private function refusesAnAnonymousVisitor(RoutingRoute $route): bool
    {
        foreach (array_filter(app('router')->gatherRouteMiddleware($route), 'is_string') as $resolved) {
            if (explode(':', $resolved)[0] === Authenticate::class) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every top-level `platform/<x>` GET screen an anonymous visitor cannot open, computed from the
     * booted route table.
     *
     * DEFAULT INCLUSION, WHICH IS THE WHOLE POINT. The gate is not matched against any list: a
     * screen leaves this set only by gating nobody at all. So `PlatformOperatorOnly`,
     * `DocumentationEditorialAccessOnly` and whatever rule arrives next are all in it, and the
     * census cannot be blinded by a spelling again.
     *
     * READ FROM THE BOOTED TABLE AND NOT FROM `routes/web.php`. A later declaration replaces an
     * earlier one for the same method+uri and silently drops the earlier middleware, so a
     * file-reading census credits middleware that is not there.
     *
     * @return array<string, string> route name => uri
     */
    private function operatorScreens(): array
    {
        $screens = [];

        foreach ($this->topLevelPlatformRoutes() as $name => $route) {
            if ($this->gatesOf($route) === [] && ! $this->refusesAnAnonymousVisitor($route)) {
                continue;   // gates nobody: the public official website under the same prefix
            }

            $screens[$name] = $route->uri();
        }

        ksort($screens);

        return $screens;
    }

    /**
     * The operator's navigation, as `Menu::add()` really filtered it.
     *
     * THE LISTENER IS INVOKED THROUGH THE EVENT, not called directly, so whatever other provider
     * also listens for `SuperAdminMenuEvent` is in the answer too — the operator's real sidebar is
     * the union, and a census that read one listener could be satisfied while the rendered sidebar
     * differed.
     *
     * @return list<array<string, mixed>>
     */
    private function operatorMenu(User $operator): array
    {
        $this->actingAs(User::find($operator->id));

        $menu = new Menu(User::find($operator->id));
        event(new SuperAdminMenuEvent($menu));

        return $menu->menu;
    }

    /**
     * EVERY ENTRY THE OPERATOR'S LISTENERS *OFFER*, admitted or refused.
     *
     * WHY THIS EXISTS, AND IT IS A DEFECT FOUND IN THIS FILE'S OWN FIRST DRAFT BY MUTATION RATHER
     * THAN BY READING. `test_the_platform_entries_carry_no_permission_name` originally read
     * `$menu->menu` — the entries that SURVIVED `Menu::permits()`. Adding
     * `'permission' => 'Manage Store Analytics'` to the Store 360 entry was then invisible to it:
     * `isAbleTo()` refuses the platform operator for a name they have not been granted, so the
     * entry was DROPPED and an assertion that iterates what is present cannot see what is absent.
     * Measured — that mutant left the permission case GREEN and was caught only by the
     * reachability case next door.
     *
     * The pair therefore composed fail-closed, which is lucky rather than designed: in THIS
     * harness the operator holds no permission at all (`Utility::addNewData()` grants the
     * `super admin` role its 28 names on LOGIN, and no test logs in), so ANY permission name drops
     * the entry and the permission case could never bite. A test that cannot fail is not evidence.
     *
     * So the declarations are recorded at the seam instead: a `Menu` whose `add()` keeps every
     * entry it is handed. `SuperAdminMenuEvent::$menu` is untyped and the listeners only call
     * `add()`, so a subclass is a drop-in and the union across listeners is preserved.
     *
     * @return list<array<string, mixed>>
     */
    private function declaredOperatorMenu(User $operator): array
    {
        $this->actingAs(User::find($operator->id));

        $recorder = new class(User::find($operator->id)) extends Menu {
            /** @var list<array<string, mixed>> */
            public array $offered = [];

            public function add(array $array): void
            {
                $this->offered[] = $array;

                parent::add($array);
            }
        };

        event(new SuperAdminMenuEvent($recorder));

        return $recorder->offered;
    }

    /**
     * PREMISE: the census really found the screens. Without this every assertion below is
     * vacuously green on an empty set — the failure mode CLAUDE.md names first.
     */
    #[Test]
    public function test_premise_the_census_finds_the_operators_platform_screens(): void
    {
        $screens = $this->operatorScreens();

        $this->assertGreaterThanOrEqual(6, count($screens),
            'the census found almost no operator screens, so every assertion in this file is '
            . 'vacuous. Found: ' . implode(', ', array_keys($screens)));

        foreach ([
            'platform.analytics',
            'platform.resources',
            'platform.revenue',
            'platform.documentation.index',
            'platform.site_content.index',
            'platform.stores.index',
        ] as $expected) {
            $this->assertArrayHasKey($expected, $screens,
                $expected . ' is no longer a parameterless `platform/<x>` GET screen behind the '
                . 'operator gate. If it moved, the census shape below needs re-deriving.');
        }

        /* The exclusions are asserted too, so the rule cannot quietly widen and start demanding a
           sidebar entry for a download or a sub-page. */
        foreach (['platform.analytics.export', 'platform.stores.show'] as $excluded) {
            $this->assertArrayNotHasKey($excluded, $screens,
                $excluded . ' entered the census. A download and a parameterised sub-page have no '
                . 'standalone address to put in a sidebar.');
        }

        /*
         * AND THE PUBLIC WEBSITE IS STILL OUT, which is the other half of a default-inclusion
         * census: the subject set grows by itself, so the thing that must be checked is that it has
         * not grown to swallow the eleven pages under this prefix that are deliberately open to an
         * anonymous visitor. An operator sidebar entry for `platform/pricing` would be the mirror
         * failure of the one this file exists to catch.
         */
        foreach (['platform.pricing', 'platform.faq', 'platform.docs.index'] as $public) {
            $this->assertArrayNotHasKey($public, $screens,
                $public . ' entered the census. It is a page of Phase 03\'s official website, open '
                . 'to any visitor, and does not belong in the operator\'s sidebar. If it has '
                . 'genuinely acquired a gate, the recognition below needs re-deriving.');
        }
    }

    /**
     * THE RECOGNITION'S OWN PREMISE, READ TWO INDEPENDENT WAYS, because the subject set is now
     * DEFAULT-INCLUSION and a wrong recognition is therefore silent in the dangerous direction.
     *
     * `operatorScreens()` excludes a route by the ABSENCE of a gate from its own declared
     * middleware. `refusesAnAnonymousVisitor()` asks a different question of a different structure
     * — whether `Authenticate` is in the RESOLVED stack. The two must agree on every route of this
     * shape. They are not the same reading: one would miss a screen gated only by an operator rule
     * outside the `auth` group, the other would miss a gate that is not authentication, and a
     * census resting on either alone is one route away from being wrong quietly.
     */
    #[Test]
    public function test_premise_the_two_readings_of_the_recognition_agree(): void
    {
        $routes = $this->topLevelPlatformRoutes();

        $this->assertGreaterThanOrEqual(20, count($routes),
            'the shape filter found almost no platform/<x> GET routes, so the recognition below is '
            . 'measuring nothing. Found: ' . implode(', ', array_keys($routes)));

        $disagree = [];
        $anonymousOpen = [];

        foreach ($routes as $name => $route) {
            $gated = $this->gatesOf($route) !== [];
            $authenticated = $this->refusesAnAnonymousVisitor($route);

            if ($gated !== $authenticated) {
                $disagree[] = sprintf('%s (/%s): own gates %s, Authenticate in the resolved stack %s',
                    $name, $route->uri(),
                    $gated ? '[' . implode(', ', $this->gatesOf($route)) . ']' : '(none)',
                    $authenticated ? 'yes' : 'no');
            }

            if (! $gated && ! $authenticated) {
                $anonymousOpen[] = $name;
            }
        }

        sort($disagree);

        $this->assertSame([], $disagree,
            "the two readings of \"can an anonymous visitor open this\" disagree, so the subject "
            . "set below depends on which one is asked. Re-derive the recognition rather than "
            . "picking the answer that makes this pass:\n  " . implode("\n  ", $disagree));

        $this->assertGreaterThanOrEqual(8, count($anonymousOpen),
            'the public pages under this prefix have vanished from the reading, which means the '
            . 'exclusion limb is no longer measuring anything and every page of the official '
            . 'website is about to be demanded in the operator\'s sidebar. Found: '
            . implode(', ', $anonymousOpen));
    }

    /**
     * EVERY SCREEN IN THE CENSUS IS BEHIND `PlatformOperatorOnly` OR A **DECLARED** NAMED RULE.
     *
     * THE SECOND AXIS. Default inclusion is what puts a screen behind a new rule into the subject
     * set; this is what stops the rule itself being anonymous. A screen behind an undeclared rule
     * fails here NAMING THE RULE, and a declared rule that no longer gates anything fails too —
     * so the map cannot keep a stale exemption, which is the failure mode a one-sided set
     * comparison has.
     *
     * THIS REQUIRES NO DISPOSITION OF ANYBODY AND CHANGES WHAT NO ROUTE ADMITS. Owner question
     * `J431` asks whether a write behind such a rule should carry an IAM disposition and offers two
     * answers; declaring the rules is common to both, so this case is deliberately silent on the
     * question it is evidence for.
     */
    #[Test]
    public function test_every_operator_screen_is_gated_and_every_named_rule_is_declared(): void
    {
        $routes = $this->topLevelPlatformRoutes();
        $ungated = [];
        $behindANamedRule = [];

        foreach ($this->operatorScreens() as $name => $uri) {
            $gates = $this->principalGatesOf($routes[$name]);

            if (in_array(PlatformOperatorOnly::class, $gates, true)) {
                continue;
            }

            if ($gates === []) {
                $ungated[] = $name . ' (/' . $uri . '): authenticated, and nothing else';

                continue;
            }

            $behindANamedRule[$name] = $gates;
        }

        sort($ungated);

        $this->assertSame([], $ungated,
            "a platform/<x> screen refuses an anonymous visitor and then admits ANY signed-in "
            . "merchant, so it is in this census — which demands a sidebar entry for it — while "
            . "reading every tenant for whoever asks. Gate it, or if it is genuinely not an "
            . "operator screen, re-derive the census shape deliberately:\n  "
            . implode("\n  ", $ungated));

        $declared = array_keys(self::NAMED_OPERATOR_GATES);
        $found = array_keys($behindANamedRule);
        sort($declared);
        sort($found);

        $this->assertSame($declared, $found, sprintf(
            "the platform/<x> screens behind a NAMED rule are not the ones this census declares.\n"
            . "  declared: %s\n  found:    %s\n\n"
            . "A new one must be added to NAMED_OPERATOR_GATES with the rule, HOW IT ADMITS THE "
            . "PLATFORM OPERATOR (there is no super-admin bypass here: isAbleTo() alone refuses "
            . "the operator, so a rule that forgets that limb locks them out of their own screen) "
            . "and the tests that drive its refusals. A declared one that is gone must be removed "
            . "rather than left as a stale exemption.\n"
            . "This is the second axis: default inclusion already put the screen in the subject "
            . "set — this is what makes its rule a decision somebody wrote down.",
            $declared === [] ? '(none)' : implode(', ', $declared),
            $found === [] ? '(none)' : implode(', ', $found)));

        foreach (self::NAMED_OPERATOR_GATES as $name => $declaration) {
            $this->assertContains($declaration['rule'], $behindANamedRule[$name],
                $name . ' no longer carries ' . $declaration['rule'] . ', which is the rule this '
                . 'census declares for it. It now carries: '
                . implode(', ', $behindANamedRule[$name]));

            /* AND THE RULE IS DECLARED WHERE THE RULES ARE DECLARED. Three censuses carried a copy
               of the one-spelling recognition and all three went blind on the same day; the shared
               trait is the single place a rule and its operator limb are written down, so a rule
               named here and absent there would be this file believing something no other census
               does. */
            $this->assertContains($declaration['rule'], $this->declaredNamedOperatorRules(),
                $declaration['rule'] . ' is declared for ' . $name . ' here and is NOT in '
                . 'Tests\Support\Security\RecognisesOperatorGatedRoutes::NAMED_OPERATOR_RULES, '
                . 'which is where a named rule and the limb that admits the operator are declared '
                . 'for every census. Declare it there in the same change.');

            /* The driven evidence must RESOLVE. A declaration whose refusal tests have been renamed
               away is a classification resting on nothing, and this limb is the one that admits a
               principal `PlatformOperatorOnly` refuses. */
            foreach ($declaration['held_by'] as $reference) {
                [$class, $method] = array_pad(explode('::', $reference, 2), 2, null);

                $this->assertTrue(class_exists($class),
                    $name . "'s declaration names " . $class . ', which does not exist.');

                $this->assertTrue(method_exists($class, (string) $method),
                    $name . "'s declaration names " . $reference . ', which does not exist. A '
                    . 'renamed test leaves this classification resting on nothing.');
            }
        }
    }

    #[Test]
    public function test_every_platform_wide_operator_screen_is_in_the_operators_navigation(): void
    {
        $operator = $this->makePlatformAdmin();
        $routes = array_column($this->operatorMenu($operator), 'route');

        $missing = [];

        foreach ($this->operatorScreens() as $name => $uri) {
            if (! in_array($name, $routes, true)) {
                $missing[] = $name . ' (/' . $uri . ')';
            }
        }

        $this->assertSame([], $missing,
            "These platform-wide operator screens exist and the operator's navigation does not "
            . "name them, so the only way to reach them is to type the uri:\n  "
            . implode("\n  ", $missing)
            . "\n\nADM-001 asks for a COMPREHENSIVE platform command surface. A built screen "
            . 'nobody can find is not delivered. Add an entry to SuperAdminMenuListener.');
    }

    /**
     * THE ENTRIES CARRY NO PERMISSION NAME, AND THAT IS THE CORRECT GATE RATHER THAN A SHORTCUT.
     *
     * `Menu::permits()` admits an entry when its module is active AND
     * (`$item['permission']` is empty OR `$user->isAbleTo($item['permission'])`). The screens
     * themselves are gated by IDENTITY (`PlatformOperatorOnly`), not by a permission — and there
     * is no super-admin bypass in this application's Laratrust setup, so `isAbleTo()` refuses the
     * platform operator for any name they have not been granted. An entry carrying a permission
     * name would therefore be capable of HIDING a screen the operator may certainly open, which is
     * the defect this file exists to prevent, in a subtler form.
     *
     * It is safe because the event itself is the gate: `getMenu()` fires `SuperAdminMenuEvent` only
     * for `type == 'super admin'`, and `MerchantPageDirectory` only for
     * `UserPolicy::isOperator()`. `add-on-manager` and `lynomia-integration` already ship this
     * way. The next case asserts the consequence rather than trusting the argument.
     *
     * READ FROM THE DECLARATIONS AND NOT FROM THE FILTERED MENU, which is the whole reason
     * `declaredOperatorMenu()` exists -- a mutant that added a permission name survived this case
     * until it did.
     */
    #[Test]
    public function test_the_platform_entries_carry_no_permission_name(): void
    {
        $operator = $this->makePlatformAdmin();
        $screens = array_keys($this->operatorScreens());

        $withPermission = [];

        /* THE DECLARATIONS, NOT THE SURVIVORS -- see `declaredOperatorMenu()` for the mutant that
           proved the difference. An entry gated on a permission the operator lacks is absent from
           `$menu->menu` entirely, so reading that array cannot see the thing this case is about. */
        foreach ($this->declaredOperatorMenu($operator) as $item) {
            if (! in_array((string) ($item['route'] ?? ''), $screens, true)) {
                continue;
            }

            if (! empty($item['permission'])) {
                $withPermission[] = $item['name'] . ' => ' . $item['permission'];
            }
        }

        $this->assertSame([], $withPermission,
            'a platform-screen navigation entry is gated on a permission name. isAbleTo() refuses '
            . 'the platform operator unless the name has been granted, so this entry can hide a '
            . "screen the operator may certainly open:\n  " . implode("\n  ", $withPermission));
    }

    /**
     * AND THEY DO NOT LEAK INTO A MERCHANT'S NAVIGATION. The permission-less entries above are
     * safe only because the EVENT is operator-only, so that is the thing asserted: a merchant
     * receives `CompanyMenuEvent`, and none of these routes may appear in what it builds.
     */
    #[Test]
    public function test_no_platform_screen_leaks_into_a_merchant_navigation(): void
    {
        $merchant = $this->makeMerchant();
        $store = $this->makeStore($merchant);
        $merchant->current_store = $store->id;
        $merchant->save();
        (new User)->flushCache();

        $this->actingAs(User::find($merchant->id));

        $menu = new Menu(User::find($merchant->id));
        event(new CompanyMenuEvent($menu));

        $routes = array_column($menu->menu, 'route');
        $screens = array_keys($this->operatorScreens());

        $this->assertSame([], array_values(array_intersect($routes, $screens)),
            'a platform-operator screen appeared in a merchant navigation. Those entries carry no '
            . 'permission name, so the event branch is the only thing keeping them operator-only.');
    }

    /**
     * EVERY NAVIGATION ENTRY'S ROUTE RESOLVES. `menuTree()` calls `route($item['route'])` while
     * building the sidebar, so a name the router does not know throws inside the layout — on every
     * operator screen at once, not just the one that is wrong.
     */
    #[Test]
    public function test_every_operator_navigation_entry_names_a_registered_route(): void
    {
        $operator = $this->makePlatformAdmin();

        $unknown = [];

        foreach ($this->operatorMenu($operator) as $item) {
            $route = (string) ($item['route'] ?? '');

            if ($route === '') {
                continue;
            }

            if (! RouteFacade::has($route)) {
                $unknown[] = $item['name'] . ' => ' . $route;
            }
        }

        $this->assertSame([], $unknown,
            "An operator navigation entry names a route the router does not know. `menuTree()` "
            . "calls route() on it, so this throws inside the layout on every operator screen:\n  "
            . implode("\n  ", $unknown));
    }

    /**
     * AND IT IS REALLY IN THE RENDERED SIDEBAR, not only in the `Menu` object.
     *
     * This is the end-to-end arm, and it is a different claim from every case above: `getMenu()`
     * builds the menu, `menuTree()` reshapes it and `partision/menu-tree.blade.php` renders it, and
     * the renderer DROPS entries of its own accord — `mobilescreensetting` is skipped unless
     * `config('platform.is_mobile')` is `'yes'`, so "in the menu" and "on the screen" are not the
     * same statement. A group could be in `$menu->menu` and absent from the page.
     *
     * `dash-submenu` IS ASSERTED TOO, because every entry in the group is a CHILD: if the parent lost its
     * children they would each render as a flat top-level item and the group would be gone while
     * every other assertion in this file stayed green.
     */
    #[Test]
    public function test_the_group_is_in_the_rendered_sidebar_and_not_only_in_the_menu_object(): void
    {
        config(['app.debug' => false]);

        $operator = $this->makePlatformAdmin();
        $this->makeStore($operator, ['default_language' => 'en']);
        (new User)->flushCache();
        \Illuminate\Support\Facades\Cache::forget('admin_details');

        $body = (string) $this->actingAs(User::find($operator->id))->get('/dashboard')->getContent();

        $this->assertStringContainsString('Across the platform', $body,
            'the platform group is not in the rendered operator sidebar.');

        /*
         * SCOPED TO THE GROUP'S OWN BLOCK, AND THIS IS THE SECOND DEFECT MUTATION FOUND IN THIS
         * FILE RATHER THAN READING. The first version asserted `dash-submenu` appeared ANYWHERE in
         * the page. Re-pointing every child to `'parent' => null` — which flattens the group
         * out of existence — left that assertion GREEN, because three other sidebar groups already
         * render a `dash-submenu` and the string merely existed somewhere. CLAUDE.md's measured
         * example of exactly this: a mutation dropping one component's 44px target survived
         * because another component had the same rule.
         *
         * `menuTree()` renders a TOP-LEVEL item as `dash-item dash-hasmenu` and a child as
         * `dash-item`, so the next top-level item is the end of this group's block. Everything the
         * group must contain is asserted INSIDE that slice.
         */
        $start = strpos($body, 'Across the platform');
        $this->assertNotFalse($start);

        $next = strpos($body, 'dash-item dash-hasmenu', $start);
        $block = $next === false ? substr($body, $start) : substr($body, $start, $next - $start);

        $this->assertStringContainsString('dash-submenu', $block,
            'the platform group rendered without a submenu of its own, so its entries are no '
            . 'longer its children and the sidebar is that many flat items instead.');

        foreach ($this->operatorScreens() as $name => $uri) {
            $this->assertStringContainsString('href="' . route($name) . '"', $block,
                $name . ' is not inside the platform group in the rendered sidebar.');
        }
    }

    /**
     * THE OPERATOR CAN REALLY OPEN EVERY SCREEN THE NAVIGATION OFFERS THEM. A sidebar that offers
     * what the request refuses is the failure `MerchantQuickActionTargetsTest` names: the render
     * being more permissive than the handler. Here the two are checked against each other.
     */
    #[Test]
    public function test_the_operator_can_open_every_platform_screen_the_navigation_offers(): void
    {
        $operator = $this->makePlatformAdmin();
        $this->makeStore($operator);
        (new User)->flushCache();
        \Illuminate\Support\Facades\Cache::forget('admin_details');

        foreach ($this->operatorScreens() as $name => $uri) {
            $status = $this->actingAs(User::find($operator->id))->get('/' . $uri)->getStatusCode();

            $this->assertSame(200, $status,
                $name . ' is offered in the operator navigation and answered HTTP ' . $status
                . ' for the operator.');
        }
    }

    /*
     * ══════════════════════════════════════════════════════════════════════════════════════════
     *  `ADM-001` — THE PATH AXIS OF THIS CENSUS, WHICH WAS STILL A ONE-SPELLING LIST.
     * ══════════════════════════════════════════════════════════════════════════════════════════
     *
     * Everything above computes its subject set from `topLevelPlatformRoutes()`, which begins
     * `str_starts_with($uri, 'platform/')`. The GATE axis of this file is default-inclusion and its
     * docblock says so — *"the census cannot be blinded by a spelling again"* — but the PATH axis
     * is exactly the dangerous-spellings list that sentence is about, one axis further out.
     * CLAUDE.md names the pair: *"A SAFE-SET CENSUS HAS TWO AXES AND INVERTING ONLY THE FIRST IS
     * NOT ENOUGH: what counts as SAFE, and how the thing is RECOGNISED."*
     *
     * AND IT IS NOT HYPOTHETICAL — measured 2026-12-13 against the booted route table: **two**
     * top-level operator screens live outside the prefix and are therefore outside every case
     * above, `super-admin/lynomia-integration` (`lynomia.admin.index`) and `plan-coupon`
     * (`plan-coupon.index`). Both have navigation today. Nothing said so, and nothing would have
     * said so if they stopped: delete either entry and every case above stays green.
     *
     * So the cases below recompute the set from the GATE, prefix-agnostically, through the shared
     * `RecognisesOperatorGatedRoutes` trait — the same instrument the other operator censuses use,
     * rather than a second copy of the walk.
     *
     * TWO HARNESS TRAPS THIS FILE ALREADY DOCUMENTS AND THE WIDENING WALKS STRAIGHT INTO:
     *
     *  1. **READ THE DECLARED MENU, NOT THE FILTERED ONE.** `lynomia.admin.index` comes from a
     *     PACKAGE listener, and `Menu::permits()` admits an entry only when its module is active.
     *     Under `RefreshDatabase` the `add_on_managers` table is empty, so `$menu->menu` drops it
     *     and a case built on the filtered menu would report a missing navigation entry that is
     *     really there — a red with no defect behind it. `declaredOperatorMenu()` records what the
     *     listeners OFFER, which is the question being asked.
     *
     *  2. **DO NOT OPEN THESE SCREENS.** `test_the_operator_can_open_every_platform_screen_…`
     *     above drives its set, and that is safe for `platform/*`. A module screen answers from
     *     whatever `ActivatedModule()` resolves, which with that table empty is a redirect to the
     *     dashboard — HTTP 200 on the wrong screen, which a status assertion photographs as
     *     success. Reachability is asserted here as NAVIGATION MEMBERSHIP only, which is the claim
     *     that was missing, and the openability claim is deliberately left to the narrower case.
     */

    /**
     * TOP-LEVEL OPERATOR SCREENS THAT ARE CORRECTLY NOT SIDEBAR ENTRIES.
     *
     * The safe set, enumerated with a reason each, because the alternative is a predicate that
     * quietly excuses the next one too. Both are parameterless GETs behind the operator gate, which
     * is why the shape filter keeps them, and neither is a place in the product: one is a form and
     * one is a download, each reached from the screen it belongs to.
     *
     * ASSERTED IN BOTH DIRECTIONS by `test_every_declared_non_screen_is_really_one`: an entry here
     * that is no longer an operator-gated parameterless GET is a dead excuse, and a dead excuse is
     * how a real screen gets quietly exempted later.
     *
     * @var array<string, string> route name => why it is not a place in the navigation
     */
    private const NOT_A_SIDEBAR_SCREEN = [
        'plan-coupon.create' => 'the CREATE FORM for a plan coupon, reached from the `plan-coupon` '
            . 'index which IS in the navigation. A sidebar entry straight into a blank form is not '
            . 'a destination, and the index is where an operator decides to make one.',
        'platform.analytics.export' => 'a DOWNLOAD, not a screen: it answers a file for the figures '
            . 'on `platform/analytics`, which is in the navigation. The existing cases exclude it '
            . 'for the same reason by segment count; this list says it in words so the two '
            . 'exclusions cannot drift apart.',
    ];

    /**
     * Every operator-gated GET route of the top-level screen shape, WHATEVER ITS PREFIX.
     *
     * @return array<string, string> route name => uri
     */
    private function everyTopLevelOperatorScreen(): array
    {
        $screens = [];

        foreach ($this->operatorGatedGetRoutes() as $name => $uri) {
            if (str_contains($uri, '{')) {
                continue;   // a parameterised sub-page has no standalone address for a sidebar
            }

            $screens[$name] = $uri;
        }

        ksort($screens);

        return $screens;
    }

    /**
     * PREMISE: THE WIDENING REALLY WIDENS SOMETHING.
     *
     * If every operator screen were under `platform/` the case below would be a restatement of
     * `test_every_platform_wide_operator_screen_is_in_the_operators_navigation` and a reader would
     * believe this file covers a prefix it does not. This fails the day that stops being true, and
     * naming the two measured screens means a RENAME shows up here rather than silently shrinking
     * the census back to one spelling.
     */
    #[Test]
    public function test_premise_the_prefix_agnostic_census_is_wider_than_the_platform_one(): void
    {
        $wide = $this->everyTopLevelOperatorScreen();

        $outside = array_filter($wide, static fn (string $uri): bool
            => ! str_starts_with($uri, 'platform/'));

        $this->assertNotSame([], $outside,
            'every top-level operator screen is now under `platform/`, so the prefix-agnostic '
            . 'cases below assert nothing the platform-keyed ones do not. Either a screen was '
            . 'moved or the census broke; read it before deleting these cases.');

        foreach (['lynomia.admin.index', 'plan-coupon.index'] as $expected) {
            $this->assertArrayHasKey($expected, $outside,
                $expected . ' is no longer a top-level operator screen outside the `platform/` '
                . 'prefix. If it was renamed, rename it here; if its gate changed, say which rule '
                . 'now holds it in RecognisesOperatorGatedRoutes::NAMED_OPERATOR_RULES.');
        }

        /*
         * A SUPERSET AND NOT MERELY A DIFFERENT SET, which is the regression that would otherwise
         * hide here. The two censuses recognise a gate DIFFERENTLY: `operatorScreens()` includes
         * any `platform/<x>` screen that gates anybody at all, while the trait accepts
         * `PlatformOperatorOnly` plus its two declared named rules. So a platform screen moved
         * behind some third rule would leave the wide census and this file would quietly be back
         * to covering less than it did, with every case still green.
         */
        $this->assertSame([], array_diff(array_keys($this->operatorScreens()), array_keys($wide)),
            'the prefix-agnostic census has LOST a screen the platform-keyed one finds, so the two '
            . 'gate recognitions disagree. Whatever rule now holds it must be declared in '
            . 'RecognisesOperatorGatedRoutes::NAMED_OPERATOR_RULES, which is where every operator '
            . 'census reads it from.');
    }

    /**
     * EVERY TOP-LEVEL OPERATOR SCREEN IS NAMED BY THE OPERATOR'S NAVIGATION, AT ANY PREFIX.
     */
    #[Test]
    public function test_every_operator_screen_at_any_prefix_is_in_the_operators_navigation(): void
    {
        $operator = $this->makePlatformAdmin();

        $offered = array_values(array_filter(
            array_column($this->declaredOperatorMenu($operator), 'route')));

        $missing = [];

        foreach ($this->everyTopLevelOperatorScreen() as $name => $uri) {
            if (array_key_exists($name, self::NOT_A_SIDEBAR_SCREEN)) {
                continue;
            }

            if (! in_array($name, $offered, true)) {
                $missing[] = $name . ' (/' . $uri . ')';
            }
        }

        $this->assertSame([], $missing,
            "These operator screens exist behind the operator gate and the operator's navigation "
            . "does not name them, so the only way to reach them is to type the uri:
  "
            . implode("
  ", $missing)
            . "

ADM-001 asks for a COMPREHENSIVE platform command surface, and a built screen "
            . "nobody can find is not delivered. Add an entry to the listener that owns the "
            . "screen -- app/Listeners/SuperAdminMenuListener.php for a first-party one, the "
            . "module's own SuperAdminMenuListener for a module screen -- or, if it is genuinely a "
            . 'form or a download rather than a place, declare it in NOT_A_SIDEBAR_SCREEN with the '
            . 'reason.');
    }

    /** The safe set read in the other direction: no entry excuses something that is not there. */
    #[Test]
    public function test_every_declared_non_screen_is_really_one(): void
    {
        $screens = $this->everyTopLevelOperatorScreen();

        foreach (self::NOT_A_SIDEBAR_SCREEN as $name => $why) {
            $this->assertArrayHasKey($name, $screens,
                $name . ' is excused from the navigation by NOT_A_SIDEBAR_SCREEN and is no longer '
                . 'an operator-gated parameterless GET route. A dead excuse is how a real screen '
                . 'gets exempted later; delete the entry.');

            $this->assertGreaterThan(40, strlen($why),
                $name . "'s exclusion gives no real reason. Say what it is instead of a label.");
        }
    }
}
