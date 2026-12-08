<?php

namespace Tests\Unit\Metrics;

use Tests\TestCase;

/**
 * EVERY METRIC CITES A SECTION OF THE DEFINITIONS DOCUMENT, AND EVERY METRIC SECTION HAS A METRIC.
 *
 * `Metric::definition()` exists so a figure on a screen can be traced to the text that says what it
 * means and what it leaves out. Nothing checked that the citation resolved. `CustomerRetention`
 * returned `'PHASE-05-EXECUTION-PLAN.md P5-6'` — a real file, but the definitions document had no
 * retention section at all, which `ANA-008` recorded as a tracked gap for months. A citation that
 * points nowhere is worse than none: it reads as though the figure were documented.
 *
 * So this asserts BOTH directions, which is the half that catches drift:
 *
 *  - forward: every `definition()` names a section the document really has;
 *  - reverse: every numbered metric section is claimed by exactly one metric class.
 *
 * The reverse direction is why `NON_METRIC_SECTIONS` is spelled out rather than inferred. Adding a
 * section to the document now forces a choice — implement it, or declare it as prose — instead of
 * letting an undelivered metric sit in a document that reads as a specification of what exists.
 */
class MetricDefinitionsAreDocumentedTest extends TestCase
{
    /** Sections that are prose, not a metric. Each must stay justified by its own heading. */
    private const NON_METRIC_SECTIONS = [
        '0a',   // which approved decisions this document answers to
        '0',    // why SUM(orders.final_price) is not revenue
        '11',   // the rules that apply to every metric
    ];

    /**
     * SECTIONS THAT DEFINE A FIGURE COMPUTED BY A PRESENTER, NOT BY A `Metric` CLASS.
     *
     * Added 2026-11-22 with §13 (conversion) and §14 (campaign arrivals). Both figures ship on
     * `/analytics`, and neither is a class of the `Metric` family -- deliberately: that base reads
     * the three money records of §0, and these read the visit log and none of them.
     *
     * The two existing answers were both wrong for them. `NON_METRIC_SECTIONS` means PROSE, and
     * these are delivered figures; listing them there would have been the cheapest way to make
     * this test pass and would have removed the only check that the thing a section describes
     * exists. Wrapping each in a `Metric` subclass purely to satisfy a regex would have moved
     * shipped, tested code to fit a test.
     *
     * So the section names the METHOD that computes it, and
     * `test_every_presenter_figure_section_names_a_method_that_exists` asserts by reflection that
     * the method is really there. The census keeps its purpose in both directions: a section still
     * cannot describe a figure nobody built, and a figure still cannot be exempted by assertion.
     *
     * @var array<string, array{0: class-string, 1: string}>
     */
    private const PRESENTER_FIGURE_SECTIONS = [
        '13' => [\App\Support\Metrics\MerchantAnalyticsFigures::class, 'conversion'],
        '14' => [\App\Support\Metrics\MerchantAnalyticsFigures::class, 'campaigns'],
        /*
         * J48 (2026-11-29). THE OPERATOR'S TWO RANKING CARDS, which had no documented definition at
         * all until the owner ruled on what they count -- recorded as an open `ANA-008` gap by
         * `PHASE-06-POPULAR-COUPON-METRIC-RECONCILIATION.md` §2, whose census of every source found
         * ZERO mentions of either card in this document.
         *
         * PRESENTER FIGURES RATHER THAN METRICS, for the same reason as §13 and §14 and a second
         * one of their own. `Metric` reads the three money records of §11 rule 1 -- `orders`,
         * `store_order_financials`, `store_wallet_transactions` -- and these read `plan_orders` and
         * `plan_user_coupons`, which are PLATFORM subscription tables and none of the three.
         * `store_order_financials.order_id` is a foreign key to the customer `orders` table, so a
         * plan order can never have a ledger row; wrapping these in a `Metric` subclass to satisfy
         * a regex would put a false statement about their source into the result.
         *
         * They also sit in `app/Support/Operator/`, not `app/Support/Metrics/`, so `citations()`
         * does not see them -- which is correct rather than convenient: they are not metrics, and
         * declaring a `definition()` on them would make them claim to be.
         */
        '18' => [\App\Support\Operator\OperatorPlanRankings::class, 'popularPlan'],
        '19' => [\App\Support\Operator\OperatorPlanRankings::class, 'popularCoupon'],
        /*
         * SAAS-007 / GAP-192 (2026-11-30). THE PLATFORM'S OWN REVENUE, which this document defined
         * from ONE SIDE ONLY: §1 is GMV -- the MERCHANT half of the very separation the recovered
         * requirement «فصل إيرادات المنصة MRR/ARR عن GMV ومبيعات التجار» asks for -- and there was
         * no section for MRR or ARR at all. So the money figures at the centre of that requirement
         * were the most conspicuous undocumented figures on the operator surface, and `ANA-008`
         * was open against them by omission rather than by argument.
         *
         * PRESENTER FIGURES RATHER THAN METRICS, for §18's and §19's reasons exactly. `Metric`
         * reads the three money records of §11 rule 1 -- `orders`, `store_order_financials`,
         * `store_wallet_transactions` -- and these read `plans`, `users` and `plan_orders`, which
         * are PLATFORM subscription records and none of the three. That is not a technicality: it
         * IS the separation. Wrapping them in a `Metric` subclass to satisfy a regex would put a
         * false statement about their source into the result, and `SaasRevenueFigures` lives in
         * `app/Services/`, not `app/Support/Metrics/`, so `citations()` does not see it -- which
         * is correct rather than convenient.
         *
         * BOTH SECTIONS NAME THE SAME METHOD, and that is the honest mapping rather than a
         * shortcut. `forPlatform()` returns one array carrying both figures, and ARR is derived
         * from the unrounded MRR INSIDE that call; giving each figure its own public accessor to
         * make the registration look tidier would invent API surface for a document's benefit.
         */
        '20' => [\App\Services\SaasRevenueFigures::class, 'forPlatform'],
        '21' => [\App\Services\SaasRevenueFigures::class, 'forPlatform'],
        /*
         * P05-03(c) (2026-11-30). THE SIX `/analytics` FIGURES A MERCHANT READS THAT HAD NO
         * DEFINITION IN THE DOCUMENT AT ALL -- three tiles and three breakdowns, named by that row:
         * Orders, Page views, Buyers, Devices, Referring pages and Orders by channel. Conversion
         * and campaign arrivals were done on 2026-11-22 as §13 and §14; these are the rest.
         *
         * PRESENTER FIGURES for §13's reason and a sharper version of it: `Metric` reads the three
         * money records of §11 rule 1, and four of these six read `shetabit_visits`, which is none
         * of them. The other two are COUNTS off `orders` with no money column in sight, so wrapping
         * them in a money-metric base to satisfy a regex would put a false statement about their
         * source into the result.
         *
         * `countOrders` and `countVisits` ARE THE FIGURES, although the tiles are assembled inline
         * in `forStore()`: each is the one method that decides the figure's source, window and
         * store predicate, which is what a definition has to be checkable against.
         */
        '22' => [\App\Support\Metrics\MerchantAnalyticsFigures::class, 'countOrders'],
        '23' => [\App\Support\Metrics\MerchantAnalyticsFigures::class, 'countVisits'],
        '24' => [\App\Support\Metrics\MerchantAnalyticsFigures::class, 'customers'],
        '25' => [\App\Support\Metrics\MerchantAnalyticsFigures::class, 'devices'],
        '26' => [\App\Support\Metrics\MerchantAnalyticsFigures::class, 'channels'],
        '27' => [\App\Support\Metrics\MerchantAnalyticsFigures::class, 'sources'],
        /*
         * P05-03(c) RESIDUAL (2026-12-01). THE MERCHANT DASHBOARD'S `Top Category` AND `Top Brand`
         * CARDS, which had **zero** mentions in the whole definitions document -- measured on this
         * tree, not inherited: `grep -ci "Top Category"` and `"Top Brand"` both answered 0 while
         * `aov` answered 1 and `total_spend` 8. `P05-03`'s own next action said clause (c) was
         * "DISCHARGED -- do not redo", and `P05-04`'s gap said those figures "have no DEFINITION";
         * the matrix recorded the pair as an unresolved cross-row contradiction. Six of the ten
         * figures (c) named are defined (section 22 to section 27 above); these two were not, and a
         * reader taking the emphatic bullet at face value would have left two shipped
         * merchant-facing cards undefined permanently.
         *
         * ONE SECTION FOR TWO CARDS, which is the honest mapping rather than a shortcut.
         * `compute()` is a single method taking a `$dimension` flag (`CATEGORY` / `BRAND`) and the
         * two cards differ in nothing else -- same window, same store predicates, same per-line
         * revenue rule, same currency rule, same caveat. Section 18 and section 19 took the
         * opposite shape for the opposite reason: two cards, two sections, one method, because
         * `popularPlan()` and `popularCoupon()` are two methods there.
         *
         * A PRESENTER FIGURE for section 13's reason and a second one of its own: `Metric` reads
         * the three money records of section 11 rule 1, and this reads `orders.product_json` --
         * the per-LINE record -- plus `products`, `categories` and `product_brands`, which is none
         * of them. It also lives in `App\Support\`, not `App\Support\Metrics\`, so
         * `citations()` does not see it, which is correct rather than convenient.
         *
         * THE SECTION DOCUMENTS; IT DOES NOT DECIDE. The ranking counts every order line in the
         * window whatever its payment or cancellation state -- broader than `J48`, the only
         * ranking rule the owner has approved -- and `J81` is open against exactly that. Section
         * 13 is the precedent: a shipped figure is written down as what it is, and the section
         * says in terms that it is not the ruling.
         */
        '28' => [\App\Support\TopSellersByRevenue::class, 'compute'],
        /*
         * `P05-05` (2026-12-06). THE SALES REPORT'S SIX FIGURES, which had no documented definition
         * at all -- measured, `grep -c` over this document answering 0 for every one of the six
         * labels -- because until 2026-12-01 the two handlers that compute them held 43 MySQL-only
         * projections and answered HTTP 500 under SQLite, so what they computed had never been read
         * back from a running request.
         *
         * A PRESENTER FIGURE AND NOT A METRIC, for §13's reason and a sharper one of its own: the
         * computing method is a CONTROLLER ACTION. Wrapping five period arms, nine series and two
         * chart bodies in a `Metric` subclass to satisfy a regex would move shipped, tested code to
         * fit a test, and `Metric` reads the three money records of §11 rule 1 while these read
         * `orders` alone. Naming the action is what keeps the census honest in both directions: the
         * reflection case below proves the method exists, so a section still cannot describe a
         * figure nobody built.
         *
         * ONE SECTION FOR BOTH HANDLERS, as §28 is one for both ranking cards. `order_reports_chart`
         * is named here and `order_reports_chart_data` is its twin: they differ in which chart
         * bodies they render and in nothing §29 states, and both render
         * `resources/views/reports/_sales_stats.blade.php`, which is the card the section defines.
         */
        '29' => [\App\Http\Controllers\ReportController::class, 'order_reports_chart'],
    ];

    /**
     * The verification tests each presenter-figure section names. A `Metric` section's test is
     * `MetricLayerTest`, which the metric's own class anchors; a presenter figure has no such
     * anchor, so the document's claim that a test exists is checked against the filesystem.
     *
     * @var array<string, list<string>> section => test files, relative to the repository root
     */
    private const PRESENTER_VERIFICATION_TESTS = [
        '13' => [
            'tests/Feature/Analytics/MerchantAnalyticsFiguresTest.php',
            'tests/Feature/Analytics/ConversionBaselineTest.php',
            'tests/Feature/Analytics/VisitCoverageStartTest.php',
        ],
        '14' => [
            'tests/Feature/Analytics/CampaignTrafficTest.php',
        ],
        '18' => [
            'tests/Feature/Saas/OperatorRankingsMirrorF257Test.php',
            'tests/Feature/Platform/OperatorDashboardCardLabelsTest.php',
        ],
        '19' => [
            'tests/Feature/Saas/OperatorRankingsMirrorF257Test.php',
            'tests/Unit/Localisation/OperatorDashboardDisclosureNamesItsCardsTest.php',
            'tests/Feature/Platform/PlanCouponRankingFreshnessTest.php',
        ],
        '20' => [
            'tests/Feature/Saas/PlatformRevenueFiguresTest.php',
            'tests/Feature/Saas/PlatformRevenueScreenTest.php',
            'tests/Feature/Saas/PlatformRevenueSeparationIsTwoSidedTest.php',
            'tests/Feature/Saas/PlatformRevenueFiguresStateTheirSourceTest.php',
            'tests/Feature/Saas/SubscriptionRenewalTest.php',
        ],
        '21' => [
            'tests/Feature/Saas/PlatformRevenueFiguresTest.php',
            'tests/Feature/Saas/PlatformRevenueFiguresStateTheirSourceTest.php',
        ],
        '22' => [
            'tests/Feature/Analytics/MerchantAnalyticsFiguresTest.php',
            'tests/Feature/Analytics/AnalyticsComparisonTest.php',
        ],
        '23' => [
            'tests/Feature/Analytics/VisitCoverageStartTest.php',
            'tests/Feature/Analytics/StorefrontVisitAttributionTest.php',
            'tests/Feature/Analytics/MerchantAnalyticsFiguresTest.php',
        ],
        '24' => [
            'tests/Feature/Analytics/MerchantAnalyticsFiguresTest.php',
        ],
        '25' => [
            'tests/Feature/Analytics/VisitBreakdownTest.php',
        ],
        '26' => [
            'tests/Feature/Analytics/VisitBreakdownTest.php',
        ],
        '27' => [
            'tests/Feature/Analytics/OrdersByChannelTest.php',
            'tests/Feature/Analytics/OrderSourceBreakdownFoldsSpellingsTest.php',
        ],
        '28' => [
            'tests/Feature/Merchant/TopSellersRevenueAccuracyTest.php',
            'tests/Feature/Merchant/DashboardFigureHonestyTest.php',
        ],
        '29' => [
            'tests/Feature/Reports/OrderReportChartsCurrencyTest.php',
            'tests/Feature/Reports/ReportMoneyDisclosesCancellationsTest.php',
            'tests/Feature/Analytics/ChartReportsSuiteReachabilityTest.php',
            'tests/Feature/Reports/OrderReportChartsCoverOneOrderSetTest.php',
        ],
    ];

    private const DOC = 'docs/development/phase-5/PHASE-05-METRIC-DEFINITIONS.md';

    /**
     * CALLS `definition()` RATHER THAN READING THE SOURCE FOR IT.
     *
     * This scan used to regex each file for `public function definition(): string { return '...' }`
     * and take the captured literal. That pattern is a declaration shape rather than a bare
     * mention, so it was not trivially satisfiable -- but it read the source with COMMENTS INTACT,
     * which is the census failure CLAUDE.md section 3 records hitting four times in one day. A
     * docblock carrying that shape would have supplied a citation for a class declaring none, or
     * masked the real one, since the match is unanchored and only the FIRST is taken. The same flaw
     * sat inside R9's own drift guard, which is what prompted replacing it here too.
     *
     * Reflection asks the class instead. `newInstanceWithoutConstructor()` because
     * `StoreRevenueMargin` and `CustomerLedgerMoney` take constructor arguments; `getDeclaringClass()`
     * because the question is which class DECLARES a citation, not which inherits one.
     *
     * @return array<string, string> metric class short name => cited section number
     */
    private function citations(): array
    {
        $found = [];

        foreach (glob(base_path('app/Support/Metrics/*.php')) as $file) {
            $class = 'App\\Support\\Metrics\\' . basename($file, '.php');

            if (! class_exists($class)) {
                continue;
            }

            $reflection = new \ReflectionClass($class);

            // Only a class that DECLARES definition() is a metric for this purpose. Metric.php is
            // the abstract base; the value objects (MetricResult, MetricWindow, ...) declare none.
            if ($reflection->isAbstract() || ! $reflection->hasMethod('definition')) {
                continue;
            }

            $method = $reflection->getMethod('definition');

            if ($method->getDeclaringClass()->getName() !== $class) {
                continue;
            }

            $found[basename($file, '.php')] = $method->invoke(
                $reflection->newInstanceWithoutConstructor()
            );
        }

        return $found;
    }

    /**
     * The body of each numbered section, keyed by its number.
     *
     * SCOPED ON PURPOSE. An assertion run over the whole document answers "does this string appear
     * anywhere in 740 lines", which is how a mutation dropping one section's class name survives
     * because another section mentions it -- the same mis-scoping that let a 44px tap-target
     * regression through (CLAUDE.md section 3).
     *
     * @return array<string, string> section number => the text under its heading
     */
    private function sectionBodies(string $doc): array
    {
        $parts = preg_split('/^## (\d+a?)\. /m', $doc, -1, PREG_SPLIT_DELIM_CAPTURE);
        $bodies = [];

        // $parts[0] is the preamble before the first heading; pairs follow.
        for ($i = 1; $i < count($parts) - 1; $i += 2) {
            $bodies[$parts[$i]] = $parts[$i + 1];
        }

        return $bodies;
    }

    public function test_the_premise_that_metrics_declare_a_definition_at_all(): void
    {
        $citations = $this->citations();

        // If this drops to nothing the regex has gone stale and both real assertions below would
        // pass vacuously, which is the failure mode this project has actually hit.
        $this->assertGreaterThanOrEqual(11, count($citations),
            'Found ' . count($citations) . ' metric definition() declarations; the scan is probably stale.');
    }

    public function test_every_metric_cites_a_section_the_definitions_document_really_has(): void
    {
        $doc = file_get_contents(base_path(self::DOC));

        foreach ($this->citations() as $class => $citation) {
            $this->assertMatchesRegularExpression(
                '/^PHASE-05-METRIC-DEFINITIONS\.md §\d+$/',
                $citation,
                "{$class}::definition() must cite a section of the definitions document, got '{$citation}'."
            );

            $section = (int) substr($citation, strpos($citation, '§') + strlen('§'));

            $this->assertMatchesRegularExpression(
                '/^## ' . $section . '\. /m',
                $doc,
                "{$class} cites §{$section}, but " . self::DOC . " has no '## {$section}.' heading."
            );
        }
    }

    /**
     * THE DOCUMENT MUST NAME ITS IMPLEMENTING CLASS, and until R9 not one section did.
     *
     * Every other assertion in this file runs CODE -> DOC: a class cites a section, and every
     * section is claimed by exactly one class. Nothing ran DOC -> CODE. A reader holding the
     * document therefore had no way to reach the code that computes a figure, and R9's census of
     * all ten money metrics measured the consequence: no section cited its class, which is the
     * concrete reason nothing checked this document against the code until a dedicated workflow did
     * it by hand. The pairing was enforced; the NAME was written at only one end.
     *
     * So each section carries a `**Computed by.**` line, and this asserts it names the class whose
     * own `definition()` claims that section -- scoped to the section's own body, so a line deleted
     * from section 8 cannot be satisfied by section 7 mentioning the same class.
     */
    public function test_every_metric_section_names_its_implementing_class(): void
    {
        $bodies = $this->sectionBodies(file_get_contents(base_path(self::DOC)));
        $citations = $this->citations();

        $this->assertGreaterThanOrEqual(11, count($citations),
            'The citation scan found ' . count($citations) . ' metrics; it has gone stale and the loop below would be vacuous.');

        foreach ($citations as $class => $citation) {
            $section = substr($citation, strpos($citation, '§') + strlen('§'));

            $this->assertArrayHasKey($section, $bodies,
                "{$class} cites section {$section}, which " . self::DOC . ' has no body for.');

            $this->assertStringContainsString(
                '**Computed by.** `App\\Support\\Metrics\\' . $class . '`',
                $bodies[$section],
                "Section {$section} of " . self::DOC . " must carry a '**Computed by.**' line naming "
                . "App\\Support\\Metrics\\{$class}, the class whose definition() claims it. Without it the "
                . 'document cannot be navigated to the code, which is what R9 found.'
            );
        }

        // The two presenter-figure sections name a METHOD, since they are not Metric subclasses.
        foreach (self::PRESENTER_FIGURE_SECTIONS as $section => [$class, $method]) {
            $this->assertArrayHasKey($section, $bodies);

            $this->assertStringContainsString(
                '**Computed by.** `' . $class . '::' . $method . '()`',
                $bodies[$section],
                "Section {$section} must name {$class}::{$method}() as the presenter figure that computes it."
            );
        }
    }

    public function test_every_numbered_metric_section_is_claimed_by_exactly_one_metric(): void
    {
        preg_match_all('/^## (\d+a?)\. /m', file_get_contents(base_path(self::DOC)), $m);

        $sections = array_values(array_diff(
            $m[1],
            self::NON_METRIC_SECTIONS,
            array_map('strval', array_keys(self::PRESENTER_FIGURE_SECTIONS))
        ));

        $claimed = [];
        foreach ($this->citations() as $class => $citation) {
            $claimed[substr($citation, strpos($citation, '§') + strlen('§'))][] = $class;
        }

        foreach ($sections as $section) {
            $this->assertArrayHasKey($section, $claimed,
                self::DOC . " §{$section} describes a metric that no class in app/Support/Metrics implements. "
                . 'Implement it, or add it to NON_METRIC_SECTIONS with a reason.');

            $this->assertCount(1, $claimed[$section],
                "§{$section} is cited by more than one metric: " . implode(', ', $claimed[$section]) . '.');
        }
    }
    /**
     * A presenter-figure section is only as good as the method it names. Reflection, not a grep:
     * a docblock mentioning the method would satisfy a string search after the method was deleted.
     */
    public function test_every_presenter_figure_section_names_a_method_that_exists(): void
    {
        $doc = file_get_contents(base_path(self::DOC));

        foreach (self::PRESENTER_FIGURE_SECTIONS as $section => [$class, $method]) {
            $this->assertMatchesRegularExpression('/^## ' . $section . '\. /m', $doc,
                "§{$section} is declared as a presenter figure and " . self::DOC . ' has no such section.');

            $this->assertTrue(method_exists($class, $method),
                "§{$section} says it is computed by {$class}::{$method}(), which does not exist. "
                . 'The section now describes a figure nobody builds.');

            // The section must SAY which method computes it, so a reader of the document is sent
            // to the code that this test checked rather than left to find it.
            preg_match('/^## ' . $section . '\. .*?(?=^## \d|\z)/ms', $doc, $body);

            $this->assertStringContainsString(
                '`' . class_basename($class) . '::' . $method . '()`',
                $body[0] ?? '',
                "§{$section} does not name {$class}::{$method}() as what computes it."
            );
        }
    }

    /** A section is a metric, a presenter figure, or prose -- exactly one, never two. */
    public function test_no_section_is_declared_in_two_categories(): void
    {
        $presenter = array_map('strval', array_keys(self::PRESENTER_FIGURE_SECTIONS));

        $this->assertSame([], array_values(array_intersect($presenter, self::NON_METRIC_SECTIONS)),
            'A section is declared both as prose and as a presenter figure.');

        $claimedByAMetric = [];
        foreach ($this->citations() as $citation) {
            $claimedByAMetric[] = substr($citation, strpos($citation, '§') + strlen('§'));
        }

        $this->assertSame([], array_values(array_intersect($presenter, $claimedByAMetric)),
            'A section is both cited by a Metric class and declared as a presenter figure. '
            . 'If the figure became a real metric, remove it from PRESENTER_FIGURE_SECTIONS.');
    }
    /** The document says a test verifies each presenter figure; each one named must be a real file. */
    public function test_every_presenter_figure_section_names_verification_tests_that_exist(): void
    {
        $doc = file_get_contents(base_path(self::DOC));

        $this->assertSame(
            array_map('strval', array_keys(self::PRESENTER_FIGURE_SECTIONS)),
            array_map('strval', array_keys(self::PRESENTER_VERIFICATION_TESTS)),
            'Every presenter-figure section must declare its verification tests, and no other section may.'
        );

        foreach (self::PRESENTER_VERIFICATION_TESTS as $section => $files) {
            preg_match('/^## ' . $section . '\. .*?(?=^## \d|\z)/ms', $doc, $body);

            foreach ($files as $file) {
                $this->assertFileExists(base_path($file),
                    "§{$section} is said to be verified by {$file}, which does not exist.");

                $this->assertStringContainsString('`' . basename($file, '.php') . '`', $body[0] ?? '',
                    "§{$section} does not name " . basename($file, '.php') . ' as a verification test.');
            }
        }
    }

    /**
     * THE OWNER'S SENTENCE IS "every metric must have an explicit definition, source,
     * inclusion/exclusion rules AND VERIFICATION TESTS", so a section with no named test does not
     * satisfy it — and `P05-03`(a) found two: §9 (coupon redemption) and §12 (retention) named
     * none, although tests for both existed in code. Naming them was a one-line correction each;
     * this is what stops the next section shipping without one.
     *
     * A SET ASSERTION RATHER THAN A HUNT. The sections are enumerated from the document's own
     * headings and every numbered one is required to carry the line, so the next section added
     * cannot be the one nobody thought of — the rule CLAUDE.md §3 states for a census over
     * something dangerous, applied to an absence.
     */
    public function test_every_numbered_metric_section_names_a_verification_test(): void
    {
        $bodies = $this->sectionBodies((string) file_get_contents(base_path(self::DOC)));

        $this->assertNotSame([], $bodies, 'premise: the section splitter found sections at all.');

        $silent = [];

        foreach ($bodies as $section => $body) {
            /*
             * `$section` ARRIVES AS AN INT for a numeric heading -- PHP casts an array key that
             * looks like an integer -- so a strict `in_array` against a list of strings missed §0
             * and §11 and reported the document's two prose sections as silent. Cast; do not
             * loosen the comparison, which would also match a section named `0abc`.
             */
            if (in_array((string) $section, self::NON_METRIC_SECTIONS, true)) {
                continue;
            }

            if (! preg_match('/\*\*Verification tests?\.\*\*/', $body)) {
                $silent[] = (string) $section;
            }
        }

        $this->assertSame([], $silent, sprintf(
            'These sections define a figure and name no verification test: §%s. The owner\'s '
            . 'requirement (this document\'s own header) asks for one per metric, and P05-03(a) '
            . 'was opened because §9 and §12 were in exactly this state while their tests existed. '
            . 'Name the test; do not delete the section.',
            implode(', §', $silent)
        ));
    }

    /**
     * EVERY TEST THE DOCUMENT NAMES RESOLVES TO A REAL CLASS AND A REAL METHOD.
     *
     * The sibling case above checks the file list this test class DECLARES for presenter sections.
     * This one reads what the DOCUMENT says, for every section, because that is what a person
     * following the citation would do — and a citation that no longer resolves is the same drift as
     * a stale line number, which CLAUDE.md §3 records going stale four times out of five for one
     * method. A `::test_…` continuation is resolved against the last class named before it in the
     * same paragraph, which is how the document writes them.
     */
    public function test_every_test_the_document_cites_resolves_to_a_real_class_and_method(): void
    {
        $doc = (string) file_get_contents(base_path(self::DOC));

        preg_match_all('/\*\*Verification tests?\.\*\*(.*?)(?=\n## |\n---|\z)/s', $doc, $paragraphs);

        $this->assertNotSame([], $paragraphs[1], 'premise: the document carries verification-test paragraphs.');

        $unresolved = [];
        $classesSeen = 0;
        $methodsSeen = 0;

        foreach ($paragraphs[1] as $paragraph) {
            $current = null;

            preg_match_all(
                '/\b([A-Z][A-Za-z0-9]*Test)\b|::(test_\w+)/',
                $paragraph,
                $tokens,
                PREG_SET_ORDER
            );

            foreach ($tokens as $token) {
                if (($token[1] ?? '') !== '') {
                    $current = $token[1];
                    $classesSeen++;

                    if ($this->testFilesNamed($current) === []) {
                        $unresolved[] = $current . ' (no such test file)';
                    }

                    continue;
                }

                $method = $token[2];
                $methodsSeen++;

                if ($current === null) {
                    $unresolved[] = '::' . $method . ' (named before any test class)';
                    continue;
                }

                $found = false;

                foreach ($this->testFilesNamed($current) as $file) {
                    if (str_contains((string) file_get_contents($file), 'function ' . $method . '(')) {
                        $found = true;
                        break;
                    }
                }

                if (! $found) {
                    $unresolved[] = $current . '::' . $method;
                }
            }
        }

        $this->assertGreaterThan(10, $classesSeen, 'premise: the scan found test classes to resolve.');
        $this->assertGreaterThan(10, $methodsSeen, 'premise: the scan found test methods to resolve.');

        $this->assertSame([], $unresolved, sprintf(
            'The definitions document cites tests that do not exist: %s. A citation that does not '
            . 'resolve is worse than none — a reader checking the definition finds nothing and '
            . 'concludes the figure is unverified, or trusts the citation and never looks.',
            implode(', ', $unresolved)
        ));
    }

    /**
     * Every test file with this basename. A glob rather than a hardcoded directory, because these
     * live under `tests/Unit/...`, `tests/Feature/...` and three levels deep in both.
     *
     * @return list<string>
     */
    private function testFilesNamed(string $class): array
    {
        return array_values(array_unique(array_merge(
            glob(base_path('tests/*/*/' . $class . '.php')) ?: [],
            glob(base_path('tests/*/*/*/' . $class . '.php')) ?: [],
        )));
    }
}
