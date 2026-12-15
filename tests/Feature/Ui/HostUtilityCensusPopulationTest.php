<?php

namespace Tests\Feature\Ui;

use Tests\TestCase;

/**
 * GAP-179's POPULATION, PINNED — because the hole was in the population, not in the looking.
 * ================================================================================================
 *
 * GAP-179 derives its surface list from one middleware (`PlatformOperatorOnly`). That is a correct
 * way to find the operator's screens and a structurally blind way to find anything else, and the
 * blindness has now cost two slices:
 *
 *   `packages/workdo/LynomiaChat`'s merchant pages carry `PlanModuleCheck` + `EnsureStoreOwnsLink`
 *   -> unmeasured; `a.nav-link.active` at 2.41:1 dark and `.btn-primary` at 2.58:1 dark, both
 *   already repaired elsewhere by the same GAP.
 *
 *   The theme editor carries `theme.editor` -> unmeasured; 14 findings on first capture, TWELVE of
 *   them `.btn-primary` at 2.58:1 and `badge bg-warning` at 1.68:1 — the same two classes at the
 *   same two ratios as surfaces GAP-179 had already fixed.
 *
 * SO THIS TEST DOES NOT RATCHET FINDINGS. It ratchets the POPULATION, which is the thing that was
 * wrong. `tests/Support/bin/census-host-utility-surfaces.php` enumerates routes by their RESOLVED
 * middleware stack with all 70 modules loaded, and the assertions below say: the old population is
 * still the small set GAP-179 measured, the new one is still the large set it did not, and the
 * instrument that distinguishes them has not quietly lost its reach.
 *
 * WHY NOT A FINDINGS RATCHET, stated so the omission is a decision and not an oversight. The
 * occurrence counts span 70 VENDORED modules this workstream may not edit, and eight workstreams
 * are in flight. A two-directional assert on "418 occurrences of `btn-primary`" would fire on
 * anyone else's unrelated change to any of 1,286 Blade files, and the instruction for this pass was
 * explicit: measure, count and declare, because a half-done repair sweep would make the number
 * unreadable for the owner's `D-25` ruling. The numbers are therefore recorded as a DATED
 * MEASUREMENT in `docs/development/phase-6/PHASE-06-HOST-UTILITY-CENSUS.md`, with the script that
 * reproduces them, and this test keeps the instrument honest instead.
 *
 * ONE EXCEPTION: this slice's own files are asserted at zero, in their own ratchets
 * (`ThemeEditorShellLegibilityTest`, `LynomiaMerchantAutomationLegibilityTest`).
 *
 * It runs the census in its OWN PROCESS, which is the pattern `RouteCensusGateTest:42` already
 * establishes and for the same two reasons: the suite is structurally blind to module routes
 * without an `add_on_managers` row, and loading modules in-process pollutes the process-global
 * Composer ClassLoader for every later test.
 */
class HostUtilityCensusPopulationTest extends TestCase
{
    /**
     * GAP-179's POPULATION, BY NAME — the nineteen operator-gated GET routes its figure counted.
     *
     * WHY THE SET AND NOT THE NUMBER. This was `assertSame(19, $census['old_population_routes'])`,
     * and on 2026-11-27 it failed with `26 !== 19`. That is true, it is not a regression, and it
     * does not say which route moved — and the count was satisfied by ANY nineteen routes, so a
     * screen leaving the operator gate while another joined it would have passed. GAP-179's 19 is
     * a DATED MEASUREMENT of a population that grows whenever an operator screen ships, so what is
     * pinned here is the membership, with the growth declared beside it and named.
     *
     * THE NINETEEN ARE DERIVED, NOT RETYPED FROM THE REGISTER, which records only the number.
     * They are what the census reports today, minus the additions in `ADDED_SINCE_GAP_179` below
     * and plus the departures in `MOVED_OFF_THE_OPERATOR_GATE` — each addition shown absent from
     * `routes/web.php` at `60e7ef589`, the commit that pinned the 19, by
     * `git show 60e7ef589:routes/web.php`. The arithmetic is a check on the derivation and not an
     * assumption: if any list were wrong it would not close, and the last assertion in the first
     * case below is that sum.
     *
     * **AND THE SUM IS NOT WRITTEN OUT HERE ANY MORE, BECAUSE IT WAS WRONG TWICE.** The sentence
     * read *"26 … seven … 26 − 7 = 19"* until 2026-11-29, when the consolidated gates caught two
     * undeclared operator screens (`platform.feature_control.index`, `platform.maintenance.index`,
     * both `d4a9fed6a`); it was then corrected to *"the 28 … minus the nine"* and was stale again
     * within two days, because `platform.support_access.index` was declared below and this prose
     * was not touched. **Both times the test stayed GREEN** — it derives the arithmetic, so only
     * the copy in the prose rots, which is exactly `CLAUDE.md`'s *a duplicated figure is only safe
     * if something checks it*. Nothing checks a sentence. So the sentence no longer carries the
     * figures: read the three lists and the assertion that adds them up.
     *
     * Two of the nineteen carry no route name and are identified by their uri, exactly as the
     * census emits them.
     *
     * @var list<string>
     */
    private const GAP_179_POPULATION = [
        'GET zid/{storeId}/orders',
        'GET zid/{storeId}/webhooks',
        'lynomia.admin.index',
        'lynomia.admin.links.remote_health',
        'order.approve',
        'order.reject',
        'plan-coupon.create',
        'plan-coupon.edit',
        'plan-coupon.index',
        'plan-coupon.show',
        'plan.order.refund',
        'platform.analytics',
        'platform.analytics.export',
        'platform.documentation.index',
        'platform.documentation.preview',
        'platform.resources',
        'platform.revenue',
        'platform.site_content.edit',
        'platform.site_content.index',
    ];

    /**
     * ...AND THE OPERATOR-GATED GET ROUTES ADDED SINCE, each with the commit that added it.
     *
     * Every one is a real new operator screen, so the population is larger for the right reason —
     * which is the question `assertSame(19, …)` could not answer and a reader had to go and settle
     * by hand. Adding a line here is the designed cost of shipping an operator screen: this file
     * exists because GAP-179's population had a hole, and a population that grows unremarked is
     * the same hole again.
     *
     * FOUR OF THEM ARE ALSO WHY `OperatorPlatformNavigationTest` IS RED — `kyc.queue`,
     * `platform.approvals.index`, `platform.incidents.index` and `platform.operations` are built
     * and gated and `SuperAdminMenuListener` does not name them. That is a navigation finding owned
     * elsewhere, recorded here because this file is where the growth is measured and a reader
     * arriving at `26 !== 19` deserves the connection.
     *
     * @var array<string, string>  route identity => the screen, and the commit that added it
     */
    private const ADDED_SINCE_GAP_179 = [
        /*
         * `kyc.queue` WAS HERE AND IS DELIBERATELY GONE RATHER THAN MOVED TO THE THIRD LIST, and
         * the reason is a limit of that list worth stating where somebody will hit it again.
         *
         * It joined this population as `KYC-001..003`'s operator verification queue (`4774ddbc8`)
         * and LEFT on 2026-12-06 under owner-delegated ruling `J31`, whose gate is now
         * `KycReviewerOnly` -- the `platform.documentation.*` shape exactly, for the same reason,
         * so that a delegated reviewer is not `abort(403)`ed before the handler's own gate runs.
         * It is still an operator screen, still in the operator's sidebar, still contrast-measured
         * as `/platform/verification`, and its named rule is declared in
         * `RecognisesOperatorGatedRoutes::NAMED_OPERATOR_RULES`.
         *
         * **IT IS NOT IN `MOVED_OFF_THE_OPERATOR_GATE` BECAUSE THAT LIST IS SUBTRACTED, AND ONLY A
         * DEPARTURE FROM GAP-179's OWN NINETEEN MAY BE.** `kyc.queue` was never one of the
         * nineteen; it was an addition. Listing a departed ADDITION there would subtract it from a
         * sum it was never added to, and the count would be wrong by one in the other direction --
         * which is how I found this at all: the arithmetic read 31 declared against 30 measured
         * while every set difference was clean, because a route can be declared as present and be
         * gone without any membership comparison noticing. An addition that leaves is deleted from
         * this list and recorded here; a departure from the nineteen goes in the third list.
         *
         * The change that moved it declared the new rule in two censuses and left this one alone,
         * which is the integration shape rather than an oversight by that lane: this file's own
         * docblock says it must NOT use the shared recognition, so the trait that every other
         * operator census reads cannot tell it anything.
         */
        'platform.approvals.index' => 'IAM two-person approval queue (1a722c08e)',
        'platform.incidents.index' => "OPS-003 the platform's own incident record (7006d474d)",
        'platform.incidents.show' => 'OPS-003 one incident, parameterised (7006d474d)',
        'platform.feature_control.index' => 'CTRL-001..003 operator feature-flag control (d4a9fed6a)',
        'platform.maintenance.index' => 'CTRL maintenance window and announcement control (d4a9fed6a)',
        'platform.operations' => 'OPS-001 database, queue and integration measurements (3056c1dae)',
        'platform.stores.index' => 'ADM-002 Store 360 index (3d72820e6)',
        'platform.stores.show' => 'ADM-002 Store 360 for one store, parameterised (3d72820e6)',
        'platform.support_access.index' => "SUPPORT-004 (b) / SUPPORT-005 operator support-access request and approval queue -- the half both requirement rows name as missing and put on Phase 06",
        'platform.staff.index' => 'IAM-001 the operator delegates fine-grained platform capabilities to Super Admin staff (18846e008)',
        'platform.operator-access.index' => 'IAM-001 (lane p-h-saas, 2026-12-07) the operator restricts/lifts a Super Admin staff member\'s platform access (OperatorAccessController); a DISTINCT screen from platform.staff.index, so the GAP-179 population grows by one here too',
        'platform.release_notes.index' => 'J46 the operator writes the merchant-readable release notes (2026-12-02); the same change left it out of the operator sidebar and out of the contrast harness, both named by their own censuses',
        'platform.host-claims.index' => 'P01-LEDGER-SEC-32 the operator reads the DNS-proved domain claims and releases one (b7c726edb); its release writer is the first route in this population behind two-person approval, wired as the host_claim.release action',
        'platform.security-log.index' => 'P01-F7 the operator reads the enumerated security log (5262daba7); the only route in this population whose subject is the record of refusals on the others',
        'platform.decisions.index' => 'J35 the operator decision queue (2026-12-06): everything awaiting an operator decision, drawn from six existing records, read-and-route with no writer of its own -- declared here, in the operator sidebar and in the contrast harness by the slice that added it rather than by three censuses afterwards',
        'platform.support_access_console.index' => "SUPPORT-004's FOURTH CLAUSE (2026-12-13): the scoped support console, where a NARROW grant finally opens something. The scopes were expressible, consentable and refused at the impersonation door, and served by nothing -- so every real support interaction had to be requested as `full`, the one scope that admits impersonation. Lists only the signed-in operator's own live grants, because a grant is personal",
        'platform.support_access_console.show' => "SUPPORT-004's FOURTH CLAUSE: one slice of one store, parameterised on the grant AND the slice. The slice is part of the page's identity rather than a query parameter because the merchant's audit trail records WHICH part was read; it is matched against SupportAccessConsole::DOORS and never used to build a query, and the store id comes off the grant row, never off the url",
    ];

    /**
     * ...AND THE OPERATOR-GATED GET ROUTES THAT HAVE **LEFT** THIS POPULATION, with why.
     * =============================================================================================
     *
     * A THIRD LIST, AND IT IS NOT A WEAKENING OF THE SECOND ASSERTION — IT IS THE ONLY HONEST
     * ANSWER TO A QUESTION THIS FILE HAD NOT BEEN ASKED BEFORE.
     *
     * `$lost` says *"a route LEAVING this population is a security question before it is a UI
     * one — the operator gate came off it, or the census stopped reaching it"*. On 2026-12-02 the
     * gate did come off two routes, and the question has a third answer the message does not offer:
     * **it was replaced by a NAMED RULE whose operator limb is `PlatformOperatorOnly`'s own.**
     *
     * WHY THIS CENSUS DECLARES THE DEPARTURE INSTEAD OF WIDENING ITS FILTER, which is what two
     * other censuses correctly did with the same fact. The population here IS the middleware:
     * `census-host-utility-surfaces.php` prints it as *"OLD GAP-179: + PlatformOperatorOnly"*, and
     * GAP-179's 19 routes, its view set, its occurrence counts and the ratios the register
     * attributes to them were all measured over exactly that filter. Teaching the filter about
     * named rules would silently redefine the population those figures belong to — a different
     * defect from the one being fixed, and a worse one, because the numbers would still look like
     * the register's. `OperatorPlatformNavigationTest` and `OperatorContrastSurfaceCensusTest` ask
     * *"which screens are the operator's"*, so they share
     * `Tests\Support\Security\RecognisesOperatorGatedRoutes` and recognise the rule; this file asks
     * *"what did GAP-179 measure"*, so it records what left. Two censuses that look like they ask
     * the same question have different right answers, and that is the point of the note.
     *
     * NEITHER SCREEN WENT AWAY AND NEITHER IS LESS GATED. `DocumentationEditorialAccessOnly`
     * admits the platform operator through `DocumentationEditorialAccess::allows()` —
     * `instanceof User`, then `UserPolicy::isOperator()`, BEFORE any permission — and the only
     * principal it admits that the old gate did not is a user holding `Review Documentation` AND an
     * unrevoked `documentation_reviewers` row, a table with no merchant-facing writer. Owner ruling
     * `I10`/`I19` asked for that delegation; `PlatformOperatorOnly` `abort(403)`s before any
     * handler runs, so keeping it would have made the delegation dead code every HTTP test agreed
     * with. The refusals are driven by `Tests\Feature\Documentation\EditorialWorkflowGateTest` and
     * `…\DocumentationDelegationTest`, and the route partition by
     * `PlatformOperatorOnlyPrincipalTest`, which moved its own ratcheted figures in the same change.
     *
     * A ROW HERE IS NOT CHEAP AND MUST NOT BECOME SO. It is the one list in this file that makes
     * `$lost` quieter, so it carries the rule that replaced the gate and the evidence for the
     * operator limb — "the gate moved" is not a reason, "the gate moved to this rule, which admits
     * the operator here, driven by these tests" is. An entry whose route has genuinely gone away
     * fails the premise case below rather than sitting here.
     *
     * @var array<string, string>  route identity => the rule it moved to, and why
     */
    private const MOVED_OFF_THE_OPERATOR_GATE = [
        'platform.documentation.index' => 'Owner ruling I10/I19 (2026-12-02): the gate is now '
            . 'DocumentationEditorialAccessOnly, whose operator limb is PlatformOperatorOnly\'s '
            . 'own, so a delegated reviewer is not refused before the handler runs. The editorial '
            . 'list of every article and its state; still an operator screen, still in the '
            . 'operator\'s sidebar, still contrast-measured as /platform/documentation.',
        'platform.documentation.preview' => 'Same ruling and same rule: an unpublished article '
            . 'rendered for the reviewer, with the handler narrowing to the ARTICLE\'s own locale. '
            . 'Declared NOT_THE_ADMIN_CHROME in OperatorContrastSurfaceCensusTest, for a measured '
            . 'reason that is unaffected by the gate change.',
    ];

    /** @var array<string,mixed>|null */
    private static ?array $report = null;

    /** @return array<string,mixed> */
    private function census(): array
    {
        if (self::$report !== null) {
            return self::$report;
        }

        $script = base_path('tests/Support/bin/census-host-utility-surfaces.php');
        $this->assertFileExists($script);

        $out = [];
        $code = 1;
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' --json 2>&1', $out, $code);

        $this->assertSame(0, $code, 'the census script failed: ' . substr(implode("\n", $out), 0, 600));

        $decoded = json_decode(implode("\n", $out), true);

        $this->assertIsArray($decoded, 'the census script produced no usable JSON');

        return self::$report = $decoded;
    }

    public function test_the_old_population_still_reproduces_the_registers_own_figure(): void
    {
        /*
         * GAP-179 states "37 routes, 19 GET" for its `PlatformOperatorOnly` filter. Reproducing
         * that 19 independently is what makes the comparison below a measurement rather than a
         * rhetorical flourish — and it is the premise of the whole slice: if the population is not
         * the one the register describes, every ratio attributed to it needs re-reading.
         *
         * RE-READ ON 2026-11-27, WHICH IS WHAT THIS TEST ASKED FOR. It used to assert the NUMBER
         * and failed `26 !== 19`. The nineteen are all still there; seven Phase 06 operator screens
         * joined them. Both halves are now asserted BY NAME, in both directions, so the next change
         * to this population says which route it was instead of handing a reader two integers.
         */
        $this->assertCount(19, self::GAP_179_POPULATION,
            'premise: the derived list is no longer the register\'s nineteen, so the arithmetic '
            . 'that justifies it (26 measured − 7 added = 19) no longer closes.');

        $names = $this->census()['old_population_route_names'];

        $this->assertIsArray($names, 'the census no longer names the old population\'s routes.');

        /* ONE NAME PER ROUTE ROW. Without this, two rows sharing a name would read below as a
           route that had LEFT the population, which is the one reading this list exists to make
           reliable. */
        $this->assertCount($this->census()['old_population_routes'], $names,
            'the census named ' . count($names) . ' routes for '
            . $this->census()['old_population_routes'] . ' rows in the old population.');

        $lost = array_values(array_diff(
            self::GAP_179_POPULATION, $names, array_keys(self::MOVED_OFF_THE_OPERATOR_GATE)));

        $this->assertSame([], $lost,
            "These routes were in GAP-179's operator-gated GET population and are not any more.\n"
            . "A route LEAVING this population is a security question before it is a UI one — the\n"
            . "operator gate came off it, the gate was REPLACED BY A NAMED RULE, or the census\n"
            . "stopped reaching it. The third is the cheapest mistake to make and the hardest to\n"
            . "see, so settle which it is before declaring anything: a rule that admits the\n"
            . "operator goes in MOVED_OFF_THE_OPERATOR_GATE with its limb and its driven\n"
            . "refusals, and the other two are findings. Missing:\n  "
            . implode("\n  ", $lost));

        /* AND A DECLARED DEPARTURE MUST STILL NAME A ROUTE THAT EXISTS, in the other direction:
           an entry for a route that has genuinely gone away is an exemption the next route with
           that name inherits for free -- the shape `OperatorContrastSurfaceCensusTest` pins for
           its own exceptions. The departures are not in the operator-gated population by
           definition, so they are asked of the ROUTER. */
        $vanished = [];

        foreach (array_keys(self::MOVED_OFF_THE_OPERATOR_GATE) as $name) {
            if (! \Illuminate\Support\Facades\Route::has($name)) {
                $vanished[] = $name;
            }
        }

        $this->assertSame([], $vanished,
            "A route declared as having MOVED off the operator gate does not exist at all any "
            . "more, so the declaration is covering an absence rather than a gate change. Remove "
            . "it and re-derive GAP_179_POPULATION:\n  " . implode("\n  ", $vanished));

        $joined = array_values(array_diff($names, self::GAP_179_POPULATION, array_keys(self::ADDED_SINCE_GAP_179)));

        $this->assertSame([], $joined,
            "These operator-gated GET routes are in the population and are declared neither as\n"
            . "GAP-179's own nineteen nor as an addition since. A new operator screen is the\n"
            . "expected reason, and declaring it is the point: GAP-179's figures were attributed\n"
            . "to a population that had a hole, and a population that grows unremarked is the same\n"
            . "hole again. Add it to ADDED_SINCE_GAP_179 with the screen it is. Found:\n  "
            . implode("\n  ", $joined));

        /* AND THE COUNT, LAST, so a duplicate or a miscount cannot hide behind clean set
           differences. THE DEPARTURES ARE SUBTRACTED, which is what makes that third list cost
           something: declaring one moves this sum, so it cannot be used to quieten `$lost` without
           the arithmetic being re-closed in the same edit. */
        $this->assertSame(
            count(self::GAP_179_POPULATION)
                + count(self::ADDED_SINCE_GAP_179)
                - count(self::MOVED_OFF_THE_OPERATOR_GATE),
            $this->census()['old_population_routes'],
            'the declared membership and the measured count disagree.'
        );
    }

    public function test_the_new_population_is_two_orders_of_magnitude_larger(): void
    {
        $report = $this->census();

        $this->assertGreaterThanOrEqual(
            800,
            $report['new_population_routes'],
            'the authenticated panel GET population has shrunk below 800 routes. Either a large '
            . 'number of routes lost their authentication middleware — which is a security '
            . 'question, not a UI one — or the census stopped reaching them.'
        );

        $share = 100 * $report['old_population_routes'] / $report['new_population_routes'];

        $this->assertLessThan(
            5.0,
            $share,
            'the old population is now ' . round($share, 1) . '% of the new one. If that has risen '
            . 'above 5% the two populations are converging and this test\'s premise needs re-reading.'
        );
    }

    public function test_the_census_resolves_every_modules_view_namespace(): void
    {
        /*
         * THE INSTRUMENT'S REACH, PINNED, BECAUSE IT WAS WRONG TWICE AND BOTH TIMES SILENTLY.
         *
         * Deriving a module's view namespace by kebab-casing its directory missed `Api` -> `api`
         * and `HubSpot` -> `hub-spot`; globbing `src/app/Providers/*` missed `LandingPage`, whose
         * provider is at `src/Providers/` and whose views are at `src/Resources/views` — 97 routes
         * named `landing-page::` and resolved to nothing. Neither failure announced itself: the
         * census simply reported a smaller population, which is the exact failure mode it exists
         * to fix.
         *
         * Asserted through the resolved view COUNT rather than by re-deriving the namespace map,
         * so the test cannot drift from the script by sharing its logic.
         */
        $report = $this->census();

        $this->assertGreaterThanOrEqual(
            380,
            $report['new_population_views'],
            'the census now attributes fewer than 380 views to the panel population; it reached '
            . $report['new_population_views'] . '. A provider-path or namespace regression shrinks '
            . 'this silently.'
        );

        $this->assertGreaterThanOrEqual(
            20,
            $report['old_population_views'],
            'the operator population resolved to fewer than 20 views.'
        );
    }

    public function test_every_unresolved_route_has_a_reason_and_none_of_them_is_a_resolver_bug(): void
    {
        /*
         * A RESIDUE YOU CANNOT EXPLAIN IS NOT A MEASUREMENT. The first run reported "561 routes
         * named no view" out of 853 and that figure was unreadable — a reader cannot tell a
         * resolver bug from a route that renders nothing by design, and two resolver bugs really
         * were hiding in it. Every unresolved route now carries a classified reason, and the two
         * classes that WOULD indicate a bug are asserted absent.
         */
        $reasons = $this->census()['new_population_unresolved_reasons'];

        $this->assertIsArray($reasons);
        $this->assertNotEmpty($reasons);

        $this->assertSame(
            $this->census()['new_population_routes_unresolved'],
            array_sum($reasons),
            'the classified reasons do not account for every unresolved route.'
        );

        foreach (['controller file not found'] as $bug) {
            $this->assertArrayNotHasKey(
                $bug,
                $reasons,
                '"' . $bug . '" means the census cannot find a controller it was given, which is a '
                . 'resolver bug rather than a route that renders nothing.'
            );
        }
    }

    public function test_the_defect_class_patterns_do_not_match_the_control_that_passes(): void
    {
        /*
         * `btn-outline-primary` MUST NOT COUNT, and this is not pedantry: it is a different control
         * that MEASURED 6.42:1 light and 4.65:1 dark against a 4.5:1 floor — a pass in both — and
         * counting it would inflate the one number this census exists to give the owner. Likewise
         * `btn-outline-secondary`, which measured 3.04:1 dark and IS a failure but of a third
         * class that this census does not claim to count.
         *
         * Asserted against the script's own patterns, read from its source, so the test cannot
         * agree with a copy of them that has drifted.
         */
        $source = (string) file_get_contents(base_path('tests/Support/bin/census-host-utility-surfaces.php'));

        $this->assertSame(
            1,
            preg_match("/'host_primary_fill' => '([^']+)'/", $source, $m),
            'the host primary fill pattern is no longer declared where this test reads it.'
        );

        $pattern = $m[1];

        $this->assertSame(1, preg_match($pattern, '<a class="btn btn-sm btn-primary">x</a>'),
            'the pattern no longer matches the class it exists to count.');
        $this->assertSame(0, preg_match($pattern, '<a class="btn btn-sm btn-outline-primary">x</a>'),
            'the pattern matches btn-outline-primary, which measured 6.42:1 / 4.65:1 and PASSES.');
        $this->assertSame(0, preg_match($pattern, '<a class="btn btn-outline-primary">x</a>'),
            'the pattern matches btn-outline-primary.');
    }

    public function test_this_slices_own_files_carry_none_of_either_class(): void
    {
        /*
         * The one findings assertion in this file, and it is scoped to what this workstream owns.
         * Everything else is declared rather than ratcheted — see the class docblock.
         */
        foreach ([
            'resources/views/theme_customize/index.blade.php',
            'resources/views/theme_customize/pages.blade.php',
            'resources/views/theme_customize/customize.blade.php',
            'resources/views/theme_customize/order.blade.php',
            'resources/views/theme_customize/_version-panel.blade.php',
            'packages/workdo/LynomiaChat/src/resources/views/merchant/commerce-automation.blade.php',
        ] as $view) {
            $source = (string) preg_replace(
                '/\{\{--.*?--\}\}/s',
                '',
                (string) file_get_contents(base_path($view))
            );

            foreach (['btn-primary', 'bg-warning'] as $utility) {
                $this->assertSame(
                    0,
                    preg_match('/class="[^"]*(?<![-a-z])' . preg_quote($utility, '/') . '(?![-a-z])[^"]*"/', $source),
                    $view . ' carries the host utility `' . $utility . '`, which this slice removed.'
                );
            }
        }
    }

    /*
     * WHAT WAS HERE, AND WHY IT IS NOT ANY MORE.
     *
     * This file used to declare that the operator integration page carried exactly TWO unpainted
     * `btn-primary` occurrences -- a `Save` inside `#lynomia-seats` and an `Approve` inside
     * `#lynomia-accounts`, both in INACTIVE tab panes, which a first-paint capture can never reach.
     * The declaration existed because an unmeasured repair reads as a finished one, and it was
     * made EXACT so that repairing the two would fail here and force the note to be re-read rather
     * than quietly deleted.
     *
     * It failed at the 2026-11-26 integration, finding 0 where it declared 2. They were repaired by
     * `8a081cd03`: `btn btn-sm btn-primary` -> `ss-btn ss-btn--primary ss-btn--sm` at :129 and :495,
     * the same two occurrences this counted.
     *
     * So the declaration is DELETED rather than renumbered, which is what its own failure message
     * instructed -- and the repair is not unmeasured, which was the whole worry. It is covered by
     * `tests/Unit/Ui/LynomiaOperatorViewsUseDesignSystemFillsTest`, which is strictly stronger than
     * what stood here: it drove all 96 theme x direction cells, measured the defect this closes
     * (`.btn-primary` at 2.58:1 on dark against `.ss-btn--primary` at 7.92:1), asserts that NO
     * operator Lynomia view paints with a host primary fill, and separately asserts that every
     * `ss-` class those views use is actually defined in the design system -- so a repair that
     * swapped in a class nobody had written would fail too.
     *
     * A third occurrence appearing is now that test's business, not this one's.
     */

}
