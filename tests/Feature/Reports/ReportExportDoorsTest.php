<?php

namespace Tests\Feature\Reports;

use App\Http\Middleware\ReportPermission;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Feature\Security\SecurityTestCase;

/**
 * ANA-003(c) — THE THREE REPORT SCREENS THAT HAD NO EXPORT NOW HAVE ONE, AND IT IS A DOWNLOAD.
 * =================================================================================================
 *
 * WHAT THIS FILE IS FOR, and what it deliberately leaves to its neighbours:
 *
 *   * THE PERMISSION GATE for the stock and carrier exports is `ReportAuthorizationTest`'s, where
 *     the four new URIs are rows of the same provider as every sibling report. A second copy of
 *     "refused without the permission / opened by the matching one / admitted for owner and
 *     operator" here would drift from those, which is what that file's own note says.
 *   * WHAT THE FILES CONTAIN is `tests/Unit/Reports/ReportExportRowsTest`, driving the row builders
 *     directly. A handler-level fact behind an `abort()`ing middleware is invisible to an HTTP test
 *     and a redirect from a gate looks identical to a redirect from a missing row, so the content
 *     assertions do not belong at this level.
 *
 * SO WHAT IS HERE IS WHAT ONLY AN HTTP TEST CAN SEE: that the route answers a FILE rather than a
 * page, with the headers that make a browser save it and Excel read Arabic; that the `?tab=`
 * allowlist refuses rather than defaults; that the finance export carries BOTH of its screen's
 * gates and its no-store refusal; and that the links on the three pages point at these routes and
 * carry the period the page is showing.
 *
 * `config(['app.debug' => false])` BEFORE ANY BODY IS READ -- an APP_DEBUG query log was once nearly
 * mis-filed as a disclosure in this very suite.
 */
class ReportExportDoorsTest extends SecurityTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.debug' => false]);
    }

    /** @return array{0: User, 1: \App\Models\Store} */
    private function merchantWith(array $permissions): array
    {
        $this->makeTenant();                        // store 1 is a decoy, never the tenant under test
        [$merchant, $store] = $this->makeTenant();

        $this->assertGreaterThan(1, (int) $store->id,
            'premise: the tenant under test is not store 1, whose id a wrong-tenant read would hard-code');

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission], ['display_name' => $permission]);
            $this->grantPermission(User::find($merchant->id), $permission);
        }

        Cache::forget('admin_details');

        return [User::find($merchant->id), $store];
    }

    private function refused($response): bool
    {
        return $response->status() === 403
            || ($response->isRedirect() && session()->has('error'));
    }

    /*
     * ---------------------------------------------------------------------------------------
     * THE STOCK EXPORT
     * ---------------------------------------------------------------------------------------
     */

    public function test_the_stock_export_answers_a_file_for_each_of_the_three_tabs(): void
    {
        [$merchant] = $this->merchantWith(['Manage Stock Reports']);

        $expected = [
            'low-stock' => 'stock-report-low-stock.csv',
            'out-of-stock' => 'stock-report-out-of-stock.csv',
            'most-stocked' => 'stock-report-most-stocked.csv',
        ];

        foreach ($expected as $tab => $filename) {
            $response = $this->actingAs($merchant)->get('/stock-report-export?tab=' . $tab);

            $this->assertSame(200, $response->status(), $tab . ' did not answer.');
            $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
            $this->assertSame('attachment; filename="' . $filename . '"',
                $response->headers->get('Content-Disposition'));

            $body = (string) $response->getContent();

            $this->assertStringStartsWith("\u{FEFF}", $body,
                'The UTF-8 BOM is what makes Excel on Windows read Arabic as Arabic.');
            $this->assertStringContainsString('Product Name', $body);
        }
    }

    public function test_an_unknown_tab_is_refused_rather_than_quietly_given_the_default(): void
    {
        [$merchant] = $this->merchantWith(['Manage Stock Reports']);

        foreach (['', 'low', 'everything', 'pills-low-stock-tab', '../../etc/passwd'] as $spelling) {
            $response = $this->actingAs($merchant)->get('/stock-report-export?tab=' . urlencode($spelling));

            $this->assertTrue($this->refused($response), sprintf(
                'tab=%s was answered %d. Defaulting to the low-stock list would hand back a file '
                . 'whose first row names a report the merchant did not ask for.',
                var_export($spelling, true),
                $response->status()
            ));

            $this->assertNotSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'),
                'A refusal must not also be a download.');
        }
    }

    public function test_the_tab_with_no_parameter_at_all_is_refused_too(): void
    {
        [$merchant] = $this->merchantWith(['Manage Stock Reports']);

        $response = $this->actingAs($merchant)->get('/stock-report-export');

        $this->assertTrue($this->refused($response),
            'Every control on the page sends a tab. A bare address is a developer error, and '
            . 'answering it with one particular tab\'s file is the mislabelling this guard exists '
            . 'to prevent.');
    }

    public function test_downloading_does_not_move_the_tab_the_screen_will_reopen_on(): void
    {
        [$merchant] = $this->merchantWith(['Manage Stock Reports']);

        /* Visiting the out-of-stock TABLE is what sets the remembered tab. */
        $this->actingAs($merchant)->get('/stock-report/out-stock');
        $this->assertSame('pills-out-of-stock-tab', session()->get('stock_active_tab'),
            'premise: the datatable handler remembers the tab.');

        $this->actingAs($merchant)->get('/stock-report-export?tab=most-stocked');

        $this->assertSame('pills-out-of-stock-tab', session()->get('stock_active_tab'),
            'Downloading the most-stocked file moved the remembered tab, so the page would reopen '
            . 'on a tab the merchant never chose. `session()->put()` stays in the HTTP handler and '
            . 'out of the row builders for exactly this reason.');
    }

    /*
     * ---------------------------------------------------------------------------------------
     * THE CARRIER EXPORT
     * ---------------------------------------------------------------------------------------
     */

    public function test_the_carrier_export_answers_a_file(): void
    {
        [$merchant] = $this->merchantWith(['Manage Order Reports']);

        $response = $this->actingAs($merchant)->get('/delivery-performance-report-export');

        $this->assertSame(200, $response->status());
        $this->assertSame('attachment; filename="delivery-performance-report.csv"',
            $response->headers->get('Content-Disposition'));

        $body = (string) $response->getContent();

        $this->assertStringContainsString('no expected delivery date is recorded', $body,
            'The file must say why there is no on-time figure. A file that omitted it would read '
            . 'as a complete carrier report.');
        $this->assertStringContainsString('All time', $body,
            'An unfiltered request is an all-time file and says so.');
    }

    public function test_the_carrier_export_follows_the_period_it_is_asked_for(): void
    {
        [$merchant] = $this->merchantWith(['Manage Order Reports']);

        $body = (string) $this->actingAs($merchant)
            ->get('/delivery-performance-report-export?ss_period=last_7_days')
            ->getContent();

        $this->assertStringNotContainsString('All time', $body,
            'A filtered request that produced an all-time file is the measured defect '
            . '`AnalyticsPeriod::asAsked()` records: a merchant who filtered to a week and pressed '
            . 'Download got thirty days.');
    }

    /*
     * ---------------------------------------------------------------------------------------
     * THE FINANCE EXPORT -- both gates, as the screen has both
     * ---------------------------------------------------------------------------------------
     */

    public function test_the_finance_export_action_is_mapped_to_the_finance_permission(): void
    {
        $this->assertArrayHasKey('finance_report_export', ReportPermission::ACTIONS,
            'An unmapped report action falls back to `Manage Reports`, which would let every '
            . 'principal holding a reports permission DOWNLOAD a tenant\'s money -- and a file '
            . 'outlives the session in a way a screen does not.');

        $this->assertSame('View Finance Dashboard', ReportPermission::ACTIONS['finance_report_export']);
        $this->assertSame(
            ReportPermission::ACTIONS['financeReport'],
            ReportPermission::ACTIONS['finance_report_export'],
            'The export and the screen must require the same permission. An export route with a '
            . 'weaker guard than the surface it exports is how a control gets lost.'
        );
    }

    public function test_a_merchant_with_every_reports_permission_but_not_the_finance_one_cannot_download_it(): void
    {
        [$merchant] = $this->merchantWith(['Manage Reports', 'Manage Order Reports', 'Manage Stock Reports']);

        $response = $this->actingAs($merchant)->get('/finance-report-export');

        $this->assertTrue($this->refused($response));
        $this->assertNotSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
    }

    public function test_a_merchant_with_the_finance_permission_downloads_it(): void
    {
        [$merchant] = $this->merchantWith(['View Finance Dashboard']);

        $response = $this->actingAs($merchant)->get('/finance-report-export');

        $this->assertSame(200, $response->status());
        $this->assertSame('attachment; filename="finance-report.csv"',
            $response->headers->get('Content-Disposition'));

        $body = (string) $response->getContent();

        $this->assertStringContainsString('Payments received', $body);
        $this->assertStringContainsString('Available to withdraw', $body,
            'The balance tile is in the file, with its own period, exactly as on the screen.');
    }

    public function test_an_anonymous_caller_downloads_nothing(): void
    {
        foreach ([
            '/finance-report-export',
            '/delivery-performance-report-export',
            '/stock-report-export?tab=low-stock',
        ] as $uri) {
            $response = $this->get($uri);

            $this->assertTrue($response->isRedirect(), $uri . ' answered an unauthenticated caller.');
            $this->assertNotSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        }
    }

    /*
     * ---------------------------------------------------------------------------------------
     * THE LINKS, because a handler nobody can reach is not a feature
     * ---------------------------------------------------------------------------------------
     */

    public function test_each_screen_offers_its_own_export(): void
    {
        [$merchant] = $this->merchantWith([
            'Manage Stock Reports', 'Manage Order Reports', 'View Finance Dashboard',
        ]);

        $pages = [
            '/stock-reports' => [
                '/stock-report-export?tab=low-stock',
                '/stock-report-export?tab=out-of-stock',
                '/stock-report-export?tab=most-stocked',
            ],
            '/delivery-performance-reports' => ['/delivery-performance-report-export'],
            '/finance-reports' => ['/finance-report-export'],
        ];

        foreach ($pages as $page => $links) {
            $body = (string) $this->actingAs($merchant)->get($page)->getContent();

            foreach ($links as $link) {
                $this->assertStringContainsString(htmlspecialchars(url($link), ENT_QUOTES), $body, sprintf(
                    '%s does not link to %s. An export reachable only by typing its address is a '
                    . 'hidden screen, which this project does not count as delivered.',
                    $page,
                    $link
                ));
            }
        }
    }

    public function test_a_filtered_screens_export_link_carries_the_filter(): void
    {
        /*
         * THE GAP THIS CLOSES, FOUND BY FALSIFYING `test_each_screen_offers_its_own_export`. That
         * test asserts the page links to the export ADDRESS, and a link built as a bare
         * `route('reports.delivery_performance.export')` contains that address too -- so it would
         * have passed against exactly the defect `AnalyticsPeriod::asAsked()` exists to prevent:
         * *"the screen's only download control was the bare export address, so a merchant who
         * filtered to a week and pressed Download got thirty days"*. The handler was right there
         * too; the PAGE never asked.
         *
         * SO THE ASSERTION IS ON THE RENDERED HREF of a FILTERED visit, which is the only reading
         * that can tell a forwarding link from a bare one. Both export tests of the analytics
         * screen typed the query string by hand, which is why they passed for eight months.
         */
        [$merchant] = $this->merchantWith(['Manage Order Reports', 'View Finance Dashboard']);

        foreach ([
            '/delivery-performance-reports' => 'delivery-performance-report-export',
            '/finance-reports' => 'finance-report-export',
        ] as $page => $exportPath) {
            $body = (string) $this->actingAs($merchant)
                ->get($page . '?ss_period=last_7_days')
                ->getContent();

            $matched = preg_match('#href="([^"]*' . preg_quote($exportPath, '#') . '[^"]*)"#', $body, $m);

            $this->assertSame(1, $matched, $page . ' renders no link to its export.');

            $this->assertStringContainsString('ss_period=last_7_days', html_entity_decode($m[1]), sprintf(
                '%s links to its export as "%s", which drops the period the page is showing. The '
                . 'merchant would download a different window from the one in front of them, and '
                . 'the file would label itself with that other window.',
                $page,
                $m[1]
            ));
        }
    }

    public function test_the_three_stock_controls_have_three_different_accessible_names(): void
    {
        [$merchant] = $this->merchantWith(['Manage Stock Reports']);

        $body = (string) $this->actingAs($merchant)->get('/stock-reports')->getContent();

        foreach ([
            'Export Low in Stock Products to CSV',
            'Export Out of Stock Products to CSV',
            'Export Most Stocked Products to CSV',
        ] as $name) {
            $this->assertStringContainsString($name, $body, sprintf(
                'The control named "%s" is missing. Three controls reading "Export to CSV" would '
                . 'be three identical names for three different files -- the defect '
                . '`orderStatusReport` records for its three identically-titled cards.',
                $name
            ));
        }
    }
}
