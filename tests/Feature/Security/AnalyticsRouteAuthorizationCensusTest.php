<?php

namespace Tests\Feature\Security;

use App\Http\Controllers\MerchantAnalyticsController;
use App\Http\Controllers\PlatformAnalyticsController;
use App\Http\Controllers\PlatformDocsController;
use App\Http\Controllers\PlatformSiteController;
use App\Http\Controllers\ThemeAnalyticController;
use App\Http\Middleware\PlatformOperatorOnly;
use App\Http\Middleware\ReportPermission;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Tests\Support\StripsSourceComments;
use Tests\TestCase;

/**
 * P05-18 / GAP-166 — THE PHASE 05 ANALYTICS ROUTES WERE OUTSIDE EVERY AUTHORIZATION CENSUS.
 * =============================================================================================
 *
 * The seven routes are gated, and gated correctly — measured 2026-11-22 by dumping
 * `gatherRouteMiddleware()` at runtime. What did not exist is anything that would notice if an
 * EIGHTH were added without a gate.
 *
 * `ReportAuthorizationTest::test_every_routed_report_action_is_mapped_and_gated` is the census
 * for this family, and it filters on `str_starts_with($controller, ReportController::class.'@')`.
 * The analytics screens deliberately live on their own two controllers — `ReportController`
 * cannot run under the Feature suite — so that filter places both of them OUTSIDE the scan. And
 * each of the seven attaches its gate per route, with `->middleware(...)`, rather than inheriting
 * it from a group or a constructor: the next route declared beside them gets `auth` from the
 * enclosing group and NOTHING ELSE unless its author remembers.
 *
 * What an ungated route would mean, concretely, is the reason this is filed under security:
 *
 *   - under `analytics/…`, any signed-in staff member holding ZERO permissions reads the store's
 *     figures, or creates a recurring export of them;
 *   - under `platform/analytics/…`, ANY MERCHANT reads figures across EVERY tenant. `Store` is not
 *     in `config/tenancy.php`'s `scoped_models`, so no global scope narrows that read for anybody.
 *
 * THE `platform/` PREFIX IS SHARED WITH THE PUBLIC WEBSITE, AND THAT IS THE TRAP. `platform`,
 * `platform/pricing`, `platform/docs/…` are Phase 03's official site and are deliberately open to
 * an anonymous visitor. The first remedy proposed for this gap was "assert `PlatformOperatorOnly`
 * on everything under `platform/`" — which fails on eleven public pages, and the cheapest way to
 * make it pass again is to weaken it. So the prefix is asserted as a PARTITION instead: a declared
 * public set, pinned exactly, and operator-only for everything else. A developer adding
 * `platform/tenants` next to `platform/pricing` by copying the route above it is exactly who this
 * is written for.
 *
 * Pure route-table reads: no database, no MySQL-only SQL.
 */
class AnalyticsRouteAuthorizationCensusTest extends TestCase
{
    use StripsSourceComments;

    /**
     * P05-18 GAP (b)(1) — THE SUBJECT SET IS NOW DERIVED FROM THE FILESYSTEM, NOT FROM THE URI.
     *
     * `P05-18` recorded three open boundaries, and the first was: *"A new analytics controller
     * declared OUTSIDE `platform/` would be in no census — which is `GAP-166`'s own finding, one
     * controller later."* That is true of everything above this map, and the reason is the failure
     * mode the project skill lists third: **this file keyed on the URI PREFIX**, plus two
     * controller classes written out by hand. A controller routed at `insights/…` matches neither.
     *
     * So the subject set is now *every first-party controller whose class name contains
     * `Analytic`*, read from disk, and this map must equal it exactly — in BOTH directions, so a
     * new controller reddens the census until somebody states what gates it, and a declared one
     * that has gone away reddens it too rather than leaving a stale exemption behind.
     *
     * AND THE THIRD CONTROLLER WAS ALREADY THERE. `ThemeAnalyticController` — *Store Analytics*,
     * routed at `themean-alytic`, in `app/Http/Controllers/` since long before Phase 05 — is
     * outside every assertion above: it is not under `platform/`, it is neither of the two classes
     * named by hand, and `ReportAuthorizationTest`'s census filters on `ReportController@`. It was
     * the live instance of the boundary this row described hypothetically.
     *
     * THREE GATE KINDS, AND THE DIFFERENCE IS NOT COSMETIC. `ReportPermission` and
     * `PlatformOperatorOnly` are ROUTE MIDDLEWARE and are asserted on the route. `ThemeAnalytic`'s
     * gate is in the HANDLER (`MerchantPermissions::allowsAny()`, P1-SEC-09's shape), so a census
     * that demanded route middleware of every analytics route would report it as ungated while it
     * refuses correctly — and the cheapest way to make that census pass is to add middleware
     * nobody needs. CLAUDE.md records the opposite confusion costing two dispositions on one day:
     * a handler check behind an `abort()`ing middleware is invisible to an HTTP test. Both
     * directions are mistakes, so the KIND is declared rather than assumed.
     *
     * @var array<class-string, array{kind: string, gate: string, held_by: string}>
     */
    private const ANALYTICS_CONTROLLERS = [
        MerchantAnalyticsController::class => [
            'kind' => 'route-middleware',
            'gate' => ReportPermission::class,
            'held_by' => 'test_every_merchant_analytics_route_carries_the_report_gate',
        ],
        PlatformAnalyticsController::class => [
            'kind' => 'route-middleware',
            'gate' => PlatformOperatorOnly::class,
            'held_by' => 'test_every_platform_analytics_route_is_operator_only',
        ],
        ThemeAnalyticController::class => [
            'kind' => 'handler',
            'gate' => 'MerchantPermissions::allowsAny(',
            'held_by' => 'Tests\Feature\Security\StoreAnalyticsPermissionTest',
        ],
    ];

    /**
     * The permission each merchant analytics action must resolve to.
     *
     * `ReportPermission::ACTIONS` is keyed on the BARE action method, so `index` and `export` here
     * are the SAME keys `ReportController@index` and `@export` use: the analytics screen takes
     * `Manage Reports` by name collision with a different controller. That is the intended answer
     * and the route comments say so — but nothing held it. Re-pointing `ACTIONS['index']` for the
     * reports hub would have moved the analytics screen's permission silently. Declared here so
     * the collision is a decision somebody can read rather than a coincidence.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *  `storeMovementSettings` ARRIVED 2026-12-02, AND THE FALLBACK WAS **NOT** WHAT WAS GATING IT.
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * This case's failure message warns that *"the report gate falls back to Manage Reports for a
     * name it does not know, which admits by the wrong permission rather than refusing"*, which is
     * the hazard the map exists for — so the first question was whether `D2`/`GAP-225`'s
     * `MetricMovement` route had landed in it. **MEASURED, against the booted container, and the
     * answer is no:** `array_key_exists('storeMovementSettings', ReportPermission::ACTIONS)` is
     * `true` and its value is `Manage Reports`, named EXPLICITLY beside `storeThresholds` with the
     * route's own note giving the reason. `ReportPermission` was the half that was done; this
     * census was the half that was stale, and the two failures look identical from the assertion.
     *
     * **SO THE PERMISSION IS NOT A NEW DECISION, IT IS THE FLOOR'S OWN.** `storeMovementSettings`
     * is `storeThresholds`'s other half — the same screen, the same `resolveStore()`, the same
     * `Setting::putForStore` write, and a judgement about the same figures. A write that decides
     * what this store calls a drop must not be reachable by somebody who cannot read the figures it
     * is about, so it takes the permission that reads them and not a wider or a narrower one. The
     * refusal is DRIVEN, not inferred, by
     * `Tests\Feature\Reports\MetricMovementScreenTest::test_a_staff_member_without_the_permission_cannot_write_them`,
     * which keys on the refusal rather than on a non-200 because the handler's own
     * "no store selected" branch is also a redirect.
     *
     * **WHAT DECLARING IT BUYS, given that the effective permission is unchanged either way.** The
     * loop below asserts `assertArrayHasKey` on the gate's map, so with the row here, DELETING the
     * explicit entry from `ReportPermission::ACTIONS` reddens this census even though the fallback
     * would answer `Manage Reports` and every behavioural test would stay green. That is the only
     * instrument that can tell "gated by decision" from "gated by accident", and it is why the name
     * is added WITH its permission rather than appended to a list.
     */
    private const MERCHANT_ACTIONS = [
        'index' => 'Manage Reports',
        'export' => 'Manage Reports',
        'storeSchedule' => 'Manage Reports',
        'destroySchedule' => 'Manage Reports',
        /*
         * `ANA-003`(d), 2026-12-05. SAME PERMISSION AS `destroySchedule` DELIBERATELY: pausing is
         * the reversible half of stopping, so a principal who may delete a schedule may certainly
         * suspend one, and a SEPARATE permission for the weaker action would be a name a merchant
         * can assign themselves that unlocks nothing `Manage Reports` does not already unlock.
         */
        'setScheduleActive' => 'Manage Reports',
        'storeThresholds' => 'Manage Reports',
        'storeMovementSettings' => 'Manage Reports',
        /*
         * `ANA-003`(b), 2026-12-06 — CUSTOM REPORTS. FOUR ACTIONS, ONE PERMISSION, AND THE REASON
         * IS THAT THEY READ THE SAME ROWS `index` READS.
         *
         * A custom report groups this store's `orders` by a merchant-chosen dimension. There is no
         * figure on it that `Manage Reports` does not already govern on `/analytics`, so a NARROWER
         * name would hide a merchant's own saved reports from them, and a WIDER one would be a
         * second and weaker door onto the same data — which is `P1-SEC-09` itself, the finding
         * `ReportPermission` was written for.
         *
         * The two WRITES take the same permission as the two reads, matching `storeSchedule` and
         * `storeThresholds` above: defining a report changes what figures a colleague is shown, so
         * it must not be reachable by somebody who may not read those figures. A separate
         * permission for defining one would be a name that unlocks nothing `Manage Reports` does
         * not already unlock.
         */
        'customReports' => 'Manage Reports',
        'exportCustomReport' => 'Manage Reports',
        'storeCustomReport' => 'Manage Reports',
        'destroyCustomReport' => 'Manage Reports',
    ];

    /**
     * The controllers under `platform/` that are PUBLIC BY DESIGN: the official website and the
     * documentation centre (Phase 03, M5 and M6). Adding to this list is a statement that an
     * anonymous visitor may reach everything the controller serves.
     *
     * `PlatformSitemapController` WAS ADDED 2026-12-02 AND THE STATEMENT ABOVE IS TRUE OF IT, which
     * is the only reason it belongs here. `P03-MP-01(b)`, on the owner's ruling on `J113`: it serves
     * three machine-readable documents and nothing else — `robots()`, `index()` (the platform
     * sitemap index) and `official()` (the official site's own `<urlset>`, the one route of the
     * three that is under this prefix). A crawler must be able to read all three ANONYMOUSLY or the
     * requirement is not met: an operator-gated sitemap indexes nothing.
     *
     * WHAT MAKES THE STATEMENT SAFE RATHER THAN MERELY CONVENIENT, which is what this census asks a
     * new entry to say: every one of the three emits **only URLs that are already public**, so each
     * document exposes strictly less than the pages it names; none of them reads a principal, a
     * guard or a session; none writes anything; and the two XML routes are throttled. The one thing
     * the index does publish that was not previously collected in one place is the roster of active
     * store slugs — inherent to the construct the ruling selected, raised to the owner as `J300`,
     * and not a disclosure of anything that was private.
     *
     * CLAUDE.md's rule for this situation was applied rather than skirted: *"when a census you do
     * not own flags your file, reword your comment; do not add your file to its declared-exception
     * list"* — because those lists are security assertions. This is the case the rule's own
     * exception covers: the list is not an exemption from a control, it IS the classification the
     * census exists to force, and the second case below asserts the set in BOTH directions, so a
     * future `platform/` route served by anything else still reddens.
     */
    private const PUBLIC_PLATFORM_CONTROLLERS = [
        PlatformSiteController::class,
        PlatformDocsController::class,
        \App\Http\Controllers\Seo\PlatformSitemapController::class,
    ];

    /**
     * THE THIRD CATEGORY: NEITHER PUBLIC NOR OPERATOR-ONLY, GATED BY A **NAMED** RULE.
     * =============================================================================================
     *
     * This census offered exactly two categories until 2026-12-02 — declared public, or
     * `PlatformOperatorOnly` — and it was the CATEGORY SET that was wrong, not the routes. Owner
     * ruling `I10` + `I19` asked for *"role-based reviewer permissions, delegation and version
     * history"* on the documentation editorial workflow, and **delegation to a non-operator
     * reviewer IS the feature**: `PlatformOperatorOnly::handle()` `abort(403)`s every non-operator
     * before any handler runs, and middleware cannot un-abort, so keeping it there would have made
     * the ruling's delegation half dead code that every HTTP test agreed with. CLAUDE.md records
     * the mirror image as a live defect class; here the invisible thing would have been a feature,
     * and the symptom is identical — green either way.
     *
     * So the partition has three limbs, and this one names the RULE rather than exempting a path.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *  WHAT WAS VERIFIED BEFORE THE CATEGORY WAS BUILT, because widening a census is the cheapest
     *  way to make a real hole pass. All four held; none is asserted here by assumption.
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     *   (a) **an anonymous request cannot reach these routes.** `Authenticate` is in every one of
     *       their resolved stacks — asserted per route by the partition case below, not read off
     *       the group — and driven by
     *       `EditorialWorkflowGateTest::test_a_signed_out_visitor_is_sent_to_sign_in_and_never_told_401`.
     *   (b) **an ordinary signed-in merchant cannot**, including one who has granted themselves
     *       every permission their own role editor offers, and including their staff:
     *       `EditorialWorkflowGateTest::test_a_merchant_cannot_open_it`,
     *       `…::test_a_merchant_who_has_granted_themselves_every_permission_is_still_refused`,
     *       `…::test_a_staff_member_of_a_merchant_is_refused`.
     *   (c) **only the operator or a LIVE delegate can.** `DocumentationEditorialAccess::allows()`
     *       is a conjunction — `Review Documentation` **and** an unrevoked `documentation_reviewers`
     *       row, a table with no merchant-facing writer anywhere — with the operator limb first,
     *       because `isAbleTo()` alone refuses the platform operator. All four combinations are
     *       driven by `DocumentationDelegationTest::test_neither_half_alone_admits_anybody_and_both_together_do`
     *       and `…::test_the_editorial_screen_admits_a_delegate_and_refuses_the_three_others`.
     *   (d) **the delegate route itself is operator-only** and a delegate cannot delegate onward:
     *       `platform/documentation/delegate` keeps `PlatformOperatorOnly`, so it is in the SECOND
     *       limb and deliberately absent from this map —
     *       `DocumentationDelegationTest::test_a_delegate_cannot_delegate_onward`.
     *
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *  KEYED ON THE HANDLER AND RECOGNISED BY A CLOSED SET OF RULES, which is the safe-set lesson.
     * ─────────────────────────────────────────────────────────────────────────────────────────────
     *
     * The keys are `$route->getActionName()` values, so a route moved to another path stays in the
     * census; and a route is only RECOGNISED as third-limb if it carries one of the middleware
     * classes declared here. Everything else under the prefix is public-by-declaration or
     * operator-gated **by default**, so a new rule nobody thought of does not quietly open a third
     * door — it reddens the partition. The set is pinned in BOTH directions by
     * `test_the_named_gate_platform_handlers_are_exactly_the_declared_ones`, so a new route behind
     * `DocumentationEditorialAccessOnly` fails until somebody states what it serves and why.
     *
     * `held_by` IS ASSERTED TO RESOLVE, unlike `ANALYTICS_CONTROLLERS`' prose field: a declaration
     * whose driven evidence has been renamed away is a classification resting on nothing, and this
     * limb is the one that admits a principal the other two refuse.
     *
     * @var array<string, array{rule: class-string, why: string, held_by: list<string>}>
     */
    private const NAMED_GATE_PLATFORM_HANDLERS = [
        'App\Http\Controllers\DocumentationEditorialController@index' => [
            'rule' => \App\Http\Middleware\DocumentationEditorialAccessOnly::class,
            'why' => 'The editorial list of every article and the state it is in, including drafts. '
                . 'Owner ruling I10/I19: a delegated reviewer must be able to open it, and the '
                . 'operator gate would abort(403) them before the handler ran. The screen lists '
                . 'BOTH languages, so the rule is asked without a locale here and narrowed per '
                . 'article in the handler, where the locale comes from the library and not from a '
                . 'query string.',
            'held_by' => [
                'Tests\Feature\Documentation\EditorialWorkflowGateTest::test_a_signed_out_visitor_is_sent_to_sign_in_and_never_told_401',
                'Tests\Feature\Documentation\EditorialWorkflowGateTest::test_a_merchant_cannot_open_it',
                'Tests\Feature\Documentation\EditorialWorkflowGateTest::test_a_merchant_who_has_granted_themselves_every_permission_is_still_refused',
                'Tests\Feature\Documentation\EditorialWorkflowGateTest::test_a_staff_member_of_a_merchant_is_refused',
                'Tests\Feature\Documentation\EditorialWorkflowGateTest::test_a_customer_carrying_the_operators_type_is_refused',
                'Tests\Feature\Documentation\DocumentationDelegationTest::test_neither_half_alone_admits_anybody_and_both_together_do',
                'Tests\Feature\Documentation\DocumentationDelegationTest::test_the_editorial_screen_admits_a_delegate_and_refuses_the_three_others',
            ],
        ],
        'App\Http\Controllers\DocumentationEditorialController@preview' => [
            'rule' => \App\Http\Middleware\DocumentationEditorialAccessOnly::class,
            'why' => 'An unpublished article rendered for the reviewer who has to read it. Same '
                . 'rule as the list, plus the handler narrows to the ARTICLE\'s own locale, so an '
                . 'Arabic-only delegate cannot open an English draft.',
            'held_by' => [
                'Tests\Feature\Documentation\EditorialWorkflowGateTest::test_the_platform_operator_can_read_an_unpublished_article',
                'Tests\Feature\Documentation\EditorialWorkflowGateTest::test_an_unpublished_article_is_not_served_to_a_reader',
                'Tests\Feature\Documentation\DocumentationDelegationTest::test_a_delegation_for_one_language_does_not_cover_the_other',
            ],
        ],
        /*
         * `J31`, 2026-12-06 -- THE SECOND NAMED GATE UNDER THIS PREFIX, AND THE SAME SHAPE AS THE
         * FIRST. `KycReviewerOnly` admits the platform operator (through
         * `PlatformOperatorOnly`'s own `UserPolicy::isOperator()` call, behind the same
         * `instanceof User` check, in the same order) and a DELEGATED REVIEWER: a user holding
         * `Review Store Verification` AND an unrevoked `kyc_reviewers` row only an operator can
         * write. The operator gate could not express that -- it `abort(403)`s before any handler
         * runs, so `J31`'s approver limb would have been dead code every HTTP test agreed with.
         *
         * THE CONJUNCTION IS WHY THE PERMISSION NAME IS NOT THE RULE: a merchant mints their own
         * roles, so a permission-only gate here would open every tenant's identity papers to every
         * merchant. `held_by` therefore names the two cases that drive each half ALONE as well as
         * the one that drives them together -- without those, a green "both halves work" is equally
         * consistent with either half being ignored.
         */
        'App\Http\Controllers\KycVerificationController@queue' => [
            'rule' => \App\Http\Middleware\KycReviewerOnly::class,
            'why' => 'The review queue, scoped in the handler to the authorities this principal\'s '
                . 'own delegations name -- all three for the operator. The gate is asked WITHOUT an '
                . 'authority (has this user any live delegation at all) and the narrowing happens '
                . 'in the handler from the reviewer\'s own rows, never from the `?authority=` query '
                . 'string the same screen takes for filtering. The platform-wide roster and the '
                . 'delegation section are the operator\'s alone and are null for a delegate.',
            'held_by' => [
                'Tests\Feature\Kyc\KycReviewerDelegationTest::test_the_permission_alone_grants_nothing',
                'Tests\Feature\Kyc\KycReviewerDelegationTest::test_the_delegation_row_alone_grants_nothing',
                'Tests\Feature\Kyc\KycReviewerDelegationTest::test_both_halves_together_admit_the_reviewer',
                'Tests\Feature\Kyc\KycReviewerDelegationTest::test_the_queue_shows_only_the_authorities_the_delegation_names',
                'Tests\Feature\Kyc\KycReviewerDelegationTest::test_the_platform_wide_roster_and_the_delegation_section_are_the_operators_alone',
                'Tests\Feature\Kyc\KycReviewerDelegationTest::test_revoking_ends_the_access_and_keeps_the_history',
            ],
        ],
        'App\Http\Controllers\KycVerificationController@decideDocument' => [
            'rule' => \App\Http\Middleware\KycReviewerOnly::class,
            'why' => 'Approves or refuses ONE document of a record. Same middleware, and the '
                . 'handler then asks `KycAccess::permitsReviewOf()` with the store and the '
                . 'authority taken from the ROW -- so a `store_syria` delegate cannot decide a '
                . 'payment-provider document, which is `KYC-003`\'s separation at the door where it '
                . 'matters most. That per-row narrowing is why this is not simply the queue\'s gate '
                . 'repeated.',
            'held_by' => [
                'Tests\Feature\Kyc\KycReviewerDelegationTest::test_a_delegate_may_not_reach_a_document_of_another_authority',
                'Tests\Feature\Kyc\KycDoorsTest::test_the_routes_carry_the_middleware_they_are_believed_to',
            ],
        ],
        'App\Http\Controllers\KycVerificationController@decideRecord' => [
            'rule' => \App\Http\Middleware\KycReviewerOnly::class,
            'why' => 'Approves or refuses the verification itself, and stamps its validity period. '
                . 'Same middleware, plus the refusal no middleware can express: NOBODY may decide a '
                . 'record belonging to a store they own, checked at DECISION time from the row '
                . 'because the operator cannot know at delegation time which stores a person will '
                . 'later own.',
            'held_by' => [
                'Tests\Feature\Kyc\KycReviewerDelegationTest::test_a_reviewer_may_not_decide_a_record_of_their_own_tenant',
                'Tests\Feature\Kyc\KycDoorsTest::test_the_routes_carry_the_middleware_they_are_believed_to',
            ],
        ],
        'App\Http\Controllers\DocumentationEditorialController@review' => [
            'rule' => \App\Http\Middleware\DocumentationEditorialAccessOnly::class,
            'why' => 'Records a review DECISION against a revision of the text -- a row about the '
                . 'process, never the prose; the corpus stays files in the repository. The rule is '
                . 'the same middleware, and the handler then asks '
                . 'DocumentationEditorialAccess::allowsApproval() for the article\'s locale, so a '
                . 'delegate can be given reading WITHOUT the authority to sign anything off. That '
                . 'second permission is why this is not simply the list\'s gate repeated.',
            'held_by' => [
                'Tests\Feature\Documentation\DocumentationDelegationTest::test_a_reader_delegate_cannot_record_a_decision_without_the_approve_permission',
                'Tests\Feature\Documentation\DocumentationDelegationTest::test_an_arabic_only_approver_cannot_sign_off_the_english',
                'Tests\Feature\Documentation\DocumentationDelegationTest::test_a_plain_merchant_cannot_record_a_decision',
            ],
        ],
    ];

    /** @return list<class-string> the distinct middleware classes this census accepts as limb three */
    private function declaredNamedGates(): array
    {
        return array_values(array_unique(array_column(self::NAMED_GATE_PLATFORM_HANDLERS, 'rule')));
    }

    /** Does this route carry one of the declared named gates? The recognition axis, closed by design. */
    private function carriesADeclaredNamedGate(RoutingRoute $route): bool
    {
        return (bool) array_intersect($this->declaredNamedGates(), $this->middlewareOf($route));
    }

    /** @return list<RoutingRoute> */
    private function routesOf(string $controller): array
    {
        $found = [];

        foreach (Route::getRoutes() as $route) {
            if (str_starts_with((string) ($route->getAction('controller') ?? ''), $controller . '@')) {
                $found[] = $route;
            }
        }

        return $found;
    }

    /** @return list<RoutingRoute> every route at `platform` or beneath `platform/` */
    private function platformRoutes(): array
    {
        $found = [];

        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();

            // `lynomia/platform-events` contains the word and is not under the prefix.
            if ($uri === 'platform' || str_starts_with($uri, 'platform/')) {
                $found[] = $route;
            }
        }

        return $found;
    }

    /** @return list<string> */
    private function middlewareOf(RoutingRoute $route): array
    {
        return array_values(array_filter(app('router')->gatherRouteMiddleware($route), 'is_string'));
    }

    private function controllerOf(RoutingRoute $route): string
    {
        return explode('@', (string) ($route->getAction('controller') ?? ''))[0];
    }

    /** Guards every assertion below against a silently empty scan. */
    public function test_premise_the_scan_finds_the_routes_it_is_about(): void
    {
        $this->assertGreaterThanOrEqual(5, count($this->routesOf(MerchantAnalyticsController::class)),
            'The scan found fewer merchant analytics routes than exist, so every assertion in this '
            . 'file is measuring nothing.');

        $this->assertGreaterThanOrEqual(2, count($this->routesOf(PlatformAnalyticsController::class)),
            'The scan found fewer platform analytics routes than exist.');

        $this->assertGreaterThanOrEqual(10, count($this->platformRoutes()),
            'The scan found fewer routes under platform/ than exist.');
    }

    public function test_every_merchant_analytics_route_carries_the_report_gate(): void
    {
        foreach ($this->routesOf(MerchantAnalyticsController::class) as $route) {
            $middleware = $this->middlewareOf($route);

            $this->assertContains(ReportPermission::class, $middleware,
                $route->uri() . ' reaches the merchant analytics controller without the report '
                . 'gate, so any signed-in staff member holding no permission at all can use it.');

            $this->assertContains(Authenticate::class, $middleware,
                $route->uri() . ' is outside the authenticated group.');
        }
    }

    public function test_every_merchant_analytics_action_resolves_to_its_declared_permission(): void
    {
        $routed = [];

        foreach ($this->routesOf(MerchantAnalyticsController::class) as $route) {
            $routed[$route->getActionMethod()] = true;
        }

        $routed = array_keys($routed);
        sort($routed);

        $declared = array_keys(self::MERCHANT_ACTIONS);
        sort($declared);

        $this->assertSame($declared, $routed,
            'The routed merchant analytics actions are not the ones this census declares. A new '
            . 'action must be added here WITH the permission it is meant to require -- the report '
            . 'gate falls back to Manage Reports for a name it does not know, which admits by the '
            . 'wrong permission rather than refusing.');

        foreach (self::MERCHANT_ACTIONS as $action => $permission) {
            $this->assertArrayHasKey($action, ReportPermission::ACTIONS,
                "The analytics action '{$action}' has no explicit entry in the report gate's map.");

            $this->assertSame($permission, ReportPermission::ACTIONS[$action],
                "The analytics action '{$action}' no longer resolves to '{$permission}'. The map "
                . 'is keyed on the bare method name, so this moves whenever the same-named '
                . 'ReportController action is re-pointed.');
        }
    }

    /**
     * `PlatformOperatorOnly` AND NOT the report gate. `ReportPermission` admits three principals in
     * order — operator, tenant OWNER, then the holder of `Manage Reports` — and two of those are
     * merchants. On a handler that reads every store, admitting either is a cross-tenant
     * disclosure; and a merchant creates their own roles, so a permission name is substantially
     * self-assignable. The report gate being PRESENT would not by itself be a defect, but it must
     * never be the only thing standing there.
     */
    public function test_every_platform_analytics_route_is_operator_only(): void
    {
        foreach ($this->routesOf(PlatformAnalyticsController::class) as $route) {
            $middleware = $this->middlewareOf($route);

            $this->assertContains(PlatformOperatorOnly::class, $middleware,
                $route->uri() . ' serves figures across every tenant and does not carry the '
                . 'platform-operator gate, so a merchant can read other merchants\' numbers.');

            $this->assertContains(Authenticate::class, $middleware,
                $route->uri() . ' is outside the authenticated group, so an anonymous caller is '
                . 'answered by the operator check instead of being sent to sign in.');
        }
    }

    /**
     * THE PREFIX IS A PARTITION: PUBLIC BY DECLARATION, A DECLARED NAMED RULE, OR OPERATOR-ONLY.
     *
     * Anything under `platform/` that is not served by one of the declared public controllers and
     * does not carry one of `NAMED_GATE_PLATFORM_HANDLERS`' declared rules must carry the operator
     * gate — whatever controller it is on, including one that does not exist yet. That is the half
     * the per-controller assertions above cannot reach.
     *
     * THE METHOD NAME STILL SAYS "OR OPERATOR ONLY" AND THE PARTITION NOW HAS THREE LIMBS. Kept
     * deliberately: `docs/development/phase-6/PHASE-06-OWNER-DECISION-PACKAGE.md` cites this method
     * BY NAME, and CLAUDE.md's rule about citations rotting applies to a test method as much as to
     * a line number. The third limb is described here and asserted below rather than renamed in.
     *
     * THE THIRD LIMB IS NOT A PASS: a route taking it must carry its declared rule AND
     * `Authenticate`, both read from the resolved stack. A declaration that let a route through on
     * the strength of being declared would be the weakening this partition exists to refuse.
     */
    public function test_everything_under_the_platform_prefix_is_public_by_declaration_or_operator_only(): void
    {
        foreach ($this->platformRoutes() as $route) {
            if (in_array($this->controllerOf($route), self::PUBLIC_PLATFORM_CONTROLLERS, true)) {
                continue;
            }

            $handler = ltrim((string) $route->getActionName(), '\\');
            $declared = self::NAMED_GATE_PLATFORM_HANDLERS[$handler] ?? null;

            if ($declared !== null) {
                $middleware = $this->middlewareOf($route);

                $this->assertContains($declared['rule'], $middleware, sprintf(
                    '%s (%s) is declared as gated by %s and does not carry it. A declaration is '
                    . 'not a gate: this entry would otherwise exempt the route from the operator '
                    . 'limb while nothing stood in its place.',
                    $handler,
                    $route->uri(),
                    $declared['rule']
                ));

                $this->assertContains(Authenticate::class, $middleware, sprintf(
                    '%s (%s) is gated by a named rule and is outside the authenticated group. '
                    . '%s returns $next($request) for a null user ON PURPOSE -- `auth` runs first '
                    . 'and owns the anonymous case -- so without `auth` the rule admits an '
                    . 'anonymous caller outright.',
                    $handler,
                    $route->uri(),
                    $declared['rule']
                ));

                continue;
            }

            $this->assertContains(PlatformOperatorOnly::class, $this->middlewareOf($route), sprintf(
                '%s is under the platform/ prefix, is not served by a declared public controller '
                . '(%s), carries none of this census\'s declared named gates (%s), and does not '
                . 'carry the platform-operator gate. The prefix is shared with the public website, '
                . 'so a route copied from one of those pages is open to everyone who can sign in '
                . '-- or to everyone. If it is gated by a rule that is neither public nor '
                . 'operator-only, declare the HANDLER in NAMED_GATE_PLATFORM_HANDLERS with that '
                . 'rule and the driven evidence that it refuses an ordinary merchant; do not add '
                . 'its controller to the public set, which states that an anonymous visitor may '
                . 'reach everything it serves.',
                $route->uri(),
                $this->controllerOf($route) ?: 'a closure',
                implode(', ', $this->declaredNamedGates()) ?: 'none declared'
            ));
        }
    }

    /**
     * THE PUBLIC SET IS PINNED IN BOTH DIRECTIONS. A controller listed above that no longer serves
     * anything under the prefix is a stale exemption waiting to be reused by something else of the
     * same name; and the declared set is what the partition's exemption rests on, so it should be
     * exactly the controllers that are really there.
     *
     * **"UNGATED" IS NOT THE SAME QUESTION AS "NOT OPERATOR-GATED", AND CONFLATING THEM IS WHAT
     * MADE THIS CASE FAIL ON 2026-12-02.** It read *"carries no `PlatformOperatorOnly`"* and so
     * counted the three editorial routes as ungated and demanded their controller be declared
     * PUBLIC — which would have said an anonymous visitor may read the platform's unpublished
     * documentation, the exact opposite of what they do. Ungated now means **carries neither the
     * operator gate nor any declared named rule**, which is the question the public set answers.
     * The named-rule limb has its own both-directions pin in the case below, so nothing is merely
     * excused here.
     */
    public function test_the_declared_public_controllers_are_exactly_the_ungated_ones(): void
    {
        $ungated = [];

        foreach ($this->platformRoutes() as $route) {
            if (in_array(PlatformOperatorOnly::class, $this->middlewareOf($route), true)) {
                continue;
            }

            if ($this->carriesADeclaredNamedGate($route)) {
                continue;
            }

            $ungated[$this->controllerOf($route)] = true;
        }

        $ungated = array_keys($ungated);
        sort($ungated);

        $declared = self::PUBLIC_PLATFORM_CONTROLLERS;
        sort($declared);

        $this->assertSame($declared, $ungated,
            'The controllers serving routes under platform/ WITHOUT the operator gate and WITHOUT '
            . 'a declared named gate are not the declared public set. Either a public page moved, '
            . 'or something that is not the public website is reachable without any of the three.');
    }

    /**
     * THE THIRD LIMB IS PINNED IN BOTH DIRECTIONS, WHICH IS WHAT KEEPS IT FROM BECOMING AN ESCAPE.
     *
     * A new route placed behind one of the declared rules reddens this until somebody states what
     * it serves and why; and a declared handler that no longer carries its rule reddens it too,
     * because a classification about a route that has moved reads as cover for a surface nobody has
     * looked at — `config/operator_approvals.php`'s census learned that the same week.
     *
     * AND EVERY `held_by` MUST RESOLVE. This limb is the only one that admits a principal the other
     * two refuse, so its declaration rests entirely on driven evidence; a renamed or deleted case
     * must fail HERE, where the reason is one line away, rather than leave the category standing on
     * a sentence. Reflection and not a string search: a method named in a comment would satisfy a
     * grep.
     *
     * **THE FIRST DRAFT OF THIS CASE PASSED AGAINST AN EMPTY DECLARATION, AND THE REASON IS WORTH
     * KEEPING.** The recognition axis is *"carries one of the DECLARED rules"*, so emptying the map
     * also empties the routed side and the set comparison is satisfied by two empty arrays — the
     * same shape CLAUDE.md records in the gateway table, where a key change *"silently emptied two
     * set comparisons"*. Measured: the map was written empty to watch the two partition cases fail
     * first, and this case went GREEN beside them. Both sides are now asserted non-empty, so a
     * category with no members has to be deleted rather than left standing as a door nobody
     * inspects.
     */
    public function test_the_named_gate_platform_handlers_are_exactly_the_declared_ones(): void
    {
        $routed = [];

        foreach ($this->platformRoutes() as $route) {
            if ($this->carriesADeclaredNamedGate($route)) {
                $routed[ltrim((string) $route->getActionName(), '\\')] = true;
            }
        }

        $routed = array_keys($routed);
        sort($routed);

        $declared = array_keys(self::NAMED_GATE_PLATFORM_HANDLERS);
        sort($declared);

        $this->assertNotEmpty($declared,
            'NAMED_GATE_PLATFORM_HANDLERS is empty, which makes the recognition set empty and this '
            . 'whole case vacuous -- see the docblock. If no route under platform/ is gated by a '
            . 'named rule any more, DELETE the category and its limb in the partition case rather '
            . 'than leaving an empty allowlist that reads as a control.');

        $this->assertNotEmpty($routed,
            'No route under platform/ carries any of the declared named gates (' . implode(', ', $this->declaredNamedGates())
            . '), so every declared handler below is a stale exemption and the comparison above '
            . 'would be satisfied by an empty map.');

        $this->assertSame($declared, $routed,
            'The handlers under platform/ carrying one of this census\'s declared named gates are '
            . 'not the ones it declares. A new route behind such a rule must be declared here WITH '
            . 'the rule and the driven evidence that it refuses an anonymous caller and an '
            . 'ordinary merchant -- the category exists because those two refusals were measured, '
            . 'not because the middleware has a reassuring name.');

        foreach (self::NAMED_GATE_PLATFORM_HANDLERS as $handler => $entry) {
            $this->assertTrue(class_exists($entry['rule']),
                "{$handler} is declared as gated by {$entry['rule']}, which does not exist.");

            $this->assertNotSame('', trim($entry['why']),
                "{$handler} carries an empty reason. \"Gated by a named rule\" with no argument is "
                . 'the same claim the two-category partition made.');

            $this->assertNotEmpty($entry['held_by'],
                "{$handler} names no driven evidence. This limb admits a principal the other two "
                . 'refuse, so the declaration rests on nothing without it.');

            foreach ($entry['held_by'] as $case) {
                [$class, $method] = array_pad(explode('::', $case, 2), 2, null);

                $this->assertTrue(class_exists($class),
                    "{$handler}'s declared evidence names {$class}, which does not exist.");

                $this->assertTrue(method_exists($class, (string) $method),
                    "{$handler}'s declared evidence names {$case}, and that method is gone. The "
                    . 'category it holds up is still here, so the rename has to fail somewhere.');
            }
        }
    }

    /**
     * EVERY FIRST-PARTY ANALYTICS CONTROLLER ON DISK IS DECLARED HERE, AND NOTHING ELSE IS.
     *
     * `P05-18`'s boundary (b)(1), closed on the axis that was open: not *is the gate right* — the
     * three assertions this map feeds answer that — but *is the controller SEEN AT ALL*. The
     * subject set comes off the filesystem, so a controller routed anywhere, under any prefix,
     * enters this census the moment its file exists.
     *
     * RECURSIVE, because `app/Http/Controllers/Api/` and `.../Customer/` are real directories and
     * a non-recursive glob would be a census that reads as complete and covers one folder.
     *
     * MATCHED ON `Analytic` AND NOT ON `Analytics`: the third controller is spelled
     * `ThemeAnalyticController`, singular, and the plural pattern would have missed the one
     * instance this case exists for. That is the census failure the project skill lists first —
     * keyed on spelling — arriving in the fix for the census failure it lists third.
     *
     * WHAT THIS CANNOT SEE, stated rather than left to be discovered: a controller whose class
     * name does not contain the word (a `TrafficController` serving the same figures), and any
     * route declared by a WorkDo module, because no module loads in a test run unless the test
     * inserts an `add_on_managers` row — `P05-18`'s boundary (b)(3), unchanged by this.
     */
    public function test_every_first_party_analytics_controller_is_declared_in_this_census(): void
    {
        $onDisk = [];

        $root = dirname(__DIR__, 3) . '/app/Http/Controllers';
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $basename = $file->getBasename('.php');

            if (! str_contains($basename, 'Analytic')) {
                continue;
            }

            // Admin-API analytics doors (`App\Http\Controllers\Api\*`) are routed under `api/admin`
            // and ARE noticed elsewhere — `AdminApiCensusVerdictCoverageGateTest` requires every
            // live `api/admin` path to sit in a behavioural census or a reasoned declaration, and
            // each carries its own Contract cases. That is exactly the "something else notices it"
            // this census exists to SUPPLY for analytics controllers that have none, so the ones
            // that already have it are out of scope here (and declaring them would mis-fit the two
            // route-middleware / handler kinds, since an admin-API door gates in-handler behind
            // `custom.auth`, not Laravel's authenticated group).
            if (str_contains($file->getPathname(), '/Http/Controllers/Api/')) {
                continue;
            }

            $relative = str_replace($root . '/', '', $file->getPathname());
            $onDisk[] = 'App\\Http\\Controllers\\' . str_replace('/', '\\', substr($relative, 0, -4));
        }

        sort($onDisk);

        $this->assertGreaterThanOrEqual(3, count($onDisk),
            'The scan found fewer analytics controllers on disk than this file names by hand, so '
            . 'the pattern or the root is wrong and this case is measuring nothing.');

        $declared = array_keys(self::ANALYTICS_CONTROLLERS);
        sort($declared);

        $this->assertSame($declared, $onDisk,
            'The first-party analytics controllers on disk are not the ones this census declares. '
            . 'A new one must be added to ANALYTICS_CONTROLLERS with the KIND of gate it carries '
            . '-- route middleware or a handler check -- because nothing else in this repository '
            . 'will notice an analytics controller routed outside the platform/ prefix.');
    }

    /**
     * THE DECLARED GATE IS REALLY THERE, KEYED ON THE ACTION AND NOT ON THE URI.
     *
     * `$route->getActionName()` is the project skill's rule for a census, and it is what makes
     * this case indifferent to the path a route is declared at. The two route-middleware
     * controllers are asserted per routed action; the handler-gated one is asserted against its
     * own source with COMMENTS STRIPPED, and that is load-bearing rather than cautious:
     * `MerchantPermissions::allowsAny(` occurs THREE times in `ThemeAnalyticController` and only
     * ONCE in its code -- the other two are the docblock explaining why the call is there. A
     * census that read the raw file would be satisfied by the prose after the call was deleted,
     * which is the trap CLAUDE.md records eight instances of.
     *
     * THE COUNTS MUST AGREE, which is what makes the handler limb a ratchet rather than a
     * reassurance: one refusal site per ROUTED action. A second action routed onto a
     * handler-gated controller without its own refusal reddens this, and that is precisely the
     * event boundary (b)(1) was written about.
     */
    public function test_every_routed_analytics_action_carries_the_gate_its_census_declares(): void
    {
        $seen = 0;

        foreach (self::ANALYTICS_CONTROLLERS as $controller => $declared) {
            $routes = $this->routesOf($controller);

            $this->assertNotEmpty($routes, sprintf(
                '%s is declared in this census and no route reaches it. Either it is dead code or '
                . 'the scan no longer finds its routes -- and a census over a controller nothing '
                . 'routes passes vacuously.',
                $controller
            ));

            if ($declared['kind'] === 'route-middleware') {
                foreach ($routes as $route) {
                    $seen++;

                    $this->assertContains($declared['gate'], $this->middlewareOf($route), sprintf(
                        '%s (%s) is an analytics action and does not carry %s, the gate this '
                        . 'census declares for its controller.',
                        $route->getActionName(),
                        $route->uri(),
                        $declared['gate']
                    ));
                }

                continue;
            }

            // A handler-gated controller: the route must still be authenticated, and the handler
            // must hold a refusal for each action that is routed to it.
            foreach ($routes as $route) {
                $seen++;

                $this->assertContains(Authenticate::class, $this->middlewareOf($route), sprintf(
                    '%s (%s) is gated in its HANDLER and is outside the authenticated group, so an '
                    . 'anonymous caller reaches the handler rather than being sent to sign in.',
                    $route->getActionName(),
                    $route->uri()
                ));
            }

            $relative = 'app/Http/Controllers/'
                . str_replace('App\\Http\\Controllers\\', '', $controller) . '.php';
            $source = $this->sourceWithoutComments(str_replace('\\', '/', $relative));

            $this->assertSame(count($routes), substr_count($source, $declared['gate']), sprintf(
                '%s has %d routed action(s) and %d occurrence(s) of its declared refusal %s in its '
                . 'CODE (comments stripped). One routed action without its own refusal is the '
                . 'defect P1-SEC-09 closed for ReportController: the permission enforced only by '
                . 'the sidebar menu, and the URL typed directly.',
                $controller,
                count($routes),
                substr_count($source, $declared['gate']),
                $declared['gate']
            ));
        }

        /* 8 -> 9 on 2026-12-02: the merchant group gained `analytics/movement`
           (`storeMovementSettings`, `D2`/`GAP-225`). Re-measured by running this case. */
        $this->assertGreaterThanOrEqual(9, $seen,
            'Fewer analytics routes were inspected than exist (6 merchant, 2 platform, 1 theme), '
            . 'so this case passed over a controller it claims to cover.');
    }

    /**
     * THE PUBLIC WEBSITE MUST STAY PUBLIC. The mirror of everything above: the same edit that
     * "fixes" a failing partition by gating the whole prefix would put the official site and its
     * documentation behind a sign-in. Stated as an assertion so that remedy fails too.
     */
    public function test_the_public_website_is_not_behind_a_sign_in(): void
    {
        foreach ($this->platformRoutes() as $route) {
            if (! in_array($this->controllerOf($route), self::PUBLIC_PLATFORM_CONTROLLERS, true)) {
                continue;
            }

            $middleware = $this->middlewareOf($route);

            $this->assertNotContains(Authenticate::class, $middleware,
                $route->uri() . ' is a public page of the official website and now requires a sign-in.');

            $this->assertNotContains(PlatformOperatorOnly::class, $middleware,
                $route->uri() . ' is a public page of the official website and is now operator-only.');
        }
    }
}
