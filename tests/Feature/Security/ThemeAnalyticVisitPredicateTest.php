<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/**
 * P05-19 — ONE HANDLER, TWO DIFFERENT STORE EXPRESSIONS, AND THE WEAKER ONE READ ROWS NO STORE
 * OWNS.
 * =================================================================================================
 *
 * `ThemeAnalyticController::index()` resolves a store id for its permission gate with
 * `getCurrentStore()` and passes that to `getStoreOrderChart()`. Its four main reads — the top-20
 * page URLs and the device, browser and platform breakdowns — did not use it. They took the COLUMN
 * off the principal directly, `->where('store_id', $user->current_store)` (named here without the
 * arrow so a source census cannot be satisfied by this sentence; CLAUDE.md §3 records eight
 * occasions prose did exactly that).
 *
 * THOSE TWO EXPRESSIONS ARE NOT THE SAME VALUE, and the difference is the whole finding.
 * `getCurrentStore()` falls back to `Store::where('created_by', $user->id)->first()` when the column
 * is empty — that fallback exists because the column really CAN be empty for a merchant who owns a
 * store and has never switched to it, which `OperatorStoreSelection`'s docblock records as a
 * legitimate case that stays. For such a merchant the gate resolved their real store and the four
 * reads resolved **null**.
 *
 * AND `where('store_id', null)` IS NOT "NO ROWS". The query builder compiles a null binding to
 * `store_id IS NULL`, and `shetabit_visits.store_id` is NULLABLE — the app's own
 * `2024_01_26_112423_create_visits_table` migration declares it so. Those rows exist and the
 * application writes them: `AppServiceProvider`'s `Visit::creating` hook fills the column from
 * `SanitisedVisitor::attributedStoreId()`, and that hook's own comment says "a console run, a queue
 * job or an unknown slug resolves null and the row honestly names no store". So the four reads
 * served the platform's unattributed traffic — request URLs, device, browser and platform strings,
 * and a distinct-IP count — to a merchant. It is the hazard `OperatorStoreSelection`'s docblock
 * states in capitals as its reason for using 0 rather than null as a refusal sentinel: *"a null
 * sentinel would not match nothing; it would match the orphaned rows, which is a different leak
 * rather than a refusal."*
 *
 * NOT THE OPERATOR. `index()`'s own `type != 'super admin'` branch sends the platform operator to
 * the dashboard, so this is reachable by merchants and their staff only.
 *
 * =================================================================================================
 *  WHY THIS FILE DOES NOT READ THE RENDERED PAGE, STATED RATHER THAN WORKED AROUND
 * =================================================================================================
 *
 * `GET /themean-alytic` answers **HTTP 500 under the suite** and would work in production.
 * `$visitor_url`'s url filter ends in an `orWhere` on the `regexp` operator (the store-homepage
 * pattern; its literal is not quoted here because it contains a comment terminator and closes this
 * docblock early — measured, one PHPUnit load error).
 * SQLite has no `REGEXP` operator: `no such function: regexp`. `KnownUnrenderableRoutesTest`'s docblock already
 * records this route as one of the two "ENVIRONMENT, NOT DEFECTS" members of that list.
 *
 * That statement is the FIRST of the handler's six `shetabit_visits` reads, so it throws before the
 * other three in `index()` run. Three consequences, each handled rather than papered over:
 *
 *   1. The failing statement is the one that carried the defect, and `DB::beforeExecuting()` fires
 *      BEFORE execution — so its bindings are capturable even though it then throws. That is what
 *      the case below reads. `DB::listen()` would not fire at all.
 *   2. `getStoreOrderChart()`'s two reads carry no MySQL-only construct, so they are driven here by
 *      a direct call with a real row set and a real absence.
 *   3. The three breakdown reads that never execute under SQLite are covered by
 *      `Tests\Feature\Tenancy\ReportSurfaceRawPredicateCensusTest`, which reads every raw statement
 *      in this file's source and asserts its predicate's SOURCE, and end-to-end by
 *      `tests/Support/Security/bin/verify-theme-analytic-visit-predicate-on-mysql.php` on a real
 *      MariaDB. Neither a conditionally-skipped test nor a silent gap: CLAUDE.md requires evidence
 *      that cannot live in the suite to be an executable script stating its own preconditions,
 *      because a skip would break the declared outcome set.
 */
final class ThemeAnalyticVisitPredicateTest extends SecurityTestCase
{
    use RefreshDatabase;

    private const URI = '/themean-alytic';

    protected function setUp(): void
    {
        parent::setUp();

        /* CLAUDE.md: with APP_DEBUG on, the debug bar puts extra strings on the page and extra
           queries in the log. Nothing here should be able to read one. */
        config(['app.debug' => false]);
    }

    private function visit(?int $storeId, string $marker): void
    {
        DB::table('shetabit_visits')->insert([
            'store_id' => $storeId,
            'method' => 'GET',
            'url' => 'http://example.test/product/' . strtolower($marker),
            'device' => 'ZZDevice' . $marker,
            'browser' => 'ZZBrowser' . $marker,
            'platform' => 'ZZPlatform' . $marker,
            'ip' => '198.51.100.' . (strlen($marker) % 200 + 1),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** A merchant who owns a store and has never switched to it, admitted to this screen. */
    private function merchantWhoNeverSwitched(): array
    {
        $merchant = $this->makeMerchant(['current_store' => null]);
        $store = $this->makeStore($merchant);
        $this->grantPermission($merchant, 'Manage Store Analytics');
        \Illuminate\Support\Facades\Cache::forget('admin_details');

        return [$merchant->fresh(), $store];
    }

    /**
     * THE PREMISE THE WHOLE FILE RESTS ON, measured rather than quoted: the two expressions really
     * disagree for this principal, and the old one really selects the unattributed rows.
     */
    public function test_premise_the_two_store_expressions_disagree_and_the_old_one_selects_orphans(): void
    {
        [$merchant, $store] = $this->merchantWhoNeverSwitched();

        $this->visit(null, 'Orphan');
        $this->visit((int) $store->id, 'Mine');

        $this->assertEmpty($merchant->current_store, 'Premise: the merchant has never switched store.');

        $this->actingAs($merchant);

        $this->assertSame((int) $store->id, (int) getCurrentStore(),
            'Premise: getCurrentStore() resolves the owned store for this principal, so the gate '
            . 'and the four reads really disagreed.');

        $this->assertSame((int) $store->id, \App\Support\Tenancy\OperatorStoreSelection::reportStoreId(),
            'Premise: the repaired expression resolves the SAME store as the gate, so the repair '
            . 'narrows nobody who was legitimately served.');

        /* THE OLD PREDICATE, run verbatim: it selects the orphan, not nothing. This is what makes
           the absence assertions elsewhere refusals rather than empty tables. */
        $old = DB::table('shetabit_visits')->where('store_id', $merchant->current_store);

        $this->assertStringContainsString('"store_id" is null', $old->toSql(),
            'Premise: `where(store_id, <empty>)` compiles to `store_id IS NULL`. If the builder '
            . 'stopped doing that, this finding is no longer reachable and this file should say so.');

        $this->assertSame(1, $old->count(),
            'Premise: the OLD predicate selects the unattributed visit row. Without this the '
            . 'finding would be an empty screen rather than a disclosure.');
    }

    /**
     * THE DEFECT, ON THE STATEMENT THE HANDLER REALLY ISSUES.
     *
     * Captured with `DB::beforeExecuting()` so the first read's bindings are read even though SQLite
     * then refuses its `regexp`. The oracle is the BINDING: before the repair the statement carried
     * no binding at all for the store (a null compiles into the SQL as `IS NULL`); after it, it
     * binds this merchant's own store id.
     */
    public function test_the_page_url_read_binds_the_resolved_store_and_not_a_null(): void
    {
        [$merchant, $store] = $this->merchantWhoNeverSwitched();

        $this->visit(null, 'Orphan');
        $this->visit((int) $store->id, 'Mine');

        $seen = [];
        DB::beforeExecuting(static function ($query, $bindings) use (&$seen): void {
            if (str_contains((string) $query, 'shetabit_visits')) {
                $seen[] = ['sql' => (string) $query, 'bindings' => (array) $bindings];
            }
        });

        /* The response is a 500 under SQLite BY DESIGN -- see the class docblock. It is asserted so
           that the reason is pinned: if this route starts answering 200 the handler has stopped
           issuing the `regexp` and this file's whole apparatus can be simplified. */
        $response = $this->actingAs($merchant)->get(self::URI);

        $this->assertNotSame(404, $response->status(), self::URI . ': the route does not exist, so nothing below measures the screen.');
        $this->assertNotSame(403, $response->status(), self::URI . ': the principal was refused, so the statements below did not come from the handler.');
        $this->assertNotSame(302, $response->status(), self::URI . ': the principal was redirected (the permission gate or the operator branch), so the handler never ran.');

        $visitReads = array_values(array_filter(
            $seen,
            static fn (array $s): bool => str_contains($s['sql'], 'shetabit_visits')
                && ! str_contains($s['sql'], 'insert into')
        ));

        $this->assertNotSame([], $visitReads,
            'The handler issued no read against `shetabit_visits` at all, so this case measures '
            . 'nothing. Either the screen stopped reading visits or it refused before doing so.');

        foreach ($visitReads as $statement) {
            $this->assertStringNotContainsString('"store_id" is null', $statement['sql'], sprintf(
                "A visit read on the store-analytics screen compiled to `store_id IS NULL`, which\n"
                . "selects the platform's UNATTRIBUTED visit rows rather than nothing. The\n"
                . "predicate must come from one resolved expression, not from the principal's\n"
                . "possibly-empty column. Statement:\n  %s",
                $statement['sql']
            ));

            $this->assertContains(
                (int) $store->id,
                array_map(static fn ($b) => is_numeric($b) ? (int) $b : $b, $statement['bindings']),
                sprintf(
                    "A visit read on the store-analytics screen does not bind this merchant's own\n"
                    . "store id (%d). Statement:\n  %s\n  bindings: %s",
                    (int) $store->id,
                    $statement['sql'],
                    json_encode($statement['bindings'])
                )
            );
        }
    }

    /**
     * THE CHART'S OWN TWO READS, DRIVEN AS DATA AND NOT AS SQL. `getStoreOrderChart()` carries no
     * MySQL-only construct, so it runs here — and it is called directly, which is CLAUDE.md's rule
     * for a handler whose route refuses or fails before the code under test.
     *
     * Both directions: the merchant's own visits are counted, the orphan's are not.
     */
    public function test_the_chart_counts_only_the_resolved_stores_visits(): void
    {
        [$merchant, $store] = $this->merchantWhoNeverSwitched();

        $this->visit((int) $store->id, 'Mine');
        $this->visit(null, 'Orphan');
        $this->visit(null, 'OrphanTwo');

        $this->actingAs($merchant);

        $controller = new \App\Http\Controllers\ThemeAnalyticController();

        $chart = $controller->getStoreOrderChart(
            ['duration' => 'month'],
            'stylique',
            $merchant,
            \App\Support\Tenancy\OperatorStoreSelection::reportStoreId()
        );

        $this->assertIsArray($chart, 'getStoreOrderChart() no longer returns the chart array.');
        $this->assertArrayHasKey('data', $chart, 'The chart lost its visitor series.');
        $this->assertNotSame([], $chart['data'], 'The chart produced no buckets at all, so the counts below prove nothing.');

        /* ONE own visit, and three rows in the table. A count of 3 means the predicate matched the
           orphans too; a count of 0 means it matched nothing and the positive half is vacuous. */
        $this->assertSame(1, (int) $chart['data'][0], sprintf(
            'The chart counted %d visits where the merchant owns exactly 1. There are 3 rows in '
            . '`shetabit_visits`, two of them unattributed, so 3 means the predicate matched the '
            . 'orphans and 0 means it matched nothing.',
            (int) $chart['data'][0]
        ));

        $this->assertSame(1, (int) $chart['unique_data'][0],
            'The unique-visitor count disagrees with the visit count, so the two reads inside '
            . 'getStoreOrderChart() are not taking the same predicate.');

        /* AND THE SAME CALL WITH THE REFUSAL SENTINEL COUNTS NOTHING -- the negative control that
           proves 0 is reachable and that `NO_STORE` really refuses. */
        $refused = $controller->getStoreOrderChart(
            ['duration' => 'month'],
            'stylique',
            $merchant,
            \App\Support\Tenancy\OperatorStoreSelection::NO_STORE
        );

        $this->assertSame(0, (int) $refused['data'][0],
            'OperatorStoreSelection::NO_STORE did not select nothing. `stores.id` is a positive '
            . 'auto-increment, so 0 must be unreachable; if this counts rows the sentinel is not a '
            . 'refusal.');
    }
}
