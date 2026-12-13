<?php

namespace Tests\Feature\Ui;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\Ui\MatchesDeclaredOperatorSurfaces;
use Tests\TestCase;

/**
 * EVERY OPERATOR SCREEN IS IN THE CONTRAST HARNESS'S SURFACE LIST — COMPUTED, NOT TYPED.
 * =================================================================================================
 *
 * `tests/Support/bin/measure-superadmin-premium-live.cjs` is the compositing text-node walk
 * CLAUDE.md names as THE instrument for contrast on this admin. Its surface list says of itself:
 *
 *   > THE SURFACE LIST IS DERIVED FROM THE ROUTE TABLE, NOT CHOSEN BY EYE [...] Taken from
 *   > `php artisan route:list --json`, filtered on that middleware, GET only, page-rendering only.
 *
 * It was derived that way ONCE. It is a hand-typed list, and it has drifted TWICE:
 *
 *   2026-11-27  `NAV-004` found FOUR screens that met the rule and were absent — `kyc.queue`,
 *               `platform/approvals`, `platform/incidents`, `platform/operations`, each from a
 *               different workstream.
 *   2026-12-01  FIVE more had accumulated from three further workstreams — `ADM-002`'s two Store
 *               360 screens, `CTRL`'s feature-control and maintenance screens, and `SUPPORT-004`
 *               (b)'s operator support-access queue.
 *
 * NINE SCREENS, SEVEN WORKSTREAMS, AND THE FAILURE IS INVISIBLE FROM BOTH ENDS. From the
 * requirement's side the screen is built, gated, tested and navigable; from the harness's side it
 * does not exist. `ADM-002`'s gap (a) — *"the contrast harness was not run"* — was that and
 * nothing else, for a month.
 *
 * AND THE SECOND DRIFT WAS FOUND BY ACCIDENT, WHICH IS THE PART THIS FILE EXISTS FOR.
 * `--surfaces /platform/stores` against a list that did not carry it filtered to the EMPTY SET,
 * and the harness printed `surfaces requested 0`, `measured 0 of 0`, `contrast findings 0` and
 * then **PASS**, exit 0. That hole is closed in the harness itself (an unknown `--surfaces` name
 * now exits 2), but closing it only turns a silent pass into a loud one FOR SOMEBODY WHO ALREADY
 * SUSPECTS THE SURFACE IS MISSING. Nobody asks for a screen they do not know is unmeasured. The
 * census has to run unprompted, which is what this is.
 *
 * -------------------------------------------------------------------------------------------------
 *  I RECORDED THIS AS UNFIXABLE IN PHPUNIT AND THAT WAS WRONG, SO THE MEASUREMENT IS WRITTEN DOWN
 * -------------------------------------------------------------------------------------------------
 *
 * My own handover said the guard *"cannot be a PHPUnit ratchet without inverting the dependency,
 * because it is a `.cjs` needing a browser and a dev server"*. That conflates RUNNING the harness
 * with READING its list. The guard needs neither a browser nor a server: it needs the route table,
 * which `TestCase` boots, and the list's text, which is a file.
 *
 * MEASURED BEFORE BUILDING, because "statically parseable" is a claim about the file and not a
 * preference: between `const TIER_A = [` and `const surfaceFilter` there is **no spread of a
 * variable, no `concat`, no `map` over anything but the three literals, no template literal and no
 * `require`** — every entry is a literal array whose first element is a single-quoted string. So a
 * regex can read it, and `test_premise_the_parse_agrees_with_the_harnesss_own_reading` pins the
 * parse against the count node itself reports, so a future rewrite into computed form reddens here
 * instead of quietly emptying the census.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE DERIVATION RULE, WHICH IS NOT `OperatorPlatformNavigationTest`'S
 * -------------------------------------------------------------------------------------------------
 *
 * That test asks which screens need a SIDEBAR ENTRY, so it takes `platform/<one segment>` with no
 * route parameter — a parameterised sub-page has no standalone address to put in a menu. A
 * CONTRAST harness has the opposite need: the detail screen is where the data actually renders, and
 * `platform/stores` alone would measure a table of links. So this rule is broader and is the
 * harness's own:
 *
 *   a GET route + carrying `PlatformOperatorOnly` + that renders a page.
 *
 * No prefix condition and no segment count: `/platform/site-content/home` (two segments) and
 * `/plan-coupon/1` (a filled parameter) are both legitimately on the list, and `/plan-coupon` and
 * `/super-admin/lynomia-integration` are not under `platform/` at all.
 *
 * A PARAMETERISED ROUTE IS MATCHED BY SHAPE, NOT BY STRING. `platform/stores/{store}` is declared
 * as `/platform/stores/1`, so a declared uri covers a route when they have the same number of
 * segments and every route segment either equals the declared one or is a `{param}`. That is why
 * this census can be exact about a parameterised screen while the navigation one has to exclude it.
 *
 * -------------------------------------------------------------------------------------------------
 *  THE SAFE SET IS DECLARED, AND THAT IS NOT A LOOPHOLE — IT IS WHAT KEEPS THE GUARD SWITCHED ON
 * -------------------------------------------------------------------------------------------------
 *
 * CLAUDE.md: *WHEN A CENSUS HUNTS FOR SOMETHING DANGEROUS, ENUMERATE THE SAFE SET INSTEAD.* Here
 * the dangerous thing is an unmeasured screen, so the safe set is the routes that legitimately have
 * nothing to look at. Each is named with the reason it is not a surface, because a guard that fires
 * on every legitimate omission is a guard somebody switches off — which is the failure this file
 * has watched twice from the other side.
 */
class OperatorContrastSurfaceCensusTest extends TestCase
{
    use \Tests\Support\Security\RecognisesOperatorGatedRoutes;

    /*
     * `RefreshDatabase`, AND IT IS IN `tests/Feature` FOR THE SAME REASON RATHER THAN BY HABIT.
     *
     * This census reads the route table and a file, so it looked like a Unit test and was written
     * as one. MEASURED: it failed with `no such table: users`. Building the route table
     * INSTANTIATES controllers, and several payment-gateway controllers call
     * `getSuperAdminAllSetting()` from their constructors, which does
     * `User::where('type', 'super admin')->first()`. So `Route::getRoutes()` cannot be enumerated
     * in this application without a database, whatever the test is about -- the same reason
     * `OperatorPlatformNavigationTest` lives in `tests/Feature/Saas` and not beside the Unit
     * censuses. Plain `Tests\TestCase` is enough: nothing here makes a request or signs anybody in.
     */
    use RefreshDatabase;

    /*
     * THE MATCHER, SHARED WITH `OperatorContrastSurfacesStayMeasuredTest` AS OF 2026-12-13 rather
     * than written twice. It used to be a private method here and a cruder normalisation there,
     * and the cruder one was wrong -- see the trait's own header for the two pairs it could not
     * see. The mutation cases in `test_the_matcher_distinguishes_segment_values_and_parameters`
     * now pin the trait, so the Unit census cannot drift away from the behaviour they protect.
     */
    use MatchesDeclaredOperatorSurfaces;

    private const HARNESS = 'tests/Support/bin/measure-superadmin-premium-live.cjs';

    /**
     * Operator GETs that legitimately have no surface, each with the reason.
     *
     * A route joins this list only because there is NOTHING TO LOOK AT — it downloads, it
     * redirects, or it answers a fragment with no page of its own. "We have not got round to it"
     * is not a reason and belongs in the failure, not here.
     *
     * @var array<string, string>
     */
    private const NOT_A_SURFACE = [
        /*
         * EVERY REASON BELOW WAS READ OFF THE HANDLER, NOT INFERRED FROM THE URI. Three of these
         * are GETs that WRITE -- an approval, a rejection and a refund -- and a name is no guide:
         * `platform/incidents/{incident}` also sounds like an action and renders a full page, so it
         * is NOT here, it is on the harness's list.
         */
        'order_approve/{id}' => 'BankTransferController::orderapprove -- a GET that WRITES and '
            . 'whose every return is redirect()->back(). There is no page: the operator lands back '
            . 'on the order modal they clicked from, which is itself measured as /stores.',
        'order_reject/{id}' => 'BankTransferController::orderreject -- same shape as the approve '
            . 'route above, every return a redirect()->back().',
        'refund/{id}/{user_id}' => 'PlanController::refund -- a GET that WRITES a refund, every '
            . 'return a redirect()->back(). Rendered from the plan-order grid, which is measured.',
        'platform/analytics/export' => 'PlatformAnalyticsController::export -- a download. The '
            . "harness's own derivation rule excludes it by name: \"the export and action "
            . 'endpoints are excluded: there is nothing to look at\".',
        'super-admin/lynomia-integration/links/{link}/remote-health' => 'LynomiaChat '
            . 'SuperAdmin\\IntegrationController::remoteHealth -- every return is '
            . 'response()->json(), including both error arms (404 and 502). An AJAX probe behind '
            . 'the integration screen, which is itself measured.',
        'zid/{storeId}/orders' => 'A route-file CLOSURE returning Zid::store($id)->get(...)->json() '
            . '-- JSON straight from the vendor API, no view. The route\'s own comment calls these '
            . '"operator tooling, referenced by no view, script or the admin app".',
        'zid/{storeId}/webhooks' => 'The same closure shape as zid/{storeId}/orders above, '
            . 'returning ->json().',
    ];

    /** The three literal arrays, comment-stripped. */
    private function harnessSlice(): string
    {
        $source = (string) file_get_contents(base_path(self::HARNESS));

        $start = strpos($source, 'const TIER_A = [');
        $end = strpos($source, 'const surfaceFilter');

        $this->assertNotFalse($start, 'the harness no longer declares TIER_A');
        $this->assertNotFalse($end, 'the harness no longer declares surfaceFilter');

        $slice = substr($source, $start, $end - $start);

        /* Comments first, so a docblock quoting a uri cannot add a surface. CLAUDE.md records a
           census satisfied by prose about the thing it measures eight times, and the list's own
           entries are heavily commented. */
        $slice = (string) preg_replace('#/\*.*?\*/#s', '', $slice);
        $slice = (string) preg_replace('#(?m)^\s*//.*$#', '', $slice);

        return $slice;
    }

    /**
     * Operator GETs that render a real page but NOT in the admin chrome, so this harness is the
     * wrong instrument for them.
     *
     * A SECOND CATEGORY, AND IT EXISTS BECAUSE `NOT_A_SURFACE` WOULD HAVE BEEN A FALSE STATEMENT.
     * That list means *there is nothing to look at*. These screens have plenty to look at; they
     * are simply not drawn in the layout `measure-superadmin-premium-live.cjs` knows how to drive.
     * Collapsing the two would have hidden a real screen behind a reason that does not apply to it,
     * which is the kind of over-broad exemption CLAUDE.md names as a way a census stops working.
     *
     * @var array<string, string>
     */
    private const NOT_THE_ADMIN_CHROME = [
        'platform/documentation/{category}/{article}' =>
            'DocumentationEditorialController::preview -- the operator\'s preview of a DRAFT public '
            . 'documentation article, rendered by view(\'platform.docs.article\') in the PUBLIC '
            . 'platform layout. MEASURED on the live page rather than read off the view: the '
            . 'document carries data-ss-theme="auto", which follows prefers-color-scheme, where '
            . 'this harness drives the admin\'s cust_darklayout SETTING -- so both dark '
            . 'combinations fail its own theme premise (2 premise failures, 2 of 4 measured) and '
            . 'neither dark reading would be of a dark page. '
            . 'AND ITS TWO LIGHT FINDINGS ARE A BLIND SPOT IN THE INSTRUMENT, NOT A DEFECT: it '
            . 'reported span.ss-ps-brand__mark at 1:1, rgb(255,255,255) on rgb(255,255,255). The '
            . 'walk reads getComputedStyle(e).backgroundColor and composites upward; that element\'s '
            . 'background is var(--ss-brand-gradient), a linear-gradient, so backgroundColor is '
            . 'rgba(0,0,0,0) and the walk composited through to the white header behind it. '
            . 'The real stops measure white-on-#335da8 at 6.42:1 and white-on-#0eafd2 at 2.60:1, '
            . 'and the glyph is an aria-hidden="true" logotype mark with the brand NAME rendered as '
            . 'real text immediately beside it -- SC 1.4.3 exempts text that is part of a logo. '
            . 'Grepped: --ss-brand-gradient has exactly ONE consumer in CSS (.ss-ps-brand__mark) '
            . 'and that class exactly ONE usage, so the 2.60:1 stop carries no other text anywhere. '
            . 'No product change, and none made on a guess.',
    ];

    /** @return list<string> the surfaces the harness declares, as written -- node's own `ALL` */
    private function declaredSurfaces(): array
    {
        $slice = $this->harnessSlice();

        preg_match_all("/\[\s*'((?:[^'\\\\]|\\\\.)*)'/", $slice, $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * The uris a declared surface actually COVERS — the 36 above plus each Tier C trigger's.
     *
     * KEPT SEPARATE FROM `declaredSurfaces()` ON PURPOSE, and that separation is a correction:
     * folding the triggers into the same method made the parse premise read 40 where node reads 36
     * for its own `ALL`, so the premise that exists to catch a shrinking census started failing on
     * a census that had grown correctly. A surface and a uri it covers are two different things.
     *
     * @return list<string>
     */
    private function coveredUris(): array
    {
        $covered = $this->declaredSurfaces();
        $slice = $this->harnessSlice();

        /*
         * A TIER C ENTRY'S URI IS NOT A URI, AND ITS TRIGGER IS. THIS WAS A DEFECT IN THIS CENSUS
         * AND IT REPORTED TWO FALSE FINDINGS BEFORE IT WAS FIXED.
         *
         * Tier C is a modal: `['/plan-coupon#create', <view>, '/plan-coupon', '[data-url*=
         * "plan-coupon/create"]']`. The first element is a LABEL -- the parent screen plus a
         * fragment -- and no route has that uri. Dropping the fragment left `/plan-coupon`, one
         * segment, which cannot match `plan-coupon/create`'s two, so `plan-coupon.create` and
         * `plan-coupon.edit` were reported as unmeasured when the harness measures both.
         *
         * THE REAL URI IS IN THE TRIGGER, which is a CSS selector the harness clicks:
         * `data-url*="plan-coupon/1/edit"` is the uri with the fixture id already filled in. So it
         * is read out of the list rather than reconstructed, which is the same rule as everything
         * else here -- the harness's own declaration is the authority, and guessing that
         * `#create` means `/create` would have been wrong for `/stores#user-create`, whose real
         * uri is `stores/user/create`.
         */
        /* OVER THE WHOLE SLICE, not over `$matches[1]`. That array holds each entry's FIRST
           string only -- the uri -- so the trigger, which is the fourth element, never appeared in
           it and the first version of this loop matched nothing. The two false findings survived
           the "fix" unchanged, which is how it was caught: a correction that changes no output is
           a correction that did not run. */
        preg_match_all('/data-url\*="([^"]+)"/', $slice, $triggers);

        foreach ($triggers[1] as $uri) {
            $covered[] = '/' . ltrim($uri, '/');
        }

        return array_values(array_unique($covered));
    }

    /**
     * @return array<string, string> route name => uri, for every operator-gated GET
     *
     * THE RECOGNITION IS SHARED NOW, AND THIS FILE IS WHY IT HAD TO BE. It carried its own copy of
     * `str_contains($middleware, 'PlatformOperatorOnly')` — so did
     * `OperatorPlatformNavigationTest` and `HostUtilityCensusPopulationTest` — and on 2026-12-02
     * all three went blind at once, when owner ruling `I10`/`I19` replaced the gate on the two
     * documentation editorial routes with `DocumentationEditorialAccessOnly`, a named rule whose
     * operator limb is `PlatformOperatorOnly`'s own.
     *
     * THE FAILURE HERE WAS THE FALSE READING, NOT THE MISSING SCREEN, which is what makes it worth
     * a note. `test_every_declared_exception_still_names_a_live_operator_route` reported the
     * `NOT_THE_ADMIN_CHROME` entry for `platform/documentation/{category}/{article}` as STALE —
     * *"an exception for a route that does not exist is an exception a future route with the same
     * uri inherits for free"* — and the route does exist, is operator-reachable, and the measured
     * reason for the exemption (`data-ss-theme="auto"` versus the admin's `cust_darklayout`
     * setting) still applies in full. The cheapest way to make that failure pass is to DELETE a
     * correct, measured exemption, after which the screen quietly re-enrols as unmeasured. A
     * recognition that misses a gate is not a conservative error.
     *
     * `Tests\Support\Security\RecognisesOperatorGatedRoutes` matches the operator gate or a rule
     * declared there, on the CLASS rather than a substring; the declared rule set is pinned in both
     * directions by
     * `OperatorPlatformNavigationTest::test_every_operator_screen_is_gated_and_every_named_rule_is_declared`,
     * which is cited rather than copied because a second copy of a set comparison is the same
     * hazard as a second copy of a figure.
     */
    private function operatorGetRoutes(): array
    {
        return $this->operatorGatedGetRoutes();
    }


    /**
     * PREMISE 1: the parse reads the real list, and reads all of it.
     *
     * Without this every assertion below is vacuously green on an empty set — the failure mode
     * CLAUDE.md names first, and the one the harness's own `--surfaces` hole was an instance of.
     * The figure is the count NODE itself reports for `ALL`, so the two readings are pinned to each
     * other: if the arrays are ever rewritten into computed form, the regex quietly returns fewer
     * and this fails instead of the census silently shrinking.
     */
    #[Test]
    public function test_premise_the_parse_agrees_with_the_harnesss_own_reading(): void
    {
        $declared = $this->declaredSurfaces();

        /* 37 -> 38 on 2026-12-02: `/platform/release-notes` (`J46`), the eleventh operator screen
           to ship unmeasured, named by this census rather than found by accident. The entry in the
           harness says the capture itself has not been taken.

           38 -> 39 on 2026-12-06: `/platform/staff` (`IAM-001`, the operator's delegation of
           fine-grained platform capabilities to Super Admin staff), the TWELFTH such screen and
           the SECOND IN A ROW named by this census rather than found by accident -- which is the
           first evidence that the instrument now catches them faster than they arrive. Its harness
           entry also records that the capture has not been taken. Cross-checked against node's own
           `ALL.length` (39) rather than against this parse alone, which is what this premise is
           for.

           39 -> 41 on 2026-12-06 at integration: `/platform/host-claims` and
           `/platform/security-log` (`P01-LEDGER-SEC-32` and `P01-F7`), the THIRTEENTH and
           FOURTEENTH such screens -- and the first pair this census could not have caught in
           either slice, because the screens and the census arrived on different branches, so
           neither branch was red alone. Both harness entries record that the capture has not been
           taken. Cross-checked the way this premise asks: node's own `ALL.length` evaluated from
           the three list literals reads 41, and this parse reads 41.

           41 -> 43 on 2026-12-07 at the p-h-saas integration: `/platform/operator-access` (`IAM-001`,
           OperatorAccessController) and `/platform/decisions` (`J35`, the operator decision queue),
           each declared by the slice that added the screen. Both harness entries record that no
           capture has been taken.

           43 -> 47 ON 2026-12-13, `SUPPORT-004`'s FOURTH CLAUSE: the scoped support console's index
           plus one page per served slice (`/platform/support-console`, then `/1/orders`,
           `/2/catalogue`, `/3/customers`). FOUR and not one, because the three slice pages are three
           DIFFERENT tables -- orders, products and customers each carry their own columns and
           badges -- and measuring the index alone is the index-is-a-table-of-links mistake this file
           already records for `/platform/incidents`, one level down. The ids are the dev fixture's,
           which was extended in the same change: it had NO support-access grant at all, which is why
           `/platform/support-access` had been on the list since that queue shipped while measuring
           only its three empty states.

           Cross-checked: node's own `ALL.length` reads 47 and this parse reads 47, measured by
           evaluating the three literal arrays in a `vm` context rather than by counting the diff. */
        $this->assertSame(47, count($declared),
            'the parse of ' . self::HARNESS . " read " . count($declared) . ' surfaces where node '
            . "reads 47 for its own `ALL`. Either the list grew (update this figure and say which\n"
            . "surface), or it is no longer three literal arrays and this census needs re-deriving\n"
            . 'rather than re-counting. Read: ' . implode(' ', $declared));

        foreach (['/platform/revenue', '/platform/stores/1', '/dashboard', '/users#create'] as $expected) {
            $this->assertContains($expected, $declared,
                $expected . ' is no longer in the harness list, so the parse is reading the wrong '
                . 'slice of the file or the list lost a surface.');
        }
    }

    /** PREMISE 2: the route census really finds the operator screens. */
    #[Test]
    public function test_premise_the_route_census_finds_the_operator_screens(): void
    {
        $routes = $this->operatorGetRoutes();

        $this->assertGreaterThanOrEqual(15, count($routes),
            'the census found ' . count($routes) . ' operator-gated GET routes, which is too few '
            . 'for the assertion below to mean anything. Found: ' . implode(', ', array_keys($routes)));
    }

    /**
     * THE MATCHER IS PINNED DIRECTLY, BECAUSE THE CENSUS CANNOT SEE ITS OWN LOOSENESS.
     *
     * ADDED AFTER A MUTATION SURVIVED. Deleting the segment-VALUE comparison from the matcher --
     * leaving it matching on segment COUNT alone -- left
     * `test_every_operator_screen_is_measured_or_declared_not_a_surface` GREEN. Every operator
     * route currently has SOME declared surface with the same number of segments, so a matcher
     * that answers "covered" for any two-segment uri reports nothing missing and the census reads
     * clean while guarding nothing. That is CLAUDE.md's rule restated: when a mutant survives, ask
     * what input makes the two behaviours disagree, rather than weakening the mutation.
     *
     * The inputs that disagree are two same-length uris that are not the same screen, so they are
     * asserted here instead of hoping the route table happens to contain a pair.
     */
    #[Test]
    public function test_the_matcher_distinguishes_segment_values_and_parameters(): void
    {
        /* SAME SEGMENT COUNT, DIFFERENT SCREEN -- the case a count-only matcher gets wrong. */
        $this->assertFalse($this->surfaceCoversRouteUri('platform/revenue', ['/platform/resources']),
            'the matcher treats any two-segment uri as covering any other, so a missing surface '
            . 'is hidden by an unrelated one of the same shape.');

        /* AND THE EXACT MATCH STILL WORKS, so the case above cannot pass by refusing everything. */
        $this->assertTrue($this->surfaceCoversRouteUri('platform/revenue', ['/platform/revenue']));

        /* A ROUTE PARAMETER IS SATISFIED BY WHATEVER THE LIST FILLED IT WITH -- the whole reason
           this census can cover a parameterised screen where the sidebar one cannot. */
        $this->assertTrue($this->surfaceCoversRouteUri('platform/stores/{store}', ['/platform/stores/1']),
            'a filled fixture id no longer satisfies a route parameter, so every parameterised '
            . 'operator screen would read as unmeasured.');

        /* BUT A PARAMETER DOES NOT MAKE THE REST OF THE PATH IRRELEVANT. */
        $this->assertFalse($this->surfaceCoversRouteUri('platform/incidents/{incident}', ['/platform/stores/1']),
            'a route parameter made the matcher ignore the segments around it.');

        /* NOR DOES A DIFFERENT DEPTH MATCH. */
        $this->assertFalse($this->surfaceCoversRouteUri('platform/stores/{store}', ['/platform/stores']),
            'an index surface is covering its own detail screen, which is the exact shape that '
            . 'left platform/incidents/{incident} unmeasured while platform/incidents was listed.');

        /* AND AN EMPTY LIST COVERS NOTHING, so a parse that reads nothing cannot read as clean. */
        $this->assertFalse($this->surfaceCoversRouteUri('platform/revenue', []));
    }

    /**
     * EVERY OPERATOR-GATED GET IS EITHER ON THE HARNESS'S LIST OR DECLARED AS NOT A SURFACE.
     *
     * This is the whole mechanism, and it is the one `OperatorPlatformNavigationTest` already has
     * for the sidebar: a new screen joins the census BY ITSELF and reddens until somebody either
     * measures it or says in writing why there is nothing to measure.
     */
    #[Test]
    public function test_every_operator_screen_is_measured_or_declared_not_a_surface(): void
    {
        $covered = $this->coveredUris();
        $unmeasured = [];

        foreach ($this->operatorGetRoutes() as $name => $uri) {
            if (array_key_exists($uri, self::NOT_A_SURFACE)) {
                continue;
            }

            if (array_key_exists($uri, self::NOT_THE_ADMIN_CHROME)) {
                continue;
            }

            if ($this->surfaceCoversRouteUri($uri, $covered)) {
                continue;
            }

            $unmeasured[] = $name . '  (' . $uri . ')';
        }

        $this->assertSame([], $unmeasured,
            "These operator-gated GET routes render for the platform operator and the contrast\n"
            . "harness does not know they exist, so nobody will ever measure them:\n  "
            . implode("\n  ", $unmeasured)
            . "\n\nThis has already happened twice -- nine screens across seven workstreams -- and\n"
            . "each time it was found by accident. Either add the surface to TIER_A in\n"
            . self::HARNESS . " (with a fixture id for any route parameter), or add the uri to\n"
            . "NOT_A_SURFACE with the reason there is nothing to look at. 'Not got round to it' is\n"
            . 'not a reason.');
    }

    /**
     * AND THE SAFE SET CANNOT ROT: every declared exception still names a live route.
     *
     * An entry for a route that has been renamed or removed is a statement nobody checked, and it
     * silently widens the exception if a NEW route ever takes that uri.
     */
    #[Test]
    public function test_every_declared_exception_still_names_a_live_operator_route(): void
    {
        $live = array_values($this->operatorGetRoutes());
        $stale = [];

        foreach (self::NOT_A_SURFACE + self::NOT_THE_ADMIN_CHROME as $uri => $reason) {
            if (! in_array($uri, $live, true)) {
                $stale[] = $uri . ' -- ' . substr($reason, 0, 80);
            }
        }

        $this->assertSame([], $stale,
            "A declared NOT_A_SURFACE entry no longer names an operator-gated GET route. Remove\n"
            . "it: an exception for a route that does not exist is an exception a future route\n"
            . "with the same uri inherits for free:\n  " . implode("\n  ", $stale));
    }
}
